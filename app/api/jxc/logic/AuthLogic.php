<?php

namespace app\api\jxc\logic;

use app\common\logic\BaseLogic;

class AuthLogic extends BaseLogic
{
    public static function info(array $adminInfo): array
    {
        $userInfo = [
            'id' => (int)($adminInfo['admin_id'] ?? 0),
            'admin_id' => (int)($adminInfo['admin_id'] ?? 0),
            'tenant_id' => (int)($adminInfo['tenant_id'] ?? 0),
            'name' => $adminInfo['name'] ?? '',
            'avatar' => '',
            'role_name' => $adminInfo['role_name'] ?? '',
            'token' => $adminInfo['token'] ?? '',
        ];

        return [
            'token' => $userInfo['token'],
            'user_info' => $userInfo,
        ];
    }

}
