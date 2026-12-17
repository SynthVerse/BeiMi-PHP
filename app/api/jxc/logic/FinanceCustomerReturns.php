<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 验收与可售回库分开；坏货仅记录隔离/待损失，贷项及退款独立。 */
final class FinanceCustomerReturns
{
    public static function input(string $type, array $input): array
    {
        return $type === 'customer_return_actual' ? array_intersect_key($input, array_flip(['subject_id', 'original_sales_order_id', 'sku_id', 'warehouse_id', 'actual_date', 'quantity',
            'expected_return_id', 'expected_sales_version', 'expected_cost_event_id', 'received_verified', 'source_reference', 'reason', 'delivery_period', 'disposition', 'resalable_verified',
            'delivery_item_id', 'quantity_facts', 'actual_return_weight', 'return_lines'])) : $input;
    }

    public static function present(array $document): array
    {
        if ($document['type'] !== 'customer_return_actual' || $document['status'] === 'confirmed') { return $document; }
        $input = $document['payload']; $document['payload']['selected_sale'] = null;
        if (!empty($input['original_sales_order_id']) && !empty($input['sku_id']) && !empty($input['subject_id'])) {
            $document['payload']['selected_sale'] = self::source((int)$input['original_sales_order_id'], (int)$input['sku_id'], (int)$input['subject_id'], $input['actual_date'] ?? null, $input['delivery_period'] ?? '');
        }
        return $document;
    }

    public static function options(int $customer, array $params): array
    {
        $read = static function () use ($customer, $params): array {
            if (!FinanceIntegration::active()) { return ['sales' => [], 'sale_has_more' => false, 'selected_sale' => null,
                'warehouses' => Db::name('warehouse')->where('tenant_id', FinanceAccess::tenant())->field('id,name')->order('id')->select()->toArray()]; }
            (new FinanceLedger(FinanceAccess::tenant()))->lockBook(); $selected = null; $choices = [];
            if (!empty($params['original_sales_order_id']) && !empty($params['sku_id']) && $customer) { $selected = self::source(FinanceValue::id($params['original_sales_order_id']), FinanceValue::id($params['sku_id']), $customer, $params['actual_date'] ?? null, $params['delivery_period'] ?? ''); }
            $query = Db::name('order_goods')->alias('g')->join('sales_order o', 'o.tenant_id=g.tenant_id AND o.id=g.order_id')
                ->where('g.tenant_id', FinanceAccess::tenant())->where('g.order_type', 'sales')->where('o.settlement_customer_id', $customer)
                ->field('g.order_id,g.sku_id')->group('g.order_id,g.sku_id')->order('g.order_id desc,g.sku_id');
            if (!empty($params['original_sales_order_id'])) { $query->where('o.id', FinanceValue::id($params['original_sales_order_id'])); }
            $keyword = FinanceValue::text($params['keyword'] ?? '', 60, false);
            if ($keyword !== '') { $query->whereLike('o.order_sn|g.name|g.sku_name', '%' . addcslashes($keyword, '%_\\') . '%'); }
            $rows = $customer ? $query->limit(1001)->select()->toArray() : [];
            if (count($rows) > 1000) { throw new \DomainException('销售明细超过一千项，请输入单号或商品缩小验收来源范围'); }
            foreach ($rows as $row) {
                $source = self::source((int)$row['order_id'], (int)$row['sku_id'], $customer, $params['actual_date'] ?? null);
                foreach ($source['delivery_period'] === '' ? [self::periodSource($source, 'pre_cutoff'), self::periodSource($source, 'current')] : [$source] as $choice) {
                    if (bccomp($choice['returnable_quantity'], '0', 4) > 0) { $choices[] = $choice; }
                }
            }
            $page = FinanceValue::id($params['page'] ?? 1);
            return ['sales' => array_slice($choices, ($page - 1) * 20, 20), 'sale_has_more' => count($choices) > $page * 20, 'selected_sale' => $selected,
                'warehouses' => Db::name('warehouse')->where('tenant_id', FinanceAccess::tenant())->field('id,name')->order('id')->select()->toArray()];
        };
        $pdo = Db::connect()->getPdo(); return $pdo && $pdo->inTransaction() ? $read() : Db::transaction($read);
    }

    public static function source(int $orderId, int $sku, int $customer, ?string $asOf = null, string $period = ''): array
    {
        $tenant = FinanceAccess::tenant();
        $asOf = $asOf ? FinanceValue::date($asOf) : date('Y-m-d');
        $order = Db::name('sales_order')->where('tenant_id', $tenant)->where('id', $orderId)->where('settlement_customer_id', $customer)->lock(true)->find();
        $name = Db::name('customer')->where('tenant_id', $tenant)->where('id', $customer)->where('parent_id', 0)->value('customer_name');
        $goods = Db::name('order_goods')->where('tenant_id', $tenant)->where('order_id', $orderId)->where('order_type', 'sales')->where('sku_id', $sku)->order('id')->lock(true)->select()->toArray();
        if (!$order || $name === null || !$goods) { throw new \DomainException('请选择本门店主客户的原销售与商品'); }
        $actual = '0'; foreach ($goods as $line) { $actual = bcadd($actual, $line['base_quantity'], 4); }
        $flowQuantity = '0'; $preCutoff = '0'; $byLine = [];
        $activation = (string)Db::name('finance_preparation')->where('tenant_id', $tenant)->value('activation_date');
        foreach (Db::name('stock_flow')->where('tenant_id', $tenant)->where('order_id', $orderId)->where('warehouse_id', $order['warehouse_id'])->where('sku_id', $sku)
            ->whereIn('order_type', ['sales', 'sales_delivery', 'sales_delivery_correction'])->order('id')->lock(true)->select()->toArray() as $flow) {
            $date = Db::name('finance_cost_event')->where('tenant_id', $tenant)->where('reference', 'stock:' . $flow['id'])->value('business_date') ?: date('Y-m-d', FinanceStockFactTime::resolve($tenant, $flow, true));
            if ($date > $asOf) { continue; }
            $lineId = (int)$flow['cost_line_id'];
            $byLine[$lineId] = (int)$flow['flow_type'] === 2
                ? bcadd($byLine[$lineId] ?? '0', $flow['quantity'], 4)
                : bcsub($byLine[$lineId] ?? '0', $flow['quantity'], 4);
            $flowQuantity = (int)$flow['flow_type'] === 2 ? bcadd($flowQuantity, $flow['quantity'], 4) : bcsub($flowQuantity, $flow['quantity'], 4);
            if ($date < $activation) { $preCutoff = (int)$flow['flow_type'] === 2 ? bcadd($preCutoff, $flow['quantity'], 4) : bcsub($preCutoff, $flow['quantity'], 4); }
        }
        if (bccomp($flowQuantity, $actual, 4) < 0) { $actual = $flowQuantity; }
        if (bccomp($actual, '0', 4) < 0) { throw new \DomainException('原销售实物数量异常，请先核对'); }
        $records = Db::name('finance_customer_return')->where('tenant_id', $tenant)->where('sales_order_id', $orderId)->where('sku_id', $sku)->order('id')->lock(true)->select()->toArray();
        $replaced = $records ? array_fill_keys(Db::name('finance_correction')->where('tenant_id', $tenant)->whereIn('original_document_id', array_column($records, 'document_id'))->column('original_document_id'), true) : [];
        $legacy = self::legacyReturns($orderId, $sku); $returned = $legacy['total']; $latest = 0;
        $preActual = bccomp($actual, $preCutoff, 4) < 0 ? $actual : $preCutoff;
        $periods = ['pre_cutoff' => ['actual_quantity' => bcadd($preActual, '0', 4), 'returned_quantity' => $legacy['pre_cutoff']],
            'current' => ['actual_quantity' => bcsub($actual, $preActual, 4), 'returned_quantity' => $legacy['current']]];
        $returnedByLine = [];
        foreach ($records as $record) {
            $latest = (int)$record['id'];
            if (isset($replaced[$record['document_id']])) { continue; }
            $fact = FinanceValue::decode($record['snapshot']); $scope = ($fact['cost_basis'] ?? '') === 'pre_cutoff' ? 'pre_cutoff' : 'current';
            foreach ($fact['return_lines'] ?? [] as $part) {
                $id = (int)$part['order_goods_id'];
                $returnedByLine[$id] = bcadd($returnedByLine[$id] ?? '0', $part['quantity'], 4);
            }
            $returned = bcadd($returned, $record['quantity'], 4); $latest = (int)$record['id'];
            $periods[$scope]['returned_quantity'] = bcadd($periods[$scope]['returned_quantity'], $record['quantity'], 4);
        }
        $mixed = bccomp($periods['pre_cutoff']['actual_quantity'], '0', 4) > 0 && bccomp($periods['current']['actual_quantity'], '0', 4) > 0;
        if (!$mixed && bccomp($legacy['unknown'], '0', 4) > 0) {
            $scope = bccomp($preActual, '0', 4) > 0 ? 'pre_cutoff' : 'current'; $periods[$scope]['returned_quantity'] = bcadd($periods[$scope]['returned_quantity'], $legacy['unknown'], 4);
        }
        $unit = Db::name('goods_sku')->where('tenant_id', $tenant)->where('id', $sku)->value('base_unit_name');
        $groups = FinanceCustomerReturnPricing::groups($orderId, $sku, $customer);
        $lines = [];
        if (!$groups) {
            foreach ($goods as $line) {
                $id = (int)$line['id'];
                $sourceLine = $line['source_line_type'] === 'customer_report_item' ? (int)$line['source_line_id'] : $id;
                $delivered = count($goods) === 1 ? $actual : ($byLine[$sourceLine] ?? '0');
                $remaining = bcsub($delivered, count($goods) === 1 ? $returned : ($returnedByLine[$id] ?? '0'), 4);
                if ($sourceLine <= 0 || bccomp($remaining, '0', 4) <= 0) { continue; }
                $lines[] = ['order_goods_id' => $id, 'source_line_id' => $sourceLine, 'actual_quantity' => $delivered,
                    'returnable_quantity' => $remaining, 'price' => $line['price'], 'unit' => $unit ?: $line['units'],
                    'pricing_unit' => $line['pricing_unit_name'] ?: $line['units']];
            }
        }
        return self::periodSource(['original_sales_order_id' => $orderId, 'order_sn' => $order['order_sn'], 'subject_id' => $customer, 'subject_name' => $name,
            'delivery_customer_name' => $order['customer_name'],
            'activation_date' => $activation, 'delivery_periods' => $periods, 'unassigned_legacy_return' => $mixed ? $legacy['unknown'] : '0.0000',
            'total_actual_quantity' => bcadd($actual, '0', 4), 'total_returned_quantity' => bcadd($returned, '0', 4), 'total_returnable_quantity' => bcsub($actual, $returned, 4),
            'sku_id' => $sku, 'goods_id' => (int)$goods[0]['goods_id'], 'goods_name' => $goods[0]['name'], 'sku_name' => $goods[0]['sku_name'], 'base_unit_name' => $unit ?: $goods[0]['units'],
            'delivery_groups' => $groups, 'return_line_options' => $lines,
            'has_line_cost' => !isset($byLine[0]),
            'original_warehouse_id' => (int)$order['warehouse_id'], 'original_warehouse_name' => Db::name('warehouse')->where('tenant_id', $tenant)->where('id', $order['warehouse_id'])->value('name'),
            'sales_date' => date('Y-m-d', (int)$order['datetimesingle']), 'as_of' => $asOf, 'actual_quantity' => bcadd($actual, '0', 4), 'returned_quantity' => bcadd($returned, '0', 4), 'returnable_quantity' => bcsub($actual, $returned, 4),
            'expected_return_id' => $latest, 'expected_sales_version' => (int)$order['settlement_version'],
            'expected_cost_event_id' => (int)Db::name('finance_cost_event')->where('tenant_id', $tenant)->where('sku_id', $sku)->order('id desc')->value('id')], $period);
    }

    private static function periodSource(array $source, string $period): array
    {
        if (!in_array($period, ['', 'pre_cutoff', 'current'], true)) { throw new \DomainException('请选择原交付所属的启用前或启用后期间'); }
        $periods = $source['delivery_periods']; $mixed = bccomp($periods['pre_cutoff']['actual_quantity'], '0', 4) > 0 && bccomp($periods['current']['actual_quantity'], '0', 4) > 0;
        if ($period === '' && !$mixed) { $period = bccomp($periods['pre_cutoff']['actual_quantity'], '0', 4) > 0 ? 'pre_cutoff' : 'current'; }
        $source['delivery_period'] = $period; $source['cost_basis'] = $period === 'pre_cutoff' ? 'pre_cutoff' : ($period === 'current' ? 'sale' : 'mixed');
        $source['selection_error'] = bccomp($source['unassigned_legacy_return'], '0', 4) > 0 ? '旧退货的原交付期间缺少依据，请先核对历史退货成本来源' : ($period === '' ? '请选择本次退回对应的启用前或启用后交付' : '');
        if ($period !== '') {
            $source['actual_quantity'] = $periods[$period]['actual_quantity']; $source['returned_quantity'] = $periods[$period]['returned_quantity'];
            $source['returnable_quantity'] = bcsub($source['actual_quantity'], $source['returned_quantity'], 4);
        }
        return $source;
    }

    /** 只信任已加锁的原销售及可退上限。多行不根据行序或价格倒推归属。 */
    private static function selectedLines(array $source, array $input, string $quantity): array
    {
        if ($source['delivery_groups']) {
            if (!empty($input['return_lines'])) { throw new \DomainException('请按实际交付子组验收'); }
            return [];
        }
        $available = array_column($source['return_line_options'], null, 'order_goods_id');
        $requested = $input['return_lines'] ?? [];
        if ($requested === [] && count($available) === 1) {
            $requested = [['order_goods_id' => array_key_first($available), 'quantity' => $quantity]];
        }
        if (!$requested || !is_array($requested) || !array_is_list($requested) || count($requested) > count($available)) {
            throw new \DomainException('请选择原销售明细并填写各行退回数量');
        }
        $sum = '0'; $parts = [];
        foreach ($requested as $part) {
            $id = FinanceValue::id($part['order_goods_id'] ?? null);
            if (!isset($available[$id]) || isset($parts[$id])) { throw new \DomainException('原销售行无效或重复，请重新选择'); }
            $row = $available[$id];
            $amount = FinancePurchaseSettlement::quantity($part['quantity'] ?? null);
            if (bccomp($amount, '0', 4) <= 0 || bccomp($amount, $row['returnable_quantity'], 4) > 0) {
                throw new \DomainException('本行实际退回量须大于零且不能超过原行可退数量');
            }
            $sum = bcadd($sum, $amount, 4);
            $parts[$id] = $row + ['quantity' => $amount];
        }
        if (bccomp($sum, $quantity, 4) !== 0) { throw new \DomainException('各行退回合计与本次退回数量不一致'); }
        ksort($parts);
        return array_values($parts);
    }

    private static function legacyReturns(int $order, int $sku): array
    {
        $ids = \app\common\model\jxc\SalesReturnOrder::where('tenant_id', FinanceAccess::tenant())->where('original_sales_order_id', $order)->column('id');
        $parts = ['total' => '0.0000', 'pre_cutoff' => '0.0000', 'current' => '0.0000', 'unknown' => '0.0000'];
        if (!$ids) { return $parts; }
        $returned = '0'; $activation = (string)Db::name('finance_preparation')->where('tenant_id', FinanceAccess::tenant())->value('activation_date');
        foreach (Db::name('stock_flow')->where('tenant_id', FinanceAccess::tenant())->whereIn('order_id', $ids)->where('order_type', 'sales-return')->where('sku_id', $sku)->lock(true)->select()->toArray() as $flow) {
            $delta = (int)$flow['flow_type'] === 1 ? $flow['quantity'] : bcsub('0', $flow['quantity'], 4); $returned = bcadd($returned, $delta, 4);
            $event = FinanceValue::decode(Db::name('finance_cost_event')->where('tenant_id', FinanceAccess::tenant())->where('reference', 'stock:' . $flow['id'])->value('snapshot') ?: '{}');
            $scope = (($event['snapshot']['cost_basis_pending'] ?? '') === 'pre_cutoff_sales_return' || ((int)$flow['create_time'] > 0 && date('Y-m-d', (int)$flow['create_time']) < $activation)) ? 'pre_cutoff'
                : (($event['type'] ?? '') === 'restore' && ($event['bucket'] ?? '') === 'sale' ? 'current' : 'unknown');
            $parts[$scope] = bcadd($parts[$scope], $delta, 4);
        }
        $recorded = (string)Db::name('order_goods')->where('tenant_id', FinanceAccess::tenant())->whereIn('order_id', $ids)->where('order_type', 'sales-return')->where('sku_id', $sku)->sum('number');
        if (bccomp($returned, '0', 4) < 0 || bccomp($returned, $recorded, 4) !== 0) { throw new \DomainException('旧退货数量与实际库存流水不一致，请先核对历史实物'); }
        $parts['total'] = $returned; return $parts;
    }

    public static function assertSalesCorrections(array $order, array $corrections): void
    {
        if (!FinanceIntegration::active()) { return; }
        $deltas = []; foreach ($corrections as $line) { $deltas[$line['sku_id']] = bcadd($deltas[$line['sku_id']] ?? '0', $line['actual_delivery_delta'], 4); }
        foreach ($deltas as $sku => $delta) {
            $replaced = Db::name('finance_correction')->where('tenant_id', FinanceAccess::tenant())->field('original_document_id')->buildSql();
            $returned = bcadd(self::legacyReturns((int)$order['id'], (int)$sku)['total'], (string)Db::name('finance_customer_return')->where('tenant_id', FinanceAccess::tenant())->where('sales_order_id', $order['id'])->where('sku_id', $sku)->whereRaw('document_id NOT IN ' . $replaced)->sum('quantity'), 4);
            $actual = (string)Db::name('order_goods')->where('tenant_id', FinanceAccess::tenant())->where('order_id', $order['id'])->where('order_type', 'sales')->where('sku_id', $sku)->sum('base_quantity');
            if (bccomp(bcadd($actual, $delta, 4), $returned, 4) < 0) { throw new \DomainException('原销售实重不能低于已实际退回数量，请先核对退货及关联实物更正'); }
            if (bccomp($returned, '0', 4) > 0 && bccomp($delta, '0', 4) < 0) {
                $source = self::source((int)$order['id'], (int)$sku, (int)$order['settlement_customer_id']); $periods = $source['delivery_periods'];
                $current = bcadd($periods['current']['actual_quantity'], $delta, 4);
                foreach (['current' => $current, 'pre_cutoff' => bcadd($periods['pre_cutoff']['actual_quantity'], bccomp($current, '0', 4) < 0 ? $current : '0', 4)] as $period => $remaining) {
                    if (bccomp($periods[$period]['returned_quantity'], '0', 4) > 0 && bccomp($remaining, $periods[$period]['returned_quantity'], 4) < 0) { throw new \DomainException('实重更正不能低于所选交付期间已实际退回的数量'); }
                }
            }
        }
    }

    public static function confirm(FinanceLedger $ledger, array $document, array $input): array
    {
        $date = FinanceValue::date($input['actual_date'] ?? null);
        if ($date > date('Y-m-d')) { throw new \DomainException('实际退货验收日期不能晚于今天'); }
        $source = self::source(FinanceValue::id($input['original_sales_order_id'] ?? null), FinanceValue::id($input['sku_id'] ?? null), FinanceValue::id($input['subject_id'] ?? null), $date, $input['delivery_period'] ?? '');
        if ($source['selection_error'] !== '') { throw new \DomainException($source['selection_error']); }
        foreach (['expected_return_id', 'expected_sales_version', 'expected_cost_event_id'] as $key) {
            if (FinanceValue::id($input[$key] ?? null, true) !== $source[$key]) { throw new \DomainException('原销售、退货或成本已有变化，请重新读取验收依据'); }
        }
        if (($input['received_verified'] ?? null) !== 1) { throw new \DomainException('须人工确认实物已经实际验收返回，未收到不能增加库存'); }
        $quantity = FinancePurchaseSettlement::quantity($input['quantity'] ?? null);
        if (bccomp($quantity, $source['returnable_quantity'], 4) > 0 || bccomp($quantity, $source['total_returnable_quantity'], 4) > 0) { throw new \DomainException('累计实际退回不能超过所选交付期间及原销售的有效交付数量'); }
        $month = $ledger->postingMonth($date);
        if ($date < $source['sales_date']) { throw new \DomainException('实际验收日期不能早于原销售'); }
        $warehouse = FinanceValue::id($input['warehouse_id'] ?? null);
        $warehouseName = Db::name('warehouse')->where('tenant_id', FinanceAccess::tenant())->where('id', $warehouse)->value('name');
        if ($warehouseName === null) { throw new \DomainException('请选择本门店实际验收仓库'); }
        $reason = FinanceValue::text($input['reason'] ?? null, 1000);
        $reference = FinanceValue::text($input['source_reference'] ?? '', 160, false);
        $cost = new FinanceCostLedger(FinanceAccess::tenant());
        $disposition = self::disposition($input);
        $quantityFacts = FinanceCustomerReturnPricing::facts($source, $input, $quantity);
        $source['return_lines'] = self::selectedLines($source, $input, $quantity);
        $deliveryItem = (int)($quantityFacts['delivery_item_id'] ?? 0);
        $source['cost_line_id'] = $deliveryItem ? (int)Db::name('fulfillment_delivery_item')->where('tenant_id', FinanceAccess::tenant())
            ->where('id', $deliveryItem)->where('sales_order_id', $source['original_sales_order_id'])->where('sku_id', $source['sku_id'])->value('report_item_id') : 0;
        if ($source['return_lines'] && $source['has_line_cost']) {
            if (count($source['return_lines']) === 1) {
                $source['cost_line_id'] = $source['return_lines'][0]['source_line_id'];
            } else {
                foreach ($source['return_lines'] as $line) {
                    $source['cost_parts'][] = ['quantity' => $line['quantity'], 'target_reference' =>
                        NegativeInventoryCosts::lineReference('sales_order', $source['original_sales_order_id'], $line['source_line_id'])];
                }
            }
        }
        unset($source['delivery_groups'], $source['has_line_cost']);
        $flow = 0;
        $valuation = ['pending' => true, 'known_cost' => '0.000000', 'allocations' => []];
        if ($disposition === 'resalable') {
            $flow = StockService::inboundFinanceCustomerReturnWithinTransaction($warehouse, $source, $quantity, (int)$document['id'], $date);
            $result = FinanceValue::decode(Db::name('finance_cost_event')->where('tenant_id', FinanceAccess::tenant())->where('reference', 'stock:' . $flow)->value('result'));
            if ($source['cost_basis'] !== 'pre_cutoff') { $valuation = self::returnedCost($result, $source['sku_id']); }
        } else {
            $loss = FinanceCustomerReturnLoss::register($source, (int)$document['id'], $warehouse, $warehouseName, $quantity, $date, $reason);
            $quantityFacts = array_merge($quantityFacts, $loss);
            $valuation['pending'] = $loss['cost_pending'];
        }
        $pending = $valuation['pending']; $known = $valuation['known_cost'];
        $snapshot = array_replace($source, $quantityFacts, ['type' => 'customer_return_actual', 'warehouse_id' => $warehouse, 'warehouse_name' => $warehouseName, 'actual_date' => $date,
            'disposition' => $disposition, 'resalable_verified' => $disposition === 'resalable', 'saleable_stock_increase' => $disposition === 'resalable' ? $quantity : '0.0000',
            'disposition_status' => 'completed',
            'disposition_notice' => $disposition === 'resalable' ? '' : '已登记腐坏报损，可售库存未增加',
            'quantity' => $quantity, 'returnable_quantity' => bcsub($source['returnable_quantity'], $quantity, 4), 'total_returnable_quantity' => bcsub($source['total_returnable_quantity'], $quantity, 4), 'stock_flow_id' => $flow, 'return_cost' => $pending ? null : $known,
            'known_return_cost' => $known, 'cost_pending' => $pending, 'cost_allocations' => $valuation['allocations'], 'cost_impacts' => $cost->documentImpacts((int)$document['id'], $pending ? [$source['sku_id'] => true] : []),
            'posting_month' => $month, 'reason' => $reason, 'source_reference' => $reference, 'received_verified' => true, 'confirmed_by' => FinanceAccess::actor(), 'confirmed_at' => time(), 'created_sources' => []]);
        $id = (int)Db::name('finance_customer_return')->insertGetId(['tenant_id' => FinanceAccess::tenant(), 'document_id' => $document['id'], 'sales_order_id' => $source['original_sales_order_id'],
            'customer_id' => $source['subject_id'], 'sku_id' => $source['sku_id'], 'original_warehouse_id' => $source['original_warehouse_id'], 'warehouse_id' => $warehouse,
            'business_date' => $date, 'quantity' => $quantity, 'snapshot' => FinanceValue::json($snapshot), 'create_time' => time()]);
        return $snapshot + ['return_id' => $id];
    }

    public static function disposition(array $input): string
    {
        $disposition = $input['disposition'] ?? '';
        if (!in_array($disposition, ['resalable', 'loss'], true)) { throw new \DomainException('请选择入库再次销售或腐坏报损'); }
        if ($disposition === 'resalable' && ($input['resalable_verified'] ?? null) !== 1) { throw new \DomainException('只有明确验收可再次销售的实物才能恢复可售库存'); }
        return $disposition;
    }

    /** 本次退回份额按重放后的来源价值核算；不混入同销售后续交付的重估差额。 */
    private static function returnedCost(array $result, int $sku): array
    {
        $known = '0.000000'; $pending = bccomp($result['unpriced_return'] ?? '0', '0', 12) > 0; $allocations = [];
        foreach ($result['movements'] ?? [] as $movement) {
            $origin = Db::name('finance_cost_origin')->where('tenant_id', FinanceAccess::tenant())->where('sku_id', $sku)->where('origin_key', $movement['origin'])->lock(true)->find();
            if (!$origin || bccomp($origin['quantity'], '0', 12) <= 0) { throw new \DomainException('原销售退回成本份额不完整，请核对原来源'); }
            $total = $origin['current_amount'] ?? (string)Db::name('finance_cost_position')->where('tenant_id', FinanceAccess::tenant())->where('sku_id', $sku)->where('origin_key', $movement['origin'])->sum('value');
            $value = bcdiv(bcmul($total, $movement['quantity'], 18), $origin['quantity'], 6);
            $unknown = $origin['current_amount'] === null; $pending = $pending || $unknown; $known = bcadd($known, $value, 6);
            $allocations[] = ['origin' => $movement['origin'], 'quantity' => $movement['quantity'], 'known_cost' => $value, 'pending' => $unknown];
        }
        return ['known_cost' => $known, 'pending' => $pending, 'allocations' => $allocations];
    }
}
