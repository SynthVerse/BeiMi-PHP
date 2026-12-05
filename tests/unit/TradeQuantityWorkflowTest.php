<?php
declare(strict_types=1);
namespace tests\unit;
use app\api\jxc\logic\CustomerReportLogic;
use app\api\jxc\logic\FulfillmentTaskLogic;
use app\api\jxc\logic\FulfillmentChangeLogic;
use app\api\jxc\logic\DeliveryInventoryLogic;
use app\api\jxc\logic\WarehouseSkuBalanceService;
use app\api\jxc\logic\StockService;
use app\api\jxc\logic\GoodsPackagingSourceService;
use app\api\jxc\logic\GoodsLogic;
use PHPUnit\Framework\TestCase;
use think\facade\Db;
require_once __DIR__ . '/CustomerReportTestSupport.php';

final class TradeQuantityWorkflowTest extends TestCase
{
    use CustomerReportTestSupport;
    protected function setUp(): void
    {
        $this->prepareCustomerReportRequestContext(); $this->ensureCustomerReportTables(); $this->cleanCustomerReportData();
        Db::name('tenant_admin')->insert(['id' => self::ADMIN_ID, 'tenant_id' => self::TENANT_ID, 'root' => 1,
            'name' => '报货计量测试管理员', 'account' => 'trade-quantity-test', 'password' => 'not-loginable', 'create_time' => time()]);
    }
    protected function tearDown(): void
    {
        Db::name('tenant_admin')->where('tenant_id', self::TENANT_ID)->where('account', 'trade-quantity-test')->delete();
        $this->cleanCustomerReportData();
    }

    private function fixture(string $baseName = '斤', string $opening = '100', string $method = 'self_delivery', bool $countPricing = false): array
    {
        $base = $this->createCustomerReportUnit($baseName); $count = $baseName === '瓶' ? $base : $this->createCustomerReportUnit('把');
        $goods = $this->createCustomerReportGoods('独立数量商品', 'TRADE-V2', $baseName); $sku = $this->customerReportSkuId($goods);
        Db::name('goods')->where('id', $goods)->update(['unit_id' => $base]);
        Db::name('goods_sku')->where('id', $sku)->update(['base_unit_id' => $base, 'base_unit_name' => $baseName]);
        foreach (array_unique([$base, $count]) as $id) {
            Db::name('goods_units_binding')->insert(['tenant_id' => self::TENANT_ID, 'goods_id' => $goods, 'unit_id' => $id,
                'unit_name' => $id === $base ? $baseName : '把', 'is_base_unit' => $id === $base ? 1 : 0, 'status' => 1]);
        }
        $warehouse = $this->createCustomerReportWarehouse('数量事实仓');
        if (bccomp($opening, '0', 4) > 0) { WarehouseSkuBalanceService::inbound($warehouse, $sku, $opening); }
        $payload = ['quantity_contract_version' => 2, 'main_customer_id' => $this->createCustomer('数量客户'),
            'delivery_date' => date('Y-m-d'), 'delivery_arrangement' => ['delivery_method' => $method], 'idempotency_key' => uniqid('trade-'),
            'items' => [['goods_id' => $goods, 'sku_id' => $sku, 'warehouse_id' => $warehouse,
                'unit_id' => $count, 'unit_name' => $baseName === '瓶' ? '瓶' : '把', 'order_qty' => '5', 'price_status' => 'unpriced', 'pricing_unit_id' => $countPricing ? $count : $base,
                'processing_groups' => [['group_key' => 'all', 'name' => '全部数量', 'planned_qty' => '5']]]]];
        $report = CustomerReportLogic::submit($payload);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        return compact('base', 'count', 'goods', 'sku', 'warehouse', 'report', 'payload');
    }

    private function deliveryCommand(array $report, string $key): array
    {
        return ['id' => $report['id'], 'version' => $report['version'], 'workspace_version' => $report['workspace']['version'] ?? 0,
            'intent' => 'save_and_deliver', 'idempotency_key' => $key,
            'sales' => ['lines' => array_map(static fn(array $item) => [
                'report_item_id' => $item['id'],
                'price_unit_id' => array_column($item['pricing_units'], 'id', 'name')['斤'],
                'price' => '15',
            ], $report['items'])]];
    }

    private function deliverMeasuredReport(array $report, string $key): array
    {
        $saved = CustomerReportLogic::saveWorkspace($this->deliveryCommand($report, $key));
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        $events = Db::name('fulfillment_delivery_event')->where('tenant_id', self::TENANT_ID)->where('report_id', $report['id'])->column('id');
        self::assertCount(1, $events);
        $event = DeliveryInventoryLogic::detail(['id' => $events[0]]);
        self::assertNotFalse($event, DeliveryInventoryLogic::getError());
        self::assertSame(0, $event['task_id']);
        return $event;
    }

    public function test_one_report_preserves_weight_and_count_demands_for_the_same_sku(): void
    {
        $jin = $this->createCustomerReportUnit('斤');
        $piece = $this->createCustomerReportUnit('条');
        $goods = GoodsLogic::add([
            'name' => '按斤和条报货的鲈鱼', 'unit_id' => $jin,
            'bound_units' => [
                ['unit_id' => $jin, 'is_base_unit' => 1],
                ['unit_id' => $piece],
            ],
            'default_order_unit_id' => $jin, 'default_pricing_unit_id' => $jin,
        ]);
        self::assertIsArray($goods, GoodsLogic::getError());
        $sku = $this->customerReportSkuId((int)$goods['id']);
        $customer = $this->createCustomer('同一商品两种报货单位');
        $line = [
            'goods_id' => $goods['id'], 'sku_id' => $sku, 'warehouse_id' => $this->createCustomerReportWarehouse('报货仓'),
            'delivery_customer_id' => $customer, 'price_status' => 'unpriced', 'pricing_unit_id' => $jin,
        ];
        $created = CustomerReportLogic::submitGrouped([
            'idempotency_key' => 'same-sku-mixed-order-units',
            'groups' => [[
                'quantity_contract_version' => 2, 'main_customer_id' => $customer,
                'delivery_date' => date('Y-m-d'), 'delivery_arrangement' => ['delivery_method' => 'self_delivery'],
                'idempotency_key' => 'same-sku-mixed-order-units-single',
                'items' => [
                    $line + ['unit_id' => $jin, 'unit_name' => '斤', 'order_qty' => '5'],
                    $line + ['unit_id' => $piece, 'unit_name' => '条', 'order_qty' => '3'],
                ],
            ]],
        ]);
        self::assertIsArray($created, CustomerReportLogic::getError());
        self::assertCount(1, $created['reports']);
        $detail = CustomerReportLogic::detail(['id' => $created['reports'][0]['id']]);
        self::assertIsArray($detail, CustomerReportLogic::getError());
        self::assertCount(2, $detail['items']);
        self::assertSame(['斤', '条'], array_column($detail['items'], 'unit_name'));
        self::assertSame([5.0, 3.0], array_map('floatval', array_column($detail['items'], 'order_qty')));
    }

    public function test_single_operator_can_save_net_weight_without_size_or_processing_confirmation(): void
    {
        $f = $this->fixture(); $report = $f['report']; $item = $report['items'][0];
        Db::name('customer_report_item')->where('id', $item['id'])->update([
            'piece_weight_confirmed' => 1, 'piece_weight_min' => '1', 'piece_weight_max' => '2',
            'size_check_stage' => 'before_processing',
        ]);
        $saved = CustomerReportLogic::saveProcessingWeights([
            'id' => $report['id'], 'version' => $report['version'], 'idempotency_key' => 'single-operator-net',
            'groups' => [['id' => $item['processing_groups'][0]['id'],
                'quantity_facts' => [['unit_id' => $f['count'], 'quantity' => '5']],
                'net_weight_input' => ['value' => '9.5', 'unit' => '斤']]],
        ]);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertSame('9.5000', $saved['items'][0]['actual_delivery_weight']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        self::assertArrayNotHasKey('specification_verification', json_decode($saved['items'][0]['processing_groups'][0]['quantity_facts_snapshot'], true));
    }

    public function test_cancel_weighed_report_releases_stock_keeps_measured_facts_and_leaves_the_active_packing_list(): void
    {
        $f = $this->fixture(); $report = $f['report'];
        $saved = CustomerReportLogic::saveProcessingWeights(['id' => $report['id'], 'version' => $report['version'],
            'idempotency_key' => 'prepared-cancel-weight', 'groups' => [['id' => $report['items'][0]['processing_groups'][0]['id'],
                'quantity_facts' => [['unit_id' => $f['count'], 'quantity' => '5']],
                'net_weight_input' => ['value' => '9.5', 'unit' => '斤']]]]);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        self::assertArrayNotHasKey('tasks', $saved['task_group']);
        self::assertSame('9.5000', WarehouseSkuBalanceService::reserved($f['warehouse'], $f['sku']));
        $cancelled = CustomerReportLogic::cancel(['id' => $saved['id'], 'version' => $saved['version'], 'reason' => '已全部备齐，客户取消']);
        self::assertNotFalse($cancelled, CustomerReportLogic::getError());
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($f['warehouse'], $f['sku']));
        self::assertSame('9.5000', $cancelled['items'][0]['actual_delivery_weight']);
        $dashboard = FulfillmentTaskLogic::dashboard(['delivery_date' => $report['delivery_date']]);
        self::assertNotFalse($dashboard, FulfillmentTaskLogic::getError());
        self::assertNotContains($report['id'], array_column($dashboard['reports'], 'id'));
        self::assertSame('cancelled', CustomerReportLogic::detail(['id' => $report['id']])['status']);
    }

    public function test_measured_report_cannot_reduce_expected_quantity_without_correcting_measured_facts(): void
    {
        $f = $this->fixture();
        $report = $f['report'];
        $saved = CustomerReportLogic::saveProcessingWeights(['id' => $report['id'], 'version' => $report['version'],
            'idempotency_key' => 'measured-reduction-weight', 'groups' => [['id' => $report['items'][0]['processing_groups'][0]['id'],
                'quantity_facts' => [['unit_id' => $f['count'], 'quantity' => '5']],
                'net_weight_input' => ['value' => '9.5', 'unit' => '斤']]]]);
        self::assertNotFalse($saved, CustomerReportLogic::getError());
        $item = $saved['items'][0];
        self::assertFalse($item['fulfillment_actions']['reduce_item']['allowed']);
        self::assertFalse(FulfillmentChangeLogic::reduceItem(['report_item_id' => $item['id'],
            'new_expected_base_qty' => '4', 'reason' => '改为只交四斤', 'idempotency_key' => 'measured-reduction-attempt']));
        self::assertStringContainsString('已核实实物数量', FulfillmentChangeLogic::getError());
        self::assertSame('9.5000', WarehouseSkuBalanceService::reserved($f['warehouse'], $f['sku']));
    }

    public function test_quantity_v2_accepts_report_without_process_configuration(): void
    {
        $f = $this->fixture();
        $payload = $f['payload'];
        $payload['idempotency_key'] = 'v2-without-process';
        unset($payload['items'][0]['processing_groups']);
        $report = CustomerReportLogic::submit($payload);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        self::assertCount(1, $report['items'][0]['processing_groups']);
        self::assertSame([], $report['items'][0]['processing_groups'][0]['processes']);
        self::assertArrayNotHasKey('tasks', $report['task_group']);
    }

    /** @dataProvider sizeConfirmationCases */
    public function test_size_confirmation_without_measured_extrema(array $verification, bool $weightOrder, ?string $error): void
    {
        $f = $this->fixture(); $report = $f['report']; $item = $report['items'][0];
        $groupId = (int)$item['processing_groups'][0]['id'];
        Db::name('customer_report_item')->where('id', $item['id'])->update([
            'piece_weight_confirmed' => 1, 'piece_weight_min' => '1', 'piece_weight_max' => '2',
            'size_check_stage' => 'before_processing',
            'unit_id' => $weightOrder ? $f['base'] : $f['count'],
        ]);
        Db::name('customer_report_processing_group_process')->where('processing_group_id', $groupId)->delete();
        $save = ['id' => $report['id'], 'version' => $report['version'], 'idempotency_key' => 'manual-size',
            'specification_verifications' => [$item['id'] => $verification],
            'groups' => [['id' => $groupId, 'net_weight_input' => ['value' => '5', 'unit' => '斤'],
                'quantity_facts' => $weightOrder ? [] : [['unit_id' => $f['count'], 'quantity' => '5']]]]];
        $result = CustomerReportLogic::saveProcessingWeights($save);
        if ($error !== null) {
            self::assertFalse($result);
            self::assertStringContainsString($error, CustomerReportLogic::getError());
            self::assertSame((int)$report['version'], (int)Db::name('customer_report')->where('id', $report['id'])->value('version'));
            return;
        }
        self::assertNotFalse($result, CustomerReportLogic::getError());
        $facts = json_decode(Db::name('customer_report_processing_group')->where('id', $groupId)->value('quantity_facts_snapshot'), true);
        $saved = $facts['specification_verification'];
        if (($verification['mode'] ?? '') === 'manual_confirmation') {
            self::assertArrayNotHasKey('min', $saved); self::assertArrayNotHasKey('max', $saved);
            self::assertSame('manual_confirmation', $saved['mode']);
            self::assertEquals(1, $saved['requirement']['min']);
            self::assertEquals(2, $saved['requirement']['max']);
        } else {
            self::assertSame('1', $saved['min']); self::assertSame('2', $saved['max']);
        }
        self::assertSame((int)$result['version'], (int)CustomerReportLogic::saveProcessingWeights($save)['version']);
    }

    public static function sizeConfirmationCases(): array
    {
        $manual = ['mode' => 'manual_confirmation', 'confirmed' => true, 'stage' => 'before_processing'];
        $legacy = ['confirmed' => true, 'stage' => 'before_processing', 'min' => '1', 'max' => '2', 'count' => '5'];
        return [
            'counted confirmation' => [$manual + ['count' => '5'], false, null],
            'weight confirmation without invented count' => [$manual, true, null],
            'manual ignores claimed extrema' => [$manual + ['min' => '8', 'max' => '9'], true, null],
            'invalid explicit count' => [$manual + ['count' => 'abc'], true, '数量必须'],
            'negative explicit count' => [$manual + ['count' => '-1'], true, '数量必须'],
            'unchecked' => [array_replace($manual, ['confirmed' => false]), true, '核对大小'],
            'wrong stage' => [array_replace($manual, ['stage' => 'delivery']), true, '核验阶段'],
            'unknown mode' => [array_replace($manual, ['mode' => 'unknown']), true, '核验方式'],
            'wrong count' => [$manual + ['count' => '4'], false, '实际清点数量一致'],
            'missing count' => [$manual, false, '数量必须'],
            'legacy accepted' => [$legacy, false, null],
            'legacy out of range' => [array_replace($legacy, ['max' => '3']), false, '核验范围'],
            'legacy missing extrema' => [array_diff_key($legacy, ['min' => 1, 'max' => 1]), false, '数量必须'],
        ];
    }

    public function test_quantity_v2_processing_groups_sum_with_four_decimal_precision(): void
    {
        $f = $this->fixture();
        $payload = $f['payload'];
        $payload['idempotency_key'] = 'v2-four-decimal-processing-groups';
        $payload['items'][0]['processing_groups'] = [
            ['group_key' => 'first', 'name' => '第一批', 'planned_qty' => '0.0050'],
            ['group_key' => 'second', 'name' => '第二批', 'planned_qty' => '4.9950'],
        ];

        self::assertNotFalse(CustomerReportLogic::submit($payload), CustomerReportLogic::getError());
    }

    public function test_unmeasured_order_can_be_cancelled_with_reason_without_creating_weight_or_stock_movements(): void
    {
        $fixture = $this->fixture();
        $report = $fixture['report'];
        $line = $report['items'][0];
        self::assertNull($line['expected_base_qty']);
        self::assertFalse($line['fulfillment_actions']['reduce_item']['allowed']);
        self::assertTrue($line['fulfillment_actions']['mark_undelivered']['allowed']);
        $moved = FulfillmentTaskLogic::changeDeliveryArrangement([
            'report_id' => $report['id'], 'version' => $report['version'], 'delivery_date' => '2026-12-02',
            'delivery_arrangement' => ['delivery_method' => 'self_delivery'], 'reason' => '客户要求改期',
        ]);
        self::assertNotFalse($moved, FulfillmentTaskLogic::getError());
        $request = ['report_item_id' => $line['id'], 'reason_code' => 'customer_cancel',
            'reason' => '客户取消，尚未称重', 'idempotency_key' => 'unmeasured-not-delivered'];
        $result = \app\api\jxc\logic\FulfillmentChangeLogic::markUndelivered($request);
        self::assertNotFalse($result, \app\api\jxc\logic\FulfillmentChangeLogic::getError());
        self::assertSame('undelivered', $result['item']['fulfillment_status']);
        self::assertSame('fulfilled_undelivered', CustomerReportLogic::detail(['id' => $report['id']])['status']);
        self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($fixture['warehouse'], $fixture['sku']));
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse'], $fixture['sku']));
    }

    public function test_unknown_estimate_saves_demand_then_measured_delivery_uses_real_stock_and_replays(): void
    {
        $f = $this->fixture(); $report = $f['report'];
        self::assertSame('submitted_pending_measurement', $report['status']); self::assertNull($report['items'][0]['expected_base_qty']);
        self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($f['warehouse'], $f['sku']));
        self::assertFalse(CustomerReportLogic::saveWorkspace($this->deliveryCommand($report, 'unmeasured-delivery')));
        self::assertStringContainsString('实际打包数量', CustomerReportLogic::getError());
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        $save = ['id' => $report['id'], 'version' => $report['version'], 'idempotency_key' => 'weight-v2', 'groups' => [[
            'id' => $report['items'][0]['processing_groups'][0]['id'], 'quantity_facts' => [['unit_id' => $f['count'], 'quantity' => '5']],
            'net_weight_input' => ['value' => '4.35', 'unit' => '公斤']]]];
        $weighted = CustomerReportLogic::saveProcessingWeights($save); self::assertNotFalse($weighted, CustomerReportLogic::getError());
        self::assertSame('8.7000', $weighted['items'][0]['actual_delivery_weight']);
        self::assertSame((int)$weighted['version'], (int)CustomerReportLogic::saveProcessingWeights($save)['version']);
        $stale = $save; $stale['idempotency_key'] = 'other-weight';
        self::assertFalse(CustomerReportLogic::saveProcessingWeights($stale));
        $event = $this->deliverMeasuredReport($weighted, 'delivery-v2');
        self::assertSame('91.3000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        self::assertSame('8.7000', $event['items'][0]['inventory_base_quantity']);
        self::assertSame((int)$event['id'], (int)$this->deliverMeasuredReport($weighted, 'delivery-v2')['id']);
        $fresh = CustomerReportLogic::detail(['id' => $report['id']]);
        self::assertFalse(CustomerReportLogic::saveWorkspace($this->deliveryCommand($fresh, 'second-entry')));
        self::assertStringContainsString('不能再次交付', CustomerReportLogic::getError());
        self::assertSame('91.3000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
    }

    public function test_bottles_do_not_deliver_until_real_jin_weight_is_recorded(): void
    {
        $this->createCustomerReportUnit('斤');
        $f = $this->fixture('瓶'); $report = $f['report'];
        $weighted = CustomerReportLogic::saveProcessingWeights(['id' => $report['id'], 'version' => $report['version'], 'idempotency_key' => 'bottle-weight', 'groups' => [[
            'id' => $report['items'][0]['processing_groups'][0]['id'], 'quantity_facts' => [['unit_id' => $f['count'], 'quantity' => '3']]]]]);
        self::assertNotFalse($weighted, CustomerReportLogic::getError()); self::assertNull($weighted['items'][0]['actual_delivery_weight']);
        self::assertFalse(CustomerReportLogic::saveWorkspace($this->deliveryCommand($weighted, 'bottle-delivery')));
        self::assertSame('sales.lines.0.actual_quantity', CustomerReportLogic::getReturnData()['field_errors'][0]['field']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
    }

    public function test_processing_records_loss_immediately_and_delivery_does_not_consume_raw_twice(): void
    {
        $f = $this->fixture(); $report = $f['report'];
        $save = ['id' => $report['id'], 'version' => $report['version'], 'idempotency_key' => 'processing-facts', 'groups' => [[
            'id' => $report['items'][0]['processing_groups'][0]['id'], 'quantity_facts' => [['unit_id' => $f['count'], 'quantity' => '5']],
            'net_weight_input' => ['value' => '18', 'unit' => '斤'],
            'processing' => ['mode' => 'direct_loss', 'raw_input_weight' => '20', 'loss_weight' => '2', 'disposition' => 'discarded', 'reason' => '修整废弃']]]];
        $weighted = CustomerReportLogic::saveProcessingWeights($save); self::assertNotFalse($weighted, CustomerReportLogic::getError());
        self::assertSame('98.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        self::assertSame('18.0000', WarehouseSkuBalanceService::reserved($f['warehouse'], $f['sku']));
        self::assertNotFalse(CustomerReportLogic::saveProcessingWeights($save));
        self::assertSame(1, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->where('order_type', 'fulfillment_internal_loss')->count());
        $event = $this->deliverMeasuredReport($weighted, 'processed-delivery');
        self::assertSame('80.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
    }

    public function test_verified_packaging_uses_receipt_snapshot_and_consumes_source_once(): void
    {
        $this->prepareLegacyOperatingStore();
        $f = $this->fixture('斤', '0'); $report = $f['report'];
        $rule = (int)Db::name('goods_unit_conversion_rule')->insertGetId(['tenant_id' => self::TENANT_ID, 'goods_id' => $f['goods'], 'sku_id' => $f['sku'],
            'supplier_id' => 0, 'from_unit_id' => $f['count'], 'to_unit_id' => $f['base'], 'from_unit_name' => '把', 'to_unit_name' => '斤', 'ratio' => '1', 'status' => 1]);
        self::assertTrue(StockService::inbound($f['warehouse'], $f['goods'], '5', 1, 'supply', 'package-receipt', '', $f['sku']));
        $flow = (int)Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->where('sku_id', $f['sku'])->max('id');
        $source = Db::transaction(fn() => GoodsPackagingSourceService::recordInbound($flow, $rule, '5', $f['count'], true));
        Db::name('goods_unit_conversion_rule')->where('id', $rule)->update(['ratio' => '2']);
        $weighted = CustomerReportLogic::saveProcessingWeights(['id' => $report['id'], 'version' => $report['version'], 'idempotency_key' => 'packaging-facts', 'groups' => [[
            'id' => $report['items'][0]['processing_groups'][0]['id'], 'packaging' => ['source_id' => $source, 'unit_id' => $f['count'], 'quantity' => '5', 'intact' => true]]]]);
        self::assertNotFalse($weighted, CustomerReportLogic::getError()); self::assertSame('5.0000', $weighted['items'][0]['actual_delivery_weight']);
        self::assertSame('verified_packaging_rule', $weighted['items'][0]['processing_groups'][0]['weight_source']);
        $event = $this->deliverMeasuredReport($weighted, 'package-delivery');
        self::assertSame('0.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
        self::assertSame('0.0000', Db::name('goods_packaging_source')->where('id', $source)->value('remaining_package_quantity'));
    }

    public function test_report_records_real_delivery_without_fabricating_vehicle(): void
    {
        $this->createCustomerReportUnit('斤');
        $f = $this->fixture('瓶'); $report = $f['report'];
        self::assertSame('ready', $report['delivery_arrangement']['status']);
        self::assertSame('', $report['delivery_arrangement']['plate_number']);
        $weighted = CustomerReportLogic::saveProcessingWeights(['id' => $report['id'], 'version' => $report['version'], 'idempotency_key' => 'counter-facts',
            'groups' => [['id' => $report['items'][0]['processing_groups'][0]['id'],
                'net_weight_input' => ['value' => '8', 'unit' => '斤'],
                'quantity_facts' => [['unit_id' => $f['count'], 'quantity' => '5']]]]]);
        self::assertNotFalse($weighted, CustomerReportLogic::getError());
        $event = $this->deliverMeasuredReport($weighted, 'counter-delivery');
        self::assertSame('report_handoff', $event['event_type']);
        self::assertSame('95.0000', WarehouseSkuBalanceService::onHand($f['warehouse'], $f['sku']));
    }


    public function test_legacy_goods_and_sku_base_units_cannot_change_quantity_meaning(): void
    {
        $f = $this->fixture();
        Db::name('goods_units_binding')->where('goods_id', $f['goods'])->delete();
        self::assertFalse(\app\api\jxc\logic\GoodsUnitLogic::edit(['id' => $f['base'], 'measure_type' => 'count', 'quantity_precision' => 0]));
        Db::name('goods')->where('id', $f['goods'])->update(['unit_id' => 0]);
        self::assertFalse(\app\api\jxc\logic\GoodsUnitLogic::edit(['id' => $f['base'], 'measure_type' => 'count', 'quantity_precision' => 0]));
    }


    public function test_packaging_source_does_not_round_indivisible_single_package(): void
    {
        $this->prepareLegacyOperatingStore();
        $f = $this->fixture('斤', '0');
        $rule = (int)Db::name('goods_unit_conversion_rule')->insertGetId(['tenant_id' => self::TENANT_ID, 'goods_id' => $f['goods'], 'sku_id' => $f['sku'],
            'supplier_id' => 0, 'from_unit_id' => $f['count'], 'to_unit_id' => $f['base'], 'from_unit_name' => '把', 'to_unit_name' => '斤', 'ratio' => '0.333330', 'status' => 1]);
        self::assertTrue(StockService::inbound($f['warehouse'], $f['goods'], '3.3333', 1, 'supply', 'package-precision', '', $f['sku']));
        $flow = (int)Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->where('sku_id', $f['sku'])->max('id');
        $source = Db::transaction(fn() => GoodsPackagingSourceService::recordInbound($flow, $rule, '10', $f['count'], true));
        $this->expectException(\DomainException::class);
        GoodsPackagingSourceService::verify(['source_id' => $source, 'unit_id' => $f['count'], 'quantity' => '1', 'intact' => true], $f['report']['items'][0]);
    }

    public function test_pricing_weight_conversion_rejects_precision_loss(): void
    {
        $kg = $this->createCustomerReportUnit('公斤');
        self::assertSame('0.3330', \app\api\jxc\logic\TradeQuantityService::weightFromJin('0.6660', $kg));
        $this->expectException(\DomainException::class);
        \app\api\jxc\logic\TradeQuantityService::weightFromJin('0.6661', $kg);
    }
}
