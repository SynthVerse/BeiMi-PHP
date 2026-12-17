<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use DomainException;
use think\db\Query;
use think\facade\Db;

final class GoodsOperations
{
    public function __construct(private readonly int $tenant, private readonly bool $financeVisible = false)
    {
    }

    public function summary(int $goodsId, int $warehouse = 0): array
    {
        $goods = $this->scope($goodsId, $warehouse);
        $warehouses = Db::name('warehouse')->where('tenant_id', $this->tenant)
            ->field('id,name,is_enabled')->order('id')->select()->toArray();
        $query = Db::name('warehouse_sku_balance')->alias('b')
            ->join('warehouse w', 'w.id=b.warehouse_id AND w.tenant_id=b.tenant_id')
            ->join('goods_sku s', 's.id=b.sku_id AND s.goods_id=b.goods_id AND s.tenant_id=b.tenant_id')
            ->where('b.tenant_id', $this->tenant)->where('b.goods_id', $goodsId)
            ->field('b.warehouse_id,w.name AS warehouse_name,b.sku_id,s.sku_name,b.base_unit_id,b.base_unit_name AS unit,'
                . 'b.on_hand_qty AS on_hand,b.reserved_qty AS reserved,b.available_qty AS available');
        $rows = $this->filterWarehouse($query, 'b', $warehouse)->order('b.warehouse_id,b.sku_id')->select()->toArray();
        $totals = ['on_hand' => '0.0000', 'reserved' => '0.0000', 'available' => '0.0000'];
        foreach ($rows as &$row) {
            $row['warehouse_id'] = (int)$row['warehouse_id'];
            $row['sku_id'] = (int)$row['sku_id'];
            foreach ($totals as $key => $total) {
                $row[$key] = bcadd((string)$row[$key], '0', 4);
                $totals[$key] = bcadd($total, $row[$key], 4);
            }
        }
        unset($row);

        $units = array_unique(array_map(static fn(array $row): string => $row['base_unit_id'] . ':' . $row['unit'], $rows));
        $mixedUnits = count($units) > 1;
        if ($mixedUnits) {
            $totals = array_fill_keys(array_keys($totals), null);
        }
        $average = null;
        if ($this->financeVisible) {
            $this->addInventoryExceptions($rows, $goodsId, $warehouse);
            $average = $this->singleInventoryCost($rows);
        }
        return [
            'goods_id' => $goodsId,
            'cost_visible' => $this->financeVisible,
            'unit' => $mixedUnits ? '' : ($rows[0]['unit'] ?? (string)$goods['units']),
            'warehouse_id' => $warehouse,
            'warehouses' => $warehouses,
            'stock' => $totals + ['rows' => $rows, 'mixed_units' => $mixedUnits],
            'prices' => [
                'purchase' => $this->latestPrice($goodsId, $warehouse, 'purchase'),
                'sale' => $this->latestPrice($goodsId, $warehouse, 'sale'),
                'average' => $average,
            ],
        ];
    }

    public function records(int $goodsId, int $warehouse, string $kind, int $page, int $size, int $sku = 0): array
    {
        $this->scope($goodsId, $warehouse);
        if ($page < 1 || $page > 100000 || $size < 1 || $size > 50) {
            throw new DomainException('分页参数无效');
        }
        if ($sku < 0 || ($sku > 0 && !Db::name('goods_sku')->where([
            'id' => $sku, 'tenant_id' => $this->tenant, 'goods_id' => $goodsId,
        ])->find())) {
            throw new DomainException('规格不属于当前商品');
        }
        $query = match ($kind) {
            'purchase', 'sale' => $this->tradeQuery($goodsId, $warehouse, $kind),
            'stock' => $this->stockQuery($goodsId, $warehouse),
            default => throw new DomainException('经营记录类型无效'),
        };
        if ($sku > 0) {
            $query->where($kind === 'stock' ? 'f.sku_id' : 'r.sku_id', $sku);
        }
        $rows = $query->limit(($page - 1) * $size, $size + 1)->select()->toArray();
        return ['rows' => array_map(self::formatRecord(...), array_slice($rows, 0, $size)), 'has_more' => count($rows) > $size];
    }

    private function scope(int $goodsId, int $warehouse): array
    {
        $goods = $this->tenant > 0 && $goodsId > 0
            ? Db::name('goods')->where('tenant_id', $this->tenant)->where('id', $goodsId)->field('units')->find()
            : null;
        if (!$goods) {
            throw new DomainException('商品不在当前门店');
        }
        if ($warehouse < 0 || ($warehouse > 0 && !Db::name('warehouse')->where('tenant_id', $this->tenant)->where('id', $warehouse)->find())) {
            throw new DomainException('仓库不在当前门店');
        }
        return $goods;
    }

    private function filterWarehouse(Query $query, string $alias, int $warehouse): Query
    {
        return $warehouse > 0 ? $query->where($alias . '.warehouse_id', $warehouse) : $query;
    }

    private function addInventoryExceptions(array &$rows, int $goods, int $warehouse): void
    {
        $scope = ['source.goods_id' => $goods];
        if ($warehouse) { $scope['source.warehouse_id'] = $warehouse; }
        if ($this->tenant !== FinanceAccess::tenant()) { throw new \DomainException('门店已切换'); }
        $result = NegativeInventoryLogic::todos(['status' => 'open'], $scope);
        if ($result === false) { throw new \DomainException(NegativeInventoryLogic::getError()); }
        [$groups, $single] = NegativeOutboundQuery::groupOpen($result['lists'], $this->tenant);
        $byDimension = $byGroup = $pending = [];
        foreach ($groups as $group) {
            unset($group['first']);
            $byGroup[$group['warehouse_id'] . ':' . $group['sku_id']][] = $group;
        }
        foreach ($result['lists'] as $issue) {
            if ($issue['cost_status'] === 'pending') { $pending[$issue['warehouse_id'] . ':' . $issue['sku_id']] = true; }
        }
        foreach ($single as $exception) {
            $key = $exception['warehouse_id'] . ':' . $exception['sku_id'];
            $byDimension[$key][] = array_intersect_key($exception, array_flip([
                'id', 'warehouse_id', 'sku_id', 'remaining_qty', 'cost_status', 'sales_order_id', 'source_type', 'source_label', 'occurred_time',
            ]));
        }
        foreach ($rows as &$row) {
            $key = $row['warehouse_id'] . ':' . $row['sku_id'];
            $issues = $byDimension[$key] ?? [];
            $row['negative_groups'] = $byGroup[$key] ?? [];
            $row['attribution_id'] = count($issues) === 1 ? (int)$issues[0]['id'] : null;
            $row['exceptions'] = $issues;
            if (isset($pending[$key])) {
                $row['cost_status'] = 'pending';
            }
        }
        unset($row);
    }

    private function singleInventoryCost(array &$rows): ?array
    {
        if (count($rows) !== 1 || bccomp($rows[0]['on_hand'], '0', 4) <= 0 || !FinanceIntegration::active()) {
            return null;
        }
        $row = &$rows[0];
        $cost = (new FinanceCostLedger($this->tenant))->balance($row['warehouse_id'], $row['sku_id']);
        $row['cost_status'] = ($row['cost_status'] ?? '') === 'pending' || $cost['pending']
            || bccomp($cost['quantity'], $row['on_hand'], 4) !== 0 ? 'pending' : 'confirmed';
        return $row['cost_status'] === 'confirmed' && $cost['unit_cost'] !== null
            ? ['price' => bcadd($cost['unit_cost'], '0.005', 2), 'unit' => $row['unit'], 'sku_id' => $row['sku_id'], 'sku_name' => $row['sku_name']]
            : null;
    }

    private function latestPrice(int $goods, int $warehouse, string $kind): ?array
    {
        $record = $this->tradeQuery($goods, $warehouse, $kind)->whereNotNull('price')->find();
        if (!$record) {
            return null;
        }
        $price = array_intersect_key(self::formatRecord($record), array_flip(['price', 'unit', 'sku_id', 'sku_name']));
        return $price['unit'] !== '' ? $price : null;
    }

    private function tradeQuery(int $goods, int $warehouse, string $kind): Query
    {
        $isSale = $kind === 'sale';
        $source = $isSale ? 'sales' : 'supply';
        $party = $isSale ? 'customer_name' : 'supplier_name';
        $unit = $isSale ? "COALESCE(NULLIF(g.pricing_unit_name,''),g.units)" : 'g.units';
        $orders = Db::name('order_goods')->alias('g')
            ->join(($isSale ? 'sales_order' : 'supply_order') . ' o', 'o.id=g.order_id AND o.tenant_id=g.tenant_id')
            ->leftJoin('warehouse w', 'w.id=o.warehouse_id AND w.tenant_id=o.tenant_id')
            ->where('g.tenant_id', $this->tenant)->where('g.goods_id', $goods)->where('g.order_type', $source)
            ->fieldRaw("g.id,g.order_id,'{$source}' AS source_type,o.datetimesingle AS occurred,o.{$party} AS party,"
                . "o.warehouse_id,w.name AS warehouse_name,g.sku_id,g.sku_name,g.number AS quantity,{$unit} AS unit,g.price,g.amount,"
                . 'NULL AS balance, o.order_sn AS label');
        if ($isSale) {
            $orders->where('o.settlement_status', 'formal');
        }
        $this->filterWarehouse($orders, 'o', $warehouse);
        if (!$isSale && $this->financeVisible) {
            $orders->union($this->financePurchases($goods, $warehouse)->buildSql(false), true);
        }
        return Db::table([$orders->buildSql() => 'r'])->order('occurred desc, id desc, source_type asc');
    }

    private function financePurchases(int $goods, int $warehouse): Query
    {
        $arrivals = Db::name('finance_purchase_arrival_line')->alias('a')
            ->join('goods_sku s', 's.id=a.sku_id AND s.tenant_id=a.tenant_id')
            ->join('finance_document d', 'd.id=a.document_id AND d.tenant_id=a.tenant_id')
            ->leftJoin('finance_purchase_legacy_link l', 'l.arrival_line_id=a.id AND l.tenant_id=a.tenant_id')
            ->leftJoin('finance_purchase_settlement_line p', 'p.arrival_line_id=a.id AND p.tenant_id=a.tenant_id')
            ->leftJoin('warehouse w', 'w.id=a.warehouse_id AND w.tenant_id=a.tenant_id')
            ->leftJoin('vendor v', 'v.id=a.vendor_id AND v.tenant_id=a.tenant_id')
            ->where('a.tenant_id', $this->tenant)->where('s.goods_id', $goods)->where('d.status', 'confirmed')->whereNull('l.id')
            ->fieldRaw("COALESCE(p.id,a.id) AS id,a.document_id AS order_id,'finance_purchase_arrival' AS source_type,"
                . 'UNIX_TIMESTAMP(a.business_date) AS occurred,v.supplier_name AS party,a.warehouse_id,w.name AS warehouse_name,'
                . "a.sku_id,s.sku_name,COALESCE(p.settlement_quantity,a.actual_quantity) AS quantity,"
                . "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(a.snapshot,'$.base_unit_name')),s.base_unit_name) AS unit,p.price,p.amount,"
                . "NULL AS balance,'' AS label");
        return $this->filterWarehouse($arrivals, 'a', $warehouse);
    }

    private function stockQuery(int $goods, int $warehouse): Query
    {
        $flows = Db::name('stock_flow')->alias('f')
            ->leftJoin('warehouse w', 'w.id=f.warehouse_id AND w.tenant_id=f.tenant_id')
            ->leftJoin('goods_sku s', 's.id=f.sku_id AND s.goods_id=f.goods_id AND s.tenant_id=f.tenant_id')
            ->where('f.tenant_id', $this->tenant)->where('f.goods_id', $goods)
            ->fieldRaw("f.id,f.order_id,f.order_type AS source_type,f.create_time AS occurred,'' AS party,f.warehouse_id,"
                . 'w.name AS warehouse_name,f.sku_id,s.sku_name,f.after_stock-f.before_stock AS quantity,s.base_unit_name AS unit,'
                . 'NULL AS price,NULL AS amount,f.after_stock AS balance,f.order_sn AS label')
            ->order('f.create_time desc,f.id desc');
        return $this->filterWarehouse($flows, 'f', $warehouse);
    }

    private static function formatRecord(array $row): array
    {
        $row['date'] = (int)$row['occurred'] > 0 ? date('Y-m-d', (int)$row['occurred']) : '';
        unset($row['occurred']);
        foreach (['id', 'order_id', 'warehouse_id', 'sku_id'] as $key) {
            $row[$key] = (int)$row[$key];
        }
        foreach (['party', 'warehouse_name', 'sku_name', 'unit', 'label'] as $key) {
            $row[$key] = (string)$row[$key];
        }
        foreach (['quantity' => 4, 'price' => 2, 'amount' => 2, 'balance' => 4] as $key => $scale) {
            $row[$key] = $row[$key] === null ? null : bcadd((string)$row[$key], '0', $scale);
        }
        return $row;
    }
}
