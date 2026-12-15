<?php

declare(strict_types=1);

use app\api\service\MiniappLoginCredentials;
use app\api\service\UserTokenService;
use app\common\cache\UserTokenCache;
use app\common\enum\user\UserTerminalEnum;
use app\common\service\jxc\StoreMembershipService;
use app\common\service\wechat\WeChatMnpService;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

final class MiniappLoginCredentialWorkflowTest extends TestCase
{
    public function test_password_login_and_recovery_use_the_bound_personal_identity(): void
    {
        Db::startTrans();
        try {
            $suffix = bin2hex(random_bytes(5));
            $session = $this->personalSession($suffix, 'bound');
            $peer = $this->personalSession($suffix, 'peer');
            $userId = $session['user_id'];
            $wechat = $this->createMock(WeChatMnpService::class);
            $wechat->method('getMnpResByCode')->willReturnCallback(static fn(string $code) => [
                'openid' => "$code-$suffix",
            ]);
            $credentials = new MiniappLoginCredentials($wechat);
            $account = 'owner_' . $suffix;
            $password = 'First pass !1';
            $newPassword = 'Second pass !2';

            self::assertSame(['has_login_account' => false, 'login_account' => ''], $credentials->status($userId));
            $credentials->setup($userId, $session['token'], strtoupper($account), $password, $password, 'bound');
            self::assertSame($account, $credentials->status($userId)['login_account']);
            $this->assertRejected('账号已设置，设置后不可修改', fn() => $credentials->setup(
                $userId, $session['token'], 'other_' . $suffix, $password, $password, 'bound'
            ));
            $this->assertRejected('账号已被占用，请换一个', fn() => $credentials->setup(
                $peer['user_id'], $peer['token'], strtoupper($account), $password, $password, 'peer'
            ));

            $loggedIn = $credentials->login(strtoupper($account), $password);
            self::assertSame($userId, $loggedIn['user_id']);
            self::assertSame(0, $loggedIn['tenant_id']);
            self::assertSame([], StoreMembershipService::listTenants($userId));
            $ownedStore = $this->ownedStore($userId, 'Own-' . $suffix);
            $peerStore = $this->ownedStore($peer['user_id'], 'Peer-' . $suffix);
            StoreMembershipService::switchTenant($userId, $ownedStore, $loggedIn['token']);
            $this->assertRejected('原密码不正确', fn() => $credentials->changePassword(
                $userId, $loggedIn['token'], 'Wrong pass !', $newPassword, $newPassword
            ));
            $this->assertRejected('请使用绑定此账号的微信核验', fn() => $credentials->resetByWechat(
                $userId, $loggedIn['token'], $newPassword, $newPassword, 'other'
            ));
            $replacement = $credentials->resetByWechat($userId, $loggedIn['token'], $newPassword, $newPassword, 'bound');
            self::assertSame($userId, $replacement['user_id']);
            self::assertNotSame($loggedIn['token'], $replacement['token']);
            self::assertFalse((new UserTokenCache())->getUserInfo($loggedIn['token']));
            $this->assertRejected('账号或密码错误', fn() => $credentials->login($account, $password));

            $loggedIn = $credentials->login($account, $newPassword);
            self::assertSame($userId, $loggedIn['user_id']);
            self::assertSame($ownedStore, $loggedIn['tenant_id']);
            self::assertSame([$ownedStore], array_column(StoreMembershipService::listTenants($loggedIn['user_id']), 'id'));
            self::assertFalse(StoreMembershipService::requireCurrentMembership($loggedIn['user_id'], $peerStore));
            $changed = $credentials->changePassword($userId, $loggedIn['token'], $newPassword, $password, $password);
            self::assertFalse((new UserTokenCache())->getUserInfo($loggedIn['token']));
            UserTokenService::expireToken($changed['token']);
            self::assertFalse((new UserTokenCache())->getUserInfo($changed['token']));
        } finally {
            Db::rollback();
        }
    }

    private function personalSession(string $suffix, string $wechat): array
    {
        $userId = (int)Db::name('user')->insertGetId([
            'tenant_id' => 0, 'sn' => random_int(100000000, 999999999),
            'account' => "$wechat-$suffix", 'nickname' => '账号测试用户',
        ]);
        Db::name('user_auth')->insert([
            'tenant_id' => 0, 'user_id' => $userId, 'openid' => "$wechat-$suffix",
            'terminal' => UserTerminalEnum::WECHAT_MMP,
        ]);
        return UserTokenService::setToken((object)['id' => $userId], UserTerminalEnum::WECHAT_MMP);
    }

    private function ownedStore(int $userId, string $sn): int
    {
        $now = time();
        $tenantId = (int)Db::name('tenant')->insertGetId([
            'sn' => $sn, 'name' => '账号测试门店', 'disable' => 0,
            'expired_time' => $now + 3600, 'create_time' => $now, 'update_time' => $now,
        ]);
        Db::name('tenant_member')->insert([
            'tenant_id' => $tenantId, 'user_id' => $userId, 'role' => 'owner', 'status' => 1,
            'create_time' => $now, 'update_time' => $now,
        ]);
        return $tenantId;
    }

    private function assertRejected(string $message, callable $operation): void
    {
        try {
            $operation();
            self::fail('The operation was expected to be rejected.');
        } catch (DomainException $error) {
            self::assertSame($message, $error->getMessage());
        }
    }
}
