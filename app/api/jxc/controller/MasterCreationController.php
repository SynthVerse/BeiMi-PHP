<?php

namespace app\api\jxc\controller;

use app\api\jxc\logic\MasterCreationReceipt;

class MasterCreationController extends BaseJxcController
{
    public function result()
    {
        $params = $this->request->get();
        $result = MasterCreationReceipt::lookup($params);
        return $result === false ? $this->fail(MasterCreationReceipt::getError()) : $this->data($result);
    }
}
