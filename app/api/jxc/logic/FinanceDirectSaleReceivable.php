<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 直接销售单开单时已收金额保存在原单，赊销部分通过与原单绑定的应收来源办理后续收款。 */
final class FinanceDirectSaleReceivable
{
    public static function sync(int $orderId, ?array $before, ?array $after, array $payment = []): void
    {
        $unchanged = $before && $after;
        foreach (['customer_id','order_sn','datetimesingle','order_arrears_money','order_pay_money'] as $key) {
            if ((string)($before[$key] ?? '') !== (string)($after[$key] ?? '')) { $unchanged = false; }
        }
        if ($unchanged) { return; }
        $tenant = FinanceAccess::tenant();
        $ledger = new FinanceLedger($tenant);
        $amount = $after['order_arrears_money'] ?? '0.00';
        $previous = null;
        if ($before && bccomp((string)$before['order_arrears_money'], '0', 2) > 0) {
            $previous = Db::name('finance_source')->where('tenant_id', $tenant)->where('category', 'receivable')
                ->where('subject_id', (int)$before['settlement_customer_id'])->where('order_bill_origin_id', $orderId)
                ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.direct_sale_id'))=?", [(string)$orderId])->order('id', 'desc')->lock(true)->find();
        }

        $ledger->lockBook();
        $businessDate = date('Y-m-d', (int)($after['datetimesingle'] ?? $before['datetimesingle']));
        $month = $ledger->postingMonth($businessDate);
        $actor = FinanceValue::json(FinanceAccess::actor());
        $order = $after ?? $before;
        $snapshot = ['sales_order_id' => $orderId, 'direct_sale_id' => $orderId, 'source_reference' => $order['order_sn'],
            'order_money' => $order['order_money'], 'order_pay_money' => $order['order_pay_money'], 'reason' => '直接销售单应收'];
        $now = time();
        $document = (int)Db::name('finance_document')->insertGetId(['tenant_id' => $tenant, 'type' => 'direct_sale_receivable', 'status' => 'confirmed', 'version' => 1,
            'payload' => FinanceValue::json($snapshot), 'confirmed_result' => '{}', 'created_by' => $actor, 'last_modified_by' => $actor,
            'confirmed_by' => $actor, 'confirmed_at' => $now, 'create_time' => $now, 'update_time' => $now]);

        $subject = (int)$order['settlement_customer_id'];
        $ledger->add($document, 'revenue', $subject, bcsub((string)($after['order_money'] ?? '0'), (string)($before['order_money'] ?? '0'), 2),
            $businessDate, $month, 'direct_sale', '', null, $snapshot);
        if (!$before && $after && bccomp((string)$after['order_pay_money'], '0', 2) > 0) {
            FinanceAccess::require('finance.receipt.confirm');
            (new FinanceMoney($tenant, $ledger))->record($document, 'receipt', $payment, 'in', $businessDate,
                (string)$after['order_pay_money'], $month);
        }
        if ($previous) {
            $reference = 'n:' . $previous['id'];
            $position = $ledger->source($reference);
            if (bccomp($position['balance'], $previous['amount'], 2) !== 0) {
                throw new \DomainException('本销售单已有收款或抵扣，请先处理原关联款项再修改金额、日期或客户');
            }
            $ledger->add($document, 'balance', (int)$previous['subject_id'], '-' . $previous['amount'], $businessDate, $month,
                'direct_sale_replaced', $reference, $businessDate, $snapshot);
        }

        $newReference = '';
        if ($after && bccomp((string)$amount, '0', 2) > 0) {
            $recipient = Db::name('customer')->where('tenant_id', $tenant)->where('id', (int)$after['customer_id'])->find();
            if (!$recipient) { throw new \DomainException('销售单实际收货客户不存在'); }
            $subject = (int)$after['settlement_customer_id'];
            $party = Db::name('customer')->where('tenant_id', $tenant)->where('id', $subject)->where('parent_id', 0)->find();
            if (!$party) { throw new \DomainException('销售单缺少有效结算客户'); }
            $terms = FinanceSalesRules::terms($subject, $businessDate);
            $snapshot += ['subject_name' => $party['customer_name'], 'delivery_customer_name' => $recipient['customer_name']];
            $newReference = $ledger->createSource($document, 'receivable', $subject, (string)$amount, $businessDate, $terms['default_due_date'], $snapshot);
        }
        Db::name('finance_document')->where('tenant_id', $tenant)->where('id', $document)
            ->update(['confirmed_result' => FinanceValue::json($snapshot + ['source_ref' => $newReference])]);
    }
}
