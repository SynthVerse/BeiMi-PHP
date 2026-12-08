<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 跨交付结算只消费覆盖量；实物库存不在此处增减。确认由调用方门店锁事务保护。 */
final class FinanceSalesBatches
{
    public static function options(int $customer, string $from, string $to): array
    {
        FinanceDocumentPolicy::read('sales_batch');
        if ($from > $to || $to > date('Y-m-d')) { throw new \DomainException('交付日期范围无效或包含尚未发生的日期'); }
        $rows = $customer ? FinanceDeliveries::rows($customer, $from, $to) : [];
        $rule = FinanceSalesRules::terms($customer, $from);
        foreach ($rows as &$row) { $row['subject_id'] = $customer; $row['terms'] = self::datedTerms($rule, $row['date']); } unset($row);
        return ['tenant_id' => FinanceAccess::tenant(), 'deliveries' => $rows, 'return_choices' => $customer ? FinanceCustomerReturnPricing::choices($customer) : [], 'precision_rules' => FinanceSalesPrecision::rules($customer),
            'can_override_precision' => FinanceAccess::has('finance.sales.precision_override'), 'can_round_sales' => FinanceAccess::has('finance.sales.rounding'),
            'can_override_due' => FinanceAccess::has('finance.sales.due_override'), 'can_confirm_difference' => FinanceAccess::owner(),
            'default_show_cumulative_debt' => (int)Db::name('customer_sales_preference')->where('tenant_id', FinanceAccess::tenant())->where('customer_id', $customer)->value('show_cumulative_debt'),
            'overdue' => $customer ? FinanceCustomers::overdue($customer) : ['amount' => '0.00']];
    }

    public static function reauthorize(array $result): void
    {
        if (!empty($result['precision']['overridden'])) { FinanceAccess::require('finance.sales.precision_override'); }
        if (bccomp($result['rounding_amount'] ?? '0', '0', 2) > 0) { FinanceAccess::require('finance.sales.rounding'); }
        foreach ($result['lines'] ?? [] as $line) {
            if (!empty($line['due_override_applied'])) { FinanceAccess::require('finance.sales.due_override'); }
            if (($line['quantity_mode'] ?? '') === 'manual' || bccomp($line['weight_difference'] ?? '0', '0', 4) !== 0) { FinanceAccess::require('', true); }
        }
    }

    public static function confirm(FinanceLedger $ledger, array $document, ?array $original = null, string $correctionReason = ''): array
    {
        return self::confirmInternal($ledger, $document, $original, $correctionReason, null);
    }

    /** 仅消费已锁定销售单的服务器审批快照，交付人员无需获得财务权限。 */
    public static function confirmIssued(FinanceLedger $ledger, array $document, int $issuedId): array
    {
        $issued = Db::name('customer_report_sales_document')->where('tenant_id', FinanceAccess::tenant())->where('id', $issuedId)->lock(true)->find();
        if (!$issued || $issued['status'] !== 'issued' || $issued['accounting_status'] !== 'pending_posting') { throw new \DomainException('销售单审批已失效'); }
        $data = FinanceValue::decode($document['payload']);
        if ((int)($data['issued_sales_document_id'] ?? 0) !== $issuedId) { throw new \DomainException('销售单审批来源不一致'); }
        return self::confirmInternal($ledger, $document, null, '', ['document' => $issued, 'snapshot' => FinanceValue::decode($issued['snapshot'])]);
    }

    private static function confirmInternal(FinanceLedger $ledger, array $document, ?array $original, string $correctionReason, ?array $approval): array
    {
        if (!$approval) { FinanceDocumentPolicy::authorize('sales_batch', true); }
        $tenant = FinanceAccess::tenant(); $id = (int)$document['id']; $data = FinanceValue::decode($document['payload']);
        $customer = FinanceValue::id($data['subject_id'] ?? 0);
        $name = Db::name('customer')->where('tenant_id', $tenant)->where('id', $customer)->where('parent_id', 0)->value('customer_name');
        if ($name === null) { throw new \DomainException('请选择本店主客户'); }
        $reason = FinanceValue::text($data['reason'] ?? '', 1000);
        $showDebt = isset($data['show_cumulative_debt']) ? FinanceValue::id($data['show_cumulative_debt'], true)
            : (int)Db::name('customer_sales_preference')->where('tenant_id', $tenant)->where('customer_id', $customer)->value('show_cumulative_debt');
        if (!in_array($showDebt, [0, 1], true)) { throw new \DomainException('累计欠款打印偏好无效'); }
        $previous = $original ? FinanceValue::decode($original['confirmed_result']) : null;
        if ($original) {
            $correctionReason = FinanceValue::text($correctionReason, 1000);
            if ((int)$previous['subject_id'] !== $customer) { throw new \DomainException('销售金额更正不能更换主客户'); }
            if (Db::name('finance_correction')->where('tenant_id', $tenant)->where('original_document_id', $original['id'])->count()) { throw new \DomainException('原销售结算已有后续更正，请打开最新版本'); }
        }
        if ($approval && ((int)$approval['snapshot']['customer_id'] !== $customer || bccomp((string)($data['rounding_amount'] ?? '0'), $approval['snapshot']['rounding_amount'], 2) !== 0)) { throw new \DomainException('销售审批金额与客户不一致'); }
        $precision = $approval ? $approval['snapshot']['precision'] : FinanceSalesPrecision::selection($customer, $data);
        $overdue = FinanceCustomers::overdue($customer);
        if (bccomp($overdue['amount'], '0', 2) > 0 && empty($data['overdue_acknowledged'])) { throw new \DomainException('客户存在逾期余额，请明确知晓后继续确认'); }
        $input = $data['lines'] ?? null;
        if (!is_array($input) || !array_is_list($input) || (!$input && !$original) || count($input) > 200) { throw new \DomainException('请选择1至200条真实交付来源'); }
        $available = array_column(FinanceDeliveries::rows($customer, '1900-01-01', date('Y-m-d'), true), null, 'delivery_item_id');
        $currentTerms = FinanceSalesRules::terms($customer, date('Y-m-d'));
        $before = array_column($previous['lines'] ?? [], null, 'delivery_item_id'); $lines = []; $seen = []; $goods = '0.00'; $automatic = '0.000000';
        $approvedLines = array_column($approval['snapshot']['lines'] ?? [], null, 'report_item_id');
        $correctionGroups = [];
        $returnInputs = [];
        foreach ($input as $item) {
            if (!is_array($item)) { throw new \DomainException('交付组成格式无效'); }
            $delivery = FinanceValue::id($item['delivery_item_id'] ?? 0);
            if (!isset($available[$delivery]) || isset($seen[$delivery])) { throw new \DomainException('交付来源不属于本客户或重复选择'); } $seen[$delivery] = true;
            $source = $available[$delivery]; $pricing = [];
            if ($approval) {
                if ((int)$source['report_id'] !== (int)$approval['document']['report_id']) { throw new \DomainException('交付来源不属于已审批报货'); }
                $approvedLine = $approvedLines[$source['report_item_id']] ?? null;
                if (!$approvedLine || (int)$approvedLine['price_unit_id'] !== (int)($item['price_unit_id'] ?? 0)
                    || bccomp($approvedLine['price'], (string)($item['price'] ?? '-1'), 2) !== 0
                    || (string)($item['zero_price_reason'] ?? '') !== $approvedLine['zero_price_reason']
                    || (string)($item['difference_reason'] ?? '') !== $approvedLine['difference_reason']) { throw new \DomainException('交付计价与销售审批不一致'); }
            } elseif (!$original) { CustomerReportSalesDocument::assertExternalSettlementAllowed((int)$source['report_id']); }
            $ticketName = $approvedLines[$source['report_item_id']]['ticket_goods_name'] ?? $before[$delivery]['ticket_goods_name'] ?? null;
            if ($ticketName !== null) {
                $source['ticket_goods_name'] = $ticketName;
            }

            if (($source['fact_version'] ?? 1) >= 2) {
                if (!empty($source['legacy_covered']) || ($source['coverage_document_id'] && (int)$source['coverage_document_id'] !== (int)($original['id'] ?? 0))) {
                    throw new \DomainException('该交付子组已确认金额，不能切换单位重复覆盖');
                }
                $pricingSource = $source;
                $reportCorrection = $source['report_handoff'] && isset($before[$delivery]);
                if ($reportCorrection && (int)($item['price_unit_id'] ?? 0) !== (int)$before[$delivery]['price_unit_id']) {
                    throw new \DomainException('报货更正沿用原打包单位');
                }
                if (isset($before[$delivery]) && ($reportCorrection || !empty($item['return_adjustments'] ?? $before[$delivery]['return_adjustments'] ?? []))) {
                    $pricingSource['pricing_units'] = $before[$delivery]['pricing_units'];
                    $pricingSource['source_version'] = $before[$delivery]['source_version'];
                    $source['pricing_units'] = $pricingSource['pricing_units']; $source['source_version'] = $pricingSource['source_version'];
                }
                $pricing = FinanceSalesQuantity::price($pricingSource, $item);
                $covered = $pricing['covered_weight']; $weight = $pricing['settlement_weight'];
                $quantity = $pricing['settlement_quantity']; $difference = $pricing['quantity_difference'];
            } else {
                if (isset($item['price_unit_id']) || isset($item['settlement_quantity'])) { throw new \DomainException('历史交付缺少独立数量事实，只能沿原重量方式结算'); }
                $covered = self::weight($item['covered_weight'] ?? null); $weight = self::weight($item['settlement_weight'] ?? null, true);
                if (bccomp($covered, bcadd($source['pending_weight'], $before[$delivery]['covered_weight'] ?? '0', 4), 4) > 0) { throw new \DomainException('本次覆盖量超过该交付剩余量'); }
                $quantity = $weight; $difference = bcsub($weight, $covered, 4);
            }
            $differenceReason = '';
            $hasDifference = $difference !== null && bccomp($difference, '0', 4) !== 0;
            if (!$approval && (($pricing['quantity_mode'] ?? '') === 'manual' || $hasDifference)) { FinanceAccess::require('', true); }
            if ($hasDifference) { $differenceReason = FinanceValue::text($item['difference_reason'] ?? '', 1000, !$approval); }
            $price = FinanceValue::money($item['price'] ?? null, true);
            if (bccomp($quantity, '0', 4) === 0 && bccomp($price, '0', 2) > 0) { throw new \DomainException('免费、赠送或赔偿应明确零价及原因，不能用零计费重量代替'); }
            $zeroReason = bccomp($price, '0', 2) === 0 ? FinanceValue::text($item['zero_price_reason'] ?? '', 500, !$approval) : '';
            $calculation = FinanceSalesPrecision::amount($quantity, $price, $precision['actual_mode']);
            if (($source['fact_version'] ?? 1) >= 2) {
                $pricing['quantity_difference_amount'] = $difference === null ? null : FinanceSalesPrecision::quantityDifferenceAmount($difference, $price, $precision['actual_mode']);
                $returnInputs[$delivery] = $item;
                if ($reportCorrection && !empty($before[$delivery]['issued_sales_document_id'])) {
                    $group = implode(':', [$source['report_id'], $source['report_item_id'], $item['price_unit_id'], $price]);
                    $correctionGroups[$group][] = count($lines);
                }
            }
            FinanceValue::money($calculation['amount'], true);
            $terms = $approval ? $approval['snapshot']['payment_terms'] : ($before[$delivery]['terms'] ?? self::datedTerms($currentTerms, $source['date']));
            if (isset($item['terms_version']) && FinanceValue::id($item['terms_version'], true) !== (int)$terms['version']) { throw new \DomainException('客户付款规则已变化，请重新核对'); }
            $due = isset($before[$delivery]) ? $before[$delivery]['due_date'] : $terms['default_due_date']; $dueReason = $before[$delivery]['due_override_reason'] ?? ''; $dueApplied = false;
            $receivableSources = $before[$delivery]['receivable_sources'] ?? [];
            if ($receivableSources) { $currentSource = $ledger->source($receivableSources[count($receivableSources) - 1]); $due = $currentSource['due_date']; }
            if (array_key_exists('due_date', $item)) {
                $selected = FinanceValue::date($item['due_date'], true);
                if (isset($before[$delivery]) && $selected !== $before[$delivery]['due_date']) { throw new \DomainException('原应收付款日应通过付款日调整处理'); }
                if (!isset($before[$delivery])) {
                    if ($selected !== $terms['default_due_date']) { if (!$approval) { FinanceAccess::require('finance.sales.due_override'); } $dueReason = FinanceValue::text($item['due_override_reason'] ?? '', 1000); $dueApplied = true; }
                    $due = $selected;
                }
            }
            if ($due && $due < $source['date']) { throw new \DomainException('付款日不能早于实际交付日'); }
            $ledger->postingMonth($source['date']);
            $lines[] = array_merge($source, $calculation, $pricing, ['covered_weight' => $covered, 'settlement_weight' => $weight, 'price' => $price,
                'weight_difference' => $pricing ? $pricing['weight_difference'] : $difference, 'difference_reason' => $differenceReason, 'zero_price_reason' => $zeroReason,
                'terms' => $terms, 'due_date' => $due, 'due_override_reason' => $dueReason, 'due_override_applied' => $dueApplied, 'receivable_sources' => $receivableSources]);
        }
        if ($approval) {
            // 先开整行单据、后分批交付时，仅分摊已批准的金额分位差，不改任何实物事实。
            foreach ($approval['snapshot']['lines'] as $approvedLine) {
                $indices = []; $quantity = '0.0000';
                foreach ($lines as $index => $line) if ((int)$line['report_item_id'] === (int)$approvedLine['report_item_id']) { $indices[] = $index; $quantity = bcadd($quantity, $line['settlement_quantity'], 4); }
                if (!$indices || bccomp($quantity, $approvedLine['settlement_quantity'], 4) !== 0) { throw new \DomainException('交付计价数量与已审批销售单不一致'); }
                $remainingAmount = $approvedLine['amount'];
                foreach ($indices as $offset => $index) {
                    $amount = $offset === count($indices) - 1 ? $remainingAmount : FinanceSalesPrecision::proratedAmount($approvedLine['amount'], $lines[$index]['settlement_quantity'], $quantity);
                    $remainingAmount = bcsub($remainingAmount, $amount, 2);
                    $lines[$index]['amount'] = $amount;
                    $lines[$index]['gross_sales_amount'] = $amount;
                    $lines[$index]['automatic_rounding_difference'] = bcsub($amount, $lines[$index]['raw_amount'], 6);
                    $lines[$index]['issued_sales_document_id'] = (int)$approval['document']['id'];
                    $lines[$index]['issued_sales_document_version'] = (int)$approval['document']['version'];
                }
            }
        }
        foreach ($correctionGroups as $indices) {
            $quantity = '0.0000';
            foreach ($indices as $index) $quantity = bcadd($quantity, $lines[$index]['settlement_quantity'], 4);
            $amount = FinanceSalesPrecision::amount($quantity, $lines[$indices[0]]['price'], $precision['actual_mode'])['amount'];
            $remaining = $amount;
            foreach ($indices as $offset => $index) {
                $part = $offset === count($indices) - 1 || $amount === '0.00'
                    ? $remaining
                    : FinanceSalesPrecision::proratedAmount($amount, $lines[$index]['settlement_quantity'], $quantity);
                $remaining = bcsub($remaining, $part, 2);
                $line = &$lines[$index];
                $line['amount'] = $part;
                $line['issued_sales_document_id'] = $before[$line['delivery_item_id']]['issued_sales_document_id'];
                $line['issued_sales_document_version'] = $before[$line['delivery_item_id']]['issued_sales_document_version'];
                unset($line);
            }
        }
        foreach ($lines as &$line) {
            $delivery = $line['delivery_item_id'];
            if (isset($returnInputs[$delivery])) {
                $line['gross_sales_amount'] = $line['amount'];
                $line['gross_raw_amount'] = $line['raw_amount'];
                $returns = FinanceCustomerReturnPricing::adjustment($line, $returnInputs[$delivery], $before[$delivery] ?? null, $line['price'], $line['settlement_quantity'], $line['amount']);
                $line = array_merge($line, $returns);
                $line['amount'] = bcsub($line['amount'], $returns['return_amount'], 2);
                $line['raw_amount'] = bcsub($line['raw_amount'], $returns['return_raw_amount'], 6);
            }
            $line['automatic_rounding_difference'] = bcsub($line['amount'], $line['raw_amount'], 6);
            $goods = bcadd($goods, $line['amount'], 2);
            $automatic = bcadd($automatic, $line['automatic_rounding_difference'], 6);
        }
        unset($line);
        $rounding = FinanceValue::money($data['rounding_amount'] ?? '0', true);
        $retainDiscount = $previous && $precision['actual_mode'] === $previous['precision']['actual_mode']
            && $rounding === $previous['rounding_amount']
            && array_filter($lines, static fn(array $line): bool => !empty($line['return_adjustments']));
        if ($retainDiscount) {
            $rounding = '0.00';
            foreach ($lines as &$line) {
                $prior = $before[$line['delivery_item_id']] ?? [];
                $discount = $prior['original_rounding_share'] ?? $prior['rounding_share'] ?? '0.00';
                $gross = $line['gross_sales_amount'] ?? $line['amount'];
                $line['original_rounding_share'] = $discount;
                $line['rounding_share'] = $gross === '0.00' ? '0.00'
                    : FinanceSalesPrecision::proratedAmount($discount, $line['amount'], $gross);
                $rounding = bcadd($rounding, $line['rounding_share'], 2);
            }
            unset($line);
            $remaining = '0.00';
        } else {
            if (bccomp($rounding, '0', 2) > 0) {
                if (!$approval) FinanceAccess::require('finance.sales.rounding');
                if (bccomp($rounding, $goods, 2) >= 0) throw new \DomainException('人工抹零必须小于商品合计');
            }
            $remaining = $rounding;
            foreach ($lines as &$line) {
                $line['rounding_share'] = bccomp($goods, '0', 2) > 0
                    ? FinanceSalesPrecision::proratedAmount($rounding, $line['amount'], $goods) : '0.00';
                $remaining = bcsub($remaining, $line['rounding_share'], 2);
            }
            unset($line);
        }
        foreach ($lines as &$line) {
            if (bccomp($remaining, '0', 2) > 0 && bccomp($line['rounding_share'], $line['amount'], 2) < 0) { $line['rounding_share'] = bcadd($line['rounding_share'], '0.01', 2); $remaining = bcsub($remaining, '0.01', 2); }
            $line['net_amount'] = bcsub($line['amount'], $line['rounding_share'], 2);
        } unset($line);
        $after = array_column($lines, null, 'delivery_item_id'); $created = []; $credits = []; $months = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $delivery) {
            $old = $before[$delivery] ?? null; $new = $after[$delivery] ?? null; $line = $new ?? $old;
            if (!$new && !empty($old['return_adjustments'])) { throw new \DomainException('原成交已关联退货冲减，不能直接释放整组覆盖；请保留交付与退货来源核对金额'); }
            if (($line['fact_version'] ?? 1) >= 2) {
                $claim = Db::name('finance_sales_group_coverage')->where('tenant_id', $tenant)->where('delivery_item_id', $delivery)->lock(true)->find();
                if ($claim && (int)$claim['document_id'] > 0 && (int)$claim['document_id'] !== (int)($original['id'] ?? 0)) { throw new \DomainException('该交付子组已被其他金额确认覆盖，请刷新'); }
                if ($claim) {
                    Db::name('finance_sales_group_coverage')->where('tenant_id', $tenant)->where('delivery_item_id', $delivery)->update(['document_id' => $new ? $id : 0, 'update_time' => time()]);
                } elseif ($new) {
                    Db::name('finance_sales_group_coverage')->insert(['tenant_id' => $tenant, 'delivery_item_id' => $delivery, 'document_id' => $id, 'update_time' => time()]);
                }
            }
            $coverage = bcsub($new['covered_weight'] ?? '0', $old['covered_weight'] ?? '0', 4);
            Db::name('finance_sales_coverage')->insert(['tenant_id' => $tenant, 'document_id' => $id, 'delivery_item_id' => $delivery, 'order_id' => $line['order_id'], 'covered_delta' => $coverage, 'create_time' => time()]);
            $delta = bcsub($new['net_amount'] ?? '0', $old['net_amount'] ?? '0', 2); $month = $ledger->postingMonth($line['date']); $months[] = $month;
            $details = $line + ['subject_name' => $name, 'source_reference' => '销售结算 #' . $id . ' / ' . $line['order_sn'], 'reason' => $reason,
                'corrects_document_id' => (int)($original['id'] ?? 0), 'confirmed_by' => $approval ? FinanceValue::decode($approval['document']['approval_actor']) : FinanceAccess::actor(), 'confirmed_at' => time()];
            if (bccomp($delta, '0', 2) > 0) {
                $reference = $ledger->createSource($id, 'receivable', $customer, $delta, $line['date'], $line['due_date'], $details); $created[] = $reference;
                $after[$delivery]['receivable_sources'][] = $reference;
            }
            elseif (bccomp($delta, '0', 2) < 0) {
                $credit = bcsub('0', $delta, 2); $reference = $ledger->createSource($id, 'customer_refund', $customer, $credit, $line['date'], null, $details);
                $credits[] = ['reference' => $reference, 'amount' => $credit, 'date' => $line['date']]; $created[] = $reference;
            }
            $ledger->add($id, 'revenue', $customer, $delta, $line['date'], $month, 'sales_batch', '', null, $details);
        }
        if ($credits) { self::allocateCredits($ledger, $id, $customer, $credits, $data); }
        if ($original) { Db::name('finance_correction')->insert(['tenant_id' => $tenant, 'original_document_id' => $original['id'], 'replacement_document_id' => $id, 'reason' => $correctionReason, 'actor' => FinanceValue::json(FinanceAccess::actor()), 'create_time' => time()]); }
        FinanceSalesPricingPreference::record($customer, $id, array_values($after));
        Db::name('customer_sales_preference')->duplicate(['show_cumulative_debt' => $showDebt, 'operator_id' => FinanceAccess::operator(), 'update_time' => time()])
            ->insert(['tenant_id' => $tenant, 'customer_id' => $customer, 'show_cumulative_debt' => $showDebt, 'operator_id' => FinanceAccess::operator(), 'create_time' => time(), 'update_time' => time()]);
        $debt = FinanceCustomerOpening::position($tenant,$customer,$ledger->categoryBalance('receivable',$customer),$ledger->categoryBalance('unallocated_repayment',$customer));
        return ['subject_id' => $customer, 'subject_name' => $name, 'lines' => array_values($after), 'goods_amount' => $goods, 'amount' => bcsub($goods, $rounding, 2),
            'precision' => $precision, 'automatic_rounding_difference' => $automatic, 'rounding_amount' => $rounding,
            'rounding_allocation' => '按行金额比例分摊，分位差依来源顺序补齐', 'created_sources' => $created, 'posting_months' => array_values(array_unique($months)),
            'debt_after_order' => $debt['total_due'], 'show_cumulative_debt' => $showDebt && $debt['total_due'] !== null, 'overdue_at_confirmation' => $overdue,
            'corrects_document_id' => (int)($original['id'] ?? 0)];
    }

    private static function datedTerms(array $rule, string $date): array
    {
        $rule['default_due_date'] = $rule['mode'] === 'unagreed' ? null : (new \DateTimeImmutable($date))->modify('+' . (int)$rule['days'] . ' days')->format('Y-m-d');
        return $rule;
    }

    private static function weight(mixed $value, bool $allowZero = false): string
    {
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,11})(\.[0-9]{1,4})?$/D', $value) || (!$allowZero && bccomp($value, '0', 4) <= 0)) { throw new \DomainException('重量须为最多四位小数，覆盖量必须大于零'); }
        return bcadd($value, '0', 4);
    }

    private static function allocateCredits(FinanceLedger $ledger, int $id, int $customer, array $credits, array $data): void
    {
        if (empty($data['credit_reviewed']) || !is_array($data['credit_allocations'] ?? null) || !array_is_list($data['credit_allocations']) || count($data['credit_allocations']) > 200) { throw new \DomainException('销售调减须明确核对冲抵应收组成及剩余应退款'); }
        $seen = []; $index = 0;
        foreach ($data['credit_allocations'] as $allocation) {
            if (!is_array($allocation)) { throw new \DomainException('冲抵组成格式无效'); }
            $reference = FinanceValue::text($allocation['source'] ?? '', 40); $source = $ledger->source($reference);
            if ($source['subject_id'] !== $customer || $source['category'] !== 'receivable' || isset($seen[$reference])) { throw new \DomainException('冲抵对象必须为本客户不重复的正式应收'); } $seen[$reference] = true;
            $amount = FinanceValue::money($allocation['amount'] ?? null);
            while (bccomp($amount, '0', 2) > 0) {
                while (isset($credits[$index]) && bccomp($credits[$index]['amount'], '0', 2) === 0) { $index++; }
                if (!isset($credits[$index])) { throw new \DomainException('贷项冲抵合计超过销售调减金额'); }
                $credit = &$credits[$index]; $part = bccomp($amount, $credit['amount'], 2) < 0 ? $amount : $credit['amount'];
                $timing = $ledger->allocationTiming($source, $credit['date']);
                $ledger->add($id, 'balance', $customer, '-' . $part, $timing['date'], $timing['month'], 'sales_credit', $reference, $timing['effective_date']);
                $ledger->add($id, 'balance', $customer, '-' . $part, $timing['date'], $timing['month'], 'credit_use', $credit['reference'], $timing['effective_date']);
                $amount = bcsub($amount, $part, 2); $credit['amount'] = bcsub($credit['amount'], $part, 2); unset($credit);
            }
        }
    }
}
