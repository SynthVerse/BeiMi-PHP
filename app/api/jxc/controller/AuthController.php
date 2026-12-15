<?php

namespace app\api\jxc\controller;

use app\api\jxc\logic\AuthLogic;

class AuthController extends BaseJxcController
{
    public function info()
    {
        $this->refreshIdentityContext();

        if ($this->adminId <= 0 && (int)($this->adminInfo['user_id'] ?? 0) <= 0) {
            return $this->fail('登录超时，请重新登录', [], -1, 0);
        }

        return $this->data(AuthLogic::info($this->adminInfo));
    }

}
