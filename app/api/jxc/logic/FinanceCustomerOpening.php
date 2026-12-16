<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 主客户的期初货款与启用后的真实货款变动。预收、应退款和待认领资金独立列示。 */
final class FinanceCustomerOpening
{
    public static function position(int $tenant, int $customer, string $receivable, string $unallocated): array
    {
        $book = Db::name('finance_opening_book')->where('tenant_id', $tenant)->field('status,reviews')->find();
        $reviews = FinanceValue::decode($book['reviews'] ?? '{}');
        $automatic = ($reviews['_guide']['mode'] ?? '') === 'automatic';
        $known = isset($reviews['_customer_debts'][$customer]) || (isset($reviews['_receivable_customer_limit'])
            ? $customer <= $reviews['_receivable_customer_limit'] : (!$automatic && ($book['status'] ?? '') === 'active'));
        $sources = Db::name('finance_opening_source')->where(['tenant_id'=>$tenant,'category'=>'receipt','subject_id'=>$customer]);
        $opening = (string)((clone $sources)->sum('amount') ?: '0');
        if ($automatic) {
            $refs = array_map(static fn(mixed $id): string => 'o:' . $id, $sources->column('id'));
            if ($refs !== []) {
                $changes = Db::name('finance_entry')->where(['tenant_id' => $tenant, 'subject_id' => $customer, 'metric' => 'balance',
                    'purpose' => 'history_adjustment'])->whereIn('source_ref', $refs)->sum('amount');
                $opening = bcadd($opening, (string)$changes, 2);
                $known = true;
            }
            return ['old_debt_state' => $known ? 'confirmed' : 'pending', 'opening_amount' => $known ? bcadd($opening, '0', 2) : null,
                'period_net' => bcsub($receivable, $opening, 2), 'unallocated_amount' => $unallocated,
                'total_due' => $receivable, 'recorded_only' => !$known];
        }
        $net = bcsub($receivable, $unallocated, 2);
        return ['old_debt_state'=>$known ? 'confirmed' : 'pending', 'opening_amount'=>$known ? bcadd($opening,'0',2) : null,
            'period_net'=>bcsub($net, $opening, 2), 'unallocated_amount'=>$unallocated, 'total_due'=>$known ? $net : null];
    }

    public static function tradingAfterReview(int $tenant, array $reviews, string $through): bool
    {
        if (!isset($reviews['_receivable_customer_limit'])) { return false; }
        $sources = Db::name('finance_source')->where('tenant_id', $tenant)->where('subject_id', '>', $reviews['_receivable_customer_limit'])
            ->whereIn('category', ['receivable', 'unallocated_repayment', 'advance', 'customer_refund'])
            ->where('business_date', '<=', $through);
        if (!empty($reviews['_customer_debts'])) { $sources->whereNotIn('subject_id', array_keys($reviews['_customer_debts'])); }
        return (bool)$sources->find();
    }

    public static function preview(int $tenant, array $params): array
    {
        $customer = FinanceValue::id($params['subject_id'] ?? null);
        $name = Db::name('customer')->where(['tenant_id'=>$tenant,'id'=>$customer,'parent_id'=>0])->value('customer_name');
        if (!$name) { throw new \DomainException('请选择本门店有效的结算主客户'); }
        $book = Db::name('finance_opening_book')->where('tenant_id',$tenant)->find();
        $date = Db::name('finance_preparation')->where('tenant_id',$tenant)->value('activation_date');
        if (!$date || !FinanceIntegration::bookOperating($book)) { throw new \DomainException('请先保存本店接续日期并开始经营'); }
        $asOf = FinanceValue::date($params['as_of'] ?? date('Y-m-d'));
        $mode = $params['mode'] ?? 'direct';
        if (!in_array($mode, ['direct','total','none'], true)) { throw new \DomainException('请选择有效的旧欠核对方式'); }
        $amount = $mode === 'none' ? '0.00' : FinanceValue::money($params['amount'] ?? null, true);
        $snapshot = FinanceStatementSnapshot::capture($customer, $date, $asOf);
        $receivable = $snapshot['balances']['receivable'];
        $repayment = $snapshot['balances']['unallocated_repayment'];
        $net = bcsub($receivable['change'], $repayment['change'], 2);
        $opening = $mode === 'total' ? bcsub($amount, $net, 2) : $amount;
        $state = self::position($tenant,$customer,$receivable['closing'],$repayment['closing']);
        $reason = '';
        if ($state['old_debt_state'] === 'confirmed') { $reason = '该客户开始使用前欠款已确认'; }
        elseif (Db::name('finance_opening_item')->where(['tenant_id'=>$tenant,'category'=>'receipt','subject_id'=>$customer])->count()) { $reason = '该客户已有期初草稿，请先在接续清单核对原稿'; }
        elseif ($mode === 'total' && ((string)($params['period_complete'] ?? '') !== '1' || $snapshot['pending_deliveries']
            || self::hasPendingMoney($tenant, $customer, $date, $asOf))) { $reason = '请先核对期间交易、待结算交付和款项用途'; }
        elseif (bccomp($opening,'0',2) < 0) { $reason = '推算的旧欠小于零，请核对收款用途、期间交易及双方确认金额'; }
        $movements = array_values(array_filter($snapshot['movements'], static fn($row) => in_array($row['category'],['receivable','unallocated_repayment'],true)));
        $basis = hash('sha256', FinanceValue::json([$tenant,$customer,$date,$asOf,$mode,$amount,$movements,$repayment['closing'],$reason]));
        return ['tenant_id'=>$tenant,'subject_id'=>$customer,'subject_name'=>$name,'activation_date'=>$date,'as_of'=>$asOf,
            'mode'=>$mode,'amount'=>$amount,'period_net'=>$net,'unallocated_amount'=>$repayment['closing'],'opening_amount'=>$opening,
            'total_due'=>bcadd($opening,$net,2),'old_debt_state'=>$state['old_debt_state'],'movements'=>$movements,'basis'=>$basis,
            'can_confirm'=>$reason === '', 'reason'=>$reason, 'expected_version'=>(int)$book['version']];
    }

    private static function hasPendingMoney(int $tenant, int $customer, string $from, string $to): bool
    {
        return (bool)Db::name('finance_document')->where('tenant_id', $tenant)->whereIn('status', ['draft','pending'])
            ->whereIn('type', ['receipt', 'receipt_return', 'customer_return_actual', 'customer_credit_allocate', 'advance_allocate'])
            ->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.subject_id')) AS UNSIGNED)=?", [$customer])
            ->whereRaw("COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.actual_date')),''), ?) BETWEEN ? AND ?", [$from, $from, $to])
            ->find();
    }

    public static function confirm(int $tenant, array $actor, array $params, int $expectedVersion): array
    {
        $preview = self::preview($tenant, $params);
        if (!$preview['can_confirm']) { throw new \DomainException($preview['reason']); }
        if (!hash_equals($preview['basis'], (string)($params['basis'] ?? ''))) { throw new \DomainException('核对期间的往来已变化，请重新查看明细和计算结果'); }
        $book = Db::name('finance_opening_book')->where('tenant_id',$tenant)->lock(true)->find();
        if ((int)$book['version'] !== $expectedVersion) { throw new \DomainException('期初资料已变化，请重新查看计算结果后确认'); }
        if ($book['status'] === 'pending') { throw new \DomainException('整份期初资料正在等待确认，请确认或退回草稿后核对新增客户'); }
        $reviews = FinanceValue::decode($book['reviews']);
        $subject = $preview['subject_id'];
        foreach ($reviews['_editors'] ?? [] as $drafts) {
            if ((int)($drafts['receipt']['form']['subject_id'] ?? 0) === $subject) { throw new \DomainException('该客户还有未完成的期初输入，请先核对原稿'); }
        }
        $remark = FinanceOpeningContract::remark($params['remark'] ?? '');
        if (bccomp($preview['opening_amount'],'0',2) > 0) {
            $row = ['tenant_id'=>$tenant,'subject_id'=>$subject,'category'=>'receipt','amount'=>$preview['opening_amount'],
                'historical_date'=>null,'due_date'=>null,'source_mode'=>'summary','source_reference'=>'店主核对期初货款 #' . $subject,
                'evidence'=>'双方核对至 ' . $preview['as_of'], 'remark'=>$remark];
            $id = (int)Db::name('finance_opening_item')->insertGetId($row);
            $postingMonth = (new FinanceLedger($tenant))->postingMonth($preview['activation_date']);
            $snapshot = $row + ['id'=>$id,'entry_type'=>'receipt','subject_name'=>$preview['subject_name'],'details'=>[], 'posting_month'=>$postingMonth];
            Db::name('finance_opening_source')->insert(['tenant_id'=>$tenant,'opening_item_id'=>$id,'category'=>'receipt','subject_id'=>$subject,
                'amount'=>$row['amount'],'activation_date'=>$preview['activation_date'],'source_snapshot'=>FinanceValue::json($snapshot),'create_time'=>time()]);
        }
        $reviews['_customer_debts'][$subject] = array_intersect_key($preview, array_flip(['basis','as_of','amount','mode','period_net','opening_amount'])) + ['confirmed_by'=>$actor,'confirmed_at'=>time()];
        Db::name('finance_opening_book')->where('tenant_id',$tenant)->update(['reviews'=>FinanceValue::json($reviews),'version'=>(int)$book['version']+1,'update_time'=>time(),'last_modified_by'=>FinanceValue::json($actor)]);
        return [[],array_replace($preview,['old_debt_state'=>'confirmed','can_confirm'=>false,'expected_version'=>(int)$book['version']+1])];
    }
}
