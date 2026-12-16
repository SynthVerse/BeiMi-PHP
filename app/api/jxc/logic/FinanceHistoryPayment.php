<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 已付旧款尚缺欠款凭据时，先保存资金事实，之后只登记关联。 */
final class FinanceHistoryPayment
{
    public const CATEGORY = 'unallocated_supplier_payment';

    public static function capture(array $payload): ?array
    {
        $input = $payload['pending_history_amount'] ?? '0';
        $amount = FinanceValue::money($input === '' ? '0' : $input, true);
        if ($amount === '0.00') {
            return null;
        }
        return ['amount' => $amount, 'category' => self::category($payload['pending_history_category'] ?? '')];
    }

    public static function sources(array $params): array
    {
        FinanceAccess::require('', true);
        return Db::transaction(static function () use ($params): array {
            $tenant = FinanceAccess::tenant();
            $ledger = new FinanceLedger($tenant);
            $ledger->lockBook();
            $subject = self::vendor($tenant, $params);
            $category = self::category($params['category'] ?? '');
            $payments = [];
            foreach ($ledger->sources(self::CATEGORY, $subject) as $payment) {
                if (($payment['snapshot']['history_category'] ?? '') !== $category || bccomp($payment['balance'], '0', 2) <= 0) {
                    continue;
                }
                $payments[] = ['reference' => $payment['reference'], 'amount' => $payment['original_amount'],
                    'remaining_amount' => $payment['balance'], 'business_date' => $payment['business_date'],
                    'remark' => $payment['snapshot']['reason'] ?? ''];
            }
            return ['tenant_id' => $tenant, 'payments' => $payments];
        });
    }

    public static function allocate(array $params): array
    {
        FinanceAccess::require('', true);
        return Db::transaction(static function () use ($params): array {
            $tenant = FinanceAccess::tenant();
            if (FinanceValue::id($params['expected_tenant_id'] ?? null) !== $tenant) {
                throw new \DomainException('门店已切换，请重新打开往来页面');
            }
            $ledger = new FinanceLedger($tenant);
            $ledger->lockBook();
            $vendor = self::vendor($tenant, $params);
            $category = self::category($params['category'] ?? '');
            $amount = FinanceValue::money($params['amount'] ?? null);
            $key = FinanceValue::text($params['idempotency_key'] ?? null, 96);
            $paymentRef = FinanceValue::text($params['payment_reference'] ?? null, 40);
            $sourceRef = FinanceValue::text($params['source_reference'] ?? null, 40);
            $actor = FinanceAccess::actor();
            $fingerprint = hash('sha256', FinanceValue::json([$actor['type'], $actor['id'], $vendor, $category, $paymentRef, $sourceRef, $amount]));
            $previous = Db::name('finance_setup_action')->where(['tenant_id' => $tenant, 'idempotency_key' => $key])->lock(true)->find();
            if ($previous) {
                if (!hash_equals($previous['fingerprint'], $fingerprint) || $previous['action_type'] !== 'history.payment_allocate') {
                    throw new \DomainException('同一关联标识不能提交不同的内容');
                }
                return FinanceValue::decode($previous['result_data']);
            }

            $payment = $ledger->source($paymentRef);
            $source = $ledger->source($sourceRef);
            if (!str_starts_with($paymentRef, 'n:') || !str_starts_with($sourceRef, 'o:')
                || $payment['category'] !== self::CATEGORY || $source['category'] !== $category
                || ($payment['snapshot']['history_category'] ?? '') !== $category
                || $payment['subject_id'] !== $vendor || $source['subject_id'] !== $vendor) {
                throw new \DomainException('请选择同一供应商、同一款项类型的已付款和旧欠款');
            }
            $undisputed = bcsub($source['balance'], FinanceStatements::disputedAmount($sourceRef), 2);
            if (bccomp($amount, $payment['balance'], 2) > 0 || bccomp($amount, $undisputed, 2) > 0) {
                throw new \DomainException('关联金额超过尚未分配的付款或无争议旧欠余额');
            }
            $date = $payment['business_date'];
            $when = $ledger->allocationTiming($source, $date);
            $ledger->add(0, 'balance', $vendor, '-' . $amount, $when['date'], $when['month'], 'history_payment_allocate',
                $sourceRef, $when['effective_date'], ['pending_payment_source' => $paymentRef, 'actor' => $actor]);
            $ledger->add(0, 'balance', $vendor, '-' . $amount, $when['date'], $when['month'], 'history_payment_use',
                $paymentRef, $when['effective_date'], ['historical_debt_source' => $sourceRef, 'actor' => $actor]);
            $result = ['tenant_id' => $tenant, 'pending_amount' => bcsub($payment['balance'], $amount, 2),
                'source_balance' => bcsub($source['balance'], $amount, 2)];
            Db::name('finance_setup_action')->insert(['tenant_id' => $tenant, 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
                'action_type' => 'history.payment_allocate', 'operator_id' => $actor['id'],
                'before_data' => FinanceValue::json(['payment' => $payment, 'source' => $source, 'amount' => $amount, 'actor' => $actor]),
                'result_data' => FinanceValue::json($result), 'create_time' => time()]);
            return $result;
        });
    }

    private static function vendor(int $tenant, array $params): int
    {
        $vendor = FinanceValue::id($params['subject_id'] ?? null);
        if (!Db::name('vendor')->where(['tenant_id' => $tenant, 'id' => $vendor])->count()) {
            throw new \DomainException('请选择本门店的有效付款对象');
        }
        return $vendor;
    }

    private static function category(mixed $category): string
    {
        if (!in_array($category, ['payable', 'expense_payable'], true)) {
            throw new \DomainException('请明确已付款对应的是旧货款或旧费用');
        }
        return $category;
    }
}
