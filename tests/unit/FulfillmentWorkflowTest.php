<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\CustomerReportBatchLogic;
use app\api\jxc\logic\FulfillmentChangeLogic;
use app\api\jxc\logic\CustomerReportLogic;
use app\api\jxc\logic\DeliveryInventoryLogic;
use app\api\jxc\logic\FulfillmentClock;
use app\api\jxc\logic\FulfillmentTaskLogic;
use app\api\jxc\logic\GoodsDimensionLogic;
use app\api\jxc\logic\NegativeInventoryLogic;
use app\api\jxc\logic\SalesOrderLogic;
use app\api\jxc\logic\StockService;
use app\api\jxc\logic\ThirdPartyDriverLogic;
use app\api\jxc\logic\WarehouseSkuBalanceService;
use tests\unit\WarehouseSkuBalanceForGoodsTestAdapter as WarehouseGoodsBalanceService;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

final class FulfillmentWorkflowTest extends TestCase
{
    use CustomerReportTestSupport { fulfillmentPayload as supportFulfillmentPayload; }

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
        FulfillmentClock::freezeForTesting(null);
        $this->cleanCustomerReportData();
        parent::tearDown();
    }

    public function test_report_batch_enforces_processing_supplement_date_tenant_and_manual_end_boundaries(): void
    {
        $customerId = $this->createCustomer('批次边界客户');
        $goodsId = $this->createCustomerReportGoods('批次桂鱼', 'TASK-BATCH');
        $warehouseId = $this->createCustomerReportWarehouse('批次仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '10.00'));

        $batchRequest = ['delivery_date' => '2026-08-10', 'idempotency_key' => 'batch-boundary-1'];
        $batch = CustomerReportBatchLogic::start($batchRequest);
        self::assertNotFalse($batch, CustomerReportBatchLogic::getError());
        self::assertSame('open', $batch['status']);
        self::assertSame((int)$batch['id'], (int)CustomerReportBatchLogic::start($batchRequest)['id']);
        $differentBatchReplay = $batchRequest;
        $differentBatchReplay['delivery_date'] = '2026-08-11';
        self::assertFalse(CustomerReportBatchLogic::start($differentBatchReplay));
        self::assertSame('幂等键已用于不同的报货批次', CustomerReportBatchLogic::getError());
        self::assertFalse(CustomerReportBatchLogic::end(['id' => $batch['id'], 'version' => $batch['version']]));
        self::assertSame('只有处理中的报货批次可以结束', CustomerReportBatchLogic::getError());

        $normal = $this->fulfillmentPayload($customerId, $goodsId, $warehouseId, 'batch-normal-1', '1', '');
        $normal['batch_id'] = (int)$batch['id'];
        $normalReport = CustomerReportLogic::submit($normal);
        self::assertNotFalse($normalReport, CustomerReportLogic::getError());
        self::assertSame(0, (int)$normalReport['is_supplement']);
        self::assertSame((int)$batch['id'], (int)$normalReport['batch_id']);

        $processRequest = ['id' => $batch['id'], 'version' => $batch['version']];
        $processing = CustomerReportBatchLogic::process($processRequest);
        self::assertNotFalse($processing, CustomerReportBatchLogic::getError());
        self::assertSame('processing', $processing['status']);
        self::assertSame((int)$processing['version'], (int)CustomerReportBatchLogic::process($processRequest)['version']);

        $ordinaryAfterProcessing = $normal;
        $ordinaryAfterProcessing['idempotency_key'] = 'batch-normal-too-late';
        self::assertFalse(CustomerReportLogic::submit($ordinaryAfterProcessing));
        self::assertSame('报货批次已开始处理，新增需求必须作为补报提交', CustomerReportLogic::getError());

        $supplement = $normal;
        $supplement['idempotency_key'] = 'batch-supplement-1';
        $supplement['is_supplement'] = 1;
        $supplement['supplement_for_report_id'] = (int)$normalReport['id'];
        $supplementReport = CustomerReportLogic::submit($supplement);
        self::assertNotFalse($supplementReport, CustomerReportLogic::getError());
        self::assertSame(1, (int)$supplementReport['is_supplement']);
        self::assertSame((int)$batch['id'], (int)$supplementReport['batch_id']);
        self::assertSame((int)$normalReport['id'], (int)$supplementReport['supplement_for_report_id']);
        self::assertSame(1, Db::name('audit_log')->where('tenant_id', self::TENANT_ID)
            ->where('module', 'customer_report')->where('action', 'supplement')
            ->where('target_id', (int)$supplementReport['id'])->count());
        self::assertSame((int)$supplementReport['id'], (int)CustomerReportLogic::submit($supplement)['id']);

        $identityEdit = $supplement;
        unset($identityEdit['idempotency_key']);
        $identityEdit['id'] = (int)$supplementReport['id'];
        $identityEdit['version'] = (int)$supplementReport['version'];
        $identityEdit['is_supplement'] = 0;
        $identityEdit['delivery_date'] = '2026-08-11';
        $identityEdit['items'][0]['client_line_id'] = (int)$supplementReport['items'][0]['id'];
        $editedSupplement = CustomerReportLogic::edit($identityEdit);
        self::assertNotFalse($editedSupplement, CustomerReportLogic::getError());
        self::assertSame(1, (int)$editedSupplement['is_supplement']);
        self::assertSame('2026-08-10', $editedSupplement['delivery_date']);
        self::assertSame((int)$batch['id'], (int)$editedSupplement['batch_id']);

        $otherBatch = CustomerReportBatchLogic::start([
            'delivery_date' => '2026-08-10', 'idempotency_key' => 'batch-boundary-other',
        ]);
        self::assertNotFalse($otherBatch, CustomerReportBatchLogic::getError());
        $otherNormal = $normal;
        $otherNormal['batch_id'] = (int)$otherBatch['id'];
        $otherNormal['idempotency_key'] = 'batch-normal-other';
        self::assertNotFalse(CustomerReportLogic::submit($otherNormal), CustomerReportLogic::getError());
        $otherProcessing = CustomerReportBatchLogic::process([
            'id' => $otherBatch['id'], 'version' => $otherBatch['version'],
        ]);
        self::assertNotFalse($otherProcessing, CustomerReportBatchLogic::getError());
        $wrongOriginalBatch = $supplement;
        $wrongOriginalBatch['batch_id'] = (int)$otherProcessing['id'];
        $wrongOriginalBatch['idempotency_key'] = 'batch-supplement-wrong-original-batch';
        self::assertFalse(CustomerReportLogic::submit($wrongOriginalBatch));
        self::assertSame('补报必须进入原报货单所属批次', CustomerReportLogic::getError());

        $otherCustomerId = $this->createCustomer('批次另一收货客户');
        $wrongCustomer = $supplement;
        $wrongCustomer['idempotency_key'] = 'batch-supplement-wrong-customer';
        $wrongCustomer['main_customer_id'] = $otherCustomerId;
        $wrongCustomer['items'][0]['delivery_customer_id'] = $otherCustomerId;
        self::assertFalse(CustomerReportLogic::submit($wrongCustomer));
        self::assertSame('补报必须沿用原报货单的主客户和实际收货客户', CustomerReportLogic::getError());

        $wrongDate = $supplement;
        $wrongDate['idempotency_key'] = 'batch-supplement-wrong-date';
        $wrongDate['delivery_date'] = '2026-08-11';
        self::assertFalse(CustomerReportLogic::submit($wrongDate));
        self::assertSame('报货单送货日期必须与报货批次一致', CustomerReportLogic::getError());

        $missingBatch = $supplement;
        $missingBatch['idempotency_key'] = 'batch-supplement-missing-batch';
        unset($missingBatch['batch_id']);
        self::assertFalse(CustomerReportLogic::submit($missingBatch));
        self::assertSame('补报必须进入原报货批次', CustomerReportLogic::getError());

        $this->prepareCustomerReportRequestContext(self::OTHER_TENANT_ID);
        self::assertFalse(CustomerReportBatchLogic::detail(['id' => (int)$batch['id']]));
        self::assertFalse(CustomerReportBatchLogic::process([
            'id' => (int)$batch['id'], 'version' => (int)$processing['version'],
        ]));
        $guessedBatch = $supplement;
        $guessedBatch['idempotency_key'] = 'batch-supplement-cross-tenant';
        self::assertFalse(CustomerReportLogic::submit($guessedBatch));
        self::assertSame('主客户不存在或已停用', CustomerReportLogic::getError());
        $this->prepareCustomerReportRequestContext();

        $endRequest = ['id' => $processing['id'], 'version' => $processing['version']];
        $ended = CustomerReportBatchLogic::end($endRequest);
        self::assertNotFalse($ended, CustomerReportBatchLogic::getError());
        self::assertSame('ended', $ended['status']);
        self::assertSame((int)$ended['version'], (int)CustomerReportBatchLogic::end($endRequest)['version']);

        $afterEnd = $supplement;
        $afterEnd['idempotency_key'] = 'batch-supplement-after-end';
        self::assertFalse(CustomerReportLogic::submit($afterEnd));
        self::assertSame('报货批次已结束，不能继续报货', CustomerReportLogic::getError());
    }

    public function test_customer_report_batch_migration_is_safe_to_replay(): void
    {
        $root = dirname(__DIR__, 2);
        $migration = $this->prepareMigration((string)file_get_contents(
            $root . '/database/migrations/20260818_000001_customer_report_batch_and_cancellation.sql'
        ));

        $this->runStatements($migration);
        $this->runStatements($migration);

        self::assertSame(1, Db::query("SHOW COLUMNS FROM `la_customer_report` LIKE 'batch_id'") !== [] ? 1 : 0);
        self::assertSame(1, Db::query("SHOW COLUMNS FROM `la_customer_report` LIKE 'supplement_for_report_id'") !== [] ? 1 : 0);
        self::assertSame(1, Db::query("SHOW COLUMNS FROM `la_customer_report` LIKE 'cancellation_reason'") !== [] ? 1 : 0);
        self::assertSame(1, Db::query("SHOW INDEX FROM `la_customer_report` WHERE Key_name = 'idx_tenant_customer_report_batch'") !== [] ? 1 : 0);
        self::assertSame(1, Db::query("SHOW INDEX FROM `la_customer_report` WHERE Key_name = 'idx_tenant_customer_report_supplement_source'") !== [] ? 1 : 0);
    }

    public function test_self_delivery_negative_inventory_migration_is_safe_to_replay(): void
    {
        $root = dirname(__DIR__, 2);
        $migration = $this->prepareMigration((string)file_get_contents(
            $root . '/database/migrations/20260818_000003_self_delivery_negative_inventory.sql'
        ));
        $this->runStatements($migration);
        $this->runStatements($migration);

        foreach ([
            'la_fulfillment_delivery_event', 'la_fulfillment_delivery_item',
            'la_negative_inventory_attribution', 'la_negative_inventory_todo',
            'la_negative_inventory_action', 'la_negative_inventory_setting',
        ] as $table) {
            self::assertNotEmpty(Db::query("SHOW TABLES LIKE '{$table}'"));
        }
        self::assertNotEmpty(Db::query("SHOW COLUMNS FROM `la_sales_order` LIKE 'settlement_status'"));
        self::assertNotEmpty(Db::query("SHOW COLUMNS FROM `la_sales_order` LIKE 'cost_status'"));
        self::assertNotEmpty(Db::query("SHOW COLUMNS FROM `la_sales_order` LIKE 'profit_status'"));
        self::assertEmpty(Db::query("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='la_warehouse_sku_balance' AND CONSTRAINT_NAME='chk_warehouse_sku_on_hand_non_negative'"));
    }

    public function test_delivery_variants_migration_is_safe_to_replay(): void
    {
        $root = dirname(__DIR__, 2);
        $migration = $this->prepareMigration((string)file_get_contents(
            $root . '/database/migrations/20260819_000002_delivery_variants.sql'
        ));
        $this->runStatements($migration);
        $this->runStatements($migration);

        foreach (['la_third_party_driver', 'la_fulfillment_delivery_loss', 'la_fulfillment_delivery_remainder'] as $table) {
            self::assertNotEmpty(Db::query("SHOW TABLES LIKE '{$table}'"));
        }
        foreach (['driver_id', 'driver_snapshot', 'actual_handoff_time', 'delivery_outcome'] as $column) {
            self::assertNotEmpty(Db::query("SHOW COLUMNS FROM `la_fulfillment_delivery_event` LIKE '{$column}'"));
        }
        foreach (['loss_weight', 'undelivered_weight', 'remaining_action'] as $column) {
            self::assertNotEmpty(Db::query("SHOW COLUMNS FROM `la_fulfillment_delivery_item` LIKE '{$column}'"));
        }
    }

    public function test_cancelled_report_idempotency_replay_does_not_revive_tasks(): void
    {
        $customerId = $this->createCustomer('取消回放客户');
        $goodsId = $this->createCustomerReportGoods('海鲈鱼', 'TASK-CANCEL');
        $warehouseId = $this->createCustomerReportWarehouse('取消回放仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '2.00'));
        $payload = $this->fulfillmentPayload($customerId, $goodsId, $warehouseId, 'task-cancel-replay', '1', '杀好');
        $submitted = CustomerReportLogic::submit($payload);
        self::assertNotFalse($submitted, CustomerReportLogic::getError());
        self::assertFalse(CustomerReportLogic::cancel(['id' => $submitted['id'], 'version' => $submitted['version']]));
        self::assertSame('取消报货单必须填写原因', CustomerReportLogic::getError());
        $cancelRequest = ['id' => $submitted['id'], 'version' => $submitted['version'], 'reason' => '客户临时取消'];
        $cancelled = CustomerReportLogic::cancel($cancelRequest);
        self::assertNotFalse($cancelled, CustomerReportLogic::getError());
        self::assertSame('客户临时取消', $cancelled['cancellation_reason']);
        self::assertSame(self::ADMIN_ID, (int)$cancelled['cancelled_by']);
        self::assertGreaterThan(0, (int)$cancelled['cancelled_time']);
        $audit = Db::name('audit_log')->where('tenant_id', self::TENANT_ID)
            ->where('module', 'customer_report')->where('action', 'cancel')->where('target_id', (int)$submitted['id'])->find();
        self::assertNotEmpty($audit);
        self::assertSame(self::ADMIN_ID, (int)$audit['admin_id']);
        self::assertSame('客户临时取消', $audit['remark']);
        self::assertSame('客户临时取消', json_decode((string)$audit['after_data'], true)['cancellation_reason']);
        $replayedCancel = CustomerReportLogic::cancel($cancelRequest);
        self::assertNotFalse($replayedCancel, CustomerReportLogic::getError());
        self::assertSame((int)$cancelled['version'], (int)$replayedCancel['version']);
        self::assertSame(1, Db::name('audit_log')->where('tenant_id', self::TENANT_ID)
            ->where('module', 'customer_report')->where('action', 'cancel')->where('target_id', (int)$submitted['id'])->count());
        $conflictingReplay = $cancelRequest;
        $conflictingReplay['reason'] = '改写取消原因';
        self::assertFalse(CustomerReportLogic::cancel($conflictingReplay));
        self::assertSame('报货单已取消，取消请求与已保存事实不一致', CustomerReportLogic::getError());
        $replayed = CustomerReportLogic::submit($payload);
        self::assertNotFalse($replayed, CustomerReportLogic::getError());
        self::assertSame('cancelled', $replayed['status']);
        self::assertSame(0, Db::name('fulfillment_task')->where('report_id', (int)$submitted['id'])->whereNotIn('status', ['cancelled', 'recovered', 'ready_to_bill', 'completed'])->count());
    }

    public function test_undelivered_is_explicit_idempotent_and_never_uses_zero_final_weight(): void
    {
        $customerId = $this->createCustomer('未交货客户');
        $goodsId = $this->createCustomerReportGoods('缺货龙虾', 'TASK-UNDELIVERED');
        $warehouseId = $this->createCustomerReportWarehouse('未交货仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '2.00'));
        $report = CustomerReportLogic::submit($this->fulfillmentPayload(
            $customerId, $goodsId, $warehouseId, 'task-undelivered', '2', '活鱼打包'
        ));
        self::assertNotFalse($report, CustomerReportLogic::getError());
        $itemId = (int)$report['items'][0]['id'];
        $request = [
            'report_item_id' => $itemId, 'reason_code' => 'shortage', 'reason' => '供应商最终无法补齐',
            'idempotency_key' => 'undelivered-1',
        ];
        $undelivered = FulfillmentChangeLogic::markUndelivered($request);
        self::assertNotFalse($undelivered, FulfillmentChangeLogic::getError());
        self::assertSame('undelivered', $undelivered['item']['fulfillment_status']);
        self::assertSame('0.0000', (string)$undelivered['item']['final_actual_weight']);
        self::assertSame('0.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
        self::assertSame(0, Db::name('fulfillment_task')->where('report_item_id', $itemId)->where('status', '<>', 'cancelled')->count());
        $groupId = (int)$report['task_group']['id'];
        self::assertSame('completed', (string)Db::name('fulfillment_task_group')->where('id', $groupId)->value('status'));
        self::assertSame('fulfilled_undelivered', (string)Db::name('customer_report')->where('id', (int)$report['id'])->value('status'));
        self::assertSame((int)$undelivered['change']['id'], (int)FulfillmentChangeLogic::markUndelivered($request)['change']['id']);
        $conflict = $request;
        $conflict['reason_code'] = 'damage';
        self::assertFalse(FulfillmentChangeLogic::markUndelivered($conflict));
        self::assertSame('幂等键已用于不同的履约变更', FulfillmentChangeLogic::getError());
    }

    public function test_concurrent_reduction_with_one_idempotency_key_applies_inventory_once(): void
    {
        $customerId = $this->createCustomer('并发减量客户');
        $goodsId = $this->createCustomerReportGoods('并发减量鱼', 'TASK-CONCURRENT-REDUCE');
        $warehouseId = $this->createCustomerReportWarehouse('并发减量仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '3.00'));
        $report = CustomerReportLogic::submit($this->fulfillmentPayload(
            $customerId, $goodsId, $warehouseId, 'task-concurrent-reduce-report', '3', '杀好'
        ));
        self::assertNotFalse($report, CustomerReportLogic::getError());
        $itemId = (int)$report['items'][0]['id'];
        $change = [
            'report_item_id' => $itemId, 'new_expected_base_qty' => '2.00',
            'processed_reduction_qty' => '0.00', 'processed_disposition' => '',
            'reason' => '并发幂等减量', 'idempotency_key' => 'concurrent-reduce-one-key',
        ];
        $paths = [];
        $startPath = tempnam(sys_get_temp_dir(), 'fulfillment-change-start-');
        unlink($startPath);
        try {
            $processes = [];
            for ($worker = 0; $worker < 2; $worker++) {
                $inputPath = tempnam(sys_get_temp_dir(), 'fulfillment-change-input-');
                $outputPath = tempnam(sys_get_temp_dir(), 'fulfillment-change-output-');
                $paths[] = $inputPath;
                $paths[] = $outputPath;
                file_put_contents($inputPath, json_encode([
                    'tenant_id' => self::TENANT_ID, 'admin_id' => self::ADMIN_ID, 'change' => $change,
                ], JSON_UNESCAPED_UNICODE));
                $command = escapeshellarg(PHP_BINARY) . ' '
                    . escapeshellarg(dirname(__DIR__) . '/fixtures/fulfillment_change_worker.php') . ' '
                    . escapeshellarg($inputPath) . ' ' . escapeshellarg($outputPath) . ' ' . escapeshellarg($startPath);
                $processes[] = [proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes, $outputPath];
            }
            usleep(100_000);
            touch($startPath);
            foreach ($processes as $index => [$process, $pipes]) {
                self::assertIsResource($process);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $processes[$index][3] = $stdout;
                $processes[$index][4] = $stderr;
                self::assertSame(0, proc_close($process), '并发减量进程失败：stdout=' . $stdout . '; stderr=' . $stderr);
            }
            $responses = array_map(static function (array $process): array {
                $response = json_decode((string)file_get_contents($process[2]), true) ?: [];
                $response['_stdout'] = (string)($process[3] ?? '');
                $response['_stderr'] = (string)($process[4] ?? '');
                return $response;
            }, $processes);
            $diagnostic = json_encode($responses, JSON_UNESCAPED_UNICODE);
            self::assertNotEmpty($responses[0]['result'], $diagnostic);
            self::assertNotEmpty($responses[1]['result'], $diagnostic);
            self::assertSame(
                (int)$responses[0]['result']['change']['id'],
                (int)$responses[1]['result']['change']['id'],
                $diagnostic
            );
            self::assertSame(1, Db::name('fulfillment_item_change')->where('idempotency_key', 'concurrent-reduce-one-key')->count());
            self::assertSame('2.0000', (string)Db::name('customer_report_item')->where('id', $itemId)->value('expected_base_qty'));
            self::assertSame('2.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
        } finally {
            if (is_file($startPath)) { unlink($startPath); }
            foreach ($paths as $path) { if (is_file($path)) { unlink($path); } }
        }
    }

    public function test_reduction_rolls_back_inventory_item_and_change_when_audit_fails(): void
    {
        $customerId = $this->createCustomer('减量回滚客户');
        $goodsId = $this->createCustomerReportGoods('减量回滚鱼', 'TASK-REDUCE-ROLLBACK');
        $warehouseId = $this->createCustomerReportWarehouse('减量回滚仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '3.00'));
        $report = CustomerReportLogic::submit($this->fulfillmentPayload(
            $customerId, $goodsId, $warehouseId, 'task-reduce-rollback', '3', '杀好'
        ));
        self::assertNotFalse($report, CustomerReportLogic::getError());
        $itemId = (int)$report['items'][0]['id'];
        Db::execute('RENAME TABLE `la_audit_log` TO `la_audit_log_forced_failure`');
        try {
            self::assertFalse(FulfillmentChangeLogic::reduceItem([
                'report_item_id' => $itemId, 'new_expected_base_qty' => '2.00',
                'processed_reduction_qty' => '0.00', 'processed_disposition' => '',
                'reason' => '强制审计失败验证回滚', 'idempotency_key' => 'reduce-rollback-1',
            ]));
        } finally {
            Db::execute('RENAME TABLE `la_audit_log_forced_failure` TO `la_audit_log`');
        }
        self::assertSame('3.0000', (string)Db::name('customer_report_item')->where('id', $itemId)->value('expected_base_qty'));
        self::assertSame('3.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
        self::assertSame(0, Db::name('fulfillment_item_change')->where('report_item_id', $itemId)->count());
    }

    public function test_unweighed_processing_group_blocks_delivery_confirmation(): void
    {
        $customerId = $this->createCustomer('异常门禁客户');
        $goodsId = $this->createCustomerReportGoods('海鲈鱼', 'TASK-EXCEPTION-GATE-A');
        $otherGoodsId = $this->createCustomerReportGoods('金鲳鱼', 'TASK-EXCEPTION-GATE-B');
        $warehouseId = $this->createCustomerReportWarehouse('异常门禁仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '1.00'));
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $otherGoodsId, '1.00'));
        $payload = $this->fulfillmentPayload($customerId, $goodsId, $warehouseId, 'task-exception-gate', '1', '杀好');
        $payload['items'][] = array_merge($payload['items'][0], [
            'goods_id' => $otherGoodsId,
            'processing_requirement' => '按老板习惯处理',
            'processing' => '按老板习惯处理',
            'line_remark' => '按老板习惯处理',
        ]);
        $report = CustomerReportLogic::submit($payload);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        $groups = Db::name('customer_report_processing_group')->where('report_id', $report['id'])->order('id')->select()->toArray();
        self::assertCount(2, $groups);
        self::assertFalse(CustomerReportLogic::saveProcessingWeights([
            'id' => $report['id'], 'version' => $report['version'],
            'groups' => [['id' => $groups[0]['id'], 'final_actual_weight' => '1.00']],
        ]));
        self::assertStringContainsString('全部加工组', CustomerReportLogic::getError());
        self::assertNull(Db::name('customer_report_item')->where('id', $report['items'][0]['id'])->value('final_actual_weight'));
        $deliveryId = (int)Db::name('fulfillment_task')->where('report_id', (int)$report['id'])->whereLike('source_key', '%:delivery')->value('id');
        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $deliveryId, 'event_type' => 'customer_handoff', 'idempotency_key' => 'unweighed-delivery',
        ]));
        self::assertSame(0, Db::name('fulfillment_delivery_event')->where('report_id', $report['id'])->count());
    }

    public function test_self_delivery_handoff_uses_final_weight_and_attributes_true_negative_stock_once(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-negative-once', '1.20', '1.50');

        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $fixture['delivery_task_id'],
            'event_type' => 'vehicle_departed',
            'idempotency_key' => 'delivery-vehicle-is-not-handoff',
        ]));
        self::assertSame('1.2000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame(0, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->count());

        $params = [
            'task_id' => $fixture['delivery_task_id'],
            'event_type' => 'customer_handoff',
            'handoff_note' => '客户本人现场签收',
            'idempotency_key' => 'delivery-negative-once-event',
            'items' => $fixture['delivery_items'],
        ];
        $first = DeliveryInventoryLogic::confirmSelfDelivery($params);
        self::assertNotFalse($first, DeliveryInventoryLogic::getError());
        self::assertSame('completed', $first['status']);
        self::assertSame('1.5000', $first['items'][0]['actual_delivery_weight']);
        self::assertSame('0.3000', $first['items'][0]['negative_qty']);
        self::assertSame('-0.3000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame(1, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)
            ->where('order_type', 'sales_delivery')->where('quantity', '1.5000')->count());

        $attribution = Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->find();
        self::assertNotEmpty($attribution);
        self::assertSame((int)$fixture['report_id'], (int)$attribution['report_id']);
        self::assertSame((int)$fixture['report_item_id'], (int)$attribution['report_item_id']);
        self::assertSame((int)$fixture['warehouse_id'], (int)$attribution['warehouse_id']);
        self::assertSame((int)$fixture['sku_id'], (int)$attribution['sku_id']);
        self::assertSame('0.3000', (string)$attribution['negative_qty']);
        self::assertGreaterThan(0, (int)$attribution['sales_order_id']);
        self::assertSame('sale_outbound', (string)$attribution['source_type']);
        self::assertSame(1, Db::name('negative_inventory_todo')->where('attribution_id', (int)$attribution['id'])
            ->where('status', 'open')->where('assignee_scope', 'highest_privilege')->count());
        self::assertSame('pending', (string)Db::name('sales_order')->where('id', (int)$attribution['sales_order_id'])->value('settlement_status'));
        self::assertSame('1.5000', (string)Db::name('order_goods')->where('order_id', (int)$attribution['sales_order_id'])
            ->where('source_line_id', (int)$fixture['report_item_id'])->value('base_quantity'));

        $replayed = DeliveryInventoryLogic::confirmSelfDelivery($params);
        self::assertNotFalse($replayed, DeliveryInventoryLogic::getError());
        self::assertSame((int)$first['id'], (int)$replayed['id']);
        self::assertSame(1, Db::name('fulfillment_delivery_event')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(1, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->where('order_type', 'sales_delivery')->count());
        self::assertSame(1, Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->count());

        $conflict = $params;
        $conflict['handoff_note'] = '同一幂等键的不同交付事实';
        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery($conflict));
        self::assertSame('同一幂等键不能提交不同的交付事实', DeliveryInventoryLogic::getError());
    }

    public function test_sale_above_threshold_commits_once_and_creates_difference_todo(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-threshold', '1.00', '1.40');
        Db::name('goods')->where('id', $fixture['goods_id'])->update(['cost' => '10.00']);
        Db::name('negative_inventory_setting')->insert([
            'tenant_id' => self::TENANT_ID,
            'quantity_threshold' => '99.0000',
            'amount_threshold' => '1.00',
            'create_time' => time(),
            'update_time' => time(),
        ]);
        $params = [
            'task_id' => $fixture['delivery_task_id'],
            'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-threshold-event', 'items' => $fixture['delivery_items'],
        ];

        self::assertNotFalse(DeliveryInventoryLogic::confirmSelfDelivery($params), DeliveryInventoryLogic::getError());
        self::assertSame('4.00', (string)Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->value('negative_amount'));
    }

    public function test_self_delivery_below_reserved_weight_releases_excess_without_creating_negative_todo(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-release-excess', '1.00', '0.60');
        $delivered = DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-release-excess-event',
        ]);
        self::assertNotFalse($delivered, DeliveryInventoryLogic::getError());
        self::assertSame('0.6000', $delivered['items'][0]['actual_delivery_weight']);
        self::assertSame('0.6000', $delivered['items'][0]['reservation_consumed_qty']);
        self::assertSame('0.4000', $delivered['items'][0]['reservation_released_qty']);
        self::assertSame('0.0000', $delivered['items'][0]['negative_qty']);
        self::assertSame('0.4000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame(0, Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(0, Db::name('negative_inventory_todo')->where('tenant_id', self::TENANT_ID)->count());
        $reservation = Db::name('customer_report_reservation')->where('report_item_id', $fixture['report_item_id'])->find();
        self::assertSame('0.6000', (string)$reservation['consumed_base_qty']);
        self::assertSame('0.4000', (string)$reservation['released_base_qty']);
    }

    public function test_self_delivery_attributes_negative_available_stock_reserved_by_another_order(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-other-reservation', '2.00', '1.50', reserveFirst: '1.0000');
        self::assertSame('0.0000', WarehouseSkuBalanceService::available($fixture['warehouse_id'], $fixture['sku_id']));

        $delivered = DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-other-reservation-event', 'items' => $fixture['delivery_items'],
        ]);
        self::assertNotFalse($delivered, DeliveryInventoryLogic::getError());
        self::assertSame('0.5000', $delivered['items'][0]['negative_qty']);
        self::assertSame('0.5000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame('1.0000', WarehouseSkuBalanceService::reserved($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame('-0.5000', WarehouseSkuBalanceService::available($fixture['warehouse_id'], $fixture['sku_id']));

        $source = Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->find();
        self::assertSame('0.5000', (string)$source['negative_qty']);
        self::assertNotFalse(NegativeInventoryLogic::resolve([
            'version' => 1,
            'id' => (int)$source['id'], 'action' => 'wait_inbound',
            'reason' => '等待其他订单占用库存补回', 'idempotency_key' => 'other-reservation-wait',
        ]), NegativeInventoryLogic::getError());
        self::assertTrue(StockService::inbound(
            $fixture['warehouse_id'], $fixture['goods_id'], '0.5000', 77882,
            'supply', 'SUP-OTHER-RESERVATION', '后续入库补平负可用量', $fixture['sku_id']
        ));
        self::assertSame('0.0000', WarehouseSkuBalanceService::available($fixture['warehouse_id'], $fixture['sku_id']));
        $after = Db::name('negative_inventory_attribution')->where('id', (int)$source['id'])->find();
        self::assertSame('0.0000', $after['remaining_qty']);
        self::assertSame('cost_pending', $after['resolution_status']);
        self::assertSame('open', Db::name('negative_inventory_todo')->where('attribution_id', $source['id'])->value('status'));
    }

    public function test_later_delivery_reservation_release_audits_and_offsets_an_earlier_negative_source(): void
    {
        $customerId = $this->createCustomer('跨订单释放预留客户');
        $goodsId = $this->createCustomerReportGoods('跨订单释放预留商品', 'DELIVERY-RELEASE-OFFSET');
        $warehouseId = $this->createCustomerReportWarehouse('跨订单释放预留仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '2.00'));
        $first = $this->selfDeliveryFixtureForCatalog(
            $customerId, $goodsId, $warehouseId, 'delivery-release-offset-a', '1.50'
        );
        $second = $this->selfDeliveryFixtureForCatalog(
            $customerId, $goodsId, $warehouseId, 'delivery-release-offset-b', '0.50'
        );
        self::assertSame('2.0000', WarehouseSkuBalanceService::reserved($warehouseId, $first['sku_id']));
        self::assertSame('0.0000', WarehouseSkuBalanceService::available($warehouseId, $first['sku_id']));

        $firstDelivery = DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $first['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-release-offset-event-a',
        ]);
        self::assertNotFalse($firstDelivery, DeliveryInventoryLogic::getError());
        self::assertSame('0.5000', $firstDelivery['items'][0]['negative_qty']);
        $source = Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->find();
        self::assertSame('0.5000', (string)$source['remaining_qty']);
        self::assertSame('-0.5000', WarehouseSkuBalanceService::available($warehouseId, $first['sku_id']));

        $secondDelivery = DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $second['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-release-offset-event-b',
        ]);
        self::assertNotFalse($secondDelivery, DeliveryInventoryLogic::getError());
        self::assertSame('0.0000', $secondDelivery['items'][0]['negative_qty']);
        self::assertSame('0.0000', WarehouseSkuBalanceService::available($warehouseId, $first['sku_id']));
        $resolved = Db::name('negative_inventory_attribution')->where('id', (int)$source['id'])->find();
        self::assertSame('0.5000', (string)$resolved['negative_qty'], '不可覆盖原负库存来源数量');
        self::assertSame('0.0000', (string)$resolved['remaining_qty']);
        self::assertSame('resolved', (string)$resolved['resolution_status']);
        self::assertSame('closed', (string)Db::name('negative_inventory_todo')
            ->where('attribution_id', (int)$source['id'])->value('status'));
        self::assertSame(1, Db::name('negative_inventory_action')->where('attribution_id', (int)$source['id'])
            ->where('action_type', 'reservation_release_offset')->where('quantity', '0.5000')->count());
    }

    public function test_same_delivery_event_offsets_an_earlier_same_sku_line_before_finishing(): void
    {
        $customerId = $this->createCustomer('同事件同 SKU 客户');
        $goodsId = $this->createCustomerReportGoods('同事件同 SKU 商品', 'DELIVERY-SAME-EVENT-SKU');
        $warehouseId = $this->createCustomerReportWarehouse('同事件同 SKU 仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '2.00'));
        $payload = $this->fulfillmentPayload(
            $customerId, $goodsId, $warehouseId, 'delivery-same-event-sku-report', '1', '杀好'
        );
        $payload['items'][] = $payload['items'][0];
        $report = CustomerReportLogic::submit($payload);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        self::assertCount(2, $report['items']);
        $this->finishProcessingGroups($report, [(int)$report['items'][0]['id'] => '1.50', (int)$report['items'][1]['id'] => '0.50']);
        $deliveryTask = Db::name('fulfillment_task')->where('tenant_id', self::TENANT_ID)
            ->where('report_id', (int)$report['id'])
            ->where('source_key', 'report:' . (int)$report['id'] . ':delivery')->find();
        self::assertNotEmpty($deliveryTask);
        self::assertNotSame('blocked', (string)$deliveryTask['status']);
        Db::name('negative_inventory_setting')->insert([
            'tenant_id' => self::TENANT_ID,
            'quantity_threshold' => '0.1000',
            'amount_threshold' => '0.10',
            'create_time' => time(),
            'update_time' => time(),
        ]);

        $delivery = DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => (int)$deliveryTask['id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-same-event-sku-event',
        ]);
        self::assertNotFalse($delivery, DeliveryInventoryLogic::getError());
        self::assertSame(['0.5000', '0.0000'], array_column($delivery['items'], 'negative_qty'));
        self::assertSame('0.0000', WarehouseSkuBalanceService::available(
            $warehouseId, (int)$report['items'][0]['sku_id']
        ));
        $source = Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->find();
        self::assertSame('0.5000', (string)$source['negative_qty']);
        self::assertSame('0.0000', (string)$source['remaining_qty']);
        self::assertSame('resolved', (string)$source['resolution_status']);
        self::assertSame('closed', (string)Db::name('negative_inventory_todo')
            ->where('attribution_id', (int)$source['id'])->value('status'));
        self::assertSame(1, Db::name('negative_inventory_action')->where('attribution_id', (int)$source['id'])
            ->where('action_type', 'reservation_release_offset')->where('quantity', '0.5000')->count());
    }

    public function test_delivery_business_failure_rolls_back_the_event_and_all_side_effects(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-existing-formal-order', '1.00', '1.00');
        $report = Db::name('customer_report')->where('id', $fixture['report_id'])->find();
        $now = time();
        Db::name('sales_order')->insert([
            'tenant_id' => self::TENANT_ID,
            'order_sn' => 'SO-FORMAL-BEFORE-DELIVERY',
            'customer_id' => (int)$report['main_customer_id'],
            'customer_name' => (string)$report['main_customer_name'],
            'warehouse_id' => $fixture['warehouse_id'],
            'order_money' => '10.00',
            'order_pay_money' => '0.00',
            'order_arrears_money' => '10.00',
            'datetimesingle' => $now,
            'source_type' => 'customer_report',
            'source_id' => $fixture['report_id'],
            'source_version' => 1,
            'settlement_status' => 'formal',
            'cost_status' => 'confirmed',
            'profit_status' => 'accurate',
            'status' => 1,
            'admin_id' => self::ADMIN_ID,
            'create_time' => $now,
            'update_time' => $now,
        ]);

        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-existing-formal-order-event',
        ]));
        self::assertSame('该报货单已存在正式销售单，不能重复交付出库', DeliveryInventoryLogic::getError());
        self::assertSame(0, Db::name('fulfillment_delivery_event')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(0, Db::name('fulfillment_delivery_item')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(0, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)
            ->where('order_type', 'sales_delivery')->count());
        self::assertSame('1.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame('1.0000', WarehouseSkuBalanceService::reserved($fixture['warehouse_id'], $fixture['sku_id']));
    }

    public function test_concurrent_same_delivery_key_returns_one_event_and_one_inventory_side_effect(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-concurrent', '1.00', '1.20');
        $delivery = [
            'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
            'handoff_note' => '并发确认同一次客户交接', 'idempotency_key' => 'delivery-concurrent-event',
            'items' => [[
                'report_item_id' => $fixture['report_item_id'],
                'actual_delivery_weight' => '1.2000',
                'loss_weight' => '0.0000',
                'remaining_action' => 'none',
            ]],
        ];
        $paths = [];
        $startPath = tempnam(sys_get_temp_dir(), 'delivery-start-');
        unlink($startPath);
        try {
            $processes = [];
            for ($worker = 0; $worker < 2; $worker++) {
                $inputPath = tempnam(sys_get_temp_dir(), 'delivery-input-');
                $outputPath = tempnam(sys_get_temp_dir(), 'delivery-output-');
                $paths[] = $inputPath;
                $paths[] = $outputPath;
                file_put_contents($inputPath, json_encode([
                    'tenant_id' => self::TENANT_ID, 'admin_id' => self::ADMIN_ID, 'delivery' => $delivery,
                ], JSON_UNESCAPED_UNICODE));
                $command = escapeshellarg(PHP_BINARY) . ' '
                    . escapeshellarg(dirname(__DIR__) . '/fixtures/delivery_inventory_worker.php') . ' '
                    . escapeshellarg($inputPath) . ' ' . escapeshellarg($outputPath) . ' ' . escapeshellarg($startPath);
                $processes[] = [proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes, $outputPath];
            }
            usleep(100_000);
            touch($startPath);
            foreach ($processes as $index => [$process, $pipes]) {
                self::assertIsResource($process);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $processes[$index][3] = $stdout;
                $processes[$index][4] = $stderr;
                self::assertSame(0, proc_close($process), '并发交付进程失败：stdout=' . $stdout . '; stderr=' . $stderr);
            }
            $responses = array_map(static function (array $process): array {
                $response = json_decode((string)file_get_contents($process[2]), true) ?: [];
                $response['_stdout'] = (string)($process[3] ?? '');
                $response['_stderr'] = (string)($process[4] ?? '');
                return $response;
            }, $processes);
            $diagnostic = json_encode($responses, JSON_UNESCAPED_UNICODE);
            self::assertNotEmpty($responses[0]['result'], $diagnostic);
            self::assertNotEmpty($responses[1]['result'], $diagnostic);
            self::assertSame((int)$responses[0]['result']['id'], (int)$responses[1]['result']['id'], $diagnostic);
            self::assertSame(1, Db::name('fulfillment_delivery_event')->where('tenant_id', self::TENANT_ID)->count());
            self::assertSame(1, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->where('order_type', 'sales_delivery')->count());
            self::assertSame(1, Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->count());
            self::assertSame('-0.2000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        } finally {
            if (is_file($startPath)) { unlink($startPath); }
            foreach ($paths as $path) { if (is_file($path)) { unlink($path); } }
        }
    }

    public function test_self_delivery_replay_ignores_server_generated_handoff_clock(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-clock-replay', '1.00', '1.00');
        $delivery = [
            'task_id' => $fixture['delivery_task_id'],
            'event_type' => 'customer_handoff',
            'handoff_note' => '同一客户交接跨服务端时钟重放',
            'idempotency_key' => 'delivery-clock-replay-event',
            'items' => [[
                'report_item_id' => $fixture['report_item_id'],
                'actual_delivery_weight' => '1.0000',
                'loss_weight' => '0.0000',
                'remaining_action' => 'none',
            ]],
        ];

        FulfillmentClock::freezeForTesting(1_776_729_600);
        $first = DeliveryInventoryLogic::confirmSelfDelivery($delivery);
        self::assertNotFalse($first, DeliveryInventoryLogic::getError());

        FulfillmentClock::freezeForTesting(1_776_729_605);
        $replayed = DeliveryInventoryLogic::confirmSelfDelivery($delivery);
        self::assertNotFalse($replayed, DeliveryInventoryLogic::getError());
        self::assertSame((int)$first['id'], (int)$replayed['id']);
        self::assertSame(1, Db::name('fulfillment_delivery_event')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(1, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)
            ->where('order_type', 'sales_delivery')->count());
    }

    public function test_two_reports_can_concurrently_create_one_missing_sku_balance_in_canonical_order(): void
    {
        $customerId = $this->createCustomer('无余额并发交付客户');
        $goodsId = $this->createCustomerReportGoods('无余额并发交付商品', 'DELIVERY-MISSING-BALANCE');
        $warehouseId = $this->createCustomerReportWarehouse('无余额并发交付仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '2.00'));
        $first = $this->selfDeliveryFixtureForCatalog(
            $customerId, $goodsId, $warehouseId, 'delivery-missing-balance-a', '0.40'
        );
        $second = $this->selfDeliveryFixtureForCatalog(
            $customerId, $goodsId, $warehouseId, 'delivery-missing-balance-b', '0.40'
        );
        self::assertSame($first['sku_id'], $second['sku_id']);
        // Model historical completed processing with no inventory reservation.
        // Removing the balance alone would leave impossible positive reservations.
        $reportIds = [$first['report_id'], $second['report_id']];
        foreach (['customer_report', 'customer_report_item', 'customer_report_reservation'] as $table) {
            $column = $table === 'customer_report' ? 'id' : 'report_id';
            Db::name($table)->where('tenant_id', self::TENANT_ID)->whereIn($column, $reportIds)->update(['reserved_base_qty' => '0.00']);
        }
        Db::name('warehouse_sku_balance')->where('tenant_id', self::TENANT_ID)->where('warehouse_id', $warehouseId)->where('sku_id', $first['sku_id'])->delete();
        self::assertSame(0, Db::name('warehouse_sku_balance')->where('tenant_id', self::TENANT_ID)
            ->where('warehouse_id', $warehouseId)->where('sku_id', $first['sku_id'])->count());

        $startPath = tempnam(sys_get_temp_dir(), 'delivery-missing-start-');
        unlink($startPath);
        $paths = [];
        try {
            $processes = [];
            foreach ([$first, $second] as $index => $fixture) {
                $inputPath = tempnam(sys_get_temp_dir(), 'delivery-missing-input-');
                $outputPath = tempnam(sys_get_temp_dir(), 'delivery-missing-output-');
                $paths[] = $inputPath;
                $paths[] = $outputPath;
                file_put_contents($inputPath, json_encode([
                    'tenant_id' => self::TENANT_ID,
                    'admin_id' => self::ADMIN_ID,
                    'delivery' => [
                        'task_id' => $fixture['delivery_task_id'],
                        'event_type' => 'customer_handoff',
                        'idempotency_key' => 'delivery-missing-balance-event-' . $index,
                    ],
                ], JSON_UNESCAPED_UNICODE));
                $command = escapeshellarg(PHP_BINARY) . ' '
                    . escapeshellarg(dirname(__DIR__) . '/fixtures/delivery_inventory_worker.php') . ' '
                    . escapeshellarg($inputPath) . ' ' . escapeshellarg($outputPath) . ' ' . escapeshellarg($startPath);
                $processes[] = [proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes, $outputPath];
            }
            usleep(100_000);
            touch($startPath);
            foreach ($processes as $index => [$process, $pipes]) {
                self::assertIsResource($process);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0, proc_close($process), '无余额并发交付失败：stdout=' . $stdout . '; stderr=' . $stderr);
                $response = json_decode((string)file_get_contents($processes[$index][2]), true) ?: [];
                self::assertNotEmpty($response['result'], json_encode($response, JSON_UNESCAPED_UNICODE));
            }
            self::assertSame(2, Db::name('fulfillment_delivery_event')->where('tenant_id', self::TENANT_ID)->count());
            self::assertSame(2, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)
                ->where('order_type', 'sales_delivery')->count());
            self::assertSame(2, Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->count());
            self::assertSame('-0.8000', WarehouseSkuBalanceService::onHand($warehouseId, $first['sku_id']));
            self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($warehouseId, $first['sku_id']));
            self::assertSame('-0.8000', WarehouseSkuBalanceService::available($warehouseId, $first['sku_id']));
        } finally {
            if (is_file($startPath)) { unlink($startPath); }
            foreach ($paths as $path) { if (is_file($path)) { unlink($path); } }
        }
    }

    public function test_waiting_negative_inventory_is_auto_offset_by_later_inbound_without_erasing_source(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-auto-offset', '1.00', '1.30');
        $delivery = DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-auto-offset-event', 'items' => $fixture['delivery_items'],
        ]);
        self::assertNotFalse($delivery, DeliveryInventoryLogic::getError());
        $attribution = Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->find();

        $waiting = NegativeInventoryLogic::resolve([
            'version' => 1,
            'id' => (int)$attribution['id'], 'action' => 'wait_inbound',
            'reason' => '等待当天采购到货', 'idempotency_key' => 'negative-wait-inbound',
        ]);
        self::assertNotFalse($waiting, NegativeInventoryLogic::getError());
        self::assertSame('waiting_inbound', $waiting['resolution_status']);

        self::assertTrue(StockService::inbound(
            $fixture['warehouse_id'], $fixture['goods_id'], '0.3000', 77881,
            'supply', 'SUP-AUTO-OFFSET', '采购到货自动补平负库存', $fixture['sku_id']
        ));
        $after = Db::name('negative_inventory_attribution')->where('id', (int)$attribution['id'])->find();
        self::assertSame('0.3000', (string)$after['negative_qty'], '负库存来源数量必须保持不可变');
        self::assertSame('0.0000', (string)$after['remaining_qty']);
        self::assertSame('cost_pending', (string)$after['resolution_status']);
        self::assertSame('0.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame(1, Db::name('negative_inventory_action')->where('attribution_id', (int)$attribution['id'])
            ->where('action_type', 'auto_offset')->where('quantity', '0.3000')->count());
        self::assertSame('open', (string)Db::name('negative_inventory_todo')->where('attribution_id', (int)$attribution['id'])->value('status'));
    }

    public function test_concurrent_same_negative_resolution_key_appends_one_action(): void
    {
        $fixture = $this->selfDeliveryFixture('negative-resolution-concurrent', '1.00', '1.20');
        self::assertNotFalse(DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'negative-resolution-source-event', 'items' => $fixture['delivery_items'],
        ]), DeliveryInventoryLogic::getError());
        $attributionId = (int)Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->value('id');
        $resolution = [
            'id' => $attributionId, 'version' => 1, 'action' => 'wait_inbound', 'reason' => '并发选择等待入库',
            'idempotency_key' => 'negative-resolution-concurrent-action',
        ];
        $paths = [];
        $startPath = tempnam(sys_get_temp_dir(), 'negative-start-');
        unlink($startPath);
        try {
            $processes = [];
            for ($worker = 0; $worker < 2; $worker++) {
                $inputPath = tempnam(sys_get_temp_dir(), 'negative-input-');
                $outputPath = tempnam(sys_get_temp_dir(), 'negative-output-');
                $paths[] = $inputPath;
                $paths[] = $outputPath;
                file_put_contents($inputPath, json_encode([
                    'tenant_id' => self::TENANT_ID, 'admin_id' => self::ADMIN_ID, 'resolution' => $resolution,
                ], JSON_UNESCAPED_UNICODE));
                $command = [PHP_BINARY, dirname(__DIR__) . '/fixtures/negative_inventory_worker.php', $inputPath, $outputPath, $startPath];
                $processes[] = [proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes, $outputPath];
            }
            usleep(100_000);
            touch($startPath);
            foreach ($processes as $index => [$process, $pipes]) {
                self::assertIsResource($process);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $processes[$index][3] = $stdout;
                $processes[$index][4] = $stderr;
                self::assertSame(0, proc_close($process), '并发负库存处理进程失败：stdout=' . $stdout . '; stderr=' . $stderr);
            }
            $responses = array_map(static function (array $process): array {
                $response = json_decode((string)file_get_contents($process[2]), true) ?: [];
                $response['_stdout'] = (string)($process[3] ?? '');
                $response['_stderr'] = (string)($process[4] ?? '');
                return $response;
            }, $processes);
            $diagnostic = json_encode($responses, JSON_UNESCAPED_UNICODE);
            self::assertNotEmpty($responses[0]['result'], $diagnostic);
            self::assertNotEmpty($responses[1]['result'], $diagnostic);
            self::assertSame('waiting_inbound', (string)$responses[0]['result']['resolution_status'], $diagnostic);
            self::assertSame('waiting_inbound', (string)$responses[1]['result']['resolution_status'], $diagnostic);
            self::assertSame(1, Db::name('negative_inventory_action')->where('tenant_id', self::TENANT_ID)
                ->where('idempotency_key', 'negative-resolution-concurrent-action')->count());
        } finally {
            if (is_file($startPath)) { unlink($startPath); }
            foreach ($paths as $path) { if (is_file($path)) { unlink($path); } }
        }
    }

    public function test_concurrent_regular_inbound_and_negative_resolution_share_one_lock_order(): void
    {
        $fixture = $this->selfDeliveryFixture('negative-inbound-lock-order', '1.00', '1.20');
        self::assertNotFalse(DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'negative-inbound-lock-source-event', 'items' => $fixture['delivery_items'],
        ]), DeliveryInventoryLogic::getError());
        $source = Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->find();
        self::assertNotFalse(NegativeInventoryLogic::resolve([
            'version' => 1,
            'id' => (int)$source['id'], 'action' => 'wait_inbound',
            'reason' => '并发锁序测试先等待入库', 'idempotency_key' => 'negative-inbound-lock-wait',
        ]), NegativeInventoryLogic::getError());

        $vendorId = Db::name('vendor')->insertGetId(['tenant_id' => self::TENANT_ID, 'supplier_name' => '并发补录供方']);
        $startPath = tempnam(sys_get_temp_dir(), 'negative-inbound-start-');
        unlink($startPath);
        $paths = [];
        try {
            $jobs = [
                [
                    'worker' => dirname(__DIR__) . '/fixtures/negative_inventory_worker.php',
                    'payload' => [
                        'tenant_id' => self::TENANT_ID, 'admin_id' => self::ADMIN_ID,
                        'resolution' => [
                            'id' => (int)$source['id'], 'version' => 2, 'action' => 'record_missing_inbound',
                            'vendor_id' => $vendorId, 'business_date' => date('Y-m-d'),
                            'quantity' => '0.1000', 'amount' => '3.00',
                            'reason' => '并发补录一半遗漏入库',
                            'idempotency_key' => 'negative-inbound-lock-manual',
                        ],
                    ],
                ],
                [
                    'worker' => dirname(__DIR__) . '/fixtures/stock_inbound_worker.php',
                    'payload' => [
                        'tenant_id' => self::TENANT_ID, 'admin_id' => self::ADMIN_ID,
                        'inbound' => [
                            'warehouse_id' => $fixture['warehouse_id'], 'goods_id' => $fixture['goods_id'],
                            'sku_id' => $fixture['sku_id'], 'quantity' => '0.1000', 'order_id' => 77883,
                            'order_type' => 'supply', 'order_sn' => 'SUP-LOCK-ORDER',
                            'remark' => '并发普通采购入库',
                        ],
                    ],
                ],
            ];
            $processes = [];
            foreach ($jobs as $job) {
                $inputPath = tempnam(sys_get_temp_dir(), 'negative-inbound-input-');
                $outputPath = tempnam(sys_get_temp_dir(), 'negative-inbound-output-');
                $paths[] = $inputPath;
                $paths[] = $outputPath;
                file_put_contents($inputPath, json_encode($job['payload'], JSON_UNESCAPED_UNICODE));
                $command = [PHP_BINARY, $job['worker'], $inputPath, $outputPath, $startPath];
                $processes[] = [proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes, $outputPath];
            }
            usleep(100_000);
            touch($startPath);
            foreach ($processes as $index => [$process, $pipes]) {
                self::assertIsResource($process);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0, proc_close($process), '锁序并发进程失败：stdout=' . $stdout . '; stderr=' . $stderr);
                $response = json_decode((string)file_get_contents($processes[$index][2]), true) ?: [];
                if ($index === 0 && empty($response['result'])) {
                    self::assertStringContainsString('新的处理记录', $response['error']);
                    $fresh = NegativeInventoryLogic::todos(['attribution_id' => (int)$source['id']])['lists'][0];
                    self::assertSame('0.1000', $fresh['remaining_qty']);
                    $response['result'] = NegativeInventoryLogic::resolve(array_replace($jobs[0]['payload']['resolution'],
                        ['version' => $fresh['version'], 'idempotency_key' => 'negative-inbound-lock-refreshed']));
                }
                self::assertNotEmpty($response['result'], json_encode($response, JSON_UNESCAPED_UNICODE));
            }
            $after = Db::name('negative_inventory_attribution')->where('id', (int)$source['id'])->find();
            self::assertSame('0.0000', (string)$after['remaining_qty']);
            self::assertSame('cost_pending', $after['resolution_status']);
            self::assertSame('open', Db::name('negative_inventory_todo')->where('attribution_id', $source['id'])->value('status'));
            self::assertSame('0.0000', WarehouseSkuBalanceService::available($fixture['warehouse_id'], $fixture['sku_id']));
            self::assertSame(1, Db::name('negative_inventory_action')->where('attribution_id', (int)$source['id'])
                ->where('action_type', 'record_missing_inbound')->count());
            self::assertSame(1, Db::name('negative_inventory_action')->where('attribution_id', (int)$source['id'])
                ->where('action_type', 'auto_offset')->count());
        } finally {
            if (is_file($startPath)) { unlink($startPath); }
            foreach ($paths as $path) { if (is_file($path)) { unlink($path); } }
        }
    }

    public function test_inventory_writeoff_is_audited_and_can_leave_profit_cost_pending(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-writeoff', '1.00', '1.25');
        self::assertNotFalse(DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-writeoff-event', 'items' => $fixture['delivery_items'],
        ]), DeliveryInventoryLogic::getError());
        $attribution = Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->find();

        $resolved = NegativeInventoryLogic::resolve([
            'version' => 1,
            'id' => (int)$attribution['id'], 'action' => 'inventory_writeoff',
            'quantity' => '0.2500', 'reason' => '复盘确认是称重与盘点差异',
            'cost_status' => 'pending', 'idempotency_key' => 'negative-writeoff-action',
        ]);
        self::assertNotFalse($resolved, NegativeInventoryLogic::getError());
        self::assertSame('cost_pending', $resolved['resolution_status']);
        self::assertSame('pending', $resolved['cost_status']);
        self::assertSame('0.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame('open', Db::name('negative_inventory_todo')->where('tenant_id', self::TENANT_ID)
            ->where('attribution_id', (int)$attribution['id'])->value('status'));
        self::assertSame(1, Db::name('negative_inventory_action')->where('attribution_id', (int)$attribution['id'])
            ->where('action_type', 'inventory_writeoff')->where('reason', '复盘确认是称重与盘点差异')->count());
        self::assertSame('cost_pending', (string)Db::name('sales_order')->where('id', (int)$attribution['sales_order_id'])->value('profit_status'));
        self::assertSame('pending', (string)Db::name('sales_order')->where('id', (int)$attribution['sales_order_id'])->value('cost_status'));

        $replayed = NegativeInventoryLogic::resolve([
            'version' => 1,
            'id' => (int)$attribution['id'], 'action' => 'inventory_writeoff',
            'quantity' => '0.2500', 'reason' => '复盘确认是称重与盘点差异',
            'cost_status' => 'pending', 'idempotency_key' => 'negative-writeoff-action',
        ]);
        self::assertNotFalse($replayed, NegativeInventoryLogic::getError());
        self::assertSame(1, Db::name('negative_inventory_action')->where('tenant_id', self::TENANT_ID)
            ->where('idempotency_key', 'negative-writeoff-action')->count());
    }

    public function test_retained_negative_inventory_can_later_be_closed_by_recording_missing_inbound(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-missing-inbound', '1.00', '1.20');
        self::assertNotFalse(DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-missing-inbound-event', 'items' => $fixture['delivery_items'],
        ]), DeliveryInventoryLogic::getError());
        $attribution = Db::name('negative_inventory_attribution')->where('tenant_id', self::TENANT_ID)->find();

        $retained = NegativeInventoryLogic::resolve([
            'version' => 1,
            'id' => (int)$attribution['id'], 'action' => 'retain',
            'reason' => '先保留负数等待采购单据核对', 'idempotency_key' => 'negative-retain-action',
        ]);
        self::assertNotFalse($retained, NegativeInventoryLogic::getError());
        self::assertSame('retained', $retained['resolution_status']);
        self::assertSame('-0.2000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));

        $vendorId = (int)Db::name('vendor')->insertGetId(['tenant_id' => self::TENANT_ID, 'supplier_name' => '补录采购供方']);
        $recorded = NegativeInventoryLogic::resolve([
            'version' => $retained['version'],
            'id' => (int)$attribution['id'], 'action' => 'record_missing_inbound',
            'vendor_id' => $vendorId, 'business_date' => date('Y-m-d'),
            'quantity' => '0.2000', 'amount' => '6.00', 'reason' => '补录漏记采购入库',
            'cost_status' => 'confirmed', 'idempotency_key' => 'negative-missing-inbound-action',
        ]);
        self::assertNotFalse($recorded, NegativeInventoryLogic::getError());
        self::assertSame('resolved', $recorded['resolution_status']);
        self::assertSame('confirmed', $recorded['cost_status']);
        self::assertSame('0.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame(1, Db::name('negative_inventory_action')->where('attribution_id', (int)$attribution['id'])
            ->where('action_type', 'record_missing_inbound')->where('amount', '6.00')->count());
        $arrival = Db::name('finance_purchase_arrival_line')->where('tenant_id', self::TENANT_ID)->where('vendor_id', $vendorId)->find();
        self::assertSame('6.00', $arrival['estimated_amount']);
        self::assertSame(1, Db::name('stock_flow')->where('order_type', 'finance_purchase_arrival')
            ->where('order_id', (int)$arrival['document_id'])->where('quantity', '0.2000')->count());
    }

    public function test_delivery_outbound_rolls_back_balance_order_flow_and_event_when_attribution_write_fails(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-rollback', '1.00', '1.20');
        Db::execute('ALTER TABLE `la_negative_inventory_attribution` ADD CONSTRAINT `chk_test_negative_attribution_fail` CHECK (`negative_qty` < 0)');
        try {
            self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery([
                'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
                'idempotency_key' => 'delivery-rollback-event',
            ]));
        } finally {
            Db::execute('ALTER TABLE `la_negative_inventory_attribution` DROP CONSTRAINT `chk_test_negative_attribution_fail`');
        }

        self::assertSame('1.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame('1.0000', WarehouseSkuBalanceService::reserved($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame(0, Db::name('fulfillment_delivery_event')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(0, Db::name('sales_order')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(0, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(0, Db::name('negative_inventory_todo')->where('tenant_id', self::TENANT_ID)->count());
    }

    public function test_delivery_confirmation_rejects_cross_tenant_ids_and_missing_electronic_permission(): void
    {
        $this->prepareLegacyOperatingStore(self::OTHER_TENANT_ID);
        $fixture = $this->selfDeliveryFixture('delivery-tenant-permission', '1.00', '1.00');
        $params = [
            'task_id' => $fixture['delivery_task_id'], 'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-tenant-permission-event',
        ];

        $this->prepareCustomerReportRequestContext(self::OTHER_TENANT_ID);
        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery($params));
        self::assertSame('送货任务不存在', DeliveryInventoryLogic::getError());

        $this->prepareCustomerReportRequestContext();
        request()->adminInfo = ['root' => 0];
        request()->adminId = 0;
        request()->userId = 0;
        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery($params));
        self::assertSame('没有执行该操作的电子权限', DeliveryInventoryLogic::getError());
        self::assertSame(0, Db::name('fulfillment_delivery_event')->where('tenant_id', self::TENANT_ID)->count());
        $this->prepareCustomerReportRequestContext();
    }

    /** Explicit persisted pre-group fixture; never used by new report submissions. */
    /** Persisted legacy bookkeeping task used only to exercise its retained completion API. */
    private function fulfillmentPayload(int $customerId, int $goodsId, int $warehouseId, string $key, string $quantity, string $processing): array
    {
        // These are explicit test-shop processes, not a production initial catalog.
        foreach ([
            ['purchase', '采购', 'inventory_shortage', 0],
            ['kill_fish', '杀鱼', 'report_selection', 10],
            ['live_pack', '活鱼打包', 'report_selection', 20],
            ['delivery', '送货', 'all_processing_completed', 30],
        ] as [$code, $name, $trigger, $sort]) {
            if (!Db::name('work_process')->where('tenant_id', self::TENANT_ID)->where('code', $code)->find()) {
                Db::name('work_process')->insert([
                    'tenant_id' => self::TENANT_ID, 'code' => $code, 'name' => $name,
                    'trigger_type' => $trigger, 'trigger_keywords' => '[]', 'sort' => $sort,
                    'is_enabled' => 1, 'is_system' => 0, 'create_time' => time(), 'update_time' => time(),
                ]);
            }
        }
        $payload = $this->supportFulfillmentPayload($customerId, $goodsId, $warehouseId, $key, $quantity, $processing);
        $codes = str_contains($processing, '活鱼打包') ? ['kill_fish', 'live_pack'] : ['kill_fish'];
        $payload['items'][0]['processing_groups'][0]['process_ids'] = array_map('intval', Db::name('work_process')
            ->where('tenant_id', self::TENANT_ID)->whereIn('code', $codes)
            ->order(['sort' => 'asc', 'id' => 'asc'])->column('id'));
        $payload['delivery_arrangement'] = ['delivery_method' => 'self_delivery'];
        return $payload;
    }

    public function test_third_party_delivery_requires_an_enabled_registered_driver_and_replays_one_fact(): void
    {
        $this->prepareLegacyOperatingStore(self::OTHER_TENANT_ID);
        $fixture = $this->selfDeliveryFixture('third-party-driver', '2.00', '2.00', 'third_party');
        $payload = [
            'task_id' => $fixture['delivery_task_id'],
            'driver_id' => 999999,
            'actual_handoff_time' => date('Y-m-d H:i:s'),
            'handoff_note' => '已交给第三方司机',
            'idempotency_key' => 'third-party-driver-handoff',
            'items' => [[
                'report_item_id' => $fixture['report_item_id'],
                'actual_delivery_weight' => '2.0000',
                'loss_weight' => '0.0000',
                'remaining_action' => 'none',
            ]],
        ];

        self::assertFalse(DeliveryInventoryLogic::confirmThirdPartyDelivery($payload));
        self::assertSame('第三方司机不存在或已停用', DeliveryInventoryLogic::getError());
        self::assertSame('2.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame(0, Db::name('fulfillment_delivery_event')->where('report_id', $fixture['report_id'])->count());

        $driver = ThirdPartyDriverLogic::save([
            'name' => '王师傅',
            'mobile' => '13800000088',
            'platform' => '货拉拉',
            'vehicle_no' => '辽A88888',
            'is_enabled' => 1,
        ]);
        self::assertNotFalse($driver, ThirdPartyDriverLogic::getError());
        $payload['driver_id'] = (int)$driver['id'];

        $this->prepareCustomerReportRequestContext(self::OTHER_TENANT_ID);
        self::assertFalse(DeliveryInventoryLogic::confirmThirdPartyDelivery($payload));
        self::assertSame('第三方司机不存在或已停用', DeliveryInventoryLogic::getError());
        $this->prepareCustomerReportRequestContext();

        $first = DeliveryInventoryLogic::confirmThirdPartyDelivery($payload);
        self::assertNotFalse($first, DeliveryInventoryLogic::getError());
        self::assertSame('third_party', (string)$first['delivery_method']);
        self::assertSame('third_party_driver_handoff', (string)$first['event_type']);
        self::assertSame((int)$driver['id'], (int)$first['driver_id']);
        self::assertSame('王师傅', (string)$first['driver']['name']);
        self::assertSame((int)$first['id'], (int)DeliveryInventoryLogic::confirmThirdPartyDelivery($payload)['id']);
        self::assertSame(1, Db::name('fulfillment_delivery_event')->where('report_id', $fixture['report_id'])->count());
        self::assertSame('0.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));

        $lossFixture = $this->selfDeliveryFixture('third-party-full-loss', '1.00', '1.00', 'third_party');
        $lossEvent = DeliveryInventoryLogic::confirmThirdPartyDelivery([
            'task_id' => $lossFixture['delivery_task_id'],
            'driver_id' => (int)$driver['id'],
            'handoff_note' => '交给司机前发现全部损坏，未发生实际交付',
            'idempotency_key' => 'third-party-full-loss-exception',
            'items' => [[
                'report_item_id' => $lossFixture['report_item_id'],
                'actual_delivery_weight' => '0.0000',
                'loss_weight' => '1.0000',
                'loss_package_count' => 1,
                'loss_reason' => '全部损坏，无法交给司机',
                'remaining_action' => 'none',
            ]],
        ]);
        self::assertNotFalse($lossEvent, DeliveryInventoryLogic::getError());
        self::assertSame('delivery_exception', (string)$lossEvent['event_type']);
        self::assertSame('handled_without_delivery', (string)$lossEvent['status']);
        self::assertSame('handled_without_delivery', (string)$lossEvent['delivery_outcome']);
        self::assertSame(0, (int)$lossEvent['actual_handoff_time']);
        self::assertSame(0, (int)$lossEvent['delivered_time']);
        self::assertSame('delivery_exception_completed', (string)Db::name('customer_report')
            ->where('id', $lossFixture['report_id'])->value('status'));
        self::assertSame(0, Db::name('sales_order')->where('source_id', $lossFixture['report_id'])->count());
        self::assertSame(1, Db::name('audit_log')->where('tenant_id', self::TENANT_ID)
            ->where('module', 'fulfillment_delivery')
            ->where('action', 'third_party_delivery_exception')
            ->where('target_id', (int)$lossEvent['id'])->count());
    }

    public function test_partial_delivery_keeps_the_remainder_pending_and_finishes_without_over_delivery(): void
    {
        $fixture = $this->selfDeliveryFixture('partial-resume', '3.00', '3.00');
        $firstPayload = [
            'task_id' => $fixture['delivery_task_id'],
            'event_type' => 'customer_handoff',
            'idempotency_key' => 'partial-resume-first',
            'items' => [[
                'report_item_id' => $fixture['report_item_id'],
                'actual_delivery_weight' => '1.0000',
                'loss_weight' => '0.0000',
                'remaining_action' => 'pending',
            ]],
        ];
        $first = DeliveryInventoryLogic::confirmSelfDelivery($firstPayload);
        self::assertNotFalse($first, DeliveryInventoryLogic::getError());
        self::assertSame('partial', (string)$first['delivery_outcome']);
        self::assertSame('2.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame('partially_delivered_pending', (string)Db::name('customer_report')->where('id', $fixture['report_id'])->value('status'));
        self::assertSame('partially_delivered_pending', (string)Db::name('customer_report_item')->where('id', $fixture['report_item_id'])->value('fulfillment_status'));
        self::assertNotSame('recovered', (string)Db::name('fulfillment_task')->where('id', $fixture['delivery_task_id'])->value('status'));

        $tooMuch = $firstPayload;
        $tooMuch['idempotency_key'] = 'partial-resume-too-much';
        $tooMuch['items'][0]['actual_delivery_weight'] = '3.0000';
        $tooMuch['items'][0]['remaining_action'] = 'none';
        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery($tooMuch));
        self::assertSame('本次交付、损耗和未交货数量不能超过该明细剩余数量', DeliveryInventoryLogic::getError());
        self::assertSame('2.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));

        $secondPayload = $firstPayload;
        $secondPayload['idempotency_key'] = 'partial-resume-second';
        $secondPayload['items'][0]['actual_delivery_weight'] = '2.0000';
        $secondPayload['items'][0]['remaining_action'] = 'none';
        $second = DeliveryInventoryLogic::confirmSelfDelivery($secondPayload);
        self::assertNotFalse($second, DeliveryInventoryLogic::getError());
        self::assertSame('partial_completed', (string)$second['delivery_outcome']);
        self::assertSame('partial_pending_settlement', (string)Db::name('customer_report')->where('id', $fixture['report_id'])->value('status'));
        self::assertSame('partially_delivered_completed', (string)Db::name('customer_report_item')->where('id', $fixture['report_item_id'])->value('fulfillment_status'));
        self::assertSame('3.0000', (string)Db::name('order_goods')->where('source_line_id', $fixture['report_item_id'])->value('base_quantity'));
        self::assertSame(2, Db::name('fulfillment_delivery_event')->where('report_id', $fixture['report_id'])->count());
        self::assertSame('0.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
    }

    public function test_transport_loss_is_separate_from_delivered_sales_quantity_and_failed_retry_rolls_back(): void
    {
        $fixture = $this->selfDeliveryFixture('transport-loss', '3.00', '3.00');
        $payload = [
            'task_id' => $fixture['delivery_task_id'],
            'event_type' => 'customer_handoff',
            'idempotency_key' => 'transport-loss-event',
            'items' => [[
                'report_item_id' => $fixture['report_item_id'],
                'actual_delivery_weight' => '2.0000',
                'loss_weight' => '1.0000',
                'loss_package_count' => 1,
                'loss_reason' => '',
                'remaining_action' => 'none',
            ]],
        ];
        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery($payload));
        self::assertSame('运输损耗必须填写损耗原因', DeliveryInventoryLogic::getError());
        self::assertSame('3.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame(0, Db::name('fulfillment_delivery_event')->where('report_id', $fixture['report_id'])->count());

        $payload['items'][0]['loss_reason'] = '送站途中包装破损，损耗 1 斤';
        $event = DeliveryInventoryLogic::confirmSelfDelivery($payload);
        self::assertNotFalse($event, DeliveryInventoryLogic::getError());
        self::assertSame('partial_completed', (string)$event['delivery_outcome']);
        self::assertSame('2.0000', (string)$event['items'][0]['actual_delivery_weight']);
        self::assertSame('1.0000', (string)$event['items'][0]['loss_weight']);
        self::assertSame('2.0000', (string)Db::name('order_goods')->where('source_line_id', $fixture['report_item_id'])->value('base_quantity'));
        self::assertSame('1.0000', (string)Db::name('fulfillment_delivery_loss')->where('report_item_id', $fixture['report_item_id'])->value('loss_weight'));
        self::assertSame(1, Db::name('stock_flow')->where('order_type', 'delivery_transport_loss')->where('order_id', (int)$event['id'])->count());
        self::assertSame('0.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
    }

    public function test_package_only_transport_loss_is_a_persisted_exception_without_weight_stock_flow(): void
    {
        $fixture = $this->selfDeliveryFixture('transport-package-loss', '2.00', '2.00');
        $payload = [
            'task_id' => $fixture['delivery_task_id'],
            'event_type' => 'customer_handoff',
            'idempotency_key' => 'transport-package-loss-event',
            'items' => [[
                'report_item_id' => $fixture['report_item_id'],
                'actual_delivery_weight' => '2.0000',
                'loss_weight' => '0.0000',
                'loss_package_count' => 1,
                'loss_reason' => '',
                'remaining_action' => 'none',
            ]],
        ];

        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery($payload));
        self::assertSame('运输损耗必须填写损耗原因', DeliveryInventoryLogic::getError());
        $payload['items'][0]['loss_reason'] = '外包装破损一包，货物重新合包后重量无损';
        $event = DeliveryInventoryLogic::confirmSelfDelivery($payload);
        self::assertNotFalse($event, DeliveryInventoryLogic::getError());
        self::assertSame('partial_completed', (string)$event['delivery_outcome']);
        $loss = Db::name('fulfillment_delivery_loss')->where('report_item_id', $fixture['report_item_id'])->find();
        self::assertNotEmpty($loss);
        self::assertSame('0.0000', (string)$loss['loss_weight']);
        self::assertSame(1, (int)$loss['loss_package_count']);
        self::assertSame(0, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)
            ->where('order_type', 'delivery_transport_loss')->count());
        self::assertSame('2.0000', (string)Db::name('order_goods')
            ->where('source_line_id', $fixture['report_item_id'])->value('base_quantity'));
    }

    public function test_full_loss_and_zero_delivery_undelivered_rows_do_not_create_empty_sales_orders(): void
    {
        $customerId = $this->createCustomer('全损耗与未交货客户');
        $goodsA = $this->createCustomerReportGoods('全损耗商品', 'DELIVERY-FULL-LOSS');
        $goodsB = $this->createCustomerReportGoods('零交付商品', 'DELIVERY-ZERO-UNDELIVERED');
        $warehouseA = $this->createCustomerReportWarehouse('全损耗仓');
        $warehouseB = $this->createCustomerReportWarehouse('零交付仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseA, $goodsA, '2.0000'));
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseB, $goodsB, '2.0000'));

        $payload = $this->fulfillmentPayload(
            $customerId, $goodsA, $warehouseA, 'delivery-non-sales-multi-warehouse', '2', '杀好'
        );
        $secondItem = $payload['items'][0];
        $secondItem['goods_id'] = $goodsB;
        $secondItem['warehouse_id'] = $warehouseB;
        $payload['items'][] = $secondItem;
        $report = CustomerReportLogic::submit($payload);
        self::assertNotFalse($report, CustomerReportLogic::getError());

        $weights = array_fill_keys(array_map('intval', array_column($report['items'], 'id')), '2.00');
        $this->finishProcessingGroups($report, $weights);
        $deliveryTask = Db::name('fulfillment_task')->where('tenant_id', self::TENANT_ID)
            ->where('report_id', (int)$report['id'])
            ->where('source_key', 'report:' . (int)$report['id'] . ':delivery')->find();
        self::assertNotEmpty($deliveryTask);

        $itemsByWarehouse = [];
        foreach ($report['items'] as $item) {
            $itemsByWarehouse[(int)$item['warehouse_id']] = $item;
        }
        $lossItem = $itemsByWarehouse[$warehouseA];
        $undeliveredItem = $itemsByWarehouse[$warehouseB];
        $event = DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => (int)$deliveryTask['id'],
            'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-non-sales-multi-warehouse-event',
            'items' => [[
                'report_item_id' => (int)$lossItem['id'],
                'actual_delivery_weight' => '0.0000',
                'loss_weight' => '2.0000',
                'loss_package_count' => 2,
                'loss_reason' => '运输途中全部损坏，无法交付',
                'remaining_action' => 'none',
            ], [
                'report_item_id' => (int)$undeliveredItem['id'],
                'actual_delivery_weight' => '0.0000',
                'loss_weight' => '0.0000',
                'remaining_action' => 'undelivered',
                'undelivered_reason_code' => 'customer_cancelled',
                'undelivered_reason' => '客户取消该商品，零交付关闭余量',
            ]],
        ]);

        self::assertNotFalse($event, DeliveryInventoryLogic::getError());
        self::assertSame('handled_without_delivery', (string)$event['delivery_outcome']);
        self::assertSame('delivery_exception', (string)$event['event_type']);
        self::assertSame('handled_without_delivery', (string)$event['status']);
        self::assertSame('delivery_exception_completed', (string)Db::name('customer_report')
            ->where('id', (int)$report['id'])->value('status'));
        self::assertSame(0, Db::name('sales_order')->where('source_id', (int)$report['id'])->count());
        self::assertSame(0, Db::name('order_goods')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame('2.0000', (string)Db::name('fulfillment_delivery_loss')
            ->where('report_item_id', (int)$lossItem['id'])->value('loss_weight'));
        self::assertSame('2.0000', (string)Db::name('fulfillment_delivery_remainder')
            ->where('report_item_id', (int)$undeliveredItem['id'])->value('quantity'));
        self::assertSame('0.0000', WarehouseSkuBalanceService::onHand($warehouseA, (int)$lossItem['sku_id']));
        self::assertSame('2.0000', WarehouseSkuBalanceService::onHand($warehouseB, (int)$undeliveredItem['sku_id']));
        self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($warehouseB, (int)$undeliveredItem['sku_id']));

        $undeliveredOnly = $this->selfDeliveryFixture('zero-delivery-undelivered-only', '1.00', '1.00');
        $undeliveredEvent = DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $undeliveredOnly['delivery_task_id'],
            'event_type' => 'customer_handoff',
            'idempotency_key' => 'zero-delivery-undelivered-only-event',
            'items' => [[
                'report_item_id' => $undeliveredOnly['report_item_id'],
                'actual_delivery_weight' => '0.0000',
                'loss_weight' => '0.0000',
                'remaining_action' => 'undelivered',
                'undelivered_reason_code' => 'customer_cancelled',
                'undelivered_reason' => '客户取消全部商品，未发生交接',
            ]],
        ]);
        self::assertNotFalse($undeliveredEvent, DeliveryInventoryLogic::getError());
        self::assertSame('delivery_exception', (string)$undeliveredEvent['event_type']);
        self::assertSame('handled_without_delivery', (string)$undeliveredEvent['status']);
        self::assertSame('undelivered', (string)Db::name('customer_report')
            ->where('id', $undeliveredOnly['report_id'])->value('status'));
        self::assertSame('undelivered', (string)Db::name('customer_report_item')
            ->where('id', $undeliveredOnly['report_item_id'])->value('fulfillment_status'));
        self::assertSame(0, Db::name('sales_order')->where('source_id', $undeliveredOnly['report_id'])->count());
    }

    public function test_loss_only_negative_inventory_is_visible_and_resolvable_without_a_sales_order(): void
    {
        $customerId = $this->createCustomer('损耗负库存客户');
        $unitId = $this->createCustomerReportUnit('斤');
        $goodsId = $this->createCustomerReportGoods('损耗负库存商品', 'DELIVERY-LOSS-NEGATIVE', '斤');
        $warehouseId = $this->createCustomerReportWarehouse('损耗负库存仓');
        $skuId = $this->customerReportSkuId($goodsId);
        Db::name('goods')->where('id', $goodsId)->update(['unit_id' => $unitId]);
        Db::name('goods_sku')->where('id', $skuId)->update(['base_unit_id' => $unitId]);
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '1.0000'));
        // Transport loss consumes a weighed legacy shipment. Current V2 submissions
        // use subgroup facts and cannot submit this retained legacy loss command.
        $reportId = (int)Db::name('customer_report')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'sn' => 'BH-TRANSPORT-LOSS',
            'main_customer_id' => $customerId, 'delivery_method' => 'self_delivery',
            'status' => 'submitted_ready', 'idempotency_key' => 'delivery-loss-negative-report',
        ]);
        $stock = ['tenant_id' => self::TENANT_ID, 'report_id' => $reportId,
            'warehouse_id' => $warehouseId, 'goods_id' => $goodsId, 'sku_id' => $skuId];
        $lineId = (int)Db::name('customer_report_item')->insertGetId($stock + [
            'delivery_customer_id' => $customerId, 'delivery_customer_name' => '损耗负库存客户',
            'goods_name' => '损耗负库存商品', 'sku_name' => '损耗负库存商品',
            'unit_id' => $unitId, 'unit_name' => '斤', 'base_unit_id' => $unitId, 'base_unit_name' => '斤',
            'order_qty' => '2.0000', 'final_actual_weight' => '2.0000',
            'fulfillment_status' => 'final_weight_recorded', 'quantity_contract_version' => 1,
        ]);
        Db::name('customer_report_reservation')->insert($stock + ['report_item_id' => $lineId]);
        $taskId = (int)Db::name('fulfillment_task')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'report_id' => $reportId,
            'source_key' => "report:{$reportId}:delivery", 'task_type' => 'delivery', 'status' => 'printable',
        ]);
        $event = DeliveryInventoryLogic::confirmSelfDelivery([
            'task_id' => $taskId,
            'event_type' => 'customer_handoff',
            'exception_reason' => '全损耗超过可用库存，进入独立待办',
            'second_confirmed' => 1,
            'idempotency_key' => 'delivery-loss-negative-event',
            'items' => [[
                'report_item_id' => $lineId,
                'actual_delivery_weight' => '0.0000',
                'loss_weight' => '2.0000',
                'loss_package_count' => 2,
                'loss_reason' => '运输途中全部损坏',
                'remaining_action' => 'none',
            ]],
        ]);
        self::assertNotFalse($event, DeliveryInventoryLogic::getError());
        self::assertSame(0, Db::name('sales_order')->where('source_id', $reportId)->count());
        self::assertSame('-1.0000', WarehouseSkuBalanceService::onHand($warehouseId, $skuId));
        $todos = NegativeInventoryLogic::todos(['status' => 'open']);
        self::assertNotFalse($todos, NegativeInventoryLogic::getError());
        self::assertCount(1, $todos['lists']);
        self::assertSame('', (string)$todos['lists'][0]['order_sn']);
        self::assertSame(0, (int)$todos['lists'][0]['sales_order_id']);
        self::assertSame('transport_loss', $todos['lists'][0]['source_type']);
        self::assertSame('损耗负库存商品', $todos['lists'][0]['goods_name']);
        self::assertSame('斤', $todos['lists'][0]['base_unit_name']);
        self::assertSame('BH-TRANSPORT-LOSS', $todos['lists'][0]['source_document_sn']);

        $resolved = NegativeInventoryLogic::resolve([
            'version' => 1,
            'id' => (int)$todos['lists'][0]['attribution_id'],
            'action' => 'inventory_writeoff',
            'quantity' => '1.0000',
            'amount' => '0.00',
            'reason' => '确认运输损耗，供应商免费补给，无销售来源负库存',
            'zero_cost_confirmed' => 1, 'profit_treatment' => 'include',
            'cost_status' => 'confirmed',
            'idempotency_key' => 'delivery-loss-negative-writeoff',
        ]);
        self::assertNotFalse($resolved, NegativeInventoryLogic::getError());
        self::assertSame('resolved', (string)$resolved['resolution_status']);
        self::assertSame('0.0000', WarehouseSkuBalanceService::onHand($warehouseId, $skuId));
        self::assertSame('closed', (string)Db::name('negative_inventory_todo')
            ->where('attribution_id', (int)$resolved['id'])->value('status'));
    }

    public function test_delivery_variant_rejects_fractional_item_ids_and_package_counts_without_side_effects(): void
    {
        $fixture = $this->selfDeliveryFixture('delivery-strict-integers', '1.00', '1.00');
        $payload = [
            'task_id' => $fixture['delivery_task_id'],
            'event_type' => 'customer_handoff',
            'idempotency_key' => 'delivery-strict-integers-event',
            'items' => [[
                'report_item_id' => (string)$fixture['report_item_id'] . '.9',
                'actual_delivery_weight' => '1.0000',
                'loss_weight' => '0.0000',
                'loss_package_count' => 0,
                'remaining_action' => 'none',
            ]],
        ];
        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery($payload));
        self::assertSame('交付明细数量、余量处理或身份格式不正确', DeliveryInventoryLogic::getError());

        $payload['items'][0]['report_item_id'] = $fixture['report_item_id'];
        $payload['items'][0]['loss_package_count'] = '1.9';
        $payload['items'][0]['loss_reason'] = '不得静默截断损耗包数';
        self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery($payload));
        self::assertSame('交付明细数量、余量处理或身份格式不正确', DeliveryInventoryLogic::getError());
        self::assertSame(0, Db::name('fulfillment_delivery_event')->where('report_id', $fixture['report_id'])->count());
        self::assertSame('1.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
    }

    public function test_partial_delivery_can_explicitly_close_the_remainder_as_undelivered(): void
    {
        $fixture = $this->selfDeliveryFixture('partial-undelivered', '3.00', '3.00');
        $payload = [
            'task_id' => $fixture['delivery_task_id'],
            'event_type' => 'customer_handoff',
            'idempotency_key' => 'partial-undelivered-event',
            'items' => [[
                'report_item_id' => $fixture['report_item_id'],
                'actual_delivery_weight' => '1.0000',
                'loss_weight' => '0.0000',
                'remaining_action' => 'undelivered',
                'undelivered_reason_code' => 'shortage',
                'undelivered_reason' => '剩余 2 斤确认缺货，不再配送',
            ]],
        ];
        $event = DeliveryInventoryLogic::confirmSelfDelivery($payload);
        self::assertNotFalse($event, DeliveryInventoryLogic::getError());
        self::assertSame('partial_completed', (string)$event['delivery_outcome']);
        self::assertSame('2.0000', (string)$event['items'][0]['undelivered_weight']);
        self::assertSame('2.0000', (string)Db::name('fulfillment_delivery_remainder')->where('report_item_id', $fixture['report_item_id'])->value('quantity'));
        self::assertSame('partial_pending_settlement', (string)Db::name('customer_report')->where('id', $fixture['report_id'])->value('status'));
        self::assertSame('1.0000', (string)Db::name('order_goods')->where('source_line_id', $fixture['report_item_id'])->value('base_quantity'));
        self::assertSame('2.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame('0.0000', WarehouseSkuBalanceService::reserved($fixture['warehouse_id'], $fixture['sku_id']));
    }

    public function test_partial_delivery_rolls_back_event_order_inventory_and_progress_when_audit_fails(): void
    {
        $fixture = $this->selfDeliveryFixture('partial-audit-rollback', '2.00', '2.00');
        Db::execute('RENAME TABLE `la_audit_log` TO `la_audit_log_delivery_variant_failure`');
        try {
            self::assertFalse(DeliveryInventoryLogic::confirmSelfDelivery([
                'task_id' => $fixture['delivery_task_id'],
                'event_type' => 'customer_handoff',
                'idempotency_key' => 'partial-audit-rollback-event',
                'items' => [[
                    'report_item_id' => $fixture['report_item_id'],
                    'actual_delivery_weight' => '1.0000',
                    'loss_weight' => '0.0000',
                    'remaining_action' => 'pending',
                ]],
            ]));
        } finally {
            Db::execute('RENAME TABLE `la_audit_log_delivery_variant_failure` TO `la_audit_log`');
        }
        self::assertSame(0, Db::name('fulfillment_delivery_event')->where('report_id', $fixture['report_id'])->count());
        self::assertSame(0, Db::name('sales_order')->where('source_id', $fixture['report_id'])->count());
        self::assertSame('2.0000', WarehouseSkuBalanceService::onHand($fixture['warehouse_id'], $fixture['sku_id']));
        self::assertSame('0.0000', (string)Db::name('customer_report_item')->where('id', $fixture['report_item_id'])->value('fulfilled_base_qty'));
        self::assertSame('final_weight_recorded', (string)Db::name('customer_report_item')->where('id', $fixture['report_item_id'])->value('fulfillment_status'));
    }

    /** @return array{report_id:int,report_item_id:int,delivery_task_id:int,warehouse_id:int,goods_id:int,sku_id:int} */
    private function selfDeliveryFixture(string $key, string $stock, string $finalWeight, string $deliveryMethod = 'self_delivery', string $reserveFirst = '0'): array
    {
        $customerId = $this->createCustomer('自配送客户-' . $key);
        $goodsId = $this->createCustomerReportGoods('自配送商品-' . $key, 'DELIVERY-' . $key, '斤');
        $warehouseId = $this->createCustomerReportWarehouse('自配送仓-' . $key);
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, $stock));
        if (bccomp($reserveFirst, '0', 4) > 0) {
            self::assertNotFalse(WarehouseSkuBalanceService::reserve($warehouseId, $this->customerReportSkuId($goodsId), $reserveFirst));
        }
        $payload = $this->fulfillmentPayload($customerId, $goodsId, $warehouseId, $key, '1', '杀好');
        $payload['delivery_arrangement'] = ['delivery_method' => $deliveryMethod];
        $report = CustomerReportLogic::submit($payload);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        $item = $report['items'][0];
        $report = $this->finishSingleGroupProcessing($report, $finalWeight);
        // 存量工票保留原配送方式；如今新建报货单统一由报货工作台交货。
        Db::name('customer_report')->where('tenant_id', self::TENANT_ID)->where('id', $report['id'])->update(['delivery_method' => $deliveryMethod]);
        $groupId = (int)Db::name('fulfillment_task_group')->where('tenant_id', self::TENANT_ID)->where('report_id', $report['id'])->value('id');
        $taskId = (int)Db::name('fulfillment_task')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'group_id' => $groupId, 'report_id' => $report['id'],
            'source_key' => 'report:' . $report['id'] . ':delivery', 'task_type' => 'delivery', 'status' => 'printable',
        ]);
        $deliveryTask = Db::name('fulfillment_task')->where('id', $taskId)->find();
        $physicalGroup = Db::name('customer_report_processing_group')->where('tenant_id', self::TENANT_ID)->where('report_item_id', $item['id'])->find();
        self::assertNotEmpty($deliveryTask);
        self::assertNotSame('blocked', (string)$deliveryTask['status']);
        return [
            'report_id' => (int)$report['id'], 'report_item_id' => (int)$item['id'],
            'delivery_task_id' => (int)$deliveryTask['id'], 'warehouse_id' => $warehouseId,
            'delivery_items' => [['report_item_id' => (int)$item['id'], 'delivery_group_ids' => [(int)$physicalGroup['id']],
                'facts_version' => (int)\app\api\jxc\logic\TradeQuantityService::snapshot($physicalGroup)['version'], 'remaining_action' => 'none']],
            'goods_id' => $goodsId, 'sku_id' => (int)$item['sku_id'],
        ];
    }

    /** @return array{report_id:int,report_item_id:int,delivery_task_id:int,warehouse_id:int,goods_id:int,sku_id:int} */
    private function selfDeliveryFixtureForCatalog(
        int $customerId,
        int $goodsId,
        int $warehouseId,
        string $key,
        string $finalWeight
    ): array {
        $report = CustomerReportLogic::submit($this->fulfillmentPayload(
            $customerId, $goodsId, $warehouseId, $key, '1', '杀好'
        ));
        self::assertNotFalse($report, CustomerReportLogic::getError());
        $item = $report['items'][0];
        Db::name('fulfillment_task')->where('tenant_id', self::TENANT_ID)->where('report_item_id', (int)$item['id'])->whereLike('source_key', '%:shortage')->update(['status' => 'recovered', 'recovered_time' => time()]);
        $report = $this->finishSingleGroupProcessing($report, $finalWeight);
        $deliveryTask = Db::name('fulfillment_task')->where('tenant_id', self::TENANT_ID)
            ->where('report_id', (int)$report['id'])
            ->where('source_key', 'report:' . (int)$report['id'] . ':delivery')->find();
        self::assertNotEmpty($deliveryTask);
        Db::name('fulfillment_task')->where('id', (int)$deliveryTask['id'])->update([
            'status' => 'printable', 'update_time' => time(),
        ]);
        return [
            'report_id' => (int)$report['id'], 'report_item_id' => (int)$item['id'],
            'delivery_task_id' => (int)$deliveryTask['id'], 'warehouse_id' => $warehouseId,
            'goods_id' => $goodsId, 'sku_id' => (int)$item['sku_id'],
        ];
    }
}
