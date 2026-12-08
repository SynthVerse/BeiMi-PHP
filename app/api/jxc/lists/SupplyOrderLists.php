<?php

namespace app\api\jxc\lists;

use app\api\jxc\logic\SupplyOrderLogic;
use app\common\model\jxc\OrderGoods;
use app\common\model\jxc\SupplyOrder;

class SupplyOrderLists extends TradeOrderLists
{
    protected function baseQuery()
    {
        $tenantId = (int)(request()->tenantId ?? 0);
        if ($tenantId <= 0) {
            throw new \RuntimeException('租户无效');
        }
        $query = SupplyOrder::field([
            'id',
            'order_sn',
            'supplier_id',
            'supplier_name',
            'warehouse_id',
            'order_money',
            'order_pay_money',
            'order_arrears_money',
            'datetimesingle',
            'status',
            'return_status',
            'purpose_type',
            'remarks',
            'admin_id',
            'create_time',
            'update_time',
        ])->where('tenant_id', $tenantId);

        $this->keywordSearch($tenantId, 'supply', 'supplier_name')->apply($query, 'supplier_name');

        $goodsId = (int)($this->params['goods_id'] ?? 0);
        if ($goodsId > 0) {
            $orderIds = OrderGoods::where('goods_id', $goodsId)
                ->where('tenant_id', $tenantId)
                ->where('order_type', 'supply')
                ->group('order_id')
                ->column('order_id');

            if (!empty($orderIds)) {
                $query->whereIn('id', $orderIds);
            } else {
                $query->where('id', 0);
            }
        }

        $supplierId = (int)($this->params['supplier_id'] ?? 0);
        if ($supplierId > 0) {
            $query->where('supplier_id', $supplierId);
        }

        $warehouseId = (int)($this->params['warehouse_id'] ?? 0);
        if ($warehouseId > 0) {
            $query->where('warehouse_id', $warehouseId);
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

        return $this->keywordSearch((int)(request()->tenantId ?? 0), 'supply', 'supplier_name')
            ->appendMatches(SupplyOrderLogic::formatList($lists));
    }

    public function count(): int
    {
        return $this->baseQuery()->count();
    }
}
