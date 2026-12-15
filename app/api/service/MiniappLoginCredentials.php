<?php

declare(strict_types=1);

namespace app\api\service;

use app\common\cache\UserAccountSafeCache;
use app\common\cache\UserTokenCache;
use app\common\enum\user\UserTerminalEnum;
use app\common\service\wechat\WeChatMnpService;
use DomainException;
use RuntimeException;
use think\db\exception\PDOException;
use think\facade\Db;

final class MiniappLoginCredentials
{
    public const ACCOUNT_FIELD = 1;
    public const PASSWORD_FIELD = 2;
    public const CONFIRM_FIELD = 3;
    public const OLD_PASSWORD_FIELD = 4;
    public const SESSION_EXPIRED = -1;

    // Keep a password check on the path where no account exists.
    private const DUMMY_HASH = '$2y$10$A7Ymw7aNE7tDe0pD/o5TGOWjU1IiTgsHYAkkv4fNLtUXvciHWQSBG';

    public function __construct(private ?WeChatMnpService $wechat = null)
    {
    }

    public function status(int $userId): array
    {
        $account = (string)Db::name('miniapp_login_credential')->where('user_id', $userId)->value('account', '');
        return ['has_login_account' => $account !== '', 'login_account' => $account];
    }

    public function setup(int $userId, string $token, string $account, string $password, string $confirmation, string $code): array
    {
        $account = $this->normalizeAccount($account);
        if ($account === '') {
            throw new DomainException('请输入4～20位字母、数字或下划线，以字母开头', self::ACCOUNT_FIELD);
        }
        $hash = $this->newPasswordHash($password, $confirmation);
        $openid = $this->wechatOpenId($code);

        try {
            return Db::transaction(function () use ($userId, $token, $account, $hash, $openid) {
                $this->lockSessionUser($userId, $token);
                $this->requireWechatBinding($userId, $openid);
                $existing = Db::name('miniapp_login_credential')->where('user_id', $userId)->find();
                if ($existing) {
                    throw new DomainException('账号已设置，设置后不可修改', self::ACCOUNT_FIELD);
                }
                Db::name('miniapp_login_credential')->insert([
                    'user_id' => $userId, 'account' => $account, 'password_hash' => $hash,
                ]);
                return ['has_login_account' => true, 'login_account' => $account];
            });
        } catch (PDOException $error) {
            if (($error->getData()['PDO Error Info']['Driver Error Code'] ?? null) == 1062
                || str_contains($error->getMessage(), '1062 Duplicate entry')) {
                throw new DomainException('账号已被占用，请换一个', self::ACCOUNT_FIELD);
            }
            throw $error;
        }
    }

    public function login(string $account, string $password): array
    {
        $account = $this->normalizeAccount($account);
        $attempts = new UserAccountSafeCache('miniapp-account:' . $account);
        $ipAttempts = new UserAccountSafeCache('miniapp-login');
        $ipAttempts->count = 75;
        $this->requireAvailableAttempt($attempts);
        $this->requireAvailableAttempt($ipAttempts);
        $userId = $account === '' ? 0 : (int)Db::name('miniapp_login_credential')->where('account', $account)->value('user_id');
        $session = Db::transaction(function () use ($userId, $password) {
            $user = $userId ? $this->lockUser($userId) : null;
            $credential = $user ? Db::name('miniapp_login_credential')->where('user_id', $userId)->lock(true)->find() : null;
            $matches = $this->validPassword($password)
                && password_verify($password, $credential['password_hash'] ?? self::DUMMY_HASH);
            if (!$matches || !$credential || (int)$user['is_disable'] !== 0) {
                return [];
            }
            Db::table('la_user')->where('id', $userId)->update([
                'login_time' => time(), 'login_ip' => request()->ip(),
            ]);
            return $this->issueSession($userId);
        });
        if (!$session) {
            $attempts->record();
            $ipAttempts->record();
            throw new DomainException('账号或密码错误');
        }
        $attempts->relieve();
        return $session;
    }

    public function changePassword(int $userId, string $token, string $oldPassword, string $password, string $confirmation): array
    {
        $attempts = new UserAccountSafeCache('miniapp-change-password:' . $userId);
        $this->requireAvailableAttempt($attempts);
        $hash = $this->newPasswordHash($password, $confirmation);
        return $this->replacePassword($userId, $token, $hash, function (array $credential) use ($attempts, $oldPassword) {
            if (!$this->validPassword($oldPassword) || !password_verify($oldPassword, $credential['password_hash'])) {
                $attempts->record();
                throw new DomainException('原密码不正确', self::OLD_PASSWORD_FIELD);
            }
            $attempts->relieve();
        });
    }

    public function resetByWechat(int $userId, string $token, string $password, string $confirmation, string $code): array
    {
        $hash = $this->newPasswordHash($password, $confirmation);
        $openid = $this->wechatOpenId($code);
        return $this->replacePassword($userId, $token, $hash, fn() => $this->requireWechatBinding($userId, $openid));
    }

    private function replacePassword(int $userId, string $token, string $hash, callable $verify): array
    {
        return Db::transaction(function () use ($userId, $token, $hash, $verify) {
            $this->lockSessionUser($userId, $token);
            $credential = Db::name('miniapp_login_credential')->where('user_id', $userId)->lock(true)->find();
            if (!$credential) {
                throw new DomainException('请先设置登录账号');
            }
            $verify($credential);
            Db::name('miniapp_login_credential')->where('user_id', $userId)->update(['password_hash' => $hash]);
            UserTokenCache::revokeUserSessions($userId);
            return $this->issueSession($userId);
        });
    }

    private function issueSession(int $userId): array
    {
        $session = UserTokenService::setToken((object)['id' => $userId], UserTerminalEnum::WECHAT_MMP);
        if (!$session || empty($session['token'])) {
            throw new RuntimeException('Unable to issue a personal session');
        }
        return $session;
    }

    private function lockUser(int $userId): ?array
    {
        return Db::table('la_user')->where('id', $userId)->whereNull('delete_time')->lock(true)->find();
    }

    private function lockSessionUser(int $userId, string $token): void
    {
        $user = $this->lockUser($userId);
        $session = Db::table('la_user_session')->where('user_id', $userId)->where('token', $token)
            ->where('expire_time', '>', time())->lock(true)->find();
        if (!$user || (int)$user['is_disable'] !== 0 || !$session) {
            throw new DomainException('登录已失效，请重新登录', self::SESSION_EXPIRED);
        }
    }

    private function wechatOpenId(string $code): string
    {
        if ($code !== '' && strlen($code) <= 128) {
            try {
                $response = ($this->wechat ?? new WeChatMnpService())->getMnpResByCode($code);
                if (is_string($response['openid'] ?? null) && $response['openid'] !== '') {
                    return $response['openid'];
                }
            } catch (\Throwable) {
                // Provider errors can include the submitted code in request details.
            }
        }
        throw new DomainException('微信身份核验失败，请重试');
    }

    private function requireWechatBinding(int $userId, string $openid): void
    {
        $binding = Db::table('la_user_auth')->where('user_id', $userId)
            ->where('terminal', UserTerminalEnum::WECHAT_MMP)->where('openid', $openid)->value('openid');
        if ($binding !== $openid) {
            throw new DomainException('请使用绑定此账号的微信核验');
        }
    }

    private function requireAvailableAttempt(UserAccountSafeCache $attempts): void
    {
        if (!$attempts->isSafe()) {
            throw new DomainException('密码尝试次数过多，请15分钟后重试');
        }
    }

    private function normalizeAccount(string $account): string
    {
        $account = strtolower(trim($account));
        return preg_match('/\A[a-z][a-z0-9_]{3,19}\z/', $account) ? $account : '';
    }

    private function validPassword(string $password): bool
    {
        // Printable ASCII keeps the full 64-character range within bcrypt's input limit.
        return trim($password) !== '' && preg_match('/\A[\x20-\x7e]{8,64}\z/', $password) === 1;
    }

    private function newPasswordHash(string $password, string $confirmation): string
    {
        if (!$this->validPassword($password)) {
            throw new DomainException('请输入8～64位密码，可用英文字母、数字和符号', self::PASSWORD_FIELD);
        }
        if ($password !== $confirmation) {
            throw new DomainException('两次输入的密码不一致', self::CONFIRM_FIELD);
        }
        return password_hash($password, PASSWORD_BCRYPT);
    }
}
