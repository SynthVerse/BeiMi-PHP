<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 按原单日期选单；收付、抵扣和剩余款均读取当前有效记录。 */
final class FinanceOrderBills
{
    private const AMOUNTS = ['confirmed', 'paid', 'offset', 'reduction', 'remaining'];

    public static function read(array $params): array
    {
        $kind = $params['subject_kind'] ?? '';
        if (!in_array($kind, ['customer', 'vendor'], true)) { throw new \DomainException('往来对象类型无效'); }
        $vendor = $kind === 'vendor';
        FinanceAccess::require($vendor ? 'finance.payable.view' : 'finance.receivable.view');
        $tenant = FinanceAccess::tenant();
        $id = FinanceValue::id($params['subject_id'] ?? null);
        $from = FinanceValue::date($params['date_from'] ?? null);
        $to = FinanceValue::date($params['date_to'] ?? null);
        if ($from > $to) { throw new \DomainException('开始日期不能晚于结束日期'); }
        $page = FinanceValue::id($params['page'] ?? 1);
        return Db::transaction(static function () use ($tenant, $id, $kind, $vendor, $from, $to, $page): array {
            $party = Db::name($vendor ? 'vendor' : 'customer')->where('tenant_id', $tenant)->where('id', $id);
            if (!$vendor) { $party->where('parent_id', 0); }
            if (!$party->find()) { throw new \DomainException('该往来对象不属于本店或不能独立结算'); }
            [$rows, $orderMap, $opening] = $vendor ? self::purchases($tenant, $id, $from, $to) : self::sales($tenant, $id, $from, $to);
            self::addLedger($tenant, $id, $vendor, $rows, $orderMap, $opening);
            $totals = array_fill_keys(self::AMOUNTS, '0.00');
            foreach ($rows as &$row) {
                if (!empty($row['unallocated'])) {
                    $row['status'] = 'unallocated';
                    foreach (['paid','offset','reduction','remaining'] as $amount) { $row[$amount] = null; }
                    unset($row['unallocated']);
                } elseif ($row['pending'] && !$row['recognized']) {
                    $row['status'] = 'pending';
                } elseif ($row['pending']) {
                    $row['status'] = 'partially_settled';
                } elseif (bccomp($row['remaining'], '0', 2) === 0) {
                    $row['status'] = 'settled';
                } else {
                    $row['status'] = bccomp(bcadd($row['paid'], bcadd($row['offset'], $row['reduction'], 2), 2), '0', 2) > 0 ? 'partial' : 'unpaid';
                }
                if ($row['status'] !== 'settled') { $row['settled_date'] = null; }
                unset($row['pending'], $row['recognized'], $row['snapshot_fallback']);
                foreach (self::AMOUNTS as $amount) { $totals[$amount] = $totals[$amount] !== null && $row[$amount] !== null ? bcadd($totals[$amount], $row[$amount], 2) : null; }
            }
            unset($row);
            usort($rows, static fn(array $a, array $b): int => [$b['date'], $b['id'], $b['kind']] <=> [$a['date'], $a['id'], $a['kind']]);
            return ['tenant_id' => $tenant, 'subject_kind' => $kind, 'subject_id' => $id, 'date_from' => $from, 'date_to' => $to,
                'as_of' => date('Y-m-d H:i:s'), 'total' => count($rows), 'totals' => $totals,
                'page' => $page, 'has_more' => count($rows) > $page * 20, 'rows' => array_slice($rows, ($page - 1) * 20, 20)];
        });
    }

    private static function row(string $kind, int $id, string $sn, string $date): array
    {
        return ['key' => $kind . ':' . $id, 'kind' => $kind, 'id' => $id, 'order_sn' => $sn, 'date' => $date, 'pending' => false, 'can_open' => true,
            'recognized' => false, 'snapshot_fallback' => false, 'settled_date' => null] + array_fill_keys(self::AMOUNTS, '0.00');
    }

    private static function purchases(int $tenant, int $vendor, string $from, string $to): array
    {
        $rows = $map = $opening = [];
        $orders = Db::name('supply_order')->where('tenant_id', $tenant)->where('supplier_id', $vendor)
            ->whereBetween('datetimesingle', [strtotime($from), strtotime($to . ' +1 day') - 1])
            ->field('id,order_sn,datetimesingle')->select()->toArray();
        foreach ($orders as $order) {
            $key = 's:' . $order['id'];
            $rows[$key] = self::row('supply', (int)$order['id'], $order['order_sn'], date('Y-m-d', (int)$order['datetimesingle']));
            $rows[$key]['pending'] = true;
        }
        $orderIds = array_column($orders, 'id');
        try { FinanceDocumentPolicy::read('purchase_arrival'); $canOpenArrival = true; }
        catch (\DomainException) { $canOpenArrival = false; }
        $arrivals = Db::name('finance_purchase_arrival_line')->alias('a')
            ->leftJoin([FinancePurchaseCoverage::sql() => 'c'], 'c.arrival_line_id=a.id')
            ->leftJoin('finance_purchase_legacy_link l', 'l.tenant_id=a.tenant_id AND l.arrival_line_id=a.id')
            ->where('a.tenant_id', $tenant)->where('a.vendor_id', $vendor)
            ->where(static function ($query) use ($orderIds, $from, $to): void {
                $query->where(static fn($native) => $native->whereNull('l.id')->whereBetween('a.business_date', [$from, $to]));
                if ($orderIds) { $query->whereOr('l.original_supply_order_id', 'in', $orderIds); }
            })
            ->fieldRaw('a.id,a.document_id,a.business_date,a.actual_quantity,l.original_supply_order_id,l.payable_source,l.linked_payable_amount,COALESCE(c.quantity,0) AS covered')->select()->toArray();
        $seen = [];
        foreach ($arrivals as $arrival) {
            $original = (int)$arrival['original_supply_order_id'];
            if ($original && !isset($rows['s:' . $original])) { continue; }
            $key = $original ? 's:' . $original : 'a:' . $arrival['document_id'];
            if (!isset($rows[$key])) {
                $rows[$key] = self::row('arrival', (int)$arrival['document_id'], '到货单 #' . $arrival['document_id'], $arrival['business_date']);
                $rows[$key]['can_open'] = $canOpenArrival;
            }
            $reference = $arrival['payable_source'] ?? '';
            if (str_starts_with($reference, 'o:') && bccomp($arrival['linked_payable_amount'], '0', 2) > 0) {
                $linked = $arrival['linked_payable_amount'];
                $opening[$reference][$key] = bcadd($opening[$reference][$key] ?? '0', $linked, 2);
                foreach (['confirmed','remaining'] as $amount) { $rows[$key][$amount] = bcadd($rows[$key][$amount], $linked, 2); }
            }
            if (!isset($seen[$key])) { $rows[$key]['pending'] = false; $seen[$key] = true; }
            $rows[$key]['pending'] = $rows[$key]['pending'] || bccomp($arrival['actual_quantity'], $arrival['covered'], 4) > 0;
            $rows[$key]['recognized'] = $rows[$key]['recognized'] || bccomp($arrival['covered'], '0', 4) > 0;
            $map[(int)$arrival['id']] = $key;
        }
        return [$rows, $map, $opening];
    }

    private static function sales(int $tenant, int $customer, string $from, string $to): array
    {
        $rows = $map = [];
        // 报货销售单的业务日期取实际交货日；直接开单使用票据日期。
        $covered = Db::name('finance_sales_coverage')->alias('v')
            ->join('sales_order b', 'b.id=v.order_id AND b.tenant_id=v.tenant_id')
            ->where('v.tenant_id', $tenant)->where('b.settlement_customer_id', $customer)
            ->fieldRaw('v.delivery_item_id,SUM(v.covered_delta) AS quantity')->group('v.delivery_item_id')->buildSql();
        $deliveries = Db::name('fulfillment_delivery_item')->alias('i')
            ->join('fulfillment_delivery_event e', "e.id=i.delivery_event_id AND e.tenant_id=i.tenant_id AND e.status='completed'")
            ->join('sales_order origin', 'origin.id=i.sales_order_id AND origin.tenant_id=i.tenant_id')
            ->leftJoin([$covered => 'c'], 'c.delivery_item_id=i.id')
            ->leftJoin('finance_sales_group_coverage g', 'g.tenant_id=i.tenant_id AND g.delivery_item_id=i.id')
            ->leftJoin('customer_report_item ri', 'ri.id=i.report_item_id AND ri.tenant_id=i.tenant_id')
            ->where('i.tenant_id', $tenant)->where('origin.settlement_customer_id', $customer)->group('i.sales_order_id')
            ->fieldRaw("i.sales_order_id,MAX(e.delivered_time) AS delivered_time,MAX(CASE WHEN g.document_id>0 OR (i.fact_version>=2 AND COALESCE(c.quantity,0)>0) OR (i.fact_version<2 AND c.quantity>=i.actual_delivery_weight) THEN 0 ELSE 1 END) AS uncovered,
                MAX(CASE WHEN g.document_id>0 OR c.quantity>0 THEN 1 ELSE 0 END) AS covered,
                GROUP_CONCAT(DISTINCT NULLIF(ri.delivery_customer_name,'') ORDER BY ri.delivery_customer_name SEPARATOR '、') AS recipients")->buildSql();
        $timestamp = "CASE WHEN o.source_type='customer_report' THEN COALESCE(f.delivered_time,o.datetimesingle) ELSE o.datetimesingle END";
        $orders = Db::name('sales_order')->alias('o')->leftJoin([$deliveries => 'f'], 'f.sales_order_id=o.id')
            ->where('o.tenant_id', $tenant)->where('o.settlement_customer_id', $customer)
            ->whereRaw($timestamp . ' BETWEEN ? AND ?', [strtotime($from), strtotime($to . ' +1 day') - 1])
            ->fieldRaw("o.id,o.customer_id,o.customer_name,o.source_type,o.source_id,o.order_sn,o.order_money,o.order_pay_money,o.order_arrears_money,o.settlement_status,f.recipients,f.uncovered,f.covered,$timestamp AS datetimesingle")
            ->select()->toArray();
        foreach ($orders as $order) {
            $id = (int)$order['id'];
            $reported = $order['source_type'] === 'customer_report';
            $row = self::row($reported ? 'report_sale' : 'sale', $id, $order['order_sn'], date('Y-m-d', (int)$order['datetimesingle']));
            $row['report_id'] = $reported ? (int)$order['source_id'] : 0;
            $row['delivery_customer'] = (string)($order['recipients'] ?: ((int)$order['customer_id'] !== $customer ? $order['customer_name'] : ''));
            $row['recognized'] = (bool)$order['covered'];
            $row['pending'] = $order['settlement_status'] !== 'formal' && (int)($order['uncovered'] ?? 1) > 0;
            if (!$row['pending']) {
                $row['recognized'] = true;
                $row['confirmed'] = (string)$order['order_money'];
                $row['paid'] = (string)$order['order_pay_money'];
                $row['remaining'] = (string)$order['order_arrears_money'];
                $row['snapshot_fallback'] = true;
                if (!$reported && bccomp($row['remaining'], '0', 2) === 0) { $row['settled_date'] = $row['date']; }
            }
            $rows[$id] = $row;
            $map[$id] = $id;
        }
        return [$rows, $map, []];
    }

    private static function addLedger(int $tenant, int $party, bool $vendor, array &$rows, array $orderMap, array $opening): void
    {
        if (!$orderMap) { return; }
        $sources = Db::name('finance_source')->alias('s')->where('s.tenant_id', $tenant)->where('s.subject_id', $party)
            ->where('s.category', $vendor ? 'payable' : 'receivable')
            ->whereIn('s.order_bill_origin_id', array_keys($orderMap))
            ->field('s.id,s.amount,s.snapshot,s.order_bill_origin_id AS origin')->select()->toArray();
        $references = [];
        foreach ($sources as $source) {
            $key = $orderMap[(int)$source['origin']];
            $row = &$rows[$key];
            if ($row['snapshot_fallback']) {
                // 开单当时的现收仍归本单，随后核销从正式来源读取。
                $openingPaid = $row['kind'] === 'sale' ? $row['paid'] : '0.00';
                foreach (self::AMOUNTS as $amount) { $row[$amount] = '0.00'; }
                $row['confirmed'] = $row['paid'] = $openingPaid;
                $row['snapshot_fallback'] = false;
            }
            $row['recognized'] = true;
            $row['confirmed'] = bcadd($row['confirmed'], $source['amount'], 2);
            $row['remaining'] = bcadd($row['remaining'], $source['amount'], 2);
            $row['delivery_customer'] = $row['delivery_customer'] ?? '';
            $snapshot = FinanceValue::decode($source['snapshot']);
            if ($row['delivery_customer'] === '' && !empty($snapshot['delivery_customer_name'])) { $row['delivery_customer'] = $snapshot['delivery_customer_name']; }
            $references['n:' . $source['id']] = $key;
            unset($row);
        }
        $shared = [];
        if ($opening) {
            $ids = array_map(static fn($ref) => (int)substr($ref, 2), array_keys($opening));
            $amounts = Db::name('finance_opening_source')->where('tenant_id', $tenant)->where('subject_id', $party)->whereIn('id', $ids)->column('amount','id');
            foreach ($opening as $reference => $orders) {
                $sourceAmount = $amounts[(int)substr($reference, 2)] ?? null;
                if ($sourceAmount === null) { throw new \DomainException('原采购关联的期初应付不存在'); }
                if (count($orders) === 1 && bccomp(reset($orders), $sourceAmount, 2) === 0) {
                    $references[$reference] = array_key_first($orders);
                } else {
                    $shared[$reference] = array_keys($orders);
                }
            }
        }
        if (!$references && !$shared) { return; }
        $entries = Db::name('finance_entry')->alias('e')->join('finance_document d', 'd.tenant_id=e.tenant_id AND d.id=e.document_id')
            ->where('e.tenant_id', $tenant)->where('e.subject_id', $party)->where('e.metric', 'balance')->whereIn('e.source_ref', array_merge(array_keys($references), array_keys($shared)))
            ->field('e.id,e.source_ref,e.purpose,e.amount,e.details,e.business_date,e.effective_date,d.type')->order('e.id')->select()->toArray();
        $buckets = [];
        foreach ($entries as $entry) {
            if (isset($shared[$entry['source_ref']])) {
                foreach ($shared[$entry['source_ref']] as $key) { $rows[$key]['unallocated'] = true; }
                continue;
            }
            $key = $references[$entry['source_ref']];
            $bucket = self::movementBucket($entry, $buckets);
            $buckets[$entry['id']] = $bucket;
            $rows[$key]['remaining'] = bcadd($rows[$key]['remaining'], $entry['amount'], 2);
            $rows[$key][$bucket] = $bucket === 'confirmed' ? bcadd($rows[$key][$bucket], $entry['amount'], 2) : bcsub($rows[$key][$bucket], $entry['amount'], 2);
            $date = $entry['effective_date'] ?: $entry['business_date'];
            $rows[$key]['settled_date'] = max($rows[$key]['settled_date'] ?? '', $date);
        }
    }

    private static function movementBucket(array $entry, array $previous): string
    {
        if ($entry['purpose'] === 'correction_reversal') {
            $original = FinanceValue::decode($entry['details'])['original_entry_id'] ?? 0;
            if (!isset($previous[$original])) { throw new \DomainException('原单更正缺少有效的收付记录'); }
            return $previous[$original];
        }
        if ($entry['purpose'] === 'receipt_return' || ($entry['purpose'] === 'allocation' && in_array($entry['type'], ['supplier_payment','receipt','repayment_allocate','unclaimed_customer_claim'], true))) {
            return 'paid';
        }
        if (in_array($entry['purpose'], ['supplier_credit','sales_credit','bad_debt'], true)) { return 'reduction'; }
        if (in_array($entry['purpose'], ['sales_amount_adjustment','correction_source','direct_sale_replaced'], true)) { return 'confirmed'; }
        return 'offset';
    }
}
