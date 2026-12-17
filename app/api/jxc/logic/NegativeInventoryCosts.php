<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

final class NegativeInventoryCosts
{
    public static function orderLine(int $order, int $line): int
    {
        if ($line <= 0) { return 0; }
        $row = Db::name('order_goods')->where('tenant_id', FinanceAccess::tenant())->where('order_type', 'sales')
            ->where('order_id', $order)->where('id', $line)->find();
        if (!$row) { throw new \DomainException('找不到原销售商品行'); }
        return $row['source_line_type'] === 'customer_report_item' ? (int)$row['source_line_id'] : $line;
    }

    public static function lineReference(string $prefix, int $id, int $line): string
    {
        return $prefix . ':' . $id . ($line > 0 ? ':line:' . $line : '');
    }

    public static function destination(array $source): string
    {
        if ($source['source_type'] === 'purchase_return') { return 'purchase-return:' . $source['source_line_id']; }
        if ($source['source_type'] === 'inventory_count' && preg_match('/FIN-COUNT-(\d+)/', $source['reason'], $m)) {
            return 'inventory-count:' . $m[1] . ':' . $source['sku_id'];
        }
        if ((int)$source['sales_order_id'] > 0) { return self::lineReference('sales_order', (int)$source['sales_order_id'], (int)($source['source_line_id'] ?? 0)); }
        return self::lineReference('delivery_loss', (int)$source['delivery_event_id'], (int)($source['source_line_id'] ?? 0));
    }

    public static function destinations(array $source): array
    {
        $targets = [self::destination($source)];
        if ($source['source_type'] === 'delivery') {
            $targets[] = self::lineReference('delivery_loss', (int)$source['delivery_event_id'], (int)($source['source_line_id'] ?? 0));
        }
        return $targets;
    }

    public static function status(array $source): string
    {
        if (($source['profit_treatment'] ?? '') === 'defer') { return 'pending'; }
        if (!FinanceIntegration::active()) { return $source['cost_status']; }
        $warehouse = (int)$source['warehouse_id']; $sku = (int)$source['sku_id'];
        $destinations = self::destinations($source);
        $dimensions = ['tenant_id' => FinanceAccess::tenant(), 'warehouse_id' => $warehouse, 'sku_id' => $sku];
        if (Db::name('finance_cost_shortage')->where($dimensions)->whereIn('reference', $destinations)->where('quantity', '>', 0)->find()) { return 'pending'; }
        $positions = Db::name('finance_cost_position')->alias('p')
            ->join('finance_cost_origin o', 'o.tenant_id=p.tenant_id AND o.origin_key=p.origin_key')
            ->where('p.tenant_id', FinanceAccess::tenant())->where('p.warehouse_id', $warehouse)->where('p.sku_id', $sku)
            ->whereIn('p.reference', $destinations)->where('p.quantity', '>', 0);
        if ((clone $positions)->whereNull('o.current_amount')->find()) { return 'pending'; }
        $origins = (clone $positions)->column('o.origin_key');
        foreach (array_unique($origins) as $origin) {
            if (!preg_match('/^purchase-arrival:([1-9][0-9]*)$/D', $origin, $match)) { continue; }
            $arrival = Db::name('finance_purchase_arrival_line')->where('tenant_id', FinanceAccess::tenant())->where('id', (int)$match[1])->find();
            if (!$arrival) { return 'pending'; }
            $basis = FinanceValue::decode($arrival['snapshot']);
            if (!in_array($basis['price_basis'] ?? '', ['agreed', 'supplier_amount'], true)
                && bccomp(FinancePurchaseCoverage::totals((int)$arrival['id'])['covered_quantity'], $arrival['actual_quantity'], 4) < 0) {
                return 'pending';
            }
        }
        if ($origins) { return 'confirmed'; }
        return $source['cost_status'];
    }

    public static function profitBuckets(array $source): array
    {
        return Db::name('finance_cost_effect')->where('tenant_id', FinanceAccess::tenant())
            ->where('warehouse_id', (int)$source['warehouse_id'])->where('sku_id', (int)$source['sku_id'])
            ->whereIn('reference', self::destinations($source))->whereIn('bucket', ['sale', 'loss'])->distinct(true)->column('bucket');
    }

    public static function pendingThrough(string $date): array
    {
        $cutoff = strtotime($date . ' 23:59:59');
        $rows = Db::name('negative_inventory_attribution')->where('tenant_id', FinanceAccess::tenant())->where('occurred_time', '<=', $cutoff)
            ->where(static fn($q) => $q->where('cost_status', 'pending')->whereOr('update_time', '>', $cutoff))->select()->toArray();
        $pending = [];
        foreach ($rows as $row) {
            if ((int)$row['update_time'] > $cutoff) {
                $next = Db::name('negative_inventory_action')->where('tenant_id', FinanceAccess::tenant())->where('attribution_id', $row['id'])
                    ->where('action_time', '>', $cutoff)->order('id')->value('before_snapshot');
                if ($next) { $row = FinanceValue::decode($next); }
            }
            if ($row['cost_status'] === 'pending') { $pending[] = $row; }
        }
        return $pending;
    }

    public static function issueStatus(int $warehouse, int $sku, int $salesOrder, int $event, string $type, int $line): string
    {
        return self::status(['source_type' => $type, 'source_line_id' => $line, 'warehouse_id' => $warehouse, 'sku_id' => $sku,
            'sales_order_id' => $salesOrder, 'delivery_event_id' => $event, 'cost_status' => 'pending']);
    }

    public static function updateOrder(int $order): void
    {
        if ($order <= 0) { return; }
        $tenant = FinanceAccess::tenant();
        $pending = Db::name('negative_inventory_attribution')->where('tenant_id', $tenant)->where('sales_order_id', $order)
            ->where('cost_status', 'pending')->find();
        if (!$pending && FinanceIntegration::active()) {
            $reference = 'sales_order:' . $order;
            $pending = Db::name('finance_cost_shortage')->where('tenant_id', $tenant)->whereRaw('SUBSTRING_INDEX(reference, ?, 1)=?', [':line:', $reference])->where('quantity', '>', 0)->find()
                || Db::name('finance_cost_position')->alias('p')->join('finance_cost_origin o', 'p.origin_key=o.origin_key AND p.tenant_id=o.tenant_id')
                    ->where('p.tenant_id', $tenant)->whereRaw('SUBSTRING_INDEX(p.reference, ?, 1)=?', [':line:', $reference])->where('p.quantity', '>', 0)->whereNull('o.current_amount')->find();
        }
        if ($pending) { SalesOrderLogic::markCostPendingWithinTransaction($order); return; }
        $row = Db::name('sales_order')->where('tenant_id', $tenant)->where('id', $order)->find();
        if ($row && $row['profit_status'] === 'cost_pending') {
            $profit = $row['source_type'] === 'customer_report' && $row['settlement_status'] !== 'formal' ? 'pending_settlement' : 'accurate';
            Db::name('sales_order')->where('tenant_id', $tenant)->where('id', $order)
                ->update(['cost_status' => 'confirmed', 'profit_status' => $profit, 'update_time' => time()]);
        }
    }

    public static function manualSources(int $id): array
    {
        if (!FinanceIntegration::active()) {
            $verified = self::beforeOpeningAmounts($id);
            $flows = Db::name('stock_flow')->where('tenant_id', FinanceAccess::tenant())->where('order_id', $id)
                ->where('order_type', 'negative_inventory_resolution')->order('id')->select()->toArray();
            $sources = [];
            foreach ($flows as $flow) {
                $key = 'stock:' . $flow['id'];
                $basis = FinanceValue::decode($flow['cost_basis_snapshot'] ?? '{}');
                if (isset($basis['amount']) || isset($verified[$key])) { continue; }
                $sources[] = ['cost_origin_key' => $key, 'quantity' => $flow['quantity'],
                    'name' => date('m月d日 H:i', (int)$flow['create_time']) . ' 库存调整 · 整笔 ' . $flow['quantity']];
            }
            return $sources;
        }
        $rows = Db::name('stock_flow')->alias('s')
            ->join('finance_cost_origin o', "o.tenant_id=s.tenant_id AND o.origin_key=CONCAT('stock:',s.id)")
            ->where('s.tenant_id', FinanceAccess::tenant())->where('s.order_id', $id)->where('s.order_type', 'negative_inventory_resolution')
            ->whereNull('o.current_amount')->field('o.origin_key AS cost_origin_key,o.quantity,s.create_time')->order('s.id')->select()->toArray();
        $source = Db::name('negative_inventory_attribution')->where('tenant_id', FinanceAccess::tenant())->where('id', $id)->find();
        if (!$source) { return []; }
        $arrivals = Db::name('finance_cost_position')->alias('p')
            ->join('finance_cost_origin o', 'o.tenant_id=p.tenant_id AND o.origin_key=p.origin_key')
            ->join('stock_flow s', "s.tenant_id=o.tenant_id AND o.origin_key=CONCAT('stock:',s.id)")
            ->where('p.tenant_id', FinanceAccess::tenant())->where('p.warehouse_id', $source['warehouse_id'])->where('p.sku_id', $source['sku_id'])
            ->whereIn('p.reference', self::destinations($source))->where('p.quantity', '>', 0)->whereNull('o.current_amount')
            ->whereIn('s.order_type', ['supply', 'purchase'])->distinct(true)
            ->field('o.origin_key AS cost_origin_key,o.quantity,s.order_sn,s.create_time')->select()->toArray();
        $choices = [];
        foreach (array_merge($rows, $arrivals) as $row) {
            $row['name'] = date('m月d日 H:i', (int)$row['create_time']) . (isset($row['order_sn']) ? ' 进货单 ' . $row['order_sn'] : ' 库存调整')
                . ' · 整笔 ' . rtrim(rtrim((string)$row['quantity'], '0'), '.');
            $choices[$row['cost_origin_key']] = $row;
        }
        return array_values($choices);
    }

    public static function beforeOpeningAmounts(int $id): array
    {
        $actions = Db::name('negative_inventory_action')->where('tenant_id', FinanceAccess::tenant())
            ->where('attribution_id', $id)->where('action_type', 'verify_cost')->order('id')->select()->toArray();
        $amounts = [];
        foreach ($actions as $action) {
            $key = FinanceValue::decode($action['after_snapshot'])['verified_cost_origin_key'] ?? '';
            if ($key !== '') { $amounts[$key] = $action['amount']; }
        }
        return $amounts;
    }

    public static function verify(array $source, string &$key, string $amount, string $requestKey, string $reason): string
    {
        $sources = self::manualSources((int)$source['id']);
        if ($key === '' && count($sources) === 1) { $key = $sources[0]['cost_origin_key']; }
        if ($key !== '') {
            if (!in_array($key, array_column($sources, 'cost_origin_key'), true)) { throw new \DomainException('该成本来源不属于本条差额或已核实'); }
            if (!FinanceIntegration::active()) { return count($sources) === 1 ? 'confirmed' : 'pending'; }
            (new FinanceCostLedger(FinanceAccess::tenant()))->recordWithinTransaction([
                'type' => 'adjust', 'reference' => 'negative-cost:' . hash('sha256', $requestKey), 'origin' => $key,
                'sku_id' => (int)$source['sku_id'], 'warehouse_id' => (int)$source['warehouse_id'],
                'amount' => $amount, 'business_date' => date('Y-m-d'), 'snapshot' => ['attribution_id' => (int)$source['id'], 'reason' => $reason],
            ]);
        } elseif ($sources) { throw new \DomainException('请选择本次核实的成本来源'); }
        if (!FinanceIntegration::active()) {
            $arrived = Db::name('negative_inventory_action')->where('tenant_id', FinanceAccess::tenant())->where('attribution_id', $source['id'])
                ->where('action_type', 'record_missing_inbound')->where('amount', '>', 0)->sum('quantity');
            if (bccomp((string)$arrived, (string)$source['negative_qty'], 4) >= 0) { return 'confirmed'; }
            throw new \DomainException('请先核实原进货成本，启用成本账后可按来源核对');
        }
        $source['profit_treatment'] = 'include';
        $status = self::status($source);
        if ($key === '' && $status === 'pending') { throw new \DomainException('请先核实实际进货或退货的来源成本'); }
        return $status;
    }

    public static function receivePurchase(array $source, string $quantity, string $amount, int $vendor, string $date, string $reason): void
    {
        $payload = ['subject_id' => $vendor, 'warehouse_id' => (int)$source['warehouse_id'], 'actual_date' => $date,
            'source_reference' => 'NEG-' . $source['id'], 'reason' => $reason,
            'lines' => [['sku_id' => (int)$source['sku_id'], 'actual_quantity' => $quantity]]];
        $actor = FinanceValue::json(FinanceAccess::actor()); $now = time();
        $document = (int)Db::name('finance_document')->insertGetId([
            'tenant_id' => FinanceAccess::tenant(), 'type' => 'purchase_arrival', 'status' => 'confirmed', 'version' => 1,
            'payload' => FinanceValue::json($payload + ['purchase_amount' => $amount]), 'confirmed_result' => '{}',
            'created_by' => $actor, 'last_modified_by' => $actor, 'confirmed_by' => $actor, 'confirmed_at' => $now,
            'create_time' => $now, 'update_time' => $now,
        ]);
        $result = FinancePurchaseArrivals::confirm(new FinanceLedger(FinanceAccess::tenant()), ['id' => $document], $payload,
            ['amount' => $amount, 'destination' => self::destinations($source)]);
        Db::name('finance_document')->where('tenant_id', FinanceAccess::tenant())->where('id', $document)
            ->update(['confirmed_result' => FinanceValue::json($result)]);
    }

    public static function refreshHealed(int $sku): void
    {
        $rows = Db::name('negative_inventory_attribution')->where('tenant_id', FinanceAccess::tenant())
            ->where('sku_id', $sku)->where('remaining_qty', 0)->where('resolution_status', 'cost_pending')
            ->where('profit_treatment', 'include')->lock(true)->select()->toArray();
        foreach ($rows as $row) {
            if (self::status($row) !== 'confirmed') { continue; }
            $now = time();
            $after = array_merge($row, ['version' => (int)$row['version'] + 1, 'cost_status' => 'confirmed',
                'resolution_status' => 'resolved', 'resolved_time' => $now, 'update_time' => $now]);
            Db::name('negative_inventory_attribution')->where('tenant_id', FinanceAccess::tenant())->where('id', $row['id'])
                ->update(array_intersect_key($after, array_flip(['version', 'cost_status', 'resolution_status', 'resolved_time', 'update_time'])));
            Db::name('negative_inventory_todo')->where('tenant_id', FinanceAccess::tenant())->where('attribution_id', $row['id'])
                ->update(['status' => 'closed', 'resolved_time' => $now, 'update_time' => $now, 'resolved_by' => FinanceAccess::operator()]);
            $identity = 'verified:' . $row['id'] . ':' . $after['version'];
            Db::name('negative_inventory_action')->insert(['tenant_id' => FinanceAccess::tenant(), 'attribution_id' => $row['id'],
                'action_type' => 'cost_verified', 'quantity' => '0', 'amount' => '0', 'reason' => '来源成本已核实',
                'cost_status' => 'confirmed', 'idempotency_key' => $identity, 'request_fingerprint' => hash('sha256', $identity),
                'operator_id' => FinanceAccess::operator(), 'action_time' => $now, 'before_snapshot' => FinanceValue::json($row),
                'after_snapshot' => FinanceValue::json($after)]);
            self::updateOrder((int)$row['sales_order_id']);
            AuditService::logWithinTransaction('negative_inventory', 'cost_verified', (int)$row['id'], 'NEG-' . $row['id'], $row,
                array_merge($row, ['resolution_status' => 'resolved', 'cost_status' => 'confirmed']), '来源成本已核实');
        }
    }
}
