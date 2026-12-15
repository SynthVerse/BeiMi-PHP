<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\CustomerReportLogic;
use app\api\jxc\logic\DeliveryQuantityFacts;
use PHPUnit\Framework\TestCase;
use tests\support\IsolatedDatabaseGuard;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

/** 履约分组数量、终态同步与 V2 动作回归；只允许既有隔离测试库。 */
final class FulfillmentProcessConsistencyTest extends TestCase
{
    use CustomerReportTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $connection = config('database.connections.' . config('database.default'));
        self::assertTrue(IsolatedDatabaseGuard::acceptsConnection($connection), '必须是 127.0.0.1:3307 / chengxing_test_* 隔离库');
        $this->prepareCustomerReportRequestContext();
        $this->ensureCustomerReportTables();
        $this->cleanCustomerReportData();
        $this->createCustomerReportUnit('件');
    }

    protected function tearDown(): void
    {
        $this->cleanCustomerReportData();
        parent::tearDown();
    }

    public function test_v2_authorized_administrator_has_a_reachable_fulfillment_change_action(): void
    {
        $unit = $this->createCustomerReportUnit('瓶');
        $goods = $this->createCustomerReportGoods('审计 V2 商品', 'AUDIT-V2-ACTIONS', '瓶');
        $sku = $this->customerReportSkuId($goods);
        Db::name('goods')->where('id', $goods)->update(['unit_id' => $unit]);
        Db::name('goods_sku')->where('id', $sku)->update(['base_unit_id' => $unit, 'base_unit_name' => '瓶']);
        Db::name('goods_units_binding')->insert([
            'tenant_id' => self::TENANT_ID, 'goods_id' => $goods, 'unit_id' => $unit,
            'unit_name' => '瓶', 'is_base_unit' => 1, 'status' => 1,
        ]);
        $warehouse = $this->createCustomerReportWarehouse('审计 V2 仓');
        self::assertNotFalse(WarehouseSkuBalanceForGoodsTestAdapter::inbound($warehouse, $goods, '5'));
        $report = CustomerReportLogic::submit([
            'quantity_contract_version' => 2, 'main_customer_id' => $this->createCustomer('审计 V2 客户'),
            'delivery_date' => date('Y-m-d'), 'delivery_arrangement' => ['delivery_method' => 'self_delivery'],
            'idempotency_key' => 'audit-v2-change-actions',
            'items' => [[
                'goods_id' => $goods, 'sku_id' => $sku, 'warehouse_id' => $warehouse,
                'unit_id' => $unit, 'unit_name' => '瓶', 'order_qty' => '5', 'price_status' => 'unpriced',
            ]],
        ]);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        self::assertSame(2, (int)Db::name('customer_report_item')->where('id', $report['items'][0]['id'])->value('quantity_contract_version'));
        try {
            DeliveryQuantityFacts::prepare([
                'idempotency_key' => 'audit-v2-no-selected-groups',
                'items' => [['report_item_id' => (int)$report['items'][0]['id'], 'facts_version' => 1]],
            ]);
            self::fail('V2 新交付请求不能省略实际交付子组');
        } catch (\DomainException $e) {
            self::assertStringContainsString('明确选择', $e->getMessage());
        }
        $actions = $report['items'][0]['fulfillment_actions'];
        self::assertTrue($actions['reduce_item']['allowed']);
        self::assertTrue($actions['mark_undelivered']['allowed']);
        self::assertArrayNotHasKey('tasks', $report['task_group']);
    }
}
