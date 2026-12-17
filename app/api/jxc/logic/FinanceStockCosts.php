<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 库存实物流水与成本去向在同一事务追加；调用方先锁财务准备行再锁库存。 */
final class FinanceStockCosts
{
    public static function flowWithinTransaction(int $id, array $flow, array $context = []): void
    {
        if ($flow['order_type'] === FinanceHistoryStock::FLOW || !FinanceIntegration::active() || bccomp($flow['quantity'], '0', 4) === 0) { return; }
        $reference = 'stock:' . $id; $date = date('Y-m-d', (int)$flow['create_time']);
        if (!empty($context['delivery_event_id'])) {
            $delivery = Db::name('fulfillment_delivery_event')->where('tenant_id', FinanceAccess::tenant())->where('id', $context['delivery_event_id'])->find();
            if (!$delivery) { throw new \DomainException('成本对应的实际交付事件不存在'); }
            $occurred = (int)(($delivery['actual_handoff_time'] ?? 0) ?: ($delivery['delivered_time'] ?: $delivery['create_time']));
            if ($occurred <= 0) { throw new \DomainException('交付或损耗缺少可核对的事实发生时间'); }
            $date = date('Y-m-d', $occurred);
        }
        $event = ['reference' => $reference, 'sku_id' => (int)$flow['sku_id'], 'warehouse_id' => (int)$flow['warehouse_id'],
            'business_date' => $date, 'quantity' => (string)$flow['quantity'], 'snapshot' => ['stock_flow_id' => $id, 'order_type' => $flow['order_type'], 'order_id' => (int)$flow['order_id'],
                'occurred_at' => $occurred ?? (int)$flow['create_time'], 'delivery_event_id' => (int)($context['delivery_event_id'] ?? 0)]];
        if (in_array($flow['order_type'], ['finance_inventory_loss', 'finance_purchase_arrival', 'finance_purchase_return', 'finance_purchase_return_back'], true)) {
            $event['business_date'] = FinanceValue::date($context['business_date'] ?? null);
            $event['document_id'] = FinanceValue::id($context['document_id'] ?? null);
        }
        if ($flow['order_type'] === 'sales' && isset($context['business_date'])) { $event['business_date'] = FinanceValue::date($context['business_date']); }
        if ($flow['order_type'] === 'finance_return_void') {
            $event['business_date'] = FinanceValue::date($context['business_date']); $event['document_id'] = FinanceValue::id($context['document_id']);
            $event += ['type' => 'customer_return_void', 'return_reference' => 'stock:' . FinanceValue::id($context['original_flow_id'])];
        } elseif ($flow['order_type'] === 'finance_customer_return') {
            $event['business_date'] = FinanceValue::date($context['business_date']); $event['document_id'] = FinanceValue::id($context['document_id']);
            $event['to_warehouse_id'] = $event['warehouse_id']; $event['warehouse_id'] = FinanceValue::id($context['original_warehouse_id']);
            $event += ['type' => 'restore', 'bucket' => 'sale', 'target_reference' => NegativeInventoryCosts::lineReference('sales_order', FinanceValue::id($context['original_sales_order_id']), (int)($context['customer_return_source']['cost_line_id'] ?? 0))];
            if (!empty($context['customer_return_source']['cost_parts']) && $context['customer_return_source']['cost_basis'] === 'sale') {
                $event['return_parts'] = $context['customer_return_source']['cost_parts'];
            }
            if (($context['customer_return_source']['cost_basis'] ?? '') === 'pre_cutoff') {
                unset($event['bucket'], $event['target_reference'], $event['to_warehouse_id']);
                $event['warehouse_id'] = (int)$flow['warehouse_id']; $event['type'] = 'receive'; $event['origin'] = $reference; $event['amount'] = null;
                $event['snapshot']['cost_basis_pending'] = 'pre_cutoff_sales_return'; $event['snapshot']['original_flow'] = $flow;
                $event['snapshot']['return_source'] = ['order_sn' => $flow['order_sn'], 'original_sales_order_id' => $context['original_sales_order_id'], 'original_order_sn' => $context['customer_return_source']['order_sn']];
            }
        } elseif ($flow['order_type'] === 'finance_count_reverse') {
            $event['business_date'] = FinanceValue::date($context['business_date']); $event['document_id'] = FinanceValue::id($context['document_id']);
            $event += ['type' => 'count_reverse', 'count_reference' => 'stock:' . FinanceValue::id($context['count_line']['stock_flow_id'])];
            if ($context['cancel_count_reverse'] ?? false) { $event['quantity'] = bcsub('0', $event['quantity'], 4); }
            $event['snapshot']['count_result_document_id'] = $context['count_line']['count_result_document_id'];
        } elseif ($flow['order_type'] === 'finance_inventory_count') {
            $line = $context['count_line']; $document = FinanceValue::id($context['document_id']);
            $event['business_date'] = FinanceValue::date($context['business_date']); $event['document_id'] = $document;
            $target = 'inventory-count:' . $document . ':' . $event['sku_id'];
            $event += ['type' => 'count', 'direction' => (int)$flow['flow_type'] === 1 ? 'in' : 'out',
                'count_cutoff_event_id' => $line['last_cost_event_id'],
                'origin' => 'inventory-count-gain:' . $document . ':' . $event['warehouse_id'] . ':' . $event['sku_id'], 'target_reference' => $target,
                'bucket' => $line['reason_verified'] ? 'loss' : 'pending',
                'amount' => $line['difference_amount'] === null ? null : bcadd(ltrim($line['difference_amount'], '-'), '0.005', 2)];
        } elseif ($flow['order_type'] === 'finance_purchase_return_back') {
            $event['to_warehouse_id'] = $event['warehouse_id']; $event['warehouse_id'] = FinanceValue::id($context['original_warehouse_id'] ?? null);
            $event += ['type' => 'restore', 'bucket' => 'return', 'target_reference' => 'purchase-return:' . FinanceValue::id($context['return_line_id'] ?? null)];
        } elseif ($flow['order_type'] === 'sales_delivery_correction') {
            $event += ['type' => (int)$flow['flow_type'] === 1 ? 'restore' : 'issue', 'bucket' => 'sale', 'target_reference' => NegativeInventoryCosts::lineReference('sales_order', (int)$flow['order_id'], (int)($flow['cost_line_id'] ?? 0))];
        } elseif ($flow['order_type'] === 'sales-return') {
            $return = Db::name('sales_return_order')->where('tenant_id', FinanceAccess::tenant())->where('id', $flow['order_id'])->find();
            $source = $return ? Db::name('sales_order')->where('tenant_id', FinanceAccess::tenant())->where('id', $return['original_sales_order_id'])->find() : null;
            if (!$source) { throw new \DomainException('销售退回缺少本门店原销售来源'); }
            $event['to_warehouse_id'] = $event['warehouse_id']; $event['warehouse_id'] = (int)$source['warehouse_id'];
            $event += ['type' => 'restore', 'bucket' => 'sale', 'target_reference' => NegativeInventoryCosts::lineReference('sales_order', (int)$source['id'], NegativeInventoryCosts::orderLine((int)$source['id'], (int)($flow['cost_line_id'] ?? 0)))];
        } elseif ((int)$flow['flow_type'] === 1) {
            $event += ['type' => 'receive', 'origin' => $context['origin'] ?? $reference, 'amount' => $context['amount'] ?? null];
            $event['snapshot']['cost_basis'] = $context['cost_basis'] ?? '';
            if (isset($context['negative_destination'])) {
                $event['negative_destination'] = $context['negative_destination'];
                $event['snapshot']['actual_business_date'] = $event['business_date'];
                $event['business_date'] = date('Y-m-d', (int)$flow['create_time']);
            }
        } else {
            [$bucket, $destination] = match ($flow['order_type']) {
                'sales', 'sales_delivery' => ['sale', NegativeInventoryCosts::lineReference('sales_order', (int)$flow['order_id'], (int)($flow['cost_line_id'] ?? 0))],
                'delivery_transport_loss' => ['loss', NegativeInventoryCosts::lineReference('delivery_loss', (int)$flow['order_id'], (int)($flow['cost_line_id'] ?? 0))],
                'fulfillment_internal_loss' => ['loss', 'fulfillment_loss:' . $flow['order_id']],
                'fulfillment_pending' => ['pending', 'fulfillment_loss:' . $flow['order_id']],
                'finance_inventory_loss' => ['pending', 'inventory-loss:' . FinanceValue::id($context['document_id'] ?? null)],
                'purchase_return', 'supply_return', 'purchase-return' => ['return', 'purchase_return:' . $flow['order_id']],
                'finance_purchase_return' => ['return', 'purchase-return:' . FinanceValue::id($context['return_line_id'] ?? null)],
                default => throw new \DomainException('财务启用后出库须明确销售、损耗或采购退货来源'),
            };
            $event += ['type' => 'issue', 'bucket' => $bucket, 'target_reference' => $destination];
        }
        (new FinanceCostLedger(FinanceAccess::tenant()))->recordWithinTransaction($event);
    }

    public static function transferWithinTransaction(int $outboundFlow, int $inboundFlow, int $from, int $to, int $sku, string $quantity): void
    {
        FinanceStockTransferPairs::recordWithinTransaction($outboundFlow, $inboundFlow, $from, $to, $sku, $quantity);
        if (!FinanceIntegration::active()) { return; }
        $occurred = (int)Db::name('stock_flow')->where('tenant_id', FinanceAccess::tenant())->where('id', $outboundFlow)->value('create_time');
        if ($occurred <= 0 || $occurred > time()) { throw new \DomainException('调拨实物发生日期尚未核实'); }
        (new FinanceCostLedger(FinanceAccess::tenant()))->recordWithinTransaction(['reference' => 'stock-transfer:' . $outboundFlow, 'type' => 'transfer',
            'sku_id' => $sku, 'warehouse_id' => $from, 'to_warehouse_id' => $to, 'quantity' => $quantity, 'business_date' => date('Y-m-d', $occurred),
            'snapshot' => ['outbound_flow_id' => $outboundFlow, 'inbound_flow_id' => $inboundFlow]]);
    }
}
