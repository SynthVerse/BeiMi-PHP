<?php

namespace app\api\jxc\controller;

use app\api\jxc\logic\FinanceSetupLogic;

class FinanceSetupController extends BaseJxcController
{
    public function workbench() { return $this->respond(FinanceSetupLogic::workbench($this->request->get())); }
    public function openingGuide() { return $this->respond(FinanceSetupLogic::openingGuide()); }
    public function accounts() { return $this->respond(FinanceSetupLogic::accounts()); }
    public function saveAccount() { return $this->respond(FinanceSetupLogic::saveAccount($this->request->post())); }
    public function removeAccount()
    {
        $params = $this->request->post();
        $raw = $this->request->post(false);
        // 保留明确的 JSON 布尔选择；默认 trim 会把 false 变成空字符串。
        if (array_key_exists('remove_opening_draft', $raw)) { $params['remove_opening_draft'] = $raw['remove_opening_draft']; }
        return $this->respond(FinanceSetupLogic::removeAccount($params));
    }
    public function opening() { return $this->respond(FinanceSetupLogic::opening()); }
    public function openingSubjects() { return $this->respond(FinanceSetupLogic::opening($this->request->get(), true)); }

    private function respond(array|false $result)
    {
        return $result === false ? $this->fail(FinanceSetupLogic::getError()) : $this->data($result);
    }
}
