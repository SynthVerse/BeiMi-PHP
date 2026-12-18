<?php
declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\CustomerReportLogic;
use app\api\jxc\logic\FulfillmentChangeLogic;
use app\api\jxc\logic\DeliveryVariantLogic;
use app\api\jxc\logic\FinanceBusinessLogic;
use app\api\jxc\logic\FinanceLedger;
use app\api\jxc\logic\FinanceSalesOutput;
use app\api\jxc\logic\TodoQueryLogic;
use app\api\jxc\logic\WarehouseSkuBalanceService;
use app\api\jxc\logic\WorkforceLogic;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

final class CustomerReportWorkspaceTest extends TestCase
{
    use CustomerReportTestSupport;

    protected function setUp(): void
    {
        $this->prepareCustomerReportRequestContext();
        request()->todoPermissionSnapshot = null;
        $this->ensureCustomerReportTables();
        $this->cleanCustomerReportData();
        foreach (glob(dirname(__DIR__, 2) . '/database/migrations/*finance*.sql') as $file) {
            if (str_ends_with($file, '20261015_000002_finance_draft_continuation.sql') && Db::query("SHOW COLUMNS FROM la_finance_document LIKE 'resume_requested'")) continue;
            $this->runStatements($this->prepareMigration((string)file_get_contents($file)));
        }
        $this->cleanFinance();
        Db::name('tenant_admin')->insert(['id' => self::ADMIN_ID, 'tenant_id' => self::TENANT_ID, 'root' => 1,
            'name' => '报货工作区测试管理员', 'account' => 'report-workspace-test', 'password' => 'not-loginable', 'create_time' => time()]);
        Db::name('finance_preparation')->insert(['tenant_id' => self::TENANT_ID, 'activation_date' => date('Y-m-01')]);
        Db::name('finance_opening_book')->insert(['tenant_id' => self::TENANT_ID, 'status' => 'active', 'reviews' => '{}', 'confirmed_snapshot' => '{}', 'created_by' => '{}', 'last_modified_by' => '{}', 'create_time' => time(), 'update_time' => time()]);
    }

    protected function tearDown(): void
    {
        request()->todoPermissionSnapshot = null;
        $this->prepareCustomerReportRequestContext();
        Db::name('tenant_admin')->where('tenant_id', self::TENANT_ID)->where('account', 'report-workspace-test')->delete();
        $this->cleanFinance();
        $this->cleanCustomerReportData();
    }

    private function cleanFinance(): void
    {
        foreach (['finance_customer_terms', 'finance_correction', 'finance_sales_pricing_fact', 'finance_sales_group_coverage', 'finance_sales_coverage', 'finance_purchase_arrival_line', 'finance_entry', 'finance_source', 'finance_document', 'finance_command', 'finance_opening_source', 'finance_opening_book', 'finance_preparation'] as $table) {
            Db::name($table)->where('tenant_id', self::TENANT_ID)->delete();
        }
        foreach (['customer_report_sales_note', 'customer_report_workspace_save'] as $table) {
            if (Db::query('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', ['la_' . $table])) Db::name($table)->where('tenant_id', self::TENANT_ID)->delete();
        }
    }

    private function fixture(string $unitName = '斤', bool $withSecondLine = false, string $startingStock = '100'): array
    {
        $unit = $this->createCustomerReportUnit($unitName);
        $warehouse = $this->createCustomerReportWarehouse('统一保存仓');
        $customer = $this->createCustomer('统一保存客户');
        $items = [$this->stockItem($warehouse, $unit, $unitName, '统一保存商品', 'WORKSPACE', '10', $startingStock)];
        if ($withSecondLine) {
            $secondWarehouse = $this->createCustomerReportWarehouse('取消行独立仓');
            $items[] = $this->stockItem($secondWarehouse, $unit, $unitName, '临时取消商品', 'WORKSPACE-UNDELIVERED', '3');
        }
        $sku = $items[0]['sku_id'];
        $report = CustomerReportLogic::submit(['quantity_contract_version' => 2, 'main_customer_id' => $customer, 'delivery_date' => date('Y-m-d'), 'delivery_arrangement' => ['delivery_method' => 'self_delivery'], 'idempotency_key' => 'workspace-report', 'remark' => '到门口打电话',
            'items' => $items]);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        return compact('report', 'unit', 'warehouse', 'sku', 'customer');
    }

    private function stockItem(int $warehouse, int $unit, string $unitName, string $name, string $code, string $quantity, string $startingStock = '100'): array
    {
        $goods = $this->createCustomerReportGoods($name, $code, $unitName);
        $sku = $this->customerReportSkuId($goods);
        Db::name('goods')->where('id', $goods)->update(['unit_id' => $unit]);
        Db::name('goods_sku')->where('id', $sku)->update(['base_unit_id' => $unit, 'base_unit_name' => $unitName]);
        Db::name('goods_units_binding')->insert(['tenant_id' => self::TENANT_ID, 'goods_id' => $goods, 'unit_id' => $unit, 'unit_name' => $unitName, 'is_base_unit' => 1, 'status' => 1]);
        if (bccomp($startingStock, '0', 4) > 0) { WarehouseSkuBalanceService::inbound($warehouse, $sku, $startingStock); }
        return ['goods_id' => $goods, 'sku_id' => $sku, 'warehouse_id' => $warehouse, 'unit_id' => $unit, 'unit_name' => $unitName,
            'order_qty' => $quantity, 'price_status' => 'unpriced', 'remark' => '七条杀好，三条打活包'];
    }

    private function payload(array $fixture, string $key = 'workspace-save'): array
    {
        $report = $fixture['report'];
        return ['id' => $report['id'], 'version' => $report['version'], 'workspace_version' => $report['workspace']['version'] ?? 0, 'idempotency_key' => $key,
            'quantities' => ['groups' => [['id' => $report['items'][0]['processing_groups'][0]['id'], 'net_weight_input' => ['value' => '10', 'unit' => '斤'], 'quantity_facts' => []]]],
            'sales' => ['document_version' => $report['sales_document']['version'] ?? 0, 'lines' => [['report_item_id' => $report['items'][0]['id'], 'quantity_mode' => 'actual', 'reference_price_unit_id' => $fixture['unit'], 'reference_price' => '20', 'price_unit_id' => $fixture['unit'], 'settlement_quantity' => '10', 'price' => '20']], 'rounding_amount' => '0']];
    }

    public function test_workspace_delivery_posts_above_threshold_and_missing_purchase_resolves_the_difference(): void
    {
        $f = $this->fixture();
        $params = $this->payload($f);
        $params['intent'] = 'save_and_deliver';
        $params['quantities']['groups'][0]['net_weight_input']['value'] = '108.3';
        $params['sales']['lines'][0] = ['report_item_id' => $f['report']['items'][0]['id'], 'price_unit_id' => $f['unit'], 'price' => '15'];
        Db::name('negative_inventory_setting')->where('tenant_id', self::TENANT_ID)->delete();
        Db::name('negative_inventory_setting')->insert(['tenant_id' => self::TENANT_ID, 'quantity_threshold' => '1', 'amount_threshold' => '1']);
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertNotFalse(CustomerReportLogic::saveWorkspace($params), CustomerReportLogic::getError());
        self::assertSame('-8.3000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        $source = Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->where('report_id', $f['report']['id'])->find();
        self::assertSame('8.3000', $source['remaining_qty']);
        $vendor = (int)Db::name('vendor')->insertGetId(['tenant_id' => self::TENANT_ID, 'supplier_name' => '漏记到货供方']);
        $record = ['id' => $source['id'], 'version' => $source['version'], 'idempotency_key' => 'real-missing-inbound',
            'action' => 'record_missing_inbound', 'quantity' => '8.3', 'amount' => '50.00', 'profit_treatment' => 'defer',
            'vendor_id' => $vendor, 'business_date' => date('Y-m-d'), 'reason' => '核对送货单后补记，利润待核'];
        $pending = \app\api\jxc\logic\NegativeInventoryLogic::resolve($record);
        self::assertNotFalse($pending, \app\api\jxc\logic\NegativeInventoryLogic::getError());
        self::assertSame('cost_pending', $pending['resolution_status']);
        self::assertNotFalse(\app\api\jxc\logic\NegativeInventoryLogic::resolve($record));
        self::assertSame('0.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        $arrivals = Db::name('finance_purchase_arrival_line')->where('tenant_id', self::TENANT_ID)->where('vendor_id', $vendor)->select()->toArray();
        self::assertCount(1, $arrivals);
        self::assertSame('50.00', $arrivals[0]['estimated_amount']);
        self::assertSame(date('Y-m-d'), $arrivals[0]['business_date']);
        self::assertSame(0, Db::name('finance_money_transaction')->where('tenant_id', self::TENANT_ID)->where('document_id', $arrivals[0]['document_id'])->count());
    }

    public static function settlementCorrections(): array
    {
        return [
            '客户次日复称' => ['19.5', '7.50', '292.50', '客户次日复称'],
            '协商少收两斤' => ['18', '30.00', '270.00', '运输问题协商后按18斤结算'],
        ];
    }

    /** @dataProvider settlementCorrections */
    public function test_save_and_deliver_posts_once_and_replays_without_duplicate_stock(
        string $quantity, string $credit, string $amount, string $reason
    ): void
    {
        $f = $this->fixture();
        self::assertSame('到门口打电话', $f['report']['remark']);
        self::assertSame('七条杀好，三条打活包', $f['report']['items'][0]['line_remark']);
        self::assertSame(0, Db::name('fulfillment_task')->where('tenant_id', self::TENANT_ID)->count());
        $params = $this->payload($f);
        $params['intent'] = 'save_and_deliver';
        $params['quantities']['groups'][0]['net_weight_input']['value'] = '20';
        $params['sales']['lines'][0] = ['report_item_id' => $f['report']['items'][0]['id'],
            'price_unit_id' => $f['unit'], 'price' => '15'];
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertSame('80.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        self::assertSame('posted', $saved['sales_document']['accounting_status']);
        self::assertSame('300.00', $saved['sales_document']['amount']);
        self::assertSame('20.0000', $saved['sales_document']['lines'][0]['settlement_quantity']);
        self::assertNotFalse(CustomerReportLogic::saveWorkspace($params), CustomerReportLogic::getError());
        self::assertSame('80.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));

        $ledger = new FinanceLedger(self::TENANT_ID);
        self::assertSame('300.00', $ledger->categoryBalance('receivable', $f['customer']));
        $original = FinanceBusinessLogic::detail(['id' => $saved['sales_document']['finance_document_id']]);
        self::assertNotFalse($original, FinanceBusinessLogic::getError());
        $replacement = $original['payload'];
        $replacement['lines'][0]['settlement_quantity'] = $quantity;
        $replacement['lines'][0]['difference_reason'] = $reason;
        $replacement['credit_reviewed'] = 1;
        $replacement['credit_allocations'] = [
            ['source' => $original['confirmed_result']['lines'][0]['receivable_sources'][0], 'amount' => $credit],
        ];
        $corrected = FinanceBusinessLogic::action('correct', ['id' => $original['id'], 'expected_tenant_id' => self::TENANT_ID,
            'expected_version' => $original['version'], 'idempotency_key' => 'customer-reweighed',
            'correction_reason' => $reason, 'payload' => $replacement]);
        self::assertNotFalse($corrected, FinanceBusinessLogic::getError());
        self::assertSame($amount, $corrected['confirmed_result']['amount']);
        self::assertSame($amount, $ledger->categoryBalance('receivable', $f['customer']));
        self::assertSame('80.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        $report = CustomerReportLogic::detail(['id' => $f['report']['id']]);
        self::assertSame(['20.0000'], array_column($report['items'][0]['source_allocations'], 'quantity'));
        self::assertSame(0, Db::name('fulfillment_delivery_loss')->where('tenant_id', self::TENANT_ID)
            ->where('report_item_id', $f['report']['items'][0]['id'])->count());
        self::assertSame(0, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)
            ->where('order_type', 'delivery_transport_loss')->count());
    }

    public function test_single_received_lot_is_selected_automatically_from_physical_weight(): void
    {
        $f = $this->fixture('斤', false, '0');
        $vendor = (int)Db::name('vendor')->insertGetId(['tenant_id' => self::TENANT_ID, 'supplier_name' => '单一货源测试']);
        try {
            $purchase = FinanceBusinessLogic::action('record', ['type' => 'purchase_arrival', 'expected_tenant_id' => self::TENANT_ID,
                'expected_version' => 0, 'idempotency_key' => 'source-arrival-only',
                'payload' => ['subject_id' => $vendor, 'warehouse_id' => $f['warehouse'], 'actual_date' => date('Y-m-d'),
                    'source_reference' => '单一供应商实到', 'reason' => '实际已到货',
                    'lines' => [['sku_id' => $f['sku'], 'actual_quantity' => '15', 'agreed_price' => '2']]]]);
            self::assertNotFalse($purchase, FinanceBusinessLogic::getError());
            $params = $this->payload($f, 'source-auto');
            $params['intent'] = 'save_and_deliver';
            $params['sales']['lines'][0]['quantity_mode'] = 'manual';
            $params['sales']['lines'][0]['settlement_quantity'] = '9';
            $saved = CustomerReportLogic::saveWorkspace($params);
            self::assertNotFalse($saved, CustomerReportLogic::getError());
            $used = $saved['items'][0]['source_allocations'];
            self::assertCount(1, $used);
            self::assertSame('10.0000', $used[0]['quantity']);
            self::assertSame((int)$purchase['id'], $used[0]['arrival_id']);
            self::assertSame('5.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        } finally {
            Db::name('vendor')->where('tenant_id', self::TENANT_ID)->where('id', $vendor)->delete();
        }
    }

    public function test_actual_receipt_and_stock_can_be_mixed_and_traced_on_both_documents_after_retry(): void
    {
        $f = $this->fixture();
        $vendor = (int)Db::name('vendor')->insertGetId(['tenant_id' => self::TENANT_ID, 'supplier_name' => '货源去向测试']);
        try {
            $purchase = FinanceBusinessLogic::action('record', ['type' => 'purchase_arrival', 'expected_tenant_id' => self::TENANT_ID,
                'expected_version' => 0, 'idempotency_key' => 'source-arrival-mixed',
                'payload' => ['subject_id' => $vendor, 'warehouse_id' => $f['warehouse'], 'actual_date' => date('Y-m-d'),
                    'source_reference' => '采购鲈鱼', 'reason' => '实际已到货',
                    'lines' => [['sku_id' => $f['sku'], 'actual_quantity' => '6', 'agreed_price' => '2']]]]);
            self::assertNotFalse($purchase, FinanceBusinessLogic::getError());
            $report = CustomerReportLogic::detail(['id' => $f['report']['id']]);
            $item = $report['items'][0];
            $options = $item['source_options'];
            self::assertCount(2, $options);
            self::assertSame((int)$purchase['id'], $options[0]['arrival_id']);
            self::assertSame('6.0000', $options[0]['available_quantity']);
            self::assertSame('stock', $options[1]['source_key']);

            $params = $this->payload($f, 'source-mix-delivery');
            $params['intent'] = 'save_and_deliver';
            self::assertFalse(CustomerReportLogic::saveWorkspace($params));
            self::assertStringContainsString('多个货源', CustomerReportLogic::getError());
            $params['delivery']['source_allocations'] = [['report_item_id' => $item['id'], 'sources' => [
                ['source_key' => $options[0]['source_key'], 'quantity' => '7'], ['source_key' => 'stock', 'quantity' => '3']]]];
            self::assertFalse(CustomerReportLogic::saveWorkspace($params));
            self::assertSame('106.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
            self::assertSame(0, Db::name('report_delivery_source')->where('tenant_id', self::TENANT_ID)->count());
            $params['delivery']['source_allocations'][0]['sources'] = [
                ['source_key' => $options[0]['source_key'], 'quantity' => '6'], ['source_key' => 'stock', 'quantity' => '4']];
            $saved = CustomerReportLogic::saveWorkspace($params);
            self::assertNotFalse($saved, CustomerReportLogic::getError());
            self::assertSame('96.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
            self::assertSame(['6.0000', '4.0000'], array_column($saved['items'][0]['source_allocations'], 'quantity'));
            self::assertNotFalse(CustomerReportLogic::saveWorkspace($params), CustomerReportLogic::getError());
            $purchase = FinanceBusinessLogic::detail(['id' => $purchase['id']]);
            $receiptLine = $purchase['confirmed_result']['lines'][0];
            self::assertSame('0.0000', $receiptLine['source_remaining_quantity']);
            self::assertCount(1, $receiptLine['report_deliveries']);
            self::assertSame((int)$item['id'], $receiptLine['report_deliveries'][0]['report_item_id']);
            self::assertSame('6.0000', $receiptLine['report_deliveries'][0]['quantity']);
        } finally {
            Db::name('vendor')->where('tenant_id', self::TENANT_ID)->where('id', $vendor)->delete();
        }
    }

    public function test_pending_stock_report_printable_without_reservation_and_reconciled_once_in_report_order(): void
    {
        $book = Db::name('finance_opening_book')->where('tenant_id', self::TENANT_ID);
        $book->update(['status' => 'draft', 'reviews' => json_encode(['_guide' => ['operating_started_at' => time()]])]);
        $fixture = $this->fixture();
        $first = $fixture['report'];
        $item = $first['items'][0];
        self::assertSame('submitted_pending_stock', $first['status']);
        self::assertSame('pending_stock', $item['reservation_status']);
        self::assertNull($item['shortage_base_qty']);
        $second = CustomerReportLogic::submit(['main_customer_id' => $fixture['customer'],
            'delivery_date' => date('Y-m-d'), 'delivery_arrangement' => ['delivery_method' => 'self_delivery'],
            'idempotency_key' => 'next-report-awaiting-stock', 'items' => [[
                'goods_id' => $item['goods_id'], 'sku_id' => $fixture['sku'], 'warehouse_id' => $fixture['warehouse'],
                'unit_id' => $fixture['unit'], 'order_qty' => '100', 'price_status' => 'unpriced',
            ]]]);
        self::assertNotFalse($second, CustomerReportLogic::getError());
        self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($fixture['warehouse'], $fixture['sku']));
        $book->update(['status' => 'active']);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            Db::transaction(static fn() => CustomerReportLogic::reconcilePendingStock($fixture['warehouse'], $fixture['sku']));
        }
        $first = CustomerReportLogic::detail(['id' => $first['id']]);
        $second = CustomerReportLogic::detail(['id' => $second['id']]);
        self::assertEquals(10, $first['items'][0]['reserved_base_qty']);
        self::assertEquals(90, $second['items'][0]['reserved_base_qty']);
        self::assertEquals(10, $second['items'][0]['shortage_base_qty']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::reserved($fixture['warehouse'], $fixture['sku']));
    }

    /** @dataProvider undeliveredMeasurementStates */
    public function test_save_and_deliver_skips_explicitly_undelivered_line(bool $previouslyWeighed): void
    {
        $fixture = $this->fixture('斤', true);
        [$deliveredItem, $cancelledItem] = $fixture['report']['items'];
        $measure = $this->payload($fixture, 'workspace-weigh-before-undelivered');
        unset($measure['sales']);
        $cancelledGroup = $cancelledItem['processing_groups'][0]['id'];
        $measure['quantities']['groups'][] = [
            'id' => $cancelledGroup,
            'net_weight_input' => ['value' => $previouslyWeighed ? '3' : '', 'unit' => '斤'],
            'quantity_facts' => [],
        ];
        $measured = CustomerReportLogic::saveWorkspace($measure);
        self::assertNotFalse($measured, CustomerReportLogic::getError());
        self::assertSame($previouslyWeighed ? 'complete' : 'incomplete', $measured['workspace']['state']);
        if (!$previouslyWeighed) {
            self::assertStringStartsWith('quantities.groups.1.', $measured['workspace']['missing_fields'][0]['path']);
        }

        $cancelled = FulfillmentChangeLogic::markUndelivered([
            'report_item_id' => $cancelledItem['id'],
            'reason_code' => 'customer_cancel',
            'reason' => '客户临时取消该商品',
            'idempotency_key' => 'workspace-mark-undelivered',
        ]);
        self::assertNotFalse($cancelled, FulfillmentChangeLogic::getError());
        self::assertSame('undelivered', $cancelled['item']['fulfillment_status']);
        $cancelledSku = (int)$cancelledItem['sku_id'];
        $cancelledWarehouse = (int)$cancelledItem['warehouse_id'];
        self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($cancelledWarehouse, $cancelledSku));

        $reportId = (int)$fixture['report']['id'];
        $fixture['report'] = CustomerReportLogic::detail(['id' => $reportId]);
        self::assertNotFalse($fixture['report'], CustomerReportLogic::getError());
        self::assertTrue($fixture['report']['actions']['confirm_delivery']['allowed']);
        $measureReplay = CustomerReportLogic::saveWorkspace($measure);
        self::assertNotFalse($measureReplay, CustomerReportLogic::getError());
        self::assertTrue($measureReplay['save_result']['replayed']);

        $newWeight = ['id' => $cancelledGroup, 'net_weight_input' => ['value' => '4', 'unit' => '斤'], 'quantity_facts' => []];
        $weight = [
            'id' => $reportId,
            'version' => $fixture['report']['version'],
            'idempotency_key' => 'workspace-cancelled-weight-direct',
            'groups' => [$newWeight],
        ];
        self::assertFalse(CustomerReportLogic::saveProcessingWeights($weight));
        self::assertSame('该商品已明确未交货，不能修改实际数量', CustomerReportLogic::getError());
        $weightEdit = [
            'id' => $reportId,
            'version' => $fixture['report']['version'],
            'workspace_version' => $fixture['report']['workspace']['version'],
            'idempotency_key' => 'workspace-cancelled-weight',
            'quantities' => ['groups' => [$newWeight]],
        ];
        self::assertFalse(CustomerReportLogic::saveWorkspace($weightEdit));
        self::assertSame('该商品已明确未交货，不能修改实际数量', CustomerReportLogic::getError());
        $fresh = CustomerReportLogic::detail(['id' => $reportId]);
        self::assertNotFalse($fresh, CustomerReportLogic::getError());
        self::assertSame('undelivered', $fresh['items'][1]['fulfillment_status']);
        self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($cancelledWarehouse, $cancelledSku));

        $delivery = $this->payload($fixture, 'workspace-deliver-with-undelivered');
        unset($delivery['quantities']);
        $delivery['intent'] = 'save_and_deliver';
        $saved = CustomerReportLogic::saveWorkspace($delivery);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        $replayed = CustomerReportLogic::saveWorkspace($delivery);
        self::assertNotFalse($replayed, CustomerReportLogic::getError());
        self::assertTrue($replayed['save_result']['replayed']);

        $deliveryRows = Db::name('fulfillment_delivery_item')->where('tenant_id', self::TENANT_ID)->where('report_id', $reportId)->select()->toArray();
        self::assertCount(1, $deliveryRows);
        self::assertSame((int)$deliveredItem['id'], (int)$deliveryRows[0]['report_item_id']);
        self::assertSame('10.0000', $deliveryRows[0]['inventory_base_quantity']);
        self::assertSame('90.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($cancelledWarehouse, $cancelledSku));
        $warehouses = Db::name('sales_order')->where('tenant_id', self::TENANT_ID)
            ->where('source_type', 'customer_report')->where('source_id', $reportId)->column('warehouse_id');
        self::assertSame([$fixture['warehouse']], array_map('intval', $warehouses));
        self::assertSame(['partial_completed'], Db::name('fulfillment_delivery_event')->where('tenant_id', self::TENANT_ID)
            ->where('report_id', $reportId)->column('delivery_outcome'));
        self::assertSame('posted', $saved['sales_document']['accounting_status']);
        self::assertSame('200.00', $saved['sales_document']['amount']);
        self::assertSame([(int)$deliveredItem['id']], array_column($saved['sales_document']['lines'], 'report_item_id'));
        self::assertSame($saved['sales_document']['finance_document_id'], $replayed['sales_document']['finance_document_id']);
    }

    public static function undeliveredMeasurementStates(): array
    {
        return ['cancelled unweighed' => [false], 'cancelled after weighing' => [true]];
    }

    public function test_inline_manual_pricing_round_trips_reference_and_effective_values_without_changing_stock_facts(): void
    {
        $f = $this->fixture();
        $params = $this->payload($f, 'inline-manual-draft');
        $params['quantities']['groups'][0]['net_weight_input']['value'] = '10.6';
        $params['sales']['lines'][0]['quantity_mode'] = 'manual';
        $params['sales']['lines'][0]['price'] = '22';
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertSame('manual', $saved['workspace']['input']['sales']['lines'][0]['quantity_mode']);
        self::assertSame('20', $saved['workspace']['input']['sales']['lines'][0]['reference_price']);
        $f['report'] = $saved;
        $params = $this->payload($f, 'inline-manual-deliver');
        $params['intent'] = 'save_and_deliver';
        $params['quantities']['groups'][0]['net_weight_input']['value'] = '10.8';
        $params['sales'] = $saved['workspace']['input']['sales'];
        $delivered = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($delivered, CustomerReportLogic::getError());
        $line = $delivered['sales_document']['lines'][0];
        self::assertSame('manual', $line['quantity_mode']);
        self::assertSame($f['unit'], $line['reference_price_unit_id']);
        self::assertSame('22.00', $line['reference_price']);
        self::assertSame('10.0000', $line['settlement_quantity']);
        self::assertSame('22.00', $line['price']);
        self::assertSame('220.00', $line['amount']);
        self::assertSame('89.2000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        $fresh = CustomerReportLogic::detail(['id' => $saved['id']]);
        self::assertSame($line, $fresh['sales_document']['lines'][0]);
    }

    public function test_delivery_accepts_an_explicit_settlement_weight_and_one_price(): void
    {
        $fixture = $this->fixture('斤', true);
        $second = $fixture['report']['items'][1];
        $params = $this->payload($fixture);
        $params['intent'] = 'save_and_deliver';
        $params['quantities']['groups'][0]['net_weight_input']['value'] = '20';
        $params['quantities']['groups'][] = ['id' => $second['processing_groups'][0]['id'],
            'net_weight_input' => ['value' => '3', 'unit' => '斤'], 'quantity_facts' => []];
        $params['sales']['lines'][0]['settlement_quantity'] = '19.5';
        $params['sales']['lines'][0]['price'] = '15';
        $params['sales']['lines'][] = ['report_item_id' => $second['id'], 'price_unit_id' => $fixture['unit'], 'price' => '7'];
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertSame('posted', $saved['sales_document']['accounting_status'], $saved['sales_document']['blocked_reason']);
        [$adjusted, $default] = $saved['sales_document']['lines'];
        self::assertSame('19.5000', $adjusted['settlement_quantity']);
        self::assertSame('20.0000', $adjusted['packed_quantity']);
        self::assertSame('-0.5000', $adjusted['quantity_difference']);
        self::assertSame('-7.50', $adjusted['quantity_difference_amount']);
        self::assertSame('292.50', $adjusted['amount']);
        self::assertSame('3.0000', $default['settlement_quantity']);
        self::assertSame('21.00', $default['amount']);
        self::assertSame('313.50', $saved['sales_document']['amount']);
        self::assertSame('80.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
        self::assertSame('97.0000', WarehouseSkuBalanceService::onHand((int)$second['warehouse_id'], (int)$second['sku_id']));
    }

    public function test_report_details_reject_the_removed_draft_intent(): void
    {
        $fixture = $this->fixture();
        $params = $this->payload($fixture);
        $params['intent'] = 'save_draft';
        self::assertFalse(CustomerReportLogic::saveWorkspace($params));
        self::assertSame('保存意图无效', CustomerReportLogic::getError());
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
    }

    public function test_manual_mode_even_with_equal_quantity_requires_weight_adjustment_permission(): void
    {
        $f = $this->fixture();
        request()->adminInfo = array_merge(request()->adminInfo, ['root' => 0]);
        request()->userId = 0;
        request()->todoPermissionSnapshot = ['tenant_id' => self::TENANT_ID, 'operator_id' => self::ADMIN_ID, 'identity' => 'tenant_admin',
            'owner' => false, 'permissions' => ['settlement.bill', 'settlement.weight', 'settlement.view']];
        $params = $this->payload($f, 'inline-manual-owner-only');
        $params['sales']['lines'][0]['quantity_mode'] = 'manual';
        self::assertFalse(CustomerReportLogic::saveWorkspace($params));
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
    }

    public function test_manual_reference_count_unit_requires_real_count_before_delivery(): void
    {
        $f = $this->fixture();
        $count = $this->createCustomerReportUnit('条');
        Db::name('goods_units_binding')->insert(['tenant_id' => self::TENANT_ID, 'goods_id' => $f['report']['items'][0]['goods_id'],
            'unit_id' => $count, 'unit_name' => '条', 'is_base_unit' => 0, 'status' => 1]);
        $params = $this->payload($f, 'inline-missing-reference-count');
        $params['sales']['lines'][0]['quantity_mode'] = 'manual';
        $params['sales']['lines'][0]['reference_price_unit_id'] = $count;
        $missing = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($missing, CustomerReportLogic::getError());
        self::assertSame('incomplete', $missing['workspace']['state']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        $params['idempotency_key'] = 'inline-reference-count-filled';
        $params['workspace_version'] = $missing['workspace']['version'];
        $params['version'] = $missing['version'];
        $params['quantities']['groups'][0]['quantity_facts'] = [['unit_id' => $count, 'quantity' => '3']];
        $params['intent'] = 'save_and_deliver';
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertSame('manual', $saved['sales_document']['lines'][0]['quantity_mode']);
        self::assertSame($f['unit'], $saved['sales_document']['lines'][0]['reference_price_unit_id']);
        self::assertSame('200.00', $saved['sales_document']['amount']);
    }

    public function test_manual_reference_price_can_be_unknown_but_invalid_reference_input_is_rejected(): void
    {
        $f = $this->fixture();
        $params = $this->payload($f, 'inline-unknown-reference-price');
        $params['sales']['lines'][0]['quantity_mode'] = 'manual';
        $params['sales']['lines'][0]['reference_price'] = '';
        $params['sales']['lines'][0]['price'] = '22';
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertSame('complete', $saved['workspace']['state']);
        self::assertSame('', $saved['workspace']['input']['sales']['lines'][0]['reference_price']);
        $params['idempotency_key'] = 'inline-invalid-reference-price';
        $params['workspace_version'] = $saved['workspace']['version'];
        $params['version'] = $saved['version'];
        $params['sales']['lines'][0]['reference_price'] = '-1';
        self::assertFalse(CustomerReportLogic::saveWorkspace($params));
        self::assertSame('sales.lines.0.reference_price', CustomerReportLogic::getReturnData()['field_errors'][0]['field']);
    }

    public function test_delivery_requires_price_before_saving_weight_or_shipping(): void
    {
        $f = $this->fixture(); $params = $this->payload($f);
        $params['intent'] = 'save_and_deliver';
        $params['sales']['lines'][0]['price'] = '';
        self::assertFalse(CustomerReportLogic::saveWorkspace($params));
        self::assertSame('sales.lines.0.price', CustomerReportLogic::getReturnData()['field_errors'][0]['field']);
        $current = CustomerReportLogic::detail(['id' => $f['report']['id']]);
        self::assertNull($current['sales_document']);
        self::assertSame($f['report']['version'], $current['version']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        $params['sales']['lines'][0]['price'] = '20';
        $priced = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($priced, CustomerReportLogic::getError());
        self::assertSame('posted', $priced['sales_document']['accounting_status']);
        self::assertSame('90.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
    }

    public function test_pack_and_settle_per_piece_while_inventory_uses_measured_weight(): void
    {
        $fixture = $this->weightDemandFixture();
        $params = $this->payload($fixture);
        $params['intent'] = 'save_and_deliver';
        $unit = $fixture['report']['items'][0]['unit_id'];
        $params['sales']['lines'][0]['price_unit_id'] = $unit;
        $params['sales']['lines'][0]['settlement_quantity'] = '';
        $params['sales']['lines'][0]['price'] = '15';
        self::assertFalse(CustomerReportLogic::saveWorkspace($params));
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));

        $params['quantities']['groups'][0]['quantity_facts'] = [['unit_id' => $unit, 'quantity' => '8']];
        $delivered = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($delivered, CustomerReportLogic::getError());
        $line = $delivered['sales_document']['lines'][0];
        self::assertSame('posted', $delivered['sales_document']['accounting_status']);
        self::assertSame($unit, (int)$line['price_unit_id']);
        self::assertSame($unit, (int)$line['reference_price_unit_id']);
        self::assertSame('8.0000', $line['settlement_quantity']);
        self::assertSame('120.00', $delivered['sales_document']['amount']);
        self::assertSame('90.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
    }

    public function test_plain_save_restores_pricing_without_issuing_before_delivery(): void
    {
        $f = $this->fixture(); $saved = CustomerReportLogic::saveWorkspace($this->payload($f));
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertNull($saved['sales_document']);
        self::assertSame('20', $saved['workspace']['input']['sales']['lines'][0]['price']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
    }

    public function test_ticket_goods_name_survives_incomplete_save_and_posts_into_the_customer_sales_output(): void
    {
        $fixture = $this->fixture();
        $original = $fixture['report']['items'][0];
        $params = $this->payload($fixture);
        $params['sales']['lines'][0]['price'] = '';
        $params['sales']['lines'][0]['reference_price'] = '';
        $params['sales']['lines'][0]['ticket_goods_name'] = '　鲜活鳜鱼 ';
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertSame('incomplete', $saved['workspace']['state']);

        $fresh = CustomerReportLogic::detail(['id' => $saved['id']]);
        self::assertSame('鲜活鳜鱼', $fresh['workspace']['ticket_goods_names'][$original['id']] ?? null);
        self::assertSame($original['goods_name'], $fresh['items'][0]['goods_name']);
        self::assertSame($original['goods_id'], $fresh['items'][0]['goods_id']);
        self::assertSame($original['sku_id'], $fresh['items'][0]['sku_id']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));

        $fixture['report'] = $fresh;
        $delivery = $this->payload($fixture, 'workspace-deliver-ticket-name');
        unset($delivery['quantities']);
        $delivery['intent'] = 'save_and_deliver';
        $invalid = $delivery;
        $invalid['sales']['lines'][0]['ticket_goods_name'] = "鳜鱼\x1b@";
        self::assertFalse(CustomerReportLogic::saveWorkspace($invalid));
        self::assertStringContainsString('控制字符', CustomerReportLogic::getError());
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
        $issued = CustomerReportLogic::saveWorkspace($delivery);
        self::assertNotFalse($issued, CustomerReportLogic::getError());
        $document = $issued['sales_document'];
        self::assertSame('posted', $document['accounting_status'], $document['blocked_reason']);
        self::assertSame('200.00', $document['amount']);
        self::assertSame('鲜活鳜鱼', $document['lines'][0]['ticket_goods_name'] ?? null);
        self::assertSame($original['goods_name'], $document['lines'][0]['goods_name']);
        self::assertSame('90.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
        $output = FinanceSalesOutput::document(['id' => $document['finance_document_id']]);
        self::assertSame($document['order_sn'], $output['order_sn']);
        self::assertSame('鲜活鳜鱼', $output['lines'][0]['name']);
        self::assertSame('200.00', $output['order_money']);
    }

    public function test_ticket_goods_name_alone_creates_a_revision_and_posting_locks_it(): void
    {
        $fixture = $this->fixture();
        $delivery = $this->payload($fixture);
        unset($delivery['sales']);
        $measured = CustomerReportLogic::saveWorkspace($delivery);
        self::assertNotFalse($measured, CustomerReportLogic::getError());
        $this->deliverAll($measured, 'historical-delivery-before-ticket-approval');
        $delivered = CustomerReportLogic::detail(['id' => $measured['id']]);
        self::assertNull($delivered['sales_document']);

        $fixture['report'] = $delivered;
        $issue = $this->payload($fixture, 'issue-ticket-name');
        unset($issue['quantities']);
        $issue['sales']['lines'][0]['ticket_goods_name'] = '001';
        Db::name('finance_preparation')->where('tenant_id', self::TENANT_ID)->update(['activation_date' => date('Y-m-d', strtotime('+1 day'))]);
        $issued = CustomerReportLogic::saveWorkspace($issue);
        self::assertNotFalse($issued, CustomerReportLogic::getError());
        self::assertSame('review_required', $issued['sales_document']['accounting_status']);
        $original = $issued['sales_document'];

        // A saved version can still be awaiting a posting retry.
        Db::name('customer_report_sales_document')->where('tenant_id', self::TENANT_ID)->where('id', $original['id'])
            ->update(['accounting_status' => 'pending_posting']);
        Db::name('finance_preparation')->where('tenant_id', self::TENANT_ID)->update(['activation_date' => date('Y-m-01')]);
        $fixture['report'] = $issued;
        $revision = $this->payload($fixture, 'revise-ticket-name');
        unset($revision['quantities']);
        $revision['sales']['lines'][0]['ticket_goods_name'] = '1';
        $saved = CustomerReportLogic::saveWorkspace($revision);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        $document = $saved['sales_document'];
        self::assertSame($original['order_sn'], $document['order_sn']);
        self::assertSame($original['version'] + 1, $document['version']);
        self::assertSame($original['amount'], $document['amount']);
        self::assertSame('001', $document['revisions'][1]['lines'][0]['ticket_goods_name']);
        self::assertSame('1', $document['lines'][0]['ticket_goods_name']);
        self::assertSame('posted', $document['accounting_status'], $document['blocked_reason']);
        self::assertFalse($saved['workspace']['can_save_sales']);

        $revision['idempotency_key'] = 'stale-ticket-name';
        $revision['sales']['lines'][0]['ticket_goods_name'] = '鳜鱼';
        self::assertFalse(CustomerReportLogic::saveWorkspace($revision));
        self::assertStringContainsString('版本', CustomerReportLogic::getError());
        $revision['version'] = $saved['version'];
        $revision['workspace_version'] = $saved['workspace']['version'];
        $revision['sales']['document_version'] = $document['version'];
        self::assertFalse(CustomerReportLogic::saveWorkspace($revision));
        self::assertStringContainsString('已入账', CustomerReportLogic::getError());
        self::assertSame('1', FinanceSalesOutput::document(['id' => $document['finance_document_id']])['lines'][0]['name']);
    }

    public function test_delivery_rejection_rolls_back_workspace_and_quantity(): void
    {
        Db::name('finance_opening_book')->where('tenant_id', self::TENANT_ID)->update([
            'status' => 'draft', 'reviews' => json_encode(['_guide' => ['operating_started_at' => time()]]),
        ]);
        $f = $this->fixture();
        self::assertSame('pending_stock', $f['report']['items'][0]['reservation_status']);
        $params = $this->payload($f);
        $params['intent'] = 'save_and_deliver';
        self::assertFalse(CustomerReportLogic::saveWorkspace($params));
        self::assertStringContainsString('先核实本单商品库存', CustomerReportLogic::getError());
        $rejection = CustomerReportLogic::getReturnData();
        self::assertSame('rejected', $rejection['command_outcome']);
        self::assertSame('REPORT_OPENING_INVENTORY_REQUIRED', $rejection['error_code'] ?? null);
        self::assertSame(0, Db::name('customer_report_workspace_save')->where('report_id', $f['report']['id'])->count());
        self::assertSame(0, Db::name('fulfillment_delivery_event')->where('report_id', $f['report']['id'])->count());
        self::assertSame(0, Db::name('customer_report_sales_document')->where('report_id', $f['report']['id'])->count());
        $fresh = CustomerReportLogic::detail(['id' => $f['report']['id']]);
        self::assertSame($f['report']['items'][0]['processing_groups'][0]['quantity_facts_snapshot'], $fresh['items'][0]['processing_groups'][0]['quantity_facts_snapshot']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
    }

    public function test_posting_rejection_rolls_back_the_entire_delivery(): void
    {
        $fixture = $this->fixture();
        Db::name('finance_preparation')->where('tenant_id', self::TENANT_ID)
            ->update(['activation_date' => date('Y-m-d', strtotime('+1 day'))]);
        $params = $this->payload($fixture);
        $params['intent'] = 'save_and_deliver';
        self::assertFalse(CustomerReportLogic::saveWorkspace($params));
        self::assertSame('rejected', CustomerReportLogic::getReturnData()['command_outcome']);
        $fresh = CustomerReportLogic::detail(['id' => $fixture['report']['id']]);
        self::assertSame($fixture['report']['version'], $fresh['version']);
        self::assertNull($fresh['sales_document']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
        self::assertSame('0.00', (new FinanceLedger(self::TENANT_ID))->categoryBalance('receivable', $fixture['customer']));
    }

    private function deliverAll(array $report, string $key): void
    {
        $item = $report['items'][0];
        $group = $item['processing_groups'][0];
        Db::transaction(static fn() => DeliveryVariantLogic::confirmReportWithinTransaction([
            'report_id' => (int)$report['id'], 'idempotency_key' => $key,
            'items' => [['report_item_id' => (int)$item['id'], 'delivery_group_ids' => [(int)$group['id']], 'facts_version' => (int)$group['version'], 'remaining_action' => 'none']],
        ]));
    }

    private function reportFinanceTodos(int $reportId): array
    {
        $list = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
        self::assertNotFalse($list, TodoQueryLogic::getError());
        return array_values(array_filter($list['items'], static fn($item) => ($item['target']['type'] ?? '') === 'report' && (int)($item['target']['params']['id'] ?? 0) === $reportId));
    }

    private function weightDemandFixture(): array
    {
        $f = $this->fixture();
        $count = $this->createCustomerReportUnit('条');
        $item = $f['report']['items'][0];
        Db::name('goods_units_binding')->insert(['tenant_id' => self::TENANT_ID, 'goods_id' => $item['goods_id'], 'unit_id' => $count, 'unit_name' => '条', 'is_base_unit' => 0, 'status' => 1]);
        Db::name('customer_report_item')->where('id', $item['id'])->update(['unit_id' => $count, 'unit_name' => '条', 'pricing_unit_id' => $f['unit'], 'pricing_unit_name' => '斤']);
        $f['report'] = CustomerReportLogic::detail(['id' => $f['report']['id']]);
        return $f;
    }

    public static function weightTargets(): array { return ['unknown remaining weight' => [false], 'explicit ten jin target' => [true]]; }



    public function test_missing_price_is_saved_on_server_without_becoming_zero_price(): void
    {
        $fixture = $this->fixture();
        $params = $this->payload($fixture);
        $params['sales']['lines'][0]['price'] = ''; $params['sales']['lines'][0]['reference_price'] = '';
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertSame('incomplete', $saved['save_result']['state']);
        self::assertNull($saved['sales_document']);
        $fresh = CustomerReportLogic::detail(['id' => $saved['id']]);
        self::assertSame('incomplete', $fresh['workspace']['state']);
        self::assertSame('', $fresh['workspace']['input']['sales']['lines'][0]['price']);
        self::assertNotEmpty($fresh['workspace']['missing_fields']);
        self::assertSame('10.0000', $fresh['items'][0]['processing_groups'][0]['inventory_base_quantity']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
    }

    public function test_invalid_price_rolls_back_the_quantity_in_the_same_save(): void
    {
        $fixture = $this->fixture();
        $params = $this->payload($fixture);
        $params['sales']['lines'][0]['price'] = '-2';
        self::assertFalse(CustomerReportLogic::saveWorkspace($params));
        $fresh = CustomerReportLogic::detail(['id' => $fixture['report']['id']]);
        self::assertNotFalse($fresh, CustomerReportLogic::getError());
        self::assertSame($fixture['report']['version'], $fresh['version']);
        self::assertNull($fresh['items'][0]['processing_groups'][0]['inventory_base_quantity'] ?? null);
        self::assertNull($fresh['sales_document']);
        self::assertSame(0, $fresh['workspace']['version']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
    }




    public function test_quantity_only_save_preserves_an_existing_sales_draft_and_cannot_issue_prices(): void
    {
        $fixture = $this->fixture();
        $params = $this->payload($fixture);
        $params['sales']['lines'][0]['price'] = ''; $params['sales']['lines'][0]['reference_price'] = '';
        $draft = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($draft, CustomerReportLogic::getError());
        $fixture['report'] = $draft;
        $params = $this->payload($fixture, 'workspace-weight-only');
        unset($params['sales']);
        $params['quantities']['groups'][0]['net_weight_input']['value'] = '9';
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertNull($saved['sales_document']);
        self::assertSame($draft['workspace']['input']['sales'], $saved['workspace']['input']['sales']);
        self::assertSame('9.0000', $saved['items'][0]['processing_groups'][0]['inventory_base_quantity']);
        $fixture['report'] = $saved;
        request()->adminInfo = array_merge(request()->adminInfo, ['root' => 0]);
        self::assertFalse(CustomerReportLogic::saveWorkspace($this->payload($fixture, 'workspace-weight-cannot-bill')));
        $this->prepareCustomerReportRequestContext();
        $fresh = CustomerReportLogic::detail(['id' => $draft['id']]);
        self::assertSame('incomplete', $fresh['workspace']['state']);
        self::assertSame('', $fresh['workspace']['input']['sales']['lines'][0]['price']);
        self::assertSame('10.0000', $fresh['workspace']['input']['sales']['lines'][0]['settlement_quantity']);
    }

    public function test_counted_inventory_uses_the_real_count_and_uses_jin_for_the_bill(): void
    {
        $fixture = $this->fixture('瓶');
        $jin = $this->createCustomerReportUnit('斤');
        $params = $this->payload($fixture);
        $params['quantities']['groups'][0]['quantity_facts'] = [['unit_id' => $fixture['unit'], 'quantity' => '10']];
        $params['intent'] = 'save_and_deliver';
        $params['quantities']['groups'][0]['net_weight_input']['value'] = '20';
        $params['sales']['lines'][0]['price_unit_id'] = $jin;
        $params['sales']['lines'][0]['settlement_quantity'] = '19.5';
        $params['sales']['lines'][0]['price'] = '15';
        $delivered = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($delivered, CustomerReportLogic::getError());
        self::assertSame('posted', $delivered['sales_document']['accounting_status'], $delivered['sales_document']['blocked_reason']);
        self::assertSame('-0.5000', $delivered['sales_document']['lines'][0]['quantity_difference']);
        self::assertSame('-7.50', $delivered['sales_document']['lines'][0]['quantity_difference_amount']);
        self::assertSame('292.50', $delivered['sales_document']['amount']);
        self::assertSame('90.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
    }

    public function test_counted_inventory_can_be_packed_and_billed_without_weight(): void
    {
        $fixture = $this->fixture('瓶');
        $params = $this->payload($fixture);
        $params['intent'] = 'save_and_deliver';
        $params['quantities']['groups'][0] = [
            'id' => $params['quantities']['groups'][0]['id'],
            'quantity_facts' => [['unit_id' => $fixture['unit'], 'quantity' => '10']],
        ];
        $params['sales']['lines'][0]['settlement_quantity'] = '';
        $params['sales']['lines'][0]['price'] = '4';
        $delivered = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($delivered, CustomerReportLogic::getError());
        self::assertSame('posted', $delivered['sales_document']['accounting_status']);
        self::assertSame('40.00', $delivered['sales_document']['amount']);
        self::assertSame('90.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
    }



    public function test_stale_or_other_tenant_workspace_cannot_overwrite_saved_sales(): void
    {
        $fixture = $this->fixture();
        $params = $this->payload($fixture);
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        $params['idempotency_key'] = 'workspace-stale-version';
        $params['sales']['lines'][0]['price'] = '21';
        self::assertFalse(CustomerReportLogic::saveWorkspace($params));
        $this->prepareCustomerReportRequestContext(self::OTHER_TENANT_ID);
        $params['idempotency_key'] = 'workspace-other-tenant';
        self::assertFalse(CustomerReportLogic::saveWorkspace($params));
        $this->prepareCustomerReportRequestContext();
        $fresh = CustomerReportLogic::detail(['id' => $saved['id']]);
        self::assertNull($fresh['sales_document']);
        self::assertSame('20', $fresh['workspace']['input']['sales']['lines'][0]['price']);
        self::assertSame(1, $fresh['workspace']['version']);
    }

    public function test_authoritative_delivered_facts_can_complete_a_draft_with_a_cleared_weight_without_rewriting_delivery(): void
    {
        $fixture = $this->fixture();
        $issued = CustomerReportLogic::saveWorkspace($this->payload($fixture));
        self::assertNotFalse($issued, CustomerReportLogic::getError());
        $originalFact = $issued['items'][0]['processing_groups'][0]['quantity_facts_snapshot'];
        $fixture['report'] = $issued;
        $params = $this->payload($fixture, 'workspace-cleared-weight');
        $params['quantities']['groups'][0]['net_weight_input']['value'] = '';
        $incomplete = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($incomplete, CustomerReportLogic::getError());
        self::assertSame('incomplete', $incomplete['workspace']['state']);
        self::assertSame('10.0000', $incomplete['items'][0]['processing_groups'][0]['actual_delivery_weight']);

        $fixture['report'] = $incomplete;
        $salesOnly = $this->payload($fixture, 'workspace-still-unresolved-weight');
        unset($salesOnly['quantities']);
        $stillIncomplete = CustomerReportLogic::saveWorkspace($salesOnly);
        self::assertNotFalse($stillIncomplete, CustomerReportLogic::getError());
        self::assertSame('incomplete', $stillIncomplete['workspace']['state'], '未交组的空白输入不得因只保存计价而被自动清除');
        self::assertNotEmpty($stillIncomplete['workspace']['missing_fields']);

        $this->deliverAll($stillIncomplete, 'workspace-deliver-authoritative-weight');
        $delivered = CustomerReportLogic::detail(['id' => $issued['id']]);
        self::assertFalse($delivered['workspace']['can_save_quantities']);
        self::assertSame('incomplete', $delivered['workspace']['state']);
        $fixture['report'] = $delivered;
        $salesOnly = $this->payload($fixture, 'workspace-confirm-authoritative-weight');
        unset($salesOnly['quantities']);
        $completed = CustomerReportLogic::saveWorkspace($salesOnly);
        self::assertNotFalse($completed, CustomerReportLogic::getError());
        self::assertSame('complete', $completed['workspace']['state']);
        self::assertSame([], $completed['workspace']['missing_fields']);
        self::assertSame(1, $completed['sales_document']['version']);
        self::assertSame('posted', $completed['sales_document']['accounting_status'], $completed['sales_document']['blocked_reason']);
        self::assertSame($originalFact, $completed['items'][0]['processing_groups'][0]['quantity_facts_snapshot']);
        self::assertSame('90.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
    }

    public function test_unpriced_workspace_after_whole_delivery_has_one_continue_todo_instead_of_an_extra_settlement_todo(): void
    {
        $fixture = $this->fixture();
        $params = $this->payload($fixture, 'workspace-measure-before-delivery');
        unset($params['sales']);
        $measured = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($measured, CustomerReportLogic::getError());
        $this->deliverAll($measured, 'workspace-deliver-before-pricing');
        $delivered = CustomerReportLogic::detail(['id' => $measured['id']]);
        self::assertNull($delivered['sales_document']);
        $fixture['report'] = $delivered;
        $params = $this->payload($fixture, 'workspace-unpriced-after-delivery');
        unset($params['quantities']);
        $params['sales']['lines'][0]['price'] = ''; $params['sales']['lines'][0]['reference_price'] = '';
        $incomplete = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($incomplete, CustomerReportLogic::getError());
        self::assertSame('incomplete', $incomplete['workspace']['state']);
        $list = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
        self::assertNotFalse($list, TodoQueryLogic::getError());
        $pricingTodos = array_values(array_filter($list['items'], static fn($item) => in_array($item['source']['code'] ?? '', ['S06', 'S27'], true)));
        self::assertCount(1, $pricingTodos, '一张报货的未完成计价只应提供一个继续填写入口');
        self::assertSame('S27', $pricingTodos[0]['source']['code']);
        self::assertSame('settlement_price', $pricingTodos[0]['target']['params']['action']);
        self::assertSame('sales.lines.0.price', $pricingTodos[0]['target']['params']['field_path']);
        self::assertSame((int)$incomplete['id'], $pricingTodos[0]['target']['params']['id']);
    }

    public function test_workspace_todos_group_by_order_and_missing_action_and_locate_the_first_affected_item(): void
    {
        $fixture = $this->fixture('斤', true);
        $params = $this->payload($fixture);
        $params['quantities']['groups'][0]['net_weight_input']['value'] = '';
        $params['sales']['lines'][0]['settlement_quantity'] = '';
        $params['sales']['lines'][0]['price'] = '';
        $second = $fixture['report']['items'][1];
        $params['quantities']['groups'][] = array_replace($params['quantities']['groups'][0], ['id' => $second['processing_groups'][0]['id']]);
        $params['sales']['lines'][] = array_replace($params['sales']['lines'][0], ['report_item_id' => $second['id']]);
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        $targets = array_column($this->reportFinanceTodos((int)$saved['id']), 'target');
        $details = array_column(array_column($targets, 'params'), null, 'action');
        self::assertCount(3, $targets);
        self::assertEqualsCanonicalizing(['packing_weight', 'settlement_quantity', 'settlement_price'], array_keys($details));
        foreach ($details as $params) self::assertSame((int)$fixture['report']['items'][0]['id'], $params['report_item_id']);
        self::assertSame('quantities.groups.0.net_weight_input.value', $details['packing_weight']['field_path']);
        self::assertSame('sales.lines.0.settlement_quantity', $details['settlement_quantity']['field_path']);
    }

    public function test_packing_count_and_stock_weight_do_not_require_an_unmeasured_order_unit(): void
    {
        $fixture = $this->weightDemandFixture();
        $item = $fixture['report']['items'][0];
        $pieces = $this->createCustomerReportUnit('个');
        Db::name('goods_units_binding')->insert(['tenant_id' => self::TENANT_ID, 'goods_id' => $item['goods_id'],
            'unit_id' => $pieces, 'unit_name' => '个', 'is_base_unit' => 0, 'status' => 1]);
        $params = $this->payload($fixture);
        $params['intent'] = 'save_and_deliver';
        $params['quantities']['groups'][0]['quantity_facts'][] = ['unit_id' => $pieces, 'quantity' => '15'];
        $params['sales']['lines'][0]['reference_price_unit_id'] = $pieces;
        $params['sales']['lines'][0]['settlement_quantity'] = '9.5';
        $saved = CustomerReportLogic::saveWorkspace($params);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertSame('posted', $saved['sales_document']['accounting_status'], $saved['sales_document']['blocked_reason']);
        self::assertSame('10.0000', $saved['sales_document']['lines'][0]['actual_packing_quantity']);
        self::assertSame('9.5000', $saved['sales_document']['lines'][0]['settlement_quantity']);
        self::assertSame('10.0000', $saved['sales_document']['lines'][0]['inventory_base_quantity']);
    }
}
