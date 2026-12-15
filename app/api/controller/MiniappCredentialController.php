<?php

declare(strict_types=1);

namespace app\api\controller;

use app\api\service\MiniappLoginCredentials;
use DomainException;
use think\facade\Log;

final class MiniappCredentialController extends BaseApiController
{
    public array $notNeedLogin = ['login'];

    public function login()
    {
        return $this->respond(fn(MiniappLoginCredentials $credentials) => $credentials->login(
            $this->input('account'), $this->input('password')
        ));
    }

    public function setup()
    {
        return $this->respond(fn(MiniappLoginCredentials $credentials) => $credentials->setup(
            $this->userId, $this->userInfo['token'] ?? '', $this->input('account'),
            $this->input('password'), $this->input('password_confirm'), $this->input('code')
        ));
    }

    public function changePassword()
    {
        return $this->respond(fn(MiniappLoginCredentials $credentials) => $credentials->changePassword(
            $this->userId, $this->userInfo['token'] ?? '', $this->input('old_password'),
            $this->input('password'), $this->input('password_confirm')
        ));
    }

    public function resetByWechat()
    {
        return $this->respond(fn(MiniappLoginCredentials $credentials) => $credentials->resetByWechat(
            $this->userId, $this->userInfo['token'] ?? '', $this->input('password'),
            $this->input('password_confirm'), $this->input('code')
        ));
    }

    private function input(string $field): string
    {
        $value = $this->request->post($field, '', null);
        return is_string($value) ? $value : '';
    }

    private function respond(callable $operation)
    {
        try {
            return $this->success('操作成功', $operation(new MiniappLoginCredentials()));
        } catch (DomainException $error) {
            $code = $error->getCode();
            $field = match ($code) {
                MiniappLoginCredentials::ACCOUNT_FIELD => 'account',
                MiniappLoginCredentials::PASSWORD_FIELD => 'password',
                MiniappLoginCredentials::CONFIRM_FIELD => 'password_confirm',
                MiniappLoginCredentials::OLD_PASSWORD_FIELD => 'old_password',
                default => '',
            };
            return $this->fail($error->getMessage(), ['field' => $field], $code === -1 ? -1 : 0, 0);
        } catch (\Throwable $error) {
            Log::error('[MiniappCredential] request failed', ['exception' => $error::class]);
            return $this->fail('账号服务暂不可用，请稍后重试', [], 0, 0);
        }
    }
}
