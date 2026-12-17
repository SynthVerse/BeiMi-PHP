<?php

declare(strict_types=1);

namespace app\api\jxc\controller;

use app\api\jxc\logic\FinanceHistory;
use app\api\jxc\logic\FinanceHistoryPayment;

class FinanceHistoryController extends BaseJxcController
{
    public function records()
    {
        return $this->respond(fn() => FinanceHistory::records($this->request->get()));
    }

    public function preview()
    {
        return $this->respond(fn() => FinanceHistory::preview($this->request->post(false)));
    }

    public function confirm()
    {
        return $this->respond(fn() => FinanceHistory::confirm($this->request->post(false)));
    }

    public function paymentSources()
    {
        return $this->respond(fn() => FinanceHistoryPayment::sources($this->request->get()));
    }

    public function paymentAllocate()
    {
        return $this->respond(fn() => FinanceHistoryPayment::allocate($this->request->post(false)));
    }

    private function respond(callable $action)
    {
        try {
            return $this->data($action());
        } catch (\DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }
}
