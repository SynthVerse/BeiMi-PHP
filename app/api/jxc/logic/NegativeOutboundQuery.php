<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 以有效销售行定位出库。交付子组、库存流水及差额先各自归并，避免相乘。 */
final class NegativeOutboundQuery
{
    private const ZERO = '0.0000';

    public static function lists(array $params): array
    {
        if (!FinanceAccess::has('inventory.negative.manage')) {
            throw new \DomainException('没有查看库存差额的权限');
        }
        $warehouse = FinanceValue::id($params['warehouse_id'] ?? null);
        $sku = FinanceValue::id($params['sku_id'] ?? null);
        $date = FinanceValue::date($params['business_date'] ?? null);
        $status = $params['status'] ?? 'open';
        if (!in_array($status, ['open', 'closed', 'all'], true)) {
            throw new \DomainException('库存差额分类无效');
        }
        $keyword = FinanceValue::text($params['keyword'] ?? '', 80, false);
        $cursor = FinanceValue::id($params['cursor'] ?? 0, true);
        $size = min(50, FinanceValue::id($params['page_size'] ?? 20));
        $tenant = FinanceAccess::tenant();
        $warehouseName = Db::name('warehouse')->where('tenant_id', $tenant)->where('id', $warehouse)->value('name');
        $product = Db::name('goods_sku')->alias('s')
            ->join('goods g', 'g.tenant_id=s.tenant_id AND g.id=s.goods_id')
            ->where('s.tenant_id', $tenant)->where('s.id', $sku)
            ->field('s.goods_id,g.name AS goods_name,s.sku_name,s.sku_code,s.base_unit_name')->find();
        if (!$product || !$warehouseName) { throw new \DomainException('请选择当前门店的商品规格和仓库'); }
        $lines = self::salesLines($tenant, [], $warehouse, $sku, $date);
        if ($lines) {
            $ids = array_unique(array_column($lines, 'sales_order_id'));
            $result = NegativeInventoryLogic::todos(['status' => 'all'], [
                ['source.warehouse_id', '=', $warehouse], ['source.sku_id', '=', $sku],
                ['source.sales_order_id', 'in', array_values($ids)],
            ]);
            if ($result === false) { throw new \DomainException(NegativeInventoryLogic::getError()); }
            foreach ($result['lists'] as $issue) {
                $key = self::sourceKey($issue);
                if (!isset($lines[$key]) || !self::matches($issue, $lines[$key])) { continue; }
                $line = $lines[$key];
                $issue['customer_id'] = $line['customer_id'];
                $issue['customer_name'] = $line['customer_name'];
                $issue['delivery_customer_name'] = $line['delivery_customer_name'];
                $issue['business_date'] = $date;
                $lines[$key]['attributions'][(int)$issue['attribution_id']] = $issue;
            }
            self::addReturns($lines, $tenant, $sku, $ids);
        }
        $spec = $product['sku_code'] === 'SKU-' . $product['goods_id'] . '-BASE' ? '不分规格' : $product['sku_name'];
        return ['warehouse_id' => $warehouse, 'warehouse_name' => $warehouseName, 'business_date' => $date,
            'sku_id' => $sku, 'specification' => $spec, 'goods_name' => $product['goods_name'],
            'goods_id' => (int)$product['goods_id'], 'base_unit_name' => $product['base_unit_name']]
            + self::page($lines, $status, $keyword, $cursor, $size);
    }

    /** 待办与商品库存明细都在分页前调用。孤立或非销售来源保留单笔核对入口。 */
    public static function groupOpen(array $issues, int $tenant): array
    {
        $ids = array_unique(array_filter(array_column($issues, 'sales_order_id')));
        $lines = $ids ? self::salesLines($tenant, array_values($ids)) : [];
        $groups = $single = [];
        foreach ($issues as $issue) {
            $line = $lines[self::sourceKey($issue)] ?? null;
            if (!$line || !self::matches($issue, $line)) {
                $single[] = $issue;
                continue;
            }
            $date = $line['business_date'];
            $key = $issue['warehouse_id'] . ':' . $issue['sku_id'] . ':' . $date;
            $groups[$key] ??= [
                'warehouse_id' => (int)$issue['warehouse_id'], 'sku_id' => (int)$issue['sku_id'],
                'business_date' => $date, 'pending_count' => 0, 'quantity_count' => 0, 'cost_count' => 0,
                'remaining_qty' => self::ZERO, 'attribution_ids' => [], 'first' => $issue,
            ];
            self::countPending($groups[$key], $issue);
            $groups[$key]['attribution_ids'][] = (int)$issue['attribution_id'];
        }
        return [$groups, $single];
    }

    private static function sourceKey(array $issue): string
    {
        // 报货来源行是 report_item_id；直接销售来源行是 order_goods.id。两者不能混用。
        return $issue['sales_order_id'] . ':' . ((int)$issue['report_item_id'] ?: (int)$issue['source_line_id']);
    }

    private static function matches(array $issue, array $line): bool
    {
        return in_array($issue['source_type'], ['sale_outbound', 'sale_correction', 'delivery'], true)
            && (int)$issue['warehouse_id'] === $line['warehouse_id'] && (int)$issue['sku_id'] === $line['sku_id']
            && (int)$issue['goods_id'] === $line['goods_id'] && (int)$issue['report_id'] === $line['report_id']
            && (int)$issue['report_item_id'] === $line['report_item_id']
            && (int)$issue['source_line_id'] === $line['source_line_id']
            && (!(int)$issue['delivery_item_id'] || isset($line['delivery_ids'][(int)$issue['delivery_item_id']]));
    }

    private static function countPending(array &$counts, array $issue): void
    {
        if (!is_numeric($issue['remaining_qty']) || bccomp((string)$issue['remaining_qty'], '0', 4) < 0) {
            throw new \DomainException('差额数量待核实，请检查原单');
        }
        $counts['pending_count']++;
        $counts[bccomp($issue['remaining_qty'], '0', 4) > 0 ? 'quantity_count' : 'cost_count']++;
        $counts['remaining_qty'] = bcadd($counts['remaining_qty'], $issue['remaining_qty'], 4);
    }

    /** 以当前有效 order_goods 行连接库存流水。改单重建行后旧流水不会串入新行。 */
    private static function salesLines(int $tenant, array $orderIds, int $warehouse = 0, int $sku = 0, string $date = ''): array
    {
        $lines = [];
        foreach ([false, true] as $report) {
            $query = Db::name('order_goods')->alias('g')
                ->join('sales_order o', 'o.tenant_id=g.tenant_id AND o.id=g.order_id')
                ->join('customer c', 'c.tenant_id=o.tenant_id AND c.id=o.settlement_customer_id AND c.parent_id=0')
                ->where('g.tenant_id', $tenant)->where('g.order_type', 'sales');
            if ($orderIds) { $query->whereIn('o.id', $orderIds); }
            if ($warehouse) { $query->where('o.warehouse_id', $warehouse)->where('g.sku_id', $sku); }
            $fields = 'g.id AS order_goods_id,g.goods_id,g.sku_id,o.id AS sales_order_id,o.order_sn,o.warehouse_id,'
                . 'o.settlement_customer_id AS customer_id,c.customer_name,o.customer_name AS buyer_name,';
            if ($report) {
                $query->where('o.source_type', 'customer_report')->where('g.source_line_type', 'customer_report_item')
                    ->join('customer_report_item i', 'i.tenant_id=g.tenant_id AND i.report_id=o.source_id AND i.id=g.source_line_id'
                        . ' AND i.warehouse_id=o.warehouse_id AND i.sku_id=g.sku_id AND i.goods_id=g.goods_id')
                    ->join('fulfillment_delivery_item d', 'd.tenant_id=g.tenant_id AND d.sales_order_id=o.id AND d.report_id=o.source_id'
                        . ' AND d.report_item_id=i.id AND d.sku_id=g.sku_id AND d.warehouse_id=o.warehouse_id AND d.goods_id=g.goods_id')
                    ->join('fulfillment_delivery_event e', "e.id=d.delivery_event_id AND e.tenant_id=d.tenant_id AND e.status='completed'");
                $fields .= 'd.id AS delivery_item_id,i.delivery_customer_name,i.report_id,i.id AS report_item_id,e.delivered_time AS moment';
            } else {
                $query->whereRaw("COALESCE(o.source_type,'') <> 'customer_report'");
                $fields .= 'o.datetimesingle AS moment';
            }
            if ($date !== '') {
                $query->whereBetween($report ? 'e.delivered_time' : 'o.datetimesingle', [strtotime($date), strtotime($date . ' +1 day') - 1]);
            }
            foreach ($query->field($fields)->order('g.id')->select()->toArray() as $row) {
                if ((int)$row['moment'] <= 0) { continue; }
                $source = (int)($row['report_item_id'] ?? $row['order_goods_id']);
                $key = $row['sales_order_id'] . ':' . $source;
                $lines[$key] ??= [
                    'line_key' => $key, 'sales_order_id' => (int)$row['sales_order_id'], 'order_sn' => $row['order_sn'],
                    'warehouse_id' => (int)$row['warehouse_id'], 'sku_id' => (int)$row['sku_id'], 'goods_id' => (int)$row['goods_id'],
                    'order_goods_id' => (int)$row['order_goods_id'], 'source_line_id' => $source, 'report_id' => (int)($row['report_id'] ?? 0),
                    'report_item_id' => (int)($row['report_item_id'] ?? 0), 'customer_id' => (int)$row['customer_id'],
                    'customer_name' => $row['customer_name'], 'delivery_customer_name' => ($row['delivery_customer_name'] ?? '') ?: $row['buyer_name'],
                    'business_date' => date('Y-m-d', (int)$row['moment']), 'occurred_time' => $report ? (int)$row['moment'] : 0,
                    'outbound_qty' => self::ZERO, 'returned_qty' => self::ZERO, 'remaining_qty' => self::ZERO,
                    'attributions' => [], 'delivery_ids' => [],
                ];
                if ($report) { $lines[$key]['delivery_ids'][(int)$row['delivery_item_id']] = true; }
            }
        }
        if (!$lines) { return []; }
        $flows = Db::name('stock_flow')->where('tenant_id', $tenant)
            ->whereIn('order_id', array_values(array_unique(array_column($lines, 'sales_order_id'))))
            ->whereIn('order_type', ['sales', 'sales_delivery', 'sales_delivery_correction'])
            ->field('order_id,order_type,cost_line_id,warehouse_id,goods_id,sku_id,flow_type,quantity')->select()->toArray();
        foreach ($flows as $flow) {
            $key = $flow['order_id'] . ':' . $flow['cost_line_id'];
            $line = $lines[$key] ?? null;
            if (!$line || $line['sku_id'] !== (int)$flow['sku_id'] || $line['goods_id'] !== (int)$flow['goods_id']
                || $line['warehouse_id'] !== (int)$flow['warehouse_id']
                || (bool)$line['report_id'] !== ($flow['order_type'] !== 'sales')) { continue; }
            $lines[$key]['outbound_qty'] = (int)$flow['flow_type'] === 2
                ? bcadd($line['outbound_qty'], $flow['quantity'], 4) : bcsub($line['outbound_qty'], $flow['quantity'], 4);
        }
        return array_filter($lines, static fn(array $line): bool => bccomp($line['outbound_qty'], '0', 4) > 0);
    }

    /** 销售退回按有效单据和真实原行扣减净出库，绝不再次冲减归因余额。 */
    private static function addReturns(array &$lines, int $tenant, int $sku, array $ids): void
    {
        $byGoods = $byDelivery = $byOrder = [];
        foreach ($lines as $key => $line) {
            $byGoods[$line['order_goods_id']] = $key;
            foreach ($line['delivery_ids'] as $item => $_) { $byDelivery[$item] = $key; }
            $byOrder[$line['sales_order_id']][] = $key;
        }
        $returned = Db::name('finance_customer_return')->alias('r')
            ->leftJoin('finance_correction x', 'x.tenant_id=r.tenant_id AND x.original_document_id=r.document_id')
            ->where('r.tenant_id', $tenant)->where('r.sku_id', $sku)->whereIn('r.sales_order_id', array_values($ids))
            ->whereNull('x.original_document_id')->field('r.sales_order_id,r.snapshot,r.quantity')->select()->toArray();
        foreach ($returned as $row) {
            $snapshot = FinanceValue::decode($row['snapshot']);
            $order = (int)$row['sales_order_id'];
            $parts = $snapshot['return_lines'] ?? [];
            if ($parts) {
                foreach ($parts as $part) {
                    $key = $byGoods[$part['order_goods_id']] ?? '';
                    if (isset($lines[$key]) && $lines[$key]['sales_order_id'] === $order) {
                        $lines[$key]['returned_qty'] = bcadd($lines[$key]['returned_qty'], $part['quantity'], 4);
                    }
                }
            } else {
                $key = !empty($snapshot['delivery_item_id']) ? ($byDelivery[$snapshot['delivery_item_id']] ?? '')
                    : (count($byOrder[$order]) === 1 ? $byOrder[$order][0] : '');
                if (!isset($lines[$key]) || $lines[$key]['sales_order_id'] !== $order) {
                    throw new \DomainException('未能定位对应的原退货行，请核对退货记录');
                }
                $lines[$key]['returned_qty'] = bcadd($lines[$key]['returned_qty'], $row['quantity'], 4);
            }
        }
        // 未启用财务时销售退货允许改单。原库存回滚按仓库规格合并，按单据现存行才能精确归属。
        $orders = Db::name('sales_return_order')->where('tenant_id', $tenant)->whereIn('original_sales_order_id', array_values($ids))
            ->column('original_sales_order_id', 'id');
        if (!$orders) { return; }
        $returns = Db::name('order_goods')->where('tenant_id', $tenant)->where('sku_id', $sku)->where('order_type', 'sales-return')
            ->whereIn('order_id', array_keys($orders))->field('order_id,original_sales_order_list_id,number')->select()->toArray();
        foreach ($returns as $item) {
            $key = $byGoods[$item['original_sales_order_list_id']] ?? '';
            if (isset($lines[$key]) && $lines[$key]['sales_order_id'] === (int)$orders[$item['order_id']]) {
                $lines[$key]['returned_qty'] = bcadd($lines[$key]['returned_qty'], $item['number'], 4);
            }
        }
    }

    private static function page(array $lines, string $status, string $keyword, int $cursor, int $size): array
    {
        $summary = [
            'customer_count' => count(array_unique(array_column($lines, 'customer_id'))), 'outbound_count' => count($lines),
            'pending_count' => 0, 'closed_count' => 0, 'quantity_count' => 0, 'cost_count' => 0,
            'outbound_qty' => self::ZERO, 'returned_qty' => self::ZERO, 'net_qty' => self::ZERO,
            'negative_qty' => self::ZERO, 'remaining_qty' => self::ZERO,
        ];
        $customers = [];
        foreach ($lines as $line) {
            unset($line['delivery_ids']);
            $line['attributions'] = array_values($line['attributions']);
            $line['status'] = $line['attributions'] ? 'closed' : 'normal';
            $line['net_qty'] = bcsub($line['outbound_qty'], $line['returned_qty'], 4);
            if (bccomp($line['net_qty'], '0', 4) < 0 || bccomp($line['returned_qty'], '0', 4) < 0) {
                throw new \DomainException('退回数量与原出库不一致，请核对原单');
            }
            foreach (['outbound_qty', 'returned_qty', 'net_qty'] as $field) {
                $summary[$field] = bcadd($summary[$field], $line[$field], 4);
            }
            foreach ($line['attributions'] as $issue) {
                $summary['negative_qty'] = bcadd($summary['negative_qty'], $issue['negative_qty'], 4);
                if ($issue['todo_status'] !== 'open') { continue; }
                self::countPending($summary, $issue);
                $line['status'] = 'open';
                $line['remaining_qty'] = bcadd($line['remaining_qty'], $issue['remaining_qty'], 4);
            }
            if ($line['status'] === 'closed') { $summary['closed_count']++; }
            if ($status !== 'all' && $line['status'] !== $status) { continue; }
            if ($keyword !== '' && mb_stripos(implode("\n", [
                $line['customer_name'], $line['delivery_customer_name'], $line['order_sn'],
            ]), $keyword) === false) { continue; }
            $id = $line['customer_id'];
            if ($id <= $cursor) { continue; }
            $customers[$id] ??= ['customer_id' => $id, 'customer_name' => $line['customer_name'],
                'outbound_count' => 0, 'remaining_qty' => self::ZERO, 'rows' => []];
            $customers[$id]['outbound_count']++;
            $customers[$id]['remaining_qty'] = bcadd($customers[$id]['remaining_qty'], $line['remaining_qty'], 4);
            $customers[$id]['rows'][] = $line;
        }
        $summary['processed_qty'] = bcsub($summary['negative_qty'], $summary['remaining_qty'], 4);
        ksort($customers, SORT_NUMERIC);
        $more = count($customers) > $size;
        $items = array_slice($customers, 0, $size);
        return ['summary' => $summary, 'customers' => $items, 'has_more' => $more,
            'next_cursor' => $more ? end($items)['customer_id'] : null];
    }
}
