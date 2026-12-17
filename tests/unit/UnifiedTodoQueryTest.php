<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\FulfillmentTaskLogic;
use app\api\jxc\logic\FinanceInventoryCounts;
use app\api\jxc\logic\NegativeInventoryLogic;
use app\api\jxc\logic\NegativeOutboundQuery;
use app\api\jxc\logic\GoodsOperations;
use app\api\jxc\logic\WarehouseSkuBalanceService;
use app\api\jxc\logic\TodoQueryLogic;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

final class UnifiedTodoQueryTest extends TestCase
{
    use CustomerReportTestSupport;
    private static bool $financeSchemaReady = false;

    protected function setUp(): void
    {
        $this->prepareCustomerReportRequestContext();
        $this->ensureCustomerReportTables();
        if (!self::$financeSchemaReady) {
            $files = array_merge(
                glob(dirname(__DIR__, 2) . '/database/migrations/20260907_*.sql') ?: [],
                glob(dirname(__DIR__, 2) . '/database/migrations/20260908_*.sql') ?: [],
                glob(dirname(__DIR__, 2) . '/database/migrations/20260909_*.sql') ?: [],
                glob(dirname(__DIR__, 2) . '/database/migrations/20260913_*.sql') ?: [],
                [dirname(__DIR__, 2) . '/database/migrations/20261015_000002_finance_draft_continuation.sql'],
            );
            sort($files);
            foreach ($files as $file) {
                if (str_ends_with($file, '20261015_000002_finance_draft_continuation.sql') && Db::query("SHOW COLUMNS FROM la_finance_document LIKE 'resume_requested'")) { continue; }
                $this->runStatements($this->prepareMigration((string)file_get_contents($file)));
            }
            self::$financeSchemaReady = true;
        }
        $this->runStatements($this->prepareMigration((string)file_get_contents(dirname(__DIR__, 2)
            . '/database/migrations/20261114_000001_customer_report_sales_document.sql')));
        $this->cleanTodoFixtures([self::TENANT_ID, self::OTHER_TENANT_ID]);
    }

    protected function tearDown(): void
    {
        $this->prepareCustomerReportRequestContext();
        $this->cleanTodoFixtures([self::TENANT_ID, self::OTHER_TENANT_ID]);
    }

    public function test_ordinary_printable_and_failed_tickets_do_not_increase_todo_counts(): void
    {
        $reportId = (int)Db::name('customer_report')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'sn' => 'TODO-CATEGORIES', 'main_customer_id' => 1,
            'main_customer_name' => '分类客户', 'status' => 'submitted_ready', 'delivery_date' => date('Y-m-d'),
            'submitted_time' => time(), 'idempotency_key' => 'todo-categories',
            'request_fingerprint' => hash('sha256', 'todo-categories'),
        ]);
        for ($index = 0; $index < 5; $index++) {
            Db::name('fulfillment_task')->insert([
                'tenant_id' => self::TENANT_ID, 'group_id' => 1, 'report_id' => $reportId,
                'source_key' => 'category:print:' . $index, 'status' => $index === 4 ? 'print_failed' : 'printable', 'task_type' => 'process',
                'goods_name' => '分类打印商品', 'create_time' => time(), 'update_time' => time(),
            ]);
        }
        $deliveryId = (int)Db::name('fulfillment_task')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'group_id' => 1, 'report_id' => $reportId,
            'source_key' => 'category:delivery', 'status' => 'unassigned', 'task_type' => 'delivery',
            'create_time' => time(), 'update_time' => time(),
        ]);
        Db::name('customer_report_item')->insert([
            'tenant_id' => self::TENANT_ID, 'report_id' => $reportId, 'goods_name' => '配送商品',
            'fulfillment_status' => 'final_weight_recorded', 'final_actual_weight' => '10.0000',
            'final_weight_task_id' => $deliveryId, 'create_time' => time(), 'update_time' => time(),
        ]);

        $summary = TodoQueryLogic::summary();
        self::assertNotFalse($summary, TodoQueryLogic::getError());
        self::assertSame(1, $summary['branches']['task']['count']);
        self::assertTrue($summary['branches']['task']['entry_visible']);
        $categories = $summary['branches']['task']['categories'];
        self::assertSame(['report', 'pending_goods'], array_column($categories, 'key'));
        self::assertSame(['报货处理', '待定货物'], array_column($categories, 'label'));
        self::assertSame([1, 0], array_column($categories, 'count'));
        self::assertSame([1, 0], array_column($categories, 'known_count'));
        self::assertSame([true, true], array_column($categories, 'complete'));
        foreach (['task'] as $branch) {
            $page = TodoQueryLogic::lists(['branch' => $branch, 'page_size' => 1]);
            self::assertNotFalse($page, TodoQueryLogic::getError());
            self::assertSame(['delivery-report:' . $reportId], array_column($page['items'], 'key'));
            self::assertSame($summary['branches'], $page['branches']);
            self::assertFalse($page['has_more']);
        }

        Db::name('fulfillment_task')->insert([
            'tenant_id' => self::TENANT_ID, 'group_id' => 1, 'report_id' => $reportId,
            'source_key' => 'category:exception', 'status' => 'unassigned', 'task_type' => 'exception',
            'exception_code' => 'missing_remark', 'create_time' => time(), 'update_time' => time(),
        ]);
        $page = TodoQueryLogic::lists(['branch' => 'task', 'task_category' => 'report', 'page_size' => 20]);
        self::assertNotFalse($page, TodoQueryLogic::getError());
        self::assertSame(['delivery-report:' . $reportId], array_column($page['items'], 'key'));
        self::assertFalse(TodoQueryLogic::lists(['branch' => 'task', 'task_category' => 'exception']));
        self::assertSame('待办分类参数无效', TodoQueryLogic::getError());
    }

    public function test_report_category_pages_reports_and_open_station_trips(): void
    {
        $date = date('Y-m-d', strtotime('-2 days'));
        $reportId = (int)Db::name('customer_report')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'sn' => 'TODO-TRIP-REPORT', 'main_customer_id' => 1,
            'main_customer_name' => '送站客户', 'status' => 'submitted_ready', 'delivery_date' => $date,
            'submitted_time' => time(), 'idempotency_key' => 'todo-trip-report',
            'request_fingerprint' => hash('sha256', 'todo-trip-report'),
        ]);
        $tripId = (int)Db::name('line_vehicle_trip')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'trip_no' => 'TODO-STATION', 'trip_date' => $date,
            'status' => 'loading', 'idempotency_key' => 'todo-station-trip',
        ]);

        $params = ['branch' => 'task', 'task_category' => 'report', 'page_size' => 1];
        $first = TodoQueryLogic::lists($params);
        self::assertNotFalse($first, TodoQueryLogic::getError());
        self::assertSame(2, $first['branches']['task']['count']);
        self::assertTrue($first['has_more']);
        $second = TodoQueryLogic::lists($params + ['cursor' => $first['next_cursor']]);
        self::assertNotFalse($second, TodoQueryLogic::getError());
        self::assertFalse($second['has_more']);
        $items = array_merge($first['items'], $second['items']);
        self::assertSame(['delivery-report:' . $reportId, 'line-trip:' . $tripId], array_column($items, 'key'));
        self::assertSame(['S01', 'S01'], array_column(array_column($items, 'source'), 'code'));
        self::assertSame(['type' => 'line_trip', 'params' => ['id' => $tripId, 'delivery_date' => $date]], $items[1]['target']);
        Db::name('line_vehicle_trip')->where('id', $tripId)->update(['status' => 'completed']);
        self::assertSame(['delivery-report:' . $reportId], array_column(TodoQueryLogic::lists($params)['items'], 'key'));
    }

    public function test_pending_goods_are_counted_per_actionable_hold_and_finance_returns_stay_separate(): void
    {
        $goods = $this->createCustomerReportGoods('鲈鱼', 'TODO-PENDING-GOODS');
        $sku = $this->customerReportSkuId($goods);
        Db::name('goods_sku')->where('tenant_id', self::TENANT_ID)->where('id', $sku)->update(['sku_name' => '大号', 'base_unit_name' => '斤']);
        $reportId = (int)Db::name('customer_report')->insertGetId(['tenant_id' => self::TENANT_ID, 'sn' => 'TODO-PENDING-REPORT',
            'main_customer_id' => 1, 'main_customer_name' => '东店收货', 'status' => 'cancelled', 'delivery_date' => date('Y-m-d'),
            'idempotency_key' => 'todo-pending-report', 'request_fingerprint' => hash('sha256', 'todo-pending-report')]);
        $hold = static function (string $origin, int $tenant, string $pending, string $returning) use ($reportId, $goods, $sku): int {
            return (int)Db::name('pending_goods')->insertGetId([
                'tenant_id' => $tenant, 'origin_key' => $origin, 'report_id' => $reportId, 'purchase_batch_id' => 1,
                'goods_id' => $goods, 'sku_id' => $sku, 'warehouse_id' => 1, 'total_qty' => '10', 'pending_qty' => $pending,
                'return_qty' => $returning, 'create_time' => strtotime('-3 days'), 'update_time' => time(),
            ]);
        };
        $arrange = static function (int $id, int $remaining): int {
            return (int)Db::name('pending_goods_return')->insertGetId([
                'tenant_id' => self::TENANT_ID, 'pending_goods_id' => $id, 'supply_order_id' => 1,
                'quantity' => 5, 'remaining_qty' => $remaining, 'status' => $remaining ? 'planned' : 'awaiting_supplier',
                'create_time' => time(), 'update_time' => time(),
            ]);
        };
        $mixed = $hold('pending-mixed', self::TENANT_ID, '3', '7');
        $arrange($mixed, 4);
        $arrange($mixed, 3);
        $handoff = $hold('handoff', self::TENANT_ID, '0', '4');
        $arrange($handoff, 4);
        $native = $hold('native', self::TENANT_ID, '0', '5');
        $finance = $hold('finance', self::TENANT_ID, '0', '5');
        foreach ([$native => null, $finance => 991991] as $id => $financeLine) {
            $fact = Db::name('pending_goods_return_fact')->insertGetId(['tenant_id' => self::TENANT_ID,
                'pending_return_id' => $arrange($id, 0), 'finance_line_id' => $financeLine,
                'quantity' => 5, 'closed' => 0, 'create_time' => time()]);
            if ($id === $native) {
                Db::name('pending_goods_return_resolution')->insert(['tenant_id' => self::TENANT_ID,
                    'fact_id' => $fact, 'kind' => 'accepted', 'quantity' => 2, 'amount' => 18,
                    'operator_id' => 1, 'note' => '供应商部分认可', 'create_time' => time()]);
            }
        }
        $hold('done', self::TENANT_ID, '0', '0');
        $hold('foreign', self::OTHER_TENANT_ID, '10', '0');

        $params = ['branch' => 'task', 'task_category' => 'pending_goods'];
        $page = TodoQueryLogic::lists($params);
        self::assertNotFalse($page, TodoQueryLogic::getError());
        self::assertSame(3, $page['branches']['task']['count']);
        self::assertSame(3, array_column($page['branches']['task']['categories'], 'count', 'key')['pending_goods']);
        self::assertSame($page['branches'], TodoQueryLogic::summary()['branches']);
        $items = array_column($page['items'], null, 'key');
        self::assertEqualsCanonicalizing(["pending-goods:$mixed", "pending-goods:$handoff", "pending-goods:$native"], array_keys($items));
        self::assertSame(['type' => 'pending_goods', 'params' => ['id' => $mixed, 'report_id' => $reportId]], $items["pending-goods:$mixed"]['target']);
        self::assertSame('鲈鱼 · 大号', $items["pending-goods:$mixed"]['title']);
        self::assertStringContainsString('待定 3斤', $items["pending-goods:$mixed"]['reason']);
        self::assertStringContainsString('待退离 7斤', $items["pending-goods:$mixed"]['reason']);
        self::assertStringContainsString('东店收货', $items["pending-goods:$mixed"]['business_object']);
        self::assertSame('处理余货', $items["pending-goods:$mixed"]['action']);
        self::assertSame('继续退货', $items["pending-goods:$native"]['action']);
        self::assertStringContainsString('待供方确认 3', $items["pending-goods:$native"]['reason']);
        self::assertStringContainsString('待处理款项 ¥18.00', $items["pending-goods:$native"]['reason']);

        Db::name('finance_opening_book')->insert(['tenant_id' => self::TENANT_ID, 'status' => 'active', 'version' => 1,
            'reviews' => '{}', 'submitted_hash' => '', 'confirmed_snapshot' => '{}', 'created_by' => '{}',
            'last_modified_by' => '{}', 'create_time' => time(), 'update_time' => time(), 'confirmed_at' => time()]);
        self::assertCount(2, TodoQueryLogic::lists($params)['items']);
        Db::name('pending_goods_return')->where('tenant_id', self::TENANT_ID)->where('pending_goods_id', $handoff)
            ->update(['remaining_qty' => 0, 'status' => 'awaiting_supplier']);
        self::assertSame(["pending-goods:$mixed"], array_column(TodoQueryLogic::lists($params)['items'], 'key'));
        $dashboard = FulfillmentTaskLogic::dashboard(['delivery_date' => date('Y-m-d')]);
        self::assertNotFalse($dashboard, FulfillmentTaskLogic::getError());
        self::assertArrayNotHasKey('pending_goods_count', $dashboard);
    }

    public function test_task_category_parameters_reject_unknown_categories_and_other_branches(): void
    {
        foreach ([['branch' => 'task', 'task_category' => 'printing'], ['branch' => 'finance', 'task_category' => 'report'],
            ['branch' => 'task', 'task_category' => 'delivery'], ['branch' => 'task', 'task_category' => 'unknown'],
            ['branch' => 'task', 'task_category' => ['report']],
            ['branch' => 'task', 'task_category' => '']] as $params) {
            self::assertFalse(TodoQueryLogic::lists($params));
            self::assertSame('待办分类参数无效', TodoQueryLogic::getError());
        }
        $empty = TodoQueryLogic::lists(['branch' => 'task', 'task_category' => 'pending_goods']);
        self::assertNotFalse($empty, TodoQueryLogic::getError());
        self::assertSame([], $empty['items']);
        self::assertFalse($empty['has_more']);
        self::assertSame([0, 0], array_column($empty['branches']['task']['categories'], 'count'));
        self::assertSame([true, true], array_column($empty['branches']['task']['categories'], 'complete'));
    }

    public function test_missing_report_source_marks_only_affected_task_categories_unknown(): void
    {
        Db::execute('RENAME TABLE `la_customer_report` TO `la_customer_report_todo_test_missing`');
        try {
            $summary = TodoQueryLogic::summary();
            self::assertNotFalse($summary, TodoQueryLogic::getError());
            self::assertFalse($summary['branches']['task']['complete']);
            self::assertNull($summary['branches']['task']['count']);
            self::assertSame([null, null], array_column($summary['branches']['task']['categories'], 'count'));
            self::assertSame([false, false], array_column($summary['branches']['task']['categories'], 'complete'));
            self::assertContains('S28', array_column($summary['unavailable_sources'], 'source'));
            $exceptions = TodoQueryLogic::lists(['branch' => 'task', 'task_category' => 'pending_goods']);
            self::assertNotFalse($exceptions, TodoQueryLogic::getError());
            self::assertSame([], $exceptions['items']);
            self::assertFalse($exceptions['has_more']);
            self::assertSame($summary['branches']['task']['categories'], $exceptions['branches']['task']['categories']);
        } finally {
            Db::execute('RENAME TABLE `la_customer_report_todo_test_missing` TO `la_customer_report`');
        }
    }

    public function test_only_an_explicit_continue_later_draft_creates_one_recoverable_todo(): void
    {
        $save = static fn(array $extra) => \app\api\jxc\logic\FinanceBusinessLogic::action('save', $extra + ['type' => 'receipt', 'id' => 0, 'expected_version' => 0,
            'expected_tenant_id' => self::TENANT_ID, 'payload' => ['amount' => '20.00']]);
        $plain = $save(['idempotency_key' => 'owner-ordinary-save-01']);
        self::assertNotFalse($plain, \app\api\jxc\logic\FinanceBusinessLogic::getError());
        $later = $save(['idempotency_key' => 'owner-continue-later-01', 'continue_later' => true]);
        self::assertNotFalse($later, \app\api\jxc\logic\FinanceBusinessLogic::getError());
        $items = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
        $resume = array_values(array_filter($items['items'], static fn(array $item): bool => ($item['source']['code'] ?? '') === 'S25'));
        self::assertCount(1, $resume);
        self::assertSame($later['id'], $resume[0]['target']['params']['id']);
        $withdraw = \app\api\jxc\logic\FinanceBusinessLogic::action('reminder_off', ['id' => $later['id'], 'expected_tenant_id' => self::TENANT_ID, 'expected_version' => $later['version'], 'idempotency_key' => 'owner-reminder-off-01']);
        self::assertNotFalse($withdraw, \app\api\jxc\logic\FinanceBusinessLogic::getError());
        self::assertSame('draft', $withdraw['status']);
        self::assertSame('20.00', $withdraw['payload']['amount']);
        $items = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
        self::assertSame([], array_values(array_filter($items['items'], static fn(array $item): bool => ($item['source']['code'] ?? '') === 'S25')));
    }

    public function test_continuation_hands_off_to_confirmation_and_non_owner_cannot_see_draft(): void
    {
        $draft = \app\api\jxc\logic\FinanceBusinessLogic::action('save', ['type' => 'receipt', 'expected_version' => 0, 'expected_tenant_id' => self::TENANT_ID, 'idempotency_key' => 'continue-handoff-save-01', 'continue_later' => true, 'payload' => ['amount' => '35.00']]);
        self::assertNotFalse($draft, \app\api\jxc\logic\FinanceBusinessLogic::getError());
        $this->useNonOwner(99178831);
        $hidden = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
        self::assertNotFalse($hidden, TodoQueryLogic::getError());
        self::assertSame([], array_values(array_filter($hidden['items'], static fn(array $item): bool => ($item['source']['code'] ?? '') === 'S25')));
        $this->prepareCustomerReportRequestContext();
        $pending = \app\api\jxc\logic\FinanceBusinessLogic::action('submit', ['id' => $draft['id'], 'expected_version' => $draft['version'], 'expected_tenant_id' => self::TENANT_ID, 'idempotency_key' => 'continue-handoff-submit-01']);
        self::assertFalse($pending, '旧版命令不能将当前草稿变为待确认');
        // 已经在旧客户端提交的资料，仍由有权限的经办人完成。
        Db::name('finance_document')->where('tenant_id', self::TENANT_ID)->where('id', $draft['id'])
            ->update(['status' => 'pending', 'resume_requested' => 0, 'version' => (int)$draft['version'] + 1]);
        $items = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100])['items'];
        self::assertSame([], array_values(array_filter($items, static fn(array $item): bool => ($item['source']['code'] ?? '') === 'S25')));
        self::assertCount(1, array_values(array_filter($items, static fn(array $item): bool => ($item['source']['code'] ?? '') === 'S05' && $item['target']['params']['id'] === $draft['id'])));
    }

    public function test_cross_day_items_draft_and_future_balance_boundaries_and_large_cursor_pagination(): void
    {
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        Db::name('finance_opening_book')->insert(['tenant_id' => self::TENANT_ID, 'status' => 'active', 'version' => 1,
            'reviews' => '{}', 'submitted_hash' => '', 'confirmed_snapshot' => '{}', 'created_by' => '{}',
            'last_modified_by' => '{}', 'create_time' => time(), 'update_time' => time(), 'confirmed_at' => time()]);
        Db::name('customer_report')->insert(['tenant_id' => self::TENANT_ID, 'sn' => 'TODO-OLD', 'main_customer_id' => 1,
            'main_customer_name' => '跨日客户', 'status' => 'submitted_ready', 'delivery_date' => $yesterday,
            'submitted_time' => strtotime('-2 days'), 'idempotency_key' => 'todo-old', 'request_fingerprint' => hash('sha256', 'todo-old')]);

        $reports = [];
        for ($index = 1; $index <= 105; $index++) {
            $reports[] = $this->todoReportRow('todo-page-' . $index, date('Y-m-d'));
        }
        Db::name('customer_report')->insertAll($reports);

        Db::name('finance_document')->insert(['tenant_id' => self::TENANT_ID, 'type' => 'expense', 'status' => 'draft',
            'payload' => '{}', 'confirmed_result' => '{}', 'created_by' => '{}', 'last_modified_by' => '{}',
            'confirmed_by' => '{}', 'create_time' => time(), 'update_time' => time()]);
        $pendingDocument = (int)Db::name('finance_document')->insertGetId(['tenant_id' => self::TENANT_ID, 'type' => 'expense', 'status' => 'pending',
            'payload' => json_encode(['subject_name' => '待确认费用', 'actual_date' => $yesterday]), 'confirmed_result' => '{}',
            'created_by' => '{}', 'last_modified_by' => '{}', 'confirmed_by' => '{}', 'create_time' => time(), 'update_time' => time()]);
        Db::name('finance_source')->insert(['tenant_id' => self::TENANT_ID, 'document_id' => $pendingDocument, 'category' => 'receivable',
            'subject_id' => 1, 'amount' => '20.00', 'business_date' => $yesterday, 'due_date' => $yesterday,
            'snapshot' => json_encode(['subject_name' => '到期客户']), 'create_time' => time()]);
        Db::name('finance_source')->insert(['tenant_id' => self::TENANT_ID, 'document_id' => $pendingDocument, 'category' => 'receivable',
            'subject_id' => 2, 'amount' => '30.00', 'business_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+1 day')),
            'snapshot' => json_encode(['subject_name' => '未来客户']), 'create_time' => time()]);

        $first = TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 100]);
        self::assertNotFalse($first, TodoQueryLogic::getError());
        self::assertSame(108, $first['total_count']);
        self::assertSame(106, $first['branches']['task']['count']);
        self::assertSame(2, $first['branches']['finance']['count']);
        self::assertCount(100, $first['items']);
        self::assertTrue($first['has_more']);
        self::assertSame('delivery-report:' . Db::name('customer_report')->where('sn', 'TODO-OLD')->value('id'), $first['items'][0]['key']);

        $second = TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 100, 'cursor' => $first['next_cursor']]);
        self::assertNotFalse($second, TodoQueryLogic::getError());
        self::assertCount(6, $second['items']);
        self::assertFalse($second['has_more']);
        self::assertCount(106, array_unique(array_merge(array_column($first['items'], 'key'), array_column($second['items'], 'key'))));

        $finance = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
        self::assertNotFalse($finance, TodoQueryLogic::getError());
        self::assertContains('finance-document:' . $pendingDocument, array_column($finance['items'], 'key'));
        self::assertSame(1, count(array_filter($finance['items'], static fn(array $item): bool => str_starts_with($item['key'], 'receivable-due:'))));
        self::assertNotContains('finance-document:' . ($pendingDocument - 1), array_column($finance['items'], 'key'));
    }

    public function test_cursor_is_rejected_after_tenant_switch(): void
    {
        Db::name('customer_report')->insertAll([
            $this->todoReportRow('cursor-test-1', date('Y-m-d')),
            $this->todoReportRow('cursor-test-2', date('Y-m-d')),
        ]);
        $first = TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 1]);
        self::assertNotFalse($first, TodoQueryLogic::getError());
        self::assertNotNull($first['next_cursor']);

        $this->prepareCustomerReportRequestContext(self::OTHER_TENANT_ID);
        self::assertFalse(TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 1, 'cursor' => $first['next_cursor']]));
        self::assertSame('待办列表上下文已变化，请刷新后重试', TodoQueryLogic::getError());
    }

    public function test_old_cursor_version_and_malformed_source_position_are_rejected(): void
    {
        Db::name('customer_report')->insertAll([
            $this->todoReportRow('malformed-cursor-1', date('Y-m-d')),
            $this->todoReportRow('malformed-cursor-2', date('Y-m-d')),
        ]);
        $first = TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 1]);
        self::assertNotFalse($first, TodoQueryLogic::getError());
        $cursor = (string)$first['next_cursor'];
        $decoded = base64_decode(strtr($cursor . str_repeat('=', (4 - strlen($cursor) % 4) % 4), '-_', '+/'), true);
        $payload = json_decode((string)$decoded, true);
        $oldPayload = array_replace($payload, ['v' => 4]);
        $oldCursor = rtrim(strtr(base64_encode(json_encode($oldPayload)), '+/', '-_'), '=');
        self::assertFalse(TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 1, 'cursor' => $oldCursor]));
        self::assertSame('待办列表上下文已变化，请刷新后重试', TodoQueryLogic::getError());

        $payload['positions'] = ['S01' => [0]];
        $malformed = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');

        self::assertFalse(TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 1, 'cursor' => $malformed]));
        self::assertSame('待办列表上下文已变化，请刷新后重试', TodoQueryLogic::getError());
    }

    public function test_kind_and_business_date_filters_are_exact_and_bound_to_cursor(): void
    {
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        Db::name('customer_report')->insert([
            'tenant_id' => self::TENANT_ID, 'sn' => 'TODO-FILTER', 'main_customer_id' => 1,
            'main_customer_name' => '筛选客户', 'status' => 'submitted_ready', 'delivery_date' => $yesterday,
            'submitted_time' => strtotime('-1 day'), 'idempotency_key' => 'todo-filter',
            'request_fingerprint' => hash('sha256', 'todo-filter'),
        ]);
        for ($index = 1; $index <= 2; $index++) {
            Db::name('line_vehicle_trip')->insert(['tenant_id' => self::TENANT_ID, 'trip_no' => 'FILTER-TRIP-' . $index,
                'trip_date' => $yesterday, 'status' => 'loading', 'idempotency_key' => 'filter-trip-' . $index]);
        }

        $reports = TodoQueryLogic::lists(['branch' => 'task', 'kind' => 'customer_report',
            'date_from' => $yesterday, 'date_to' => $yesterday, 'page_size' => 10]);
        self::assertNotFalse($reports, TodoQueryLogic::getError());
        self::assertSame(1, $reports['total_count']);
        self::assertSame(['customer_report'], array_values(array_unique(array_column($reports['items'], 'kind'))));

        $tasks = TodoQueryLogic::lists(['branch' => 'task', 'kind' => 'line_vehicle_trip', 'page_size' => 1]);
        self::assertNotFalse($tasks, TodoQueryLogic::getError());
        self::assertNotNull($tasks['next_cursor']);
        self::assertFalse(TodoQueryLogic::lists(['branch' => 'task', 'kind' => 'line_vehicle_trip',
            'date_from' => date('Y-m-d'), 'page_size' => 1, 'cursor' => $tasks['next_cursor']]));
        self::assertSame('待办列表上下文已变化，请刷新后重试', TodoQueryLogic::getError());

        self::assertFalse(TodoQueryLogic::lists(['date_from' => '2026-02-30']));
        self::assertSame('待办筛选参数无效', TodoQueryLogic::getError());
    }

    public function test_source_failure_is_reported_as_partial_instead_of_zero(): void
    {
        Db::execute('RENAME TABLE `la_finance_sales_print` TO `la_finance_sales_print_todo_test_missing`');
        try {
            $summary = TodoQueryLogic::summary();
            self::assertNotFalse($summary, TodoQueryLogic::getError());
            self::assertFalse($summary['complete']);
            self::assertNull($summary['total_count']);
            self::assertFalse($summary['branches']['finance']['complete']);
            self::assertContains('S22', array_column($summary['unavailable_sources'], 'source'));
            self::assertSame([0, 0], array_column($summary['branches']['task']['categories'], 'count'));
            self::assertSame([true, true], array_column($summary['branches']['task']['categories'], 'complete'));
        } finally {
            Db::execute('RENAME TABLE `la_finance_sales_print_todo_test_missing` TO `la_finance_sales_print`');
        }
    }

    public function test_every_submitted_undelivered_report_has_one_stable_todo_without_print_or_weight_task(): void
    {
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $reportIds = [];
        foreach (['submitted_pending_measurement', 'submitted_shortage', 'submitted_ready', 'partially_delivered_pending'] as $index => $status) {
            $reportId = (int)Db::name('customer_report')->insertGetId([
                'tenant_id' => self::TENANT_ID, 'sn' => 'TODO-UNDELIVERED-' . $index,
                'main_customer_id' => 1, 'main_customer_name' => '未交付客户', 'status' => $status,
                'delivery_date' => $yesterday, 'delivery_arrangement_status' => 'ready',
                'submitted_time' => strtotime('-2 days'), 'idempotency_key' => 'todo-undelivered-' . $index,
                'request_fingerprint' => hash('sha256', 'todo-undelivered-' . $index),
            ]);
            Db::name('customer_report_item')->insert([
                'tenant_id' => self::TENANT_ID, 'report_id' => $reportId, 'goods_name' => '配送商品',
                'fulfillment_status' => $index === 0 ? 'pending' : ($index === 3 ? 'partially_delivered_pending' : 'final_weight_recorded'),
                'final_actual_weight' => $index === 0 ? '0.0000' : '10.0000', 'final_weight_task_id' => 0,
                'shortage_base_qty' => $index === 1 ? '10.0000' : '0.0000',
                'fulfilled_base_qty' => $index === 3 ? '4.0000' : '0.0000',
                'create_time' => time(), 'update_time' => time(),
            ]);
            $reportIds[] = $reportId;
        }
        $all = TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 100]);
        self::assertNotFalse($all, TodoQueryLogic::getError());
        $deliveries = array_values(array_filter($all['items'], static fn(array $item): bool => $item['task_category'] === 'report'));
        self::assertCount(4, $deliveries);
        $deliveriesById = array_column($deliveries, null, 'key');
        foreach ($reportIds as $index => $reportId) {
            $item = $deliveriesById['delivery-report:' . $reportId];
            self::assertSame('delivery-report:' . $reportIds[$index], $item['key']);
            self::assertSame(['待称重', '待补货', '待交付', '部分交付'][$index], $item['reason']);
            self::assertSame(['type' => 'report', 'params' => ['id' => $reportIds[$index], 'focus' => 'delivery']], $item['target']);
            self::assertSame($yesterday, $item['business_date']);
        }
        Db::name('customer_report')->where('id', $reportIds[0])->update(['status' => 'cancelled']);
        Db::name('customer_report_item')->where('report_id', $reportIds[1])->update(['fulfillment_status' => 'undelivered']);
        Db::name('customer_report_item')->where('report_id', $reportIds[2])->update(['fulfillment_status' => 'delivered', 'fulfilled_base_qty' => '10.0000']);
        $remaining = TodoQueryLogic::lists(['branch' => 'task', 'task_category' => 'report']);
        self::assertNotFalse($remaining, TodoQueryLogic::getError());
        self::assertSame(['delivery-report:' . $reportIds[3]], array_column($remaining['items'], 'key'));
        $this->useNonOwner(99178849);
        self::assertSame([], TodoQueryLogic::lists(['branch' => 'task', 'task_category' => 'report'])['items']);
    }

    public function test_unprinted_undelivered_reports_page_without_duplicates_or_shrinking_summary(): void
    {
        $reports = [];
        for ($index = 0; $index < 501; $index++) {
            $reports[] = ['tenant_id' => self::TENANT_ID, 'sn' => 'TODO-DELIVERY-PAGE-' . $index,
                'main_customer_id' => 1, 'main_customer_name' => '配送分页客户', 'status' => 'submitted_pending_measurement',
                'delivery_date' => date('Y-m-d', strtotime('-1 day')), 'submitted_time' => strtotime('-2 days'),
                'idempotency_key' => 'todo-delivery-page-' . $index, 'request_fingerprint' => hash('sha256', 'todo-delivery-page-' . $index)];
        }
        Db::name('customer_report')->insertAll($reports);
        $items = [];
        foreach (Db::name('customer_report')->where('tenant_id', self::TENANT_ID)->whereLike('sn', 'TODO-DELIVERY-PAGE-%')->column('id') as $reportId) {
            $items[] = ['tenant_id' => self::TENANT_ID, 'report_id' => $reportId, 'goods_name' => '待称重配送商品',
                'fulfillment_status' => 'pending', 'create_time' => time(), 'update_time' => time()];
        }
        Db::name('customer_report_item')->insertAll($items);
        $summary = TodoQueryLogic::summary();
        self::assertNotFalse($summary, TodoQueryLogic::getError());
        $cursor = null; $keys = [];
        do {
            $params = ['branch' => 'task', 'task_category' => 'report', 'page_size' => 100];
            if ($cursor) { $params['cursor'] = $cursor; }
            $page = TodoQueryLogic::lists($params);
            self::assertNotFalse($page, TodoQueryLogic::getError());
            self::assertSame(501, $page['branches']['task']['categories'][0]['count']);
            self::assertSame($summary['total_count'], $page['total_count']);
            $keys = array_merge($keys, array_column($page['items'], 'key'));
            $cursor = $page['next_cursor'];
        } while ($page['has_more']);
        self::assertCount(501, $keys);
        self::assertCount(501, array_unique($keys));
    }

    public function test_issued_sales_document_hands_off_to_one_finance_todo_only_after_fulfillment_closes(): void
    {
        $reportId = (int)Db::name('customer_report')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'sn' => 'TODO-ISSUED-SALES', 'main_customer_id' => 1,
            'main_customer_name' => '已开单客户', 'status' => 'partially_delivered_pending',
            'delivery_date' => date('Y-m-d'), 'submitted_time' => time(),
            'idempotency_key' => 'todo-issued-sales', 'request_fingerprint' => hash('sha256', 'todo-issued-sales'),
        ]);
        $documentId = (int)Db::name('customer_report_sales_document')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'report_id' => $reportId, 'order_sn' => 'XS-TODO-ISSUED',
            'version' => 1, 'status' => 'issued', 'accounting_status' => 'pending_posting',
            'snapshot' => '{}', 'approval_actor' => '{}', 'blocked_reason' => '财务账套暂不可记账',
            'last_operation_key' => 'todo-issued-sales', 'last_operation_fingerprint' => hash('sha256', 'todo-issued-sales'),
            'create_time' => time(), 'update_time' => time(),
        ]);
        $orderId = (int)Db::name('sales_order')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'order_sn' => 'XS-TODO-DELIVERY-IDENTITY',
            'customer_id' => 1, 'customer_name' => '已开单客户', 'source_type' => 'customer_report',
            'source_id' => $reportId, 'settlement_status' => 'pending', 'create_time' => time(), 'update_time' => time(),
        ]);
        $before = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
        self::assertNotFalse($before, TodoQueryLogic::getError());
        self::assertNotContains('sales-document:' . $documentId, array_column($before['items'], 'key'));
        self::assertNotContains('sales-settlement:' . $orderId, array_column($before['items'], 'key'));
        Db::name('customer_report')->where('id', $reportId)->update(['status' => 'delivered_pending_settlement']);
        $after = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
        self::assertNotFalse($after, TodoQueryLogic::getError());
        $items = array_values(array_filter($after['items'], static fn(array $item): bool => $item['key'] === 'sales-document:' . $documentId));
        self::assertCount(1, $items);
        self::assertSame('S26', $items[0]['source']['code']);
        self::assertSame('财务账套暂不可记账', $items[0]['reason']);
        self::assertSame(['type' => 'report', 'params' => ['id' => $reportId, 'action' => 'sales_posting']], $items[0]['target']);
        $this->useNonOwner(99178850);
        $hidden = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
        self::assertNotContains('sales-document:' . $documentId, array_column($hidden['items'], 'key'));
        $this->prepareCustomerReportRequestContext();
        Db::name('customer_report_sales_document')->where('id', $documentId)->update(['accounting_status' => 'posted']);
        self::assertNotContains('sales-document:' . $documentId, array_column(TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100])['items'], 'key'));
    }

    public function test_sales_settlement_todo_without_an_issued_invoice_waits_for_the_whole_report(): void
    {
        $reportId = (int)Db::name('customer_report')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'sn' => 'TODO-NO-INVOICE', 'main_customer_id' => 1,
            'main_customer_name' => '先交付客户', 'status' => 'partially_delivered_pending',
            'delivery_date' => date('Y-m-d'), 'submitted_time' => time(),
            'idempotency_key' => 'todo-no-invoice', 'request_fingerprint' => hash('sha256', 'todo-no-invoice'),
        ]);
        $orderId = (int)Db::name('sales_order')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'order_sn' => 'XS-TODO-NO-INVOICE',
            'customer_id' => 1, 'customer_name' => '先交付客户', 'source_type' => 'customer_report',
            'source_id' => $reportId, 'settlement_status' => 'pending', 'create_time' => time(), 'update_time' => time(),
        ]);
        $before = TodoQueryLogic::lists(['branch' => 'all', 'page_size' => 100]);
        self::assertNotFalse($before, TodoQueryLogic::getError());
        self::assertContains('delivery-report:' . $reportId, array_column($before['items'], 'key'));
        self::assertNotContains('sales-settlement:' . $orderId, array_column($before['items'], 'key'));
        Db::name('customer_report')->where('id', $reportId)->update(['status' => 'delivered_pending_settlement']);
        $after = TodoQueryLogic::lists(['branch' => 'all', 'page_size' => 100]);
        self::assertNotFalse($after, TodoQueryLogic::getError());
        self::assertNotContains('delivery-report:' . $reportId, array_column($after['items'], 'key'));
        self::assertContains('sales-settlement:' . $orderId, array_column($after['items'], 'key'));
    }

    public function test_delivery_todo_survives_partial_delivery_and_disappears_after_completed_event(): void
    {
        $reportId = (int)Db::name('customer_report')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'sn' => 'TODO-DELIVERY', 'main_customer_id' => 1,
            'main_customer_name' => '配送客户', 'status' => 'submitted_ready', 'delivery_date' => date('Y-m-d'),
            'submitted_time' => time(), 'idempotency_key' => 'todo-delivery',
            'request_fingerprint' => hash('sha256', 'todo-delivery'),
        ]);
        $itemId = (int)Db::name('customer_report_item')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'report_id' => $reportId, 'goods_name' => '配送商品',
            'fulfillment_status' => 'pending', 'create_time' => time(), 'update_time' => time(),
        ]);
        $taskId = (int)Db::name('fulfillment_task')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'group_id' => 1, 'report_id' => $reportId,
            'source_key' => 'todo:delivery', 'status' => 'unassigned', 'task_type' => 'delivery',
            'create_time' => time(), 'update_time' => time(),
        ]);

        $notReady = TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 100]);
        self::assertNotFalse($notReady, TodoQueryLogic::getError());
        self::assertContains('delivery-report:' . $reportId, array_column($notReady['items'], 'key'));

        Db::name('customer_report_item')->where('id', $itemId)->update([
            'fulfillment_status' => 'final_weight_recorded', 'final_actual_weight' => '10.0000',
            'final_weight_task_id' => $taskId, 'fulfilled_base_qty' => '0.0000',
            'delivery_loss_total_qty' => '0.0000', 'undelivered_total_qty' => '0.0000',
        ]);
        $ready = TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 100]);
        self::assertNotFalse($ready, TodoQueryLogic::getError());
        self::assertContains('delivery-report:' . $reportId, array_column($ready['items'], 'key'));

        Db::name('fulfillment_delivery_event')->insert([
            'tenant_id' => self::TENANT_ID, 'report_id' => $reportId, 'task_id' => $taskId,
            'status' => 'completed', 'idempotency_key' => 'todo-delivery-event',
            'request_fingerprint' => hash('sha256', 'todo-delivery-event'), 'create_time' => time(), 'update_time' => time(),
        ]);
        Db::name('customer_report_item')->where('id', $itemId)->update([
            'fulfillment_status' => 'partially_delivered_pending', 'fulfilled_base_qty' => '4.0000',
        ]);
        $partial = TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 100]);
        self::assertNotFalse($partial, TodoQueryLogic::getError());
        self::assertContains('delivery-report:' . $reportId, array_column($partial['items'], 'key'));

        Db::name('customer_report_item')->where('id', $itemId)->update([
            'fulfillment_status' => 'delivered', 'fulfilled_base_qty' => '10.0000',
        ]);
        $completed = TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 100]);
        self::assertNotFalse($completed, TodoQueryLogic::getError());
        self::assertNotContains('delivery-report:' . $reportId, array_column($completed['items'], 'key'));
    }

    public function test_closed_period_keeps_unresolved_historical_followups_without_an_id_column(): void
    {
        $month = date('Y-m', strtotime('first day of last month'));
        Db::name('finance_opening_book')->insert([
            'tenant_id' => self::TENANT_ID, 'status' => 'active', 'version' => 1,
            'reviews' => '{}', 'submitted_hash' => '', 'confirmed_snapshot' => '{}', 'created_by' => '{}',
            'last_modified_by' => '{}', 'create_time' => time(), 'update_time' => time(), 'confirmed_at' => time(),
        ]);
        Db::name('finance_period')->insert([
            'tenant_id' => self::TENANT_ID, 'month' => $month, 'status' => 'closed_estimated',
            'snapshot' => json_encode(['unresolved' => [[
                'id' => 'pending-document:998877', 'category' => 'pending_document',
                'reference' => 'n:998877', 'title' => '历史待确认单据',
                'details' => ['document_id' => 998877],
            ]]]),
            'closed_by' => '{}', 'closed_at' => time(),
        ]);

        $result = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
        self::assertNotFalse($result, TodoQueryLogic::getError());
        self::assertContains('period-followup:' . $month . ':pending-document:998877', array_column($result['items'], 'key'));
        self::assertNotContains('finance-period:' . $month, array_column($result['items'], 'key'));
    }

    public function test_live_item_and_period_snapshot_of_the_same_action_are_counted_once(): void
    {
        $month = date('Y-m', strtotime('first day of last month'));
        Db::name('finance_opening_book')->insert([
            'tenant_id' => self::TENANT_ID, 'status' => 'active', 'version' => 1,
            'reviews' => '{}', 'submitted_hash' => '', 'confirmed_snapshot' => '{}', 'created_by' => '{}',
            'last_modified_by' => '{}', 'create_time' => time(), 'update_time' => time(), 'confirmed_at' => time(),
        ]);
        $documentId = (int)Db::name('finance_document')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'type' => 'expense', 'status' => 'pending',
            'payload' => json_encode(['subject_name' => '月结重复动作', 'actual_date' => $month . '-10']),
            'confirmed_result' => '{}', 'created_by' => '{}', 'last_modified_by' => '{}', 'confirmed_by' => '{}',
            'create_time' => time(), 'update_time' => time(),
        ]);
        foreach (['01', '02'] as $day) {
            Db::name('finance_document')->insert([
                'tenant_id' => self::TENANT_ID, 'type' => 'expense', 'status' => 'pending',
                'payload' => json_encode(['subject_name' => '分页占位单据', 'actual_date' => $month . '-' . $day]),
                'confirmed_result' => '{}', 'created_by' => '{}', 'last_modified_by' => '{}', 'confirmed_by' => '{}',
                'create_time' => time(), 'update_time' => time(),
            ]);
        }
        Db::name('finance_period')->insert([
            'tenant_id' => self::TENANT_ID, 'month' => $month, 'status' => 'closed_estimated',
            'snapshot' => json_encode(['unresolved' => [[
                'id' => 'pending_document:' . $documentId, 'category' => 'pending_document',
                'reference' => (string)$documentId, 'title' => '历史待确认单据',
                'details' => ['document_id' => $documentId],
            ]]]),
            'closed_by' => '{}', 'closed_at' => time(),
        ]);

        $keys = []; $cursor = null; $pages = 0;
        do {
            self::assertLessThan(10, ++$pages, '游标分页未收敛');
            $params = ['branch' => 'finance', 'page_size' => 1];
            if ($cursor) { $params['cursor'] = $cursor; }
            $result = TodoQueryLogic::lists($params);
            self::assertNotFalse($result, TodoQueryLogic::getError());
            self::assertSame(3, $result['total_count']);
            $keys = array_merge($keys, array_column($result['items'], 'key'));
            $cursor = $result['next_cursor'];
        } while ($result['has_more']);
        self::assertCount(3, $keys);
        self::assertSame(1, count(array_filter($keys, static fn(string $key): bool => $key === 'finance-document:' . $documentId)));
    }

    public function test_more_than_five_thousand_items_are_counted_without_workbench_cap(): void
    {
        for ($start = 1; $start <= 5001; $start += 500) {
            $rows = [];
            for ($index = $start; $index < min($start + 500, 5002); $index++) {
                $rows[] = $this->todoReportRow('large-todo-' . $index, date('Y-m-d'));
            }
            Db::name('customer_report')->insertAll($rows);
        }
        $result = TodoQueryLogic::lists(['branch' => 'task', 'page_size' => 100]);
        self::assertNotFalse($result, TodoQueryLogic::getError());
        self::assertSame(5001, $result['branches']['task']['count']);
        self::assertCount(100, $result['items']);
        self::assertTrue($result['has_more']);
    }

    public function test_negative_outbounds_groups_sales_before_paging_and_keeps_all_totals_on_search(): void
    {
        $this->runStatements($this->prepareMigration((string)file_get_contents(dirname(__DIR__, 2)
            . '/database/migrations/20260630_000002_add_sales_return_original_line_to_order_goods.sql')));
        Db::startTrans();
        try {
            $goods = $this->createCustomerReportGoods('草鱼', 'NEGATIVE-BY-CUSTOMER', '斤');
            $sku = $this->customerReportSkuId($goods);
            $warehouse = $this->createCustomerReportWarehouse('一号仓');
            $customer = $this->createCustomer('江畔餐饮');
            $buyers = [$this->createCustomer('城南水产店'), $this->createCustomer('东街店', $customer),
                $this->createCustomer('西湖店', $customer), $this->createCustomer('正常出库客户')];
            $date = '2026-12-13';
            $scope = ['warehouse_id' => $warehouse, 'sku_id' => $sku, 'business_date' => $date];
            $base = ['tenant_id' => self::TENANT_ID, 'goods_id' => $goods, 'warehouse_id' => $warehouse, 'sku_id' => $sku];
            self::assertNotFalse(WarehouseSkuBalanceService::inbound($warehouse, $sku, '10.0000'));
            $before = TodoQueryLogic::summary()['branches']['finance']['count'];
            foreach ([[0, '9.5', '3.5'], [0, '1.2', '0'], [1, '2.8', '2.8'], [2, '2', '2'], [3, '4', null]] as $i => [$buyer, $out, $left]) {
                $order = (int)Db::name('sales_order')->insertGetId([
                    'tenant_id' => self::TENANT_ID, 'warehouse_id' => $warehouse, 'order_sn' => 'CX-700' . $i,
                    'customer_id' => $buyers[$buyer], 'settlement_customer_id' => in_array($buyer, [1, 2]) ? $customer : $buyers[$buyer],
                    'customer_name' => ['城南水产店', '东街店', '西湖店', '正常出库客户'][$buyer],
                    'settlement_status' => 'formal', 'datetimesingle' => strtotime($date),
                ]);
                $line = (int)Db::name('order_goods')->insertGetId(['tenant_id' => self::TENANT_ID, 'goods_id' => $goods,
                    'sku_id' => $sku, 'order_id' => $order, 'order_type' => 'sales', 'base_quantity' => $out]);
                Db::name('stock_flow')->insert($base + ['order_type' => 'sales', 'order_id' => $order,
                    'cost_line_id' => $line, 'flow_type' => 2, 'quantity' => $out]);
                if ($left === null) { continue; }
                $id = (int)Db::name('negative_inventory_attribution')->insertGetId($base + [
                    'delivery_item_id' => null, 'sales_order_id' => $order, 'source_type' => 'sale_outbound',
                    'source_line_id' => $line, 'negative_qty' => $left === '0' ? $out : $left, 'remaining_qty' => $left,
                    'resolution_status' => $left === '0' ? 'cost_pending' : 'open', 'cost_status' => $i === 3 ? 'confirmed' : 'pending',
                    'occurred_time' => strtotime($date)]);
                Db::name('negative_inventory_todo')->insert(['tenant_id' => self::TENANT_ID, 'attribution_id' => $id, 'status' => 'open']);
            }
            $all = NegativeOutboundQuery::lists($scope + ['status' => 'all', 'page_size' => 1]);
            self::assertSame(3, $all['summary']['customer_count']);
            self::assertSame(5, $all['summary']['outbound_count']);
            self::assertSame('19.5000', $all['summary']['outbound_qty']);
            self::assertSame('8.3000', $all['summary']['remaining_qty']);
            self::assertSame(3, $all['summary']['quantity_count']);
            self::assertSame(1, $all['summary']['cost_count']);
            self::assertTrue($all['has_more']);
            $page2 = NegativeOutboundQuery::lists($scope + ['status' => 'all', 'page_size' => 1, 'cursor' => $all['next_cursor']]);
            self::assertNotSame($page2['customers'][0]['customer_id'], $all['customers'][0]['customer_id']);
            $filtered = NegativeOutboundQuery::lists($scope + ['keyword' => '江畔']);
            self::assertSame($all['summary'], $filtered['summary']);
            self::assertCount(1, $filtered['customers']);
            self::assertSame('4.8000', $filtered['customers'][0]['remaining_qty']);
            self::assertCount(2, $filtered['customers'][0]['rows']);
            self::assertCount(1, NegativeOutboundQuery::lists($scope + ['keyword' => '7002'])['customers'][0]['rows']);
            self::assertSame($before + 1, TodoQueryLogic::summary()['branches']['finance']['count']);
            $cards = $this->financeTodoItemsByPrefix('negative-inventory-group:');
            self::assertCount(1, $cards);
            self::assertSame('negative_inventory_group', $cards[0]['target']['type']);
            self::assertEquals($scope, $cards[0]['target']['params']);
            self::assertSame(4, $cards[0]['pending_count']);
            $details = (new GoodsOperations(self::TENANT_ID, true))->summary($goods);
            self::assertTrue($details['cost_visible']);
            self::assertFalse((new GoodsOperations(self::TENANT_ID, false))->summary($goods)['cost_visible']);
            $stock = $details['stock']['rows'][0];
            self::assertSame('8.3000', $stock['negative_groups'][0]['remaining_qty']);
            self::assertSame([], $stock['exceptions']);
            // 最后一笔普通销售曾退 3 斤，改为 1 斤。冲销流水按仓库规格，不再带原销售行号。
            $return = (int)Db::name('sales_return_order')->insertGetId(['tenant_id' => self::TENANT_ID,
                'original_sales_order_id' => $order, 'warehouse_id' => $warehouse]);
            Db::name('order_goods')->insert(['tenant_id' => self::TENANT_ID, 'goods_id' => $goods, 'sku_id' => $sku,
                'order_type' => 'sales-return', 'order_id' => $return, 'original_sales_order_list_id' => $line, 'number' => 1]);
            foreach ([$line, 0, $line] as $index => $original) {
                Db::name('stock_flow')->insert($base + ['order_type' => 'sales-return', 'order_id' => $return,
                    'cost_line_id' => $original, 'flow_type' => $index === 1 ? 2 : 1, 'quantity' => $index === 2 ? 1 : 3]);
            }
            $returns = NegativeOutboundQuery::lists($scope + ['status' => 'all', 'keyword' => '正常出库']);
            self::assertSame('1.0000', $returns['summary']['returned_qty']);
            self::assertSame('3.0000', $returns['customers'][0]['rows'][0]['net_qty']);
            $this->useNonOwner(99178853);
            $this->expectException(\DomainException::class);
            NegativeOutboundQuery::lists($scope);
        } finally {
            Db::rollback();
        }
    }

    public function test_negative_outbounds_keeps_multi_group_corrections_on_the_delivery_day_and_returns_once(): void
    {
        Db::startTrans();
        try {
            $goods = $this->createCustomerReportGoods('草鱼', 'MULTIPLE-DELIVERIES', '斤');
            $warehouse = $this->createCustomerReportWarehouse('一号仓');
            $sku = $this->customerReportSkuId($goods);
            $customer = $this->createCustomer('江畔餐饮');
            $base = ['tenant_id' => self::TENANT_ID, 'warehouse_id' => $warehouse, 'sku_id' => $sku, 'goods_id' => $goods];
            $day = '2026-12-13'; $later = '2026-12-15';
            $report = (int)Db::name('customer_report')->insertGetId($this->todoReportRow('GROUP-DELIVERY', $day));
            $source = (int)Db::name('customer_report_item')->insertGetId($base + ['report_id' => $report, 'goods_name' => '草鱼',
                'unit_name' => '斤', 'base_unit_name' => '斤', 'delivery_customer_name' => '东街店']);
            $order = (int)Db::name('sales_order')->insertGetId(['tenant_id' => self::TENANT_ID, 'warehouse_id' => $warehouse,
                'customer_id' => $customer, 'customer_name' => '江畔餐饮', 'settlement_customer_id' => $customer,
                'order_sn' => 'PENDING-DELIVERY', 'datetimesingle' => strtotime($later), 'source_type' => 'customer_report',
                'source_id' => $report, 'settlement_status' => 'pending']);
            Db::name('order_goods')->insert(['tenant_id' => self::TENANT_ID, 'goods_id' => $goods, 'sku_id' => $sku,
                'order_id' => $order, 'order_type' => 'sales', 'source_line_type' => 'customer_report_item', 'source_line_id' => $source]);
            $event = (int)Db::name('fulfillment_delivery_event')->insertGetId(['tenant_id' => self::TENANT_ID,
                'report_id' => $report, 'delivered_time' => strtotime("$day 06:46"), 'idempotency_key' => 'GROUP-DELIVERY-EVENT']);
            $sale = ['sales_order_id' => $order, 'report_id' => $report, 'report_item_id' => $source];
            foreach ([1, 2] as $group) {
                $delivery = (int)Db::name('fulfillment_delivery_item')->insertGetId($base + $sale + [
                    'delivery_event_id' => $event, 'processing_group_id' => $group, 'actual_delivery_weight' => '3.0000']);
            }
            foreach (['6.0000', '1.0000'] as $index => $qty) {
                Db::name('stock_flow')->insert($base + ['order_type' => 'sales_delivery', 'order_id' => $order,
                    'cost_line_id' => $source, 'flow_type' => 2, 'quantity' => $qty]);
                $id = (int)Db::name('negative_inventory_attribution')->insertGetId($base + $sale + [
                    'source_type' => $index ? 'sale_correction' : 'sale_outbound', 'source_line_id' => $source,
                    'delivery_item_id' => $index ? null : $delivery, 'negative_qty' => '1', 'remaining_qty' => $index ? '1' : '0',
                    'resolution_status' => $index ? 'open' : 'resolved', 'occurred_time' => strtotime($index ? $later : $day)]);
                Db::name('negative_inventory_todo')->insert(['tenant_id' => self::TENANT_ID, 'attribution_id' => $id,
                    'status' => $index ? 'open' : 'closed']);
            }
            Db::name('finance_customer_return')->insert(['tenant_id' => self::TENANT_ID, 'document_id' => 994722,
                'sales_order_id' => $order, 'customer_id' => $customer, 'sku_id' => $sku, 'warehouse_id' => $warehouse,
                'original_warehouse_id' => $warehouse, 'business_date' => $later, 'quantity' => '1', 'create_time' => time(),
                'snapshot' => json_encode(['delivery_item_id' => $delivery])]);
            $scope = ['warehouse_id' => $warehouse, 'sku_id' => $sku];
            $result = NegativeOutboundQuery::lists($scope + ['business_date' => $day, 'keyword' => '东街店']);
            self::assertSame(1, $result['summary']['outbound_count']);
            self::assertSame(1, $result['summary']['pending_count']);
            self::assertSame(0, $result['summary']['closed_count']);
            self::assertSame('7.0000', $result['summary']['outbound_qty']);
            self::assertSame('6.0000', $result['summary']['net_qty']);
            self::assertSame('1.0000', $result['summary']['remaining_qty']);
            self::assertCount(2, $result['customers'][0]['rows'][0]['attributions']);
            self::assertSame($day, $this->financeTodoItemsByPrefix('negative-inventory-group:')[0]['business_date']);
            self::assertSame(0, NegativeOutboundQuery::lists($scope + ['business_date' => $later])['summary']['outbound_count']);
            $this->prepareCustomerReportRequestContext(self::OTHER_TENANT_ID);
            $this->expectException(\DomainException::class);
            NegativeOutboundQuery::lists($scope + ['business_date' => $day]);
        } finally {
            Db::rollback();
        }
    }

    public function test_negative_inventory_todo_uses_open_closed_state_and_disappears_after_processing(): void
    {
        Db::startTrans();
        try {
            $goodsId = $this->createCustomerReportGoods('待处理差额商品', 'NEGATIVE-TODO-LIFECYCLE', '斤');
            $warehouseId = $this->createCustomerReportWarehouse('待处理差额仓库');
            $skuId = $this->customerReportSkuId($goodsId);
            $attributionIds = [];
            $todoIds = [];
            foreach (['open', 'closed'] as $status) {
                $attributionIds[$status] = (int)Db::name('negative_inventory_attribution')->insertGetId([
                    'tenant_id' => self::TENANT_ID, 'goods_id' => $goodsId, 'sku_id' => $skuId,
                    'warehouse_id' => $warehouseId, 'delivery_item_id' => null, 'negative_qty' => '1.0000',
                    'remaining_qty' => $status === 'open' ? '1.0000' : '0.0000',
                    'resolution_status' => $status === 'open' ? 'open' : 'resolved', 'occurred_time' => time(),
                ]);
                $todoIds[$status] = (int)Db::name('negative_inventory_todo')->insertGetId([
                    'tenant_id' => self::TENANT_ID, 'attribution_id' => $attributionIds[$status], 'status' => $status,
                    'severity' => 'red', 'assignee_scope' => 'highest_privilege', 'resolved_by' => 0,
                    'resolved_time' => 0, 'create_time' => time(), 'update_time' => time(),
                ]);
            }

            $before = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
            self::assertNotFalse($before, TodoQueryLogic::getError());
            self::assertContains('negative-inventory:' . $todoIds['open'], array_column($before['items'], 'key'));
            self::assertNotContains('negative-inventory:' . $todoIds['closed'], array_column($before['items'], 'key'));

            Db::name('negative_inventory_todo')->where('tenant_id', self::TENANT_ID)
                ->where('attribution_id', $attributionIds['open'])->update(['status' => 'closed', 'resolved_by' => self::ADMIN_ID, 'resolved_time' => time()]);
            $after = TodoQueryLogic::lists(['branch' => 'finance', 'page_size' => 100]);
            self::assertNotFalse($after, TodoQueryLogic::getError());
            self::assertSame([], array_values(array_filter($after['items'], static fn(array $item): bool => $item['kind'] === 'negative_inventory_todo')));
        } finally {
            Db::rollback();
        }
    }

    public function test_pending_inventory_count_uses_result_document_and_is_deduplicated_across_sources_and_pages(): void
    {
        $startDocument = $this->insertFinanceDocument('inventory_count_start', 'confirmed', ['warehouse_id' => 71, 'scope' => 'all']);
        $resultDocument = $this->insertFinanceDocument('inventory_count', 'pending', FinanceInventoryCounts::input('inventory_count', [
            'count_document_id' => $startDocument, 'reason' => '实盘待核实',
            'lines' => [['sku_id' => 1, 'counted_quantity' => '2.0000', 'reason' => '', 'reason_verified' => 0]],
        ]));
        Db::name('finance_inventory_count')->insert([
            'tenant_id' => self::TENANT_ID, 'document_id' => $startDocument, 'warehouse_id' => 71,
            'status' => 'pending', 'snapshot' => json_encode(['warehouse_name' => '盘点测试仓']),
            'result_document_id' => $resultDocument, 'create_time' => strtotime('-1 day'),
        ]);

        $expectedKeys = ['finance-document:' . $resultDocument];
        for ($index = 0; $index < 21; $index++) {
            $expense = $this->insertFinanceDocument('expense', 'pending', ['actual_date' => date('Y-m-d')]);
            $expectedKeys[] = 'finance-document:' . $expense;
        }
        sort($expectedKeys);
        foreach ([1, 20] as $pageSize) {
            $items = $this->allFinanceTodoItems($pageSize);
            $keys = array_column($items, 'key');
            self::assertCount(count(array_unique($keys)), $keys, '不同来源排序日期不同时，跨页也不得重复返回同一动作');
            $documentKeys = array_values(array_filter($keys, static fn(string $key): bool => str_starts_with($key, 'finance-document:')));
            sort($documentKeys);
            self::assertSame($expectedKeys, $documentKeys, '跨来源去重不得漏掉其他待确认单据');
            $summary = TodoQueryLogic::summary();
            self::assertNotFalse($summary, TodoQueryLogic::getError());
            self::assertSame($summary['total_count'], count($items));
        }
        $related = array_values(array_filter($items, static fn(array $item): bool =>
            $item['key'] === 'finance-document:' . $resultDocument || $item['kind'] === 'finance_inventory_count'));
        self::assertCount(1, $related, '同一张盘点结果单不得以 S05 与 S12 两种身份重复出现');
        $matching = array_values(array_filter($items, static fn(array $item): bool =>
            (int)($item['target']['params']['id'] ?? $item['target']['params']['document_id'] ?? 0) === $resultDocument));
        self::assertCount(1, $matching);
        self::assertSame('finance-document:' . $resultDocument, $matching[0]['key']);
        self::assertSame('finance_document', $matching[0]['target']['type']);
        self::assertSame($resultDocument, (int)$matching[0]['target']['params']['id']);
    }

    public function test_due_payables_keep_current_categories_and_exclude_retired_employee_items(): void
    {
        $categories = [
            'payable' => ['finance.payment.prepare'],
            'expense_payable' => ['finance.payment.prepare'],
            'salary' => ['finance.salary.view', 'finance.salary.prepare'],
            'reimbursement' => ['finance.reimbursement.prepare'],
            'customer_refund' => ['finance.refund.prepare'],
            'equipment' => ['finance.equipment.prepare'],
        ];
        $sourceIds = [];
        $targets = [
            'payable' => ['supplier_payment', 'vendor'],
            'expense_payable' => ['supplier_payment', 'vendor'],
            'salary' => ['salary_payment', 'employee'],
            'reimbursement' => ['reimbursement_payment', 'employee'],
            'customer_refund' => ['customer_refund', 'customer'],
            'equipment' => ['equipment_payment', 'vendor'],
        ];
        $subjectId = 30;
        foreach (array_keys($categories) as $category) {
            $subjectId++;
            $sourceIds[$category] = (int)Db::name('finance_source')->insertGetId([
                'tenant_id' => self::TENANT_ID, 'document_id' => 900000 + $subjectId, 'category' => $category,
                'subject_id' => $subjectId, 'amount' => '12.00', 'business_date' => date('Y-m-d'),
                'due_date' => date('Y-m-d'), 'snapshot' => json_encode(['subject_name' => $category]), 'create_time' => time(),
            ]);
        }

        $ownerItems = $this->financeTodoItemsByPrefix('payable-due:');
        self::assertCount(4, $ownerItems);
        foreach ($ownerItems as $item) {
            $category = (string)$item['target']['params']['category'];
            self::assertArrayHasKey($category, $categories);
            self::assertSame('n:' . $sourceIds[$category], $item['target']['params']['source']);
            self::assertSame($category, $item['target']['params']['category']);
            self::assertSame($targets[$category][0], $item['target']['params']['action']);
            self::assertSame($targets[$category][1], $item['target']['params']['subject_kind']);
        }

        $this->useNonOwner(993410);
        self::assertSame([], $this->financeTodoItemsByPrefix('payable-due:'));
    }

    public function test_print_recovery_is_only_visible_to_an_authorized_operator(): void
    {
        $userId = 993420;
        $this->useNonOwner($userId);
        $sameUser = $this->insertSalesPrint([$userId, 'user'], 'same-user');
        $otherUser = $this->insertSalesPrint([$userId + 1, 'user'], 'other-user');
        $sameNumberOtherIdentity = $this->insertSalesPrint([$userId, 'tenant_admin'], 'same-number-admin');

        self::assertSame([], $this->financeTodoItemsByPrefix('finance-print:'));

        $this->prepareCustomerReportRequestContext();
        $ownerKeys = array_column($this->financeTodoItemsByPrefix('finance-print:'), 'key');
        self::assertContains('finance-print:' . $sameUser, $ownerKeys);
        self::assertContains('finance-print:' . $otherUser, $ownerKeys);
        self::assertContains('finance-print:' . $sameNumberOtherIdentity, $ownerKeys);
    }

    public function test_negative_lookup_accepts_exact_attribution(): void
    {
        foreach ([980101, 980102] as $attributionId) {
            Db::name('negative_inventory_attribution')->insert([
                'id' => $attributionId, 'tenant_id' => self::TENANT_ID, 'delivery_event_id' => 0,
                'delivery_item_id' => null, 'sales_order_id' => 0, 'report_id' => 0, 'report_item_id' => 0,
                'warehouse_id' => 1, 'goods_id' => 1, 'sku_id' => $attributionId, 'negative_qty' => '1.0000',
                'remaining_qty' => '1.0000', 'negative_amount' => '0.00', 'cost_status' => 'confirmed',
                'reason' => '聚焦定位测试', 'threshold_explanation' => '', 'threshold_confirmed' => 1,
                'resolution_status' => 'open', 'operator_id' => self::ADMIN_ID, 'occurred_time' => time(),
                'resolved_time' => 0, 'update_time' => time(),
            ]);
            Db::name('negative_inventory_todo')->insert([
                'tenant_id' => self::TENANT_ID, 'attribution_id' => $attributionId, 'status' => 'open',
                'severity' => 'red', 'assignee_scope' => 'highest_privilege', 'resolved_by' => 0,
                'resolved_time' => 0, 'create_time' => time(), 'update_time' => time(),
            ]);
        }
        $negative = NegativeInventoryLogic::todos(['status' => 'open', 'attribution_id' => 980102]);
        self::assertNotFalse($negative, NegativeInventoryLogic::getError());
        self::assertSame([980102], array_map('intval', array_column($negative['lists'], 'attribution_id')));
        self::assertSame('inventory_change', $negative['lists'][0]['source_type']);
        self::assertSame('', $negative['lists'][0]['goods_name']);
        self::assertSame('', $negative['lists'][0]['specification']);
        self::assertSame('', $negative['lists'][0]['base_unit_name']);
    }

    public function test_inventory_discrepancy_uses_matching_identity_and_scopes_processing_history(): void
    {
        Db::startTrans();
        try {
            $goodsId = $this->createCustomerReportGoods('改名后水产', 'DISCREPANCY-READ', '斤');
            $warehouseId = $this->createCustomerReportWarehouse('水产二仓');
            $skuId = (int)Db::name('goods_sku')->insertGetId([
                'tenant_id' => self::TENANT_ID, 'goods_id' => $goodsId, 'sku_code' => 'DISCREPANCY-READ-SKU',
                'sku_name' => '改名后水产-小规格', 'base_unit_name' => '斤',
            ]);
            $reportId = (int)Db::name('customer_report')->insertGetId([
                'tenant_id' => self::TENANT_ID, 'sn' => 'BH-DISCREPANCY-READ', 'idempotency_key' => 'discrepancy-read',
            ]);
            $lineId = (int)Db::name('customer_report_item')->insertGetId([
                'tenant_id' => self::TENANT_ID, 'report_id' => $reportId,
                'warehouse_id' => $warehouseId, 'goods_id' => $goodsId, 'sku_id' => $skuId,
                'delivery_customer_name' => '海鲜大排档', 'goods_name' => '大黄鱼',
                'sku_name' => '大黄鱼-鲜活-大号', 'unit_name' => '条', 'base_unit_name' => '斤',
            ]);
            $stock = ['warehouse_id' => $warehouseId, 'goods_id' => $goodsId, 'sku_id' => $skuId];
            $attributionId = (int)Db::name('negative_inventory_attribution')->insertGetId($stock + [
                'tenant_id' => self::TENANT_ID, 'report_id' => $reportId, 'report_item_id' => $lineId,
                'negative_qty' => '8.3000', 'remaining_qty' => '5.3000', 'source_type' => 'sale_outbound',
            ]);
            Db::name('negative_inventory_todo')->insert([
                'tenant_id' => self::TENANT_ID, 'attribution_id' => $attributionId, 'status' => 'open',
            ]);
            foreach ([
                [self::TENANT_ID, 'wait_inbound', 102],
                [self::TENANT_ID, 'record_missing_inbound', 101],
                [self::OTHER_TENANT_ID, 'retain', 103],
            ] as [$tenant, $action, $time]) {
                Db::name('negative_inventory_action')->insert([
                    'tenant_id' => $tenant, 'attribution_id' => $attributionId, 'action_type' => $action,
                    'action_time' => $time, 'idempotency_key' => 'discrepancy-history-' . $time,
                    'reason' => '原记录处理说明', 'before_snapshot' => '{}',
                ]);
            }

            $read = ['status' => 'open', 'attribution_id' => $attributionId];
            $todo = NegativeInventoryLogic::todos($read)['lists'][0];
            self::assertSame('大黄鱼', $todo['goods_name']);
            self::assertSame('鲜活-大号', $todo['specification']);
            self::assertSame('斤', $todo['base_unit_name']);
            self::assertSame('水产二仓', $todo['warehouse_name']);
            self::assertSame('海鲜大排档', $todo['delivery_customer_name']);
            self::assertSame('BH-DISCREPANCY-READ', $todo['report_sn']);
            self::assertSame('5.3000', $todo['remaining_qty']);
            self::assertSame('sale_outbound', $todo['source_type']);
            self::assertArrayNotHasKey('actions', $todo);

            $read['include_actions'] = '1';
            $history = NegativeInventoryLogic::todos($read)['lists'][0]['actions'];
            self::assertSame(['record_missing_inbound', 'wait_inbound'], array_column($history, 'action_type'));
            self::assertSame('原记录处理说明', $history[0]['reason']);
            self::assertArrayNotHasKey('before_snapshot', $history[0]);
            self::assertArrayNotHasKey('idempotency_key', $history[0]);
            self::assertFalse(NegativeInventoryLogic::todos(['include_actions' => '1']));

            Db::name('customer_report_item')->where('id', $lineId)->update(['sku_id' => $this->customerReportSkuId($goodsId)]);
            $todo = NegativeInventoryLogic::todos($read)['lists'][0];
            self::assertSame('改名后水产', $todo['goods_name']);
            self::assertSame('小规格', $todo['specification']);
            self::assertSame('', $todo['delivery_customer_name']);

            $this->prepareCustomerReportRequestContext(self::OTHER_TENANT_ID);
            self::assertSame([], NegativeInventoryLogic::todos($read)['lists']);
        } finally {
            Db::rollback();
        }
    }

    public function test_task_branch_entry_visibility_requires_owner_even_when_count_is_zero(): void
    {
        $userId = 993430;
        $this->useNonOwner($userId);
        $hidden = TodoQueryLogic::summary();
        self::assertNotFalse($hidden, TodoQueryLogic::getError());
        self::assertFalse($hidden['branches']['task']['entry_visible']);
        self::assertSame(0, $hidden['branches']['task']['count']);

        $this->prepareCustomerReportRequestContext();
        $visible = TodoQueryLogic::summary();
        self::assertNotFalse($visible, TodoQueryLogic::getError());
        self::assertTrue($visible['branches']['task']['entry_visible']);
        self::assertSame(0, $visible['branches']['task']['count']);
    }

    /** @param array<int,int> $tenants */
    private function cleanTodoFixtures(array $tenants): void
    {
        foreach (['finance_command', 'finance_sales_print', 'finance_inventory_count_measurement', 'finance_inventory_count_line',
            'finance_inventory_count', 'finance_entry', 'finance_source', 'finance_document', 'finance_period', 'finance_opening_book',
            'negative_inventory_action', 'negative_inventory_todo', 'negative_inventory_attribution',
            'pending_goods_return_resolution', 'pending_goods_return_fact', 'pending_goods_return', 'pending_goods',
            'tenant_member', 'fulfillment_delivery_event', 'customer_report_sales_document', 'sales_order',
            'line_vehicle_trip', 'fulfillment_task', 'customer_report_item', 'customer_report'] as $table) {
            Db::name($table)->whereIn('tenant_id', $tenants)->delete();
        }
    }

    /** @param array<string,mixed> $payload */
    private function insertFinanceDocument(string $type, string $status, array $payload): int
    {
        return (int)Db::name('finance_document')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'type' => $type, 'status' => $status,
            'payload' => json_encode($payload), 'confirmed_result' => '{}', 'created_by' => '{}',
            'last_modified_by' => '{}', 'confirmed_by' => '{}', 'create_time' => time(), 'update_time' => time(),
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    private function allFinanceTodoItems(int $pageSize = 100): array
    {
        $items = []; $cursor = null; $pages = 0;
        do {
            self::assertLessThan(100, ++$pages, '财务待办游标分页未收敛');
            $params = ['branch' => 'finance', 'page_size' => $pageSize];
            if ($cursor) { $params['cursor'] = $cursor; }
            $result = TodoQueryLogic::lists($params);
            self::assertNotFalse($result, TodoQueryLogic::getError());
            $items = array_merge($items, $result['items']);
            $cursor = $result['next_cursor'];
        } while ($result['has_more']);
        return $items;
    }

    /** @return array<int,array<string,mixed>> */
    private function financeTodoItemsByPrefix(string $prefix): array
    {
        return array_values(array_filter($this->allFinanceTodoItems(),
            static fn(array $item): bool => str_starts_with((string)$item['key'], $prefix)));
    }

    private function todoReportRow(string $key, string $day): array
    {
        return ['tenant_id' => self::TENANT_ID, 'sn' => $key, 'main_customer_id' => 1,
            'main_customer_name' => '待办测试客户', 'status' => 'submitted_ready', 'delivery_date' => $day,
            'submitted_time' => time(), 'idempotency_key' => $key, 'request_fingerprint' => hash('sha256', $key)];
    }

    private function useNonOwner(int $userId): void
    {
        request()->tenantId = self::TENANT_ID;
        request()->adminId = $userId;
        request()->userId = $userId;
        request()->jxcFromUserToken = true;
        request()->adminInfo = ['user_id' => $userId, 'tenant_id' => self::TENANT_ID, 'root' => 0];
    }

    /** @param array{0:int,1:string} $actor */
    private function insertSalesPrint(array $actor, string $suffix): int
    {
        static $copy = 0; $copy++;
        return (int)Db::name('finance_sales_print')->insertGetId([
            'tenant_id' => self::TENANT_ID, 'sales_id' => 770000 + $copy,
            'document_id' => 880000 + $copy, 'copy_no' => 1,
            'idempotency_key' => 'todo-print-' . $suffix . '-' . uniqid(), 'fingerprint' => hash('sha256', $suffix),
            'actor' => json_encode($actor), 'status' => 'pending', 'prepared_result' => '{}',
            'error_message' => '', 'create_time' => time(), 'finished_at' => 0,
        ]);
    }
}
