<?php

namespace app\api\jxc\lists;

use app\api\jxc\logic\SalesOrderLogic;
use app\common\model\jxc\SalesOrder;

class SalesOrderLists extends TradeOrderLists
{
    protected function baseQuery()
    {
        $tenantId = (int)(request()->tenantId ?? 0);
        $query = SalesOrder::field([
            'id',
            'order_sn',
            'customer_id',
            'customer_name',
            'warehouse_id',
            'order_money',
            'order_pay_money',
            'order_arrears_money',
            'datetimesingle',
            'status',
            'purpose_type',
            'remarks',
            'source_type',
            'source_id',
            'source_version',
            'settlement_status',
            'cost_status',
            'profit_status',
            'admin_id',
            'create_time',
            'update_time',
        ])->where('tenant_id', $tenantId > 0 ? $tenantId : -1)
            ->where('settlement_status', 'formal');

        $this->keywordSearch($tenantId, 'sales', 'customer_name')->apply($query, 'customer_name');

        $customerId = (int)($this->params['customer_id'] ?? 0);
        if ($customerId > 0) {
            $query->where('customer_id', $customerId);
        }

        $warehouseId = (int)($this->params['warehouse_id'] ?? 0);
        if ($warehouseId > 0) {
            $query->where('warehouse_id', $warehouseId);
        }

        if ((int)($this->params['returnable_only'] ?? 0) === 1) {
            $query->where('status', '<>', SalesOrder::STATUS_RETURNED);
        }

        $this->applyDateBounds($query);

        return $query->order(['datetimesingle' => 'desc', 'id' => 'desc']);
    }

    public function lists(): array
    {
        $lists = $this->baseQuery()
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();

        return $this->keywordSearch((int)(request()->tenantId ?? 0), 'sales', 'customer_name')
            ->appendMatches(SalesOrderLogic::formatList($lists));
    }

    public function count(): int
    {
        return $this->baseQuery()->count();
    }
}
