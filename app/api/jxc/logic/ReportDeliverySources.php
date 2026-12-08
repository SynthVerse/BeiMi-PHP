<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 仅在实际交货时确认商品的进货来源；所有数量均使用该仓 SKU 的库存基础单位。 */
final class ReportDeliverySources
{
    private static function lots()
    {
        return Db::name('report_arrival_source')->where('tenant_id', FinanceAccess::tenant());
    }

    private static function uses()
    {
        return Db::name('report_delivery_source')->where('tenant_id', FinanceAccess::tenant());
    }

    private static function minimum(string $left, string $right): string
    {
        return bccomp($left, $right, 4) < 0 ? $left : $right;
    }

    private static function positive(string $value): string
    {
        return bccomp($value, '0', 4) > 0 ? $value : '0.0000';
    }

    public static function received(array $source, string $quantity, string $stockAfter): void
    {
        self::lots()->insert($source + ['tenant_id' => FinanceAccess::tenant(), 'received_quantity' => $quantity,
            'remaining_quantity' => self::minimum($quantity, self::positive($stockAfter))]);
    }

    public static function linkSupply(int $arrivalLine, int $supplyOrder, int $supplyLine, string $sn): void
    {
        self::lots()->where('arrival_line_id', $arrivalLine)->update([
            'supply_order_id' => $supplyOrder, 'supply_line_id' => $supplyLine, 'source_sn' => $sn,
        ]);
    }

    public static function removeSupply(int $orderId): void
    {
        $ids = self::lots()->where('supply_order_id', $orderId)->order('id')->lock(true)->column('id');
        if (!$ids) { return; }
        if (self::uses()->whereIn('source_id', $ids)->lock(true)->find()) {
            throw new \DomainException('这张进货单已有实际交货记录，请保留原单并办理关联更正');
        }
        self::lots()->whereIn('id', $ids)->delete();
    }

    /** 已知原进货行的退供应商只冲减该来源。其他未指定来源的出库不能虚构批次去向。 */
    public static function otherOutbound(int $warehouse, int $sku, string $quantity, int $supplyLine = 0, int $arrivalLine = 0): void
    {
        $query = self::lots()->where('warehouse_id', $warehouse)->where('sku_id', $sku);
        if ($arrivalLine || $supplyLine) {
            $query->where($arrivalLine ? 'arrival_line_id' : 'supply_line_id', $arrivalLine ?: $supplyLine);
        }
        // 无法分清来自哪一批时，仅保留每批仍能肯定存在的部分，其他仍是可用库存。
        $query->where('remaining_quantity', '>', 0)->update([
            'remaining_quantity' => Db::raw('GREATEST(0, remaining_quantity - :outbound_qty)', ['outbound_qty' => $quantity]),
        ]);
    }

    public static function supplierReturnBack(int $warehouse, string $quantity, string $stockAfter, int $arrivalLine = 0, int $supplyLine = 0): void
    {
        if (!$arrivalLine && !$supplyLine) { return; }
        $row = self::lots()->where('warehouse_id', $warehouse)
            ->where($arrivalLine ? 'arrival_line_id' : 'supply_line_id', $arrivalLine ?: $supplyLine)->lock(true)->find();
        if (!$row) { return; }
        $used = (string)self::uses()->where('source_id', $row['id'])->sum('quantity');
        $addition = self::minimum($quantity, self::positive($stockAfter));
        $maximum = self::positive(bcsub((string)$row['received_quantity'], $used, 4));
        self::lots()->where('id', $row['id'])->update(['remaining_quantity' =>
            self::minimum($maximum, bcadd((string)$row['remaining_quantity'], $addition, 4))]);
    }

    public static function options(array $item, bool $lock = false): array
    {
        $warehouse = (int)$item['warehouse_id'];
        $sku = (int)$item['sku_id'];
        $balance = Db::name('warehouse_sku_balance')->where('tenant_id', FinanceAccess::tenant())
            ->where('warehouse_id', $warehouse)->where('sku_id', $sku)->lock($lock)->find();
        $onHand = self::positive((string)($balance['on_hand_qty'] ?? '0'));
        if (bccomp($onHand, '0', 4) <= 0) { return []; }
        $rows = self::lots()->where('warehouse_id', $warehouse)->where('sku_id', $sku)->where('remaining_quantity', '>', 0)
            ->order('arrival_date,id')->lock($lock)->select()->toArray();
        $options = [];
        $covered = '0.0000';
        $unit = (string)$item['base_unit_name'];
        foreach ($rows as $row) {
            $available = self::minimum((string)$row['remaining_quantity'], $onHand);
            $covered = bcadd($covered, $available, 4);
            $options[] = self::describe($row, $unit) + ['available_quantity' => $available];
        }
        $untraced = bcsub($onHand, $covered, 4);
        if ($rows && bccomp($untraced, '0', 4) > 0) {
            $options[] = self::describe(null, $unit) + ['available_quantity' => $untraced];
        }
        return $options;
    }

    private static function describe(?array $lot, string $unit): array
    {
        return ['source_key' => $lot ? 'receipt:' . $lot['id'] : 'stock',
            'source_label' => $lot ? trim($lot['supplier_name'] . ' ' . $lot['source_sn']) : '其他库存',
            'supplier_name' => $lot['supplier_name'] ?? '', 'source_sn' => $lot['source_sn'] ?? '',
            'arrival_date' => $lot['arrival_date'] ?? '', 'base_unit_name' => $unit,
            'supply_order_id' => (int)($lot['supply_order_id'] ?? 0), 'supply_line_id' => (int)($lot['supply_line_id'] ?? 0),
            'arrival_id' => (int)($lot['arrival_id'] ?? 0), 'arrival_line_id' => (int)($lot['arrival_line_id'] ?? 0)];
    }

    public static function submittedItems(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > 200) {
            throw new \DomainException('请核对报货商品的货源选择');
        }
        $items = [];
        foreach ($input as $row) {
            $id = FinanceValue::id($row['report_item_id'] ?? null);
            if (isset($items[$id]) || !is_array($row['sources'] ?? null)) {
                throw new \DomainException('报货商品的货源重复或缺失');
            }
            $items[$id] = $row['sources'];
        }
        return $items;
    }

    public static function quantities(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > 200) {
            throw new \DomainException('请选择有效的出库货源');
        }
        $quantities = [];
        foreach ($input as $entry) {
            $key = $entry['source_key'] ?? null;
            if (!is_string($key) || !preg_match('/^(stock|receipt:[1-9][0-9]{0,17})$/D', $key) || isset($quantities[$key])) {
                throw new \DomainException('所选出库货源无效或重复');
            }
            $amount = $entry['quantity'] ?? null;
            if ((!is_string($amount) && !is_int($amount)) || !preg_match('/^(0|[1-9][0-9]{0,11})(\.[0-9]{1,4})?$/D', (string)$amount)
                || bccomp((string)$amount, '0', 4) <= 0) { throw new \DomainException('货源用量必须大于零，最多四位小数'); }
            $quantities[$key] = bcadd((string)$amount, '0', 4);
        }
        ksort($quantities);
        return $quantities;
    }

    /** 与实际出库共用事务和仓库 SKU 锁；这里只记录归属，不再扣一次库存。 */
    public static function record(int $event, array $item, string $actual, array $requested): void
    {
        $options = array_column(self::options($item, true), 'available_quantity', 'source_key');
        $selected = $requested;
        $available = '0.0000';
        foreach ($options as $amount) { $available = bcadd($available, $amount, 4); }
        $untraceable = $options ? self::positive(bcsub($actual, $available, 4)) : $actual;
        if (count($options) > 1 && !$requested) {
            throw new \DomainException($item['goods_name'] . '有多个货源，请确认各来源的实际用量');
        }
        if (!$requested && $options) {
            $key = array_key_first($options);
            $selected[$key] = self::minimum($options[$key], $actual);
        }
        $options['stock'] = bcadd($options['stock'] ?? '0', $untraceable, 4);
        $total = '0.0000';
        foreach ($selected as $key => $amount) {
            if (!isset($options[$key]) || bccomp($amount, $options[$key], 4) > 0) {
                throw new \DomainException($item['goods_name'] . '所选货源的剩余量已变化，请重新核对');
            }
            $total = bcadd($total, $amount, 4);
        }
        $missing = bcsub($actual, $total, 4);
        if (bccomp($missing, '0', 4) < 0 || bccomp($missing, $untraceable, 4) > 0
            || bccomp(bcadd($selected['stock'] ?? '0', $missing, 4), $options['stock'], 4) > 0) {
            throw new \DomainException($item['goods_name'] . '各货源用量合计应等于实际出库量');
        }
        if (bccomp($missing, '0', 4) > 0) { $selected['stock'] = bcadd($selected['stock'] ?? '0', $missing, 4); }
        foreach ($selected as $key => $amount) {
            $sourceId = $key === 'stock' ? 0 : (int)substr($key, 8);
            if ($sourceId > 0) {
                if (self::lots()->where('id', $sourceId)->where('remaining_quantity', '>=', $amount)
                    ->update(['remaining_quantity' => Db::raw('remaining_quantity - :used_qty', ['used_qty' => $amount])]) !== 1) {
                    throw new \DomainException('货源库存已被使用，请重新核对');
                }
            }
            self::uses()->insert(['tenant_id' => FinanceAccess::tenant(), 'source_id' => $sourceId,
                'delivery_event_id' => $event, 'report_id' => $item['report_id'], 'report_item_id' => $item['id'],
                'quantity' => $amount, 'base_unit_name' => $item['base_unit_name']]);
        }
    }

    public static function forReport(int $reportId): array
    {
        $uses = self::uses()->where('report_id', $reportId)->order('id')->select()->toArray();
        $ids = array_values(array_unique(array_filter(array_column($uses, 'source_id'))));
        $lots = $ids ? array_column(self::lots()->whereIn('id', $ids)->select()->toArray(), null, 'id') : [];
        $result = [];
        foreach ($uses as $use) {
            $result[$use['report_item_id']][] = self::describe($lots[$use['source_id']] ?? null, $use['base_unit_name'])
                + ['quantity' => (string)$use['quantity'], 'delivery_event_id' => (int)$use['delivery_event_id']];
        }
        return $result;
    }

    /** 将真实交货回填到每一条进货明细，允许同一 SKU 在同一批采购中重复出现。 */
    public static function attachDeliveries(array &$rows, bool $finance): void
    {
        $key = $finance ? 'arrival_line_id' : 'supply_line_id';
        $rowId = $finance ? 'arrival_line_id' : 'id';
        $ids = array_column($rows, $rowId);
        $sources = $ids ? self::lots()->whereIn($key, $ids)->field(['id', $key, 'remaining_quantity'])->select()->toArray() : [];
        $lots = array_column($sources, $key, 'id');
        $remaining = array_column($sources, 'remaining_quantity', $key);
        $byLine = [];
        if ($lots) {
            $tenant = FinanceAccess::tenant();
            $result = Db::name('report_delivery_source')->alias('d')
                ->join('customer_report r', 'r.id=d.report_id AND r.tenant_id=d.tenant_id')
                ->join('customer_report_item i', 'i.id=d.report_item_id AND i.report_id=d.report_id AND i.tenant_id=d.tenant_id')
                ->where('d.tenant_id', $tenant)->whereIn('d.source_id', array_keys($lots))->order('d.id')
                ->field('d.source_id,d.report_id,d.report_item_id,d.quantity,d.base_unit_name,r.sn AS report_sn,r.main_customer_name,i.delivery_customer_name')
                ->select()->toArray();
            foreach ($result as $row) {
                $line = $lots[$row['source_id']];
                unset($row['source_id']);
                $row['report_id'] = (int)$row['report_id'];
                $row['report_item_id'] = (int)$row['report_item_id'];
                $row['customer_name'] = $row['delivery_customer_name'] ?: $row['main_customer_name'];
                $byLine[$line][] = $row;
            }
        }
        foreach ($rows as &$row) {
            $id = $row[$rowId] ?? 0;
            $row['report_deliveries'] = $byLine[$id] ?? [];
            $row['source_remaining_quantity'] = (string)($remaining[$id] ?? '0.0000');
        }
        unset($row);
    }
}
