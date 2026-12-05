<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\CustomerReportLogic;
use app\api\jxc\logic\FulfillmentTaskLogic;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

final class DeliveryArrangementChangeTest extends TestCase
{
    use CustomerReportTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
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

    public function test_change_updates_current_remainder_without_modifying_historical_delivery_and_records_audit(): void
    {
        $fixture = $this->arrangementFixture();
        $oldArrangement = $fixture['report']['delivery_arrangement'];
        $eventId = (int)Db::name('fulfillment_delivery_event')->insertGetId([
            'tenant_id' => self::TENANT_ID,
            'report_id' => $fixture['report_id'],
            'task_id' => 0,
            'delivery_method' => 'customer_vehicle',
            'delivery_arrangement_snapshot' => json_encode($oldArrangement, JSON_UNESCAPED_UNICODE),
            'event_type' => 'customer_handoff',
            'status' => 'completed',
            'idempotency_key' => 'arrangement-change-delivered-fact',
            'request_fingerprint' => hash('sha256', 'arrangement-change-delivered-fact'),
            'handoff_note' => '首批已按原车交付',
            'exception_reason' => '',
            'second_confirmed' => 0,
            'operator_id' => self::ADMIN_ID,
            'delivered_time' => time(),
            'create_time' => time(),
            'update_time' => time(),
        ]);
        Db::name('customer_report_item')->where('id', $fixture['item_id'])->update([
            'final_actual_weight' => '10.00',
            'fulfilled_base_qty' => '4.00',
            'fulfillment_status' => 'partially_delivered_pending',
            'update_time' => time(),
        ]);
        Db::name('customer_report')->where('id', $fixture['report_id'])->update([
            'status' => 'partially_delivered_pending',
            'update_time' => time(),
        ]);

        $result = FulfillmentTaskLogic::changeDeliveryArrangement([
            'report_id' => $fixture['report_id'],
            'version' => $fixture['version'],
            'delivery_date' => '2026-08-11',
            'delivery_arrangement' => [
                'source_vehicle_id' => $fixture['alternate_vehicle_id'],
                'sort_time_override' => '07:15',
            ],
            'reason' => '原车临时故障，剩余六件改由备用车配送',
        ]);

        self::assertNotFalse($result, FulfillmentTaskLogic::getError());
        self::assertSame($fixture['version'] + 1, (int)$result['report']['version']);
        self::assertSame('2026-08-11', $result['report']['delivery_arrangement']['delivery_date']);
        self::assertSame('粤B67890', $result['report']['delivery_arrangement']['plate_number']);
        self::assertSame('07:15', $result['report']['delivery_arrangement']['earliest_delivery_time']);
        self::assertSame('06:30', $result['report']['delivery_arrangement']['vehicle_sort_time']);

        $eventSnapshot = json_decode((string)Db::name('fulfillment_delivery_event')
            ->where('id', $eventId)->value('delivery_arrangement_snapshot'), true);
        self::assertSame('粤A12345', $eventSnapshot['plate_number']);
        self::assertSame('2026-08-10', $eventSnapshot['delivery_date']);

        self::assertArrayNotHasKey('tasks', $result['task_group']);

        $audit = Db::name('audit_log')->where('tenant_id', self::TENANT_ID)
            ->where('module', 'customer_report')->where('action', 'delivery_arrangement_change')
            ->where('target_id', $fixture['report_id'])->find();
        self::assertNotEmpty($audit);
        self::assertSame(self::ADMIN_ID, (int)$audit['admin_id']);
        self::assertSame('原车临时故障，剩余六件改由备用车配送', $audit['remark']);
        self::assertSame('粤A12345', json_decode((string)$audit['before_data'], true)['delivery_arrangement']['plate_number']);
        self::assertSame('粤B67890', json_decode((string)$audit['after_data'], true)['delivery_arrangement']['plate_number']);

        $detail = CustomerReportLogic::detail(['id' => $fixture['report_id']]);
        self::assertNotFalse($detail, CustomerReportLogic::getError());
        self::assertSame('粤B67890', $detail['delivery_arrangement']['plate_number']);
        self::assertSame('2026-08-11', $detail['delivery_date']);
        self::assertSame($fixture['version'] + 1, (int)$detail['version']);
    }

    public function test_change_rejects_stale_version_no_diff_and_missing_reason_without_fake_audit(): void
    {
        $fixture = $this->arrangementFixture();
        $changed = FulfillmentTaskLogic::changeDeliveryArrangement([
            'report_id' => $fixture['report_id'],
            'version' => $fixture['version'],
            'delivery_date' => '2026-08-10',
            'delivery_arrangement' => [
                'source_vehicle_id' => $fixture['original_vehicle_id'],
                'sort_time_override' => '07:00',
            ],
            'reason' => '本单改为七点排序',
        ]);
        self::assertNotFalse($changed, FulfillmentTaskLogic::getError());
        $auditCount = Db::name('audit_log')->where('tenant_id', self::TENANT_ID)
            ->where('module', 'customer_report')->where('action', 'delivery_arrangement_change')->count();

        self::assertFalse(FulfillmentTaskLogic::changeDeliveryArrangement([
            'report_id' => $fixture['report_id'],
            'version' => $fixture['version'],
            'delivery_date' => '2026-08-10',
            'delivery_arrangement' => ['source_vehicle_id' => $fixture['alternate_vehicle_id']],
            'reason' => '并发旧版本',
        ]));
        self::assertSame('报货单版本已变化，请刷新后重试', FulfillmentTaskLogic::getError());

        self::assertFalse(FulfillmentTaskLogic::changeDeliveryArrangement([
            'report_id' => $fixture['report_id'],
            'version' => $fixture['version'] + 1,
            'delivery_date' => '2026-08-10',
            'delivery_arrangement' => [
                'source_vehicle_id' => $fixture['original_vehicle_id'], 'sort_time_override' => '07:00',
            ],
            'reason' => '没有实际变化',
        ]));
        self::assertSame('送货安排没有实际变化', FulfillmentTaskLogic::getError());

        self::assertFalse(FulfillmentTaskLogic::changeDeliveryArrangement([
            'report_id' => $fixture['report_id'],
            'version' => $fixture['version'] + 1,
            'delivery_date' => '2026-08-11',
            'delivery_arrangement' => ['source_vehicle_id' => $fixture['alternate_vehicle_id']],
            'reason' => '   ',
        ]));
        self::assertSame('请填写本次送货安排变更原因', FulfillmentTaskLogic::getError());
        self::assertSame($auditCount, Db::name('audit_log')->where('tenant_id', self::TENANT_ID)
            ->where('module', 'customer_report')->where('action', 'delivery_arrangement_change')->count());

        Db::name('customer_delivery_vehicle')->where('id', $fixture['original_vehicle_id'])
            ->update(['earliest_delivery_time' => '08:30', 'plate_number' => '粤A33333']);
        $cleared = FulfillmentTaskLogic::changeDeliveryArrangement([
            'report_id' => $fixture['report_id'],
            'version' => $fixture['version'] + 1,
            'delivery_date' => '2026-08-10',
            'delivery_arrangement' => ['source_vehicle_id' => $fixture['original_vehicle_id'], 'sort_time_override' => ''],
            'reason' => '恢复本单原有车辆时间',
        ]);
        self::assertNotFalse($cleared, FulfillmentTaskLogic::getError());
        self::assertSame('05:30', $cleared['report']['delivery_arrangement']['earliest_delivery_time']);
        self::assertSame('粤A12345', $cleared['report']['delivery_arrangement']['plate_number']);
    }

    public function test_change_requires_control_permission_and_rejects_completed_or_cancelled_facts(): void
    {
        $fixture = $this->arrangementFixture();
        request()->adminInfo = ['root' => 0, 'tenant_id' => self::TENANT_ID];
        request()->adminId = 0;
        request()->userId = 0;
        self::assertFalse(FulfillmentTaskLogic::changeDeliveryArrangement($this->changePayload($fixture)));
        self::assertSame('没有执行该操作的权限', FulfillmentTaskLogic::getError());

        $this->prepareCustomerReportRequestContext();
        foreach (['completed', 'cancelled'] as $status) {
            Db::name('customer_report')->where('id', $fixture['report_id'])->update(['status' => $status]);
            self::assertFalse(FulfillmentTaskLogic::changeDeliveryArrangement($this->changePayload($fixture)));
            self::assertSame('已完成或已取消的报货单不能变更送货安排', FulfillmentTaskLogic::getError());
        }
    }

    public function test_change_rejects_report_without_undelivered_remainder(): void
    {
        $fixture = $this->arrangementFixture();
        Db::name('customer_report_item')->where('id', $fixture['item_id'])->update([
            'final_actual_weight' => '10.00',
            'fulfilled_base_qty' => '10.00',
            'fulfillment_status' => 'delivered',
        ]);

        self::assertFalse(FulfillmentTaskLogic::changeDeliveryArrangement($this->changePayload($fixture)));
        self::assertSame('当前没有可变更安排的未交付余量', FulfillmentTaskLogic::getError());
    }

    public function test_migration_backfills_existing_delivery_events_with_the_pre_change_arrangement(): void
    {
        $fixture = $this->arrangementFixture();
        $eventId = (int)Db::name('fulfillment_delivery_event')->insertGetId([
            'tenant_id' => self::TENANT_ID,
            'report_id' => $fixture['report_id'],
            'task_id' => 0,
            'delivery_method' => 'customer_vehicle',
            'delivery_arrangement_snapshot' => null,
            'event_type' => 'customer_handoff',
            'status' => 'completed',
            'idempotency_key' => 'arrangement-migration-' . uniqid(),
            'request_fingerprint' => hash('sha256', uniqid('migration', true)),
            'handoff_note' => '',
            'exception_reason' => '',
            'second_confirmed' => 0,
            'operator_id' => self::ADMIN_ID,
            'delivered_time' => time(),
            'create_time' => time(),
            'update_time' => time(),
        ]);

        $migration = dirname(__DIR__, 2) . '/database/migrations/20260930_000005_delivery_arrangement_change.sql';
        $this->runStatements($this->prepareMigration((string)file_get_contents($migration)));

        $snapshot = json_decode((string)Db::name('fulfillment_delivery_event')
            ->where('id', $eventId)->value('delivery_arrangement_snapshot'), true);
        self::assertSame('report_handoff', $snapshot['delivery_method']);
        self::assertSame('2026-08-10', $snapshot['delivery_date']);
        self::assertSame('粤A12345', $snapshot['plate_number']);
    }

    public function test_public_route_controller_and_validation_scene_are_exposed(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertStringContainsString(
            "Route::post('jxc/tasks/change_delivery_arrangement', 'jxc.FulfillmentTask/changeDeliveryArrangement')",
            (string)file_get_contents($root . '/app/api/route/jxc.php')
        );
        self::assertStringContainsString(
            'public function changeDeliveryArrangement()',
            (string)file_get_contents($root . '/app/api/jxc/controller/FulfillmentTaskController.php')
        );
        self::assertStringContainsString(
            'sceneChangeDeliveryArrangement',
            (string)file_get_contents($root . '/app/api/jxc/validate/FulfillmentTaskValidate.php')
        );
    }

    /** @return array<string,mixed> */
    private function arrangementFixture(): array
    {
        $customerId = $this->createCustomer('换车测试客户');
        $originalVehicleId = (int)Db::name('customer_delivery_vehicle')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'customer_id' => $customerId,
            'earliest_delivery_time' => '05:30', 'plate_number' => '粤A12345',
        ]);
        $alternateVehicleId = (int)Db::name('customer_delivery_vehicle')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'customer_id' => $customerId,
            'earliest_delivery_time' => '06:30', 'plate_number' => '粤B67890',
        ]);
        $goodsId = $this->createCustomerReportGoods('换车测试鱼', 'ARRANGE-CHANGE');
        $warehouseId = $this->createCustomerReportWarehouse('换车测试仓');
        $unitId = (int)Db::name('goods_unit')->where(['tenant_id' => self::TENANT_ID, 'name' => '件'])->value('id');
        $skuId = $this->customerReportSkuId($goodsId);
        Db::name('goods')->where('id', $goodsId)->update(['unit_id' => $unitId]);
        Db::name('goods_sku')->where('id', $skuId)->update(['base_unit_id' => $unitId, 'base_unit_name' => '件']);
        Db::name('goods_units_binding')->insert([
            'tenant_id' => self::TENANT_ID, 'goods_id' => $goodsId, 'unit_id' => $unitId,
            'unit_name' => '件', 'is_base_unit' => 1, 'status' => 1,
        ]);
        $payload = [
            'main_customer_id' => $customerId,
            'delivery_date' => '2026-08-10',
            'idempotency_key' => 'arrangement-change-' . uniqid(),
            'items' => [[
                'goods_id' => $goodsId, 'sku_id' => $skuId, 'warehouse_id' => $warehouseId,
                'unit_id' => $unitId, 'unit_name' => '件', 'order_qty' => '10', 'price_status' => 'unpriced',
            ]],
            'delivery_arrangement' => ['source_vehicle_id' => $originalVehicleId],
        ];
        $report = CustomerReportLogic::submit($payload);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        self::assertSame(0, Db::name('fulfillment_task')->where('tenant_id', self::TENANT_ID)
            ->where('report_id', (int)$report['id'])->count());
        return [
            'report' => $report,
            'original_vehicle_id' => $originalVehicleId,
            'alternate_vehicle_id' => $alternateVehicleId,
            'report_id' => (int)$report['id'],
            'item_id' => (int)$report['items'][0]['id'],
            'version' => (int)$report['version'],
        ];
    }

    /** @param array<string,mixed> $fixture @return array<string,mixed> */
    private function changePayload(array $fixture): array
    {
        return [
            'report_id' => (int)$fixture['report_id'],
            'version' => (int)$fixture['version'],
            'delivery_date' => '2026-08-11',
            'delivery_arrangement' => ['source_vehicle_id' => $fixture['alternate_vehicle_id']],
            'reason' => '测试不可变边界',
        ];
    }
}
