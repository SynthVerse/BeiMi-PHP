<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use think\facade\Db;

/** 腐坏退货直接确认门店损失，沿原出货成本来源计价。 */
final class FinanceCustomerReturnLoss
{
    public static function register(array $source, int $document, int $warehouse, string $warehouseName, string $quantity, string $date, string $reason): array
    {
        $costWarehouse = (int)$source['original_warehouse_id']; $reference = 'inventory-loss:' . $document;
        $costEvent = 'customer-return-loss:' . $document;
        $snapshot = ['type' => 'inventory_loss', 'source_type' => 'customer_return', 'return_document_id' => $document,
            'warehouse_id' => $warehouse, 'warehouse_name' => $warehouseName, 'cost_warehouse_id' => $costWarehouse,
            'sku_id' => $source['sku_id'], 'goods_id' => $source['goods_id'],
            'goods_name' => $source['goods_name'], 'sku_name' => $source['sku_name'], 'base_unit_name' => $source['base_unit_name'],
            'quantity' => $quantity, 'actual_date' => $date, 'source_reference' => 'customer-return:' . $document, 'reason' => $reason,
            'responsibility' => '退回腐坏商品由门店承担损失', 'resolution_pending' => false, 'disposition' => 'loss',
            'customer_return_loss_recognized' => true,
            'confirmed_by' => FinanceAccess::actor(), 'confirmed_at' => time()];
        $valuationEvent = $source['cost_basis'] === 'sale'
            ? ['type' => 'reclassify', 'bucket' => 'sale', 'target_reference' => NegativeInventoryCosts::lineReference('sales_order', (int)$source['original_sales_order_id'], (int)($source['cost_line_id'] ?? 0)), 'to_bucket' => 'loss', 'to_reference' => $reference]
            : ['type' => 'excluded_loss', 'origin' => $costEvent, 'amount' => null, 'target_reference' => $reference];
        if ($source['cost_basis'] === 'sale' && !empty($source['cost_parts'])) {
            $valuationEvent['return_parts'] = $source['cost_parts'];
        }
        $cost = new FinanceCostLedger(FinanceAccess::tenant());
        $cost->recordWithinTransaction($valuationEvent + ['reference' => $costEvent, 'warehouse_id' => $costWarehouse,
            'sku_id' => $source['sku_id'], 'quantity' => $quantity, 'document_id' => $document, 'business_date' => $date, 'snapshot' => $snapshot]);
        $valuation = self::valuation($document, (int)$source['sku_id'], $costWarehouse, $source['cost_basis']);
        Db::name('finance_inventory_loss')->insert(['tenant_id' => FinanceAccess::tenant(), 'document_id' => $document,
            'warehouse_id' => $warehouse, 'sku_id' => $source['sku_id'], 'quantity' => $quantity, 'business_date' => $date,
            'source_reference' => $snapshot['source_reference'], 'snapshot' => FinanceValue::json($snapshot + $valuation), 'create_time' => time()]);
        // Preserve the confirmed quantity in the existing loss records without opening a second settlement.
        $resolution = array_replace($snapshot, $valuation, ['type' => 'inventory_loss_resolution', 'incident_document_id' => $document,
            'previous_resolution_id' => 0, 'remaining_quantity' => '0.0000', 'incident_source_reference' => $snapshot['source_reference']]);
        Db::name('finance_inventory_loss_resolution')->insert(['tenant_id' => FinanceAccess::tenant(), 'document_id' => $document,
            'incident_document_id' => $document, 'quantity' => $quantity, 'snapshot' => FinanceValue::json($resolution), 'create_time' => time()]);
        return $valuation + ['loss_incident_document_id' => $document, 'loss_cost_event_reference' => $costEvent];
    }

    public static function valuation(int $document, int $sku, int $costWarehouse, string $basis): array
    {
        $destination = (new FinanceCostLedger(FinanceAccess::tenant()))->destination($costWarehouse, $sku, 'loss', 'inventory-loss:' . $document);
        return ['loss_cost' => $destination['cost'], 'known_loss_cost' => $destination['known_cost'], 'cost_pending' => $destination['pending'],
            'return_loss_cost_route' => $basis === 'pre_cutoff' && $destination['pending']
                ? '/sub-finance/inventory/cost?type=legacy_return_cost&loss_document_id=' . $document : ''];
    }

    public static function reverse(array $fact, int $replacement, int $original): void
    {
        if (empty($fact['loss_incident_document_id'])) { return; }
        if (!empty($fact['loss_cost_event_reference'])) {
            (new FinanceCostLedger(FinanceAccess::tenant()))->recordWithinTransaction(['reference' => 'customer-return-loss-void:' . $replacement,
                'type' => 'customer_return_void', 'warehouse_id' => (int)$fact['original_warehouse_id'], 'sku_id' => (int)$fact['sku_id'],
                'document_id' => $replacement, 'business_date' => $fact['actual_date'], 'return_reference' => $fact['loss_cost_event_reference'],
                'snapshot' => ['corrects_return_document_id' => $original]]);
            return;
        }
        if (Db::name('finance_inventory_loss_resolution')->where('tenant_id', FinanceAccess::tenant())->where('incident_document_id', $original)->count()) {
            throw new \DomainException('退回实物已有损失结案，须先核清已结成本，不能直接撤销验收');
        }
        (new FinanceCostLedger(FinanceAccess::tenant()))->recordWithinTransaction(['reference' => 'customer-return-pending-reversal:' . $replacement, 'type' => 'reclassify',
            'warehouse_id' => (int)$fact['original_warehouse_id'], 'sku_id' => (int)$fact['sku_id'], 'quantity' => $fact['quantity'], 'document_id' => $replacement,
            'business_date' => $fact['actual_date'], 'bucket' => 'pending', 'target_reference' => 'inventory-loss:' . $original,
            'to_bucket' => 'sale', 'to_reference' => 'sales_order:' . $fact['original_sales_order_id'], 'snapshot' => ['corrects_return_document_id' => $original]]);
    }
}
