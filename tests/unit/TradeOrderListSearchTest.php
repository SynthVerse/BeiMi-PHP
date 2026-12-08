<?php

declare(strict_types=1);

namespace tests\unit;

use app\Request;
use app\api\jxc\lists\SalesOrderLists;
use app\api\jxc\lists\SupplyOrderLists;
use PHPUnit\Framework\TestCase;
use think\Container;
use think\exception\HttpResponseException;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

final class TradeOrderListSearchTest extends TestCase
{
    use CustomerReportTestSupport;

    private const STORE_ID = 882281;
    private const OTHER_STORE_ID = 882282;
    private const SATURDAY_START = 1796400000;
    private const SATURDAY_END = self::SATURDAY_START + 86399;

    private Request $originalRequest;

    protected function setUp(): void
    {
        $this->originalRequest = request();
        $this->ensureCustomerReportTables();
        Db::startTrans();
    }

    protected function tearDown(): void
    {
        Db::rollback();
        Container::getInstance()->instance('request', $this->originalRequest);
    }

    public function test_purchase_goods_search_filters_by_date_before_pagination(): void
    {
        $this->purchase('P-OLD', '前日供货', self::SATURDAY_START - 1, '鲈鱼');
        $match = $this->purchase('P-BASS', '甲水产', self::SATURDAY_START, '鲜鲈鱼', '鲜鲈鱼');
        $this->purchase('P-GRASS', '乙水产', self::SATURDAY_END, '草鱼');
        $this->purchase('P-NEXT', '次日供货', self::SATURDAY_END + 1, '鲈鱼');

        $this->listRequest([
            'keyword' => '鲈鱼',
            'include_goods' => 1,
            'start_time' => self::SATURDAY_START,
            'end_time' => self::SATURDAY_END,
            'page_no' => 1,
            'page_size' => 1,
        ]);
        $list = new SupplyOrderLists();
        $rows = $list->lists();
        self::assertSame(1, $list->count());
        self::assertSame([$match], array_column($rows, 'id'));
        self::assertSame(['鲜鲈鱼'], $rows[0]['matched_goods_names']);
    }

    public function test_sales_search_checks_actual_goods_and_the_effective_ticket_for_each_order(): void
    {
        $direct = $this->sale('S-DIRECT', '甲客户', self::SATURDAY_START);
        $this->orderGoods($direct, 'sales', '鲈鱼');
        $current = $this->sale('S-REPORT-A', '乙客户', self::SATURDAY_END, 1, 71);
        $this->orderGoods($current, 'sales', '鲈鱼', 722);
        $otherWarehouse = $this->sale('S-REPORT-B', '乙客户', self::SATURDAY_END, 2, 71);
        $this->orderGoods($otherWarehouse, 'sales', '草鱼', 733);
        $this->saveTicket(71, [
            ['report_item_id' => 722, 'warehouse_id' => 1, 'ticket_goods_name' => '水库花鲈'],
            ['report_item_id' => 733, 'warehouse_id' => 2, 'ticket_goods_name' => '河草鱼'],
            ['report_item_id' => 744, 'warehouse_id' => 2, 'ticket_goods_name' => '未交货的花鲈'],
        ]);

        $pending = $this->sale('S-PENDING', '丙客户', self::SATURDAY_END, 1, 72, 'pending');
        $this->orderGoods($pending, 'sales', '鲈鱼', 777);
        $this->orderGoods($otherWarehouse, 'supply', '鲈鱼');
        $this->orderGoods($otherWarehouse, 'sales', '鲈鱼', 0, self::OTHER_STORE_ID);

        $this->listRequest(['keyword' => '鲈鱼', 'include_goods' => 1, 'page_size' => 1]);
        $list = new SalesOrderLists();
        self::assertSame(2, $list->count());
        self::assertSame([$current], array_column($list->lists(), 'id'));

        $this->listRequest(['keyword' => '鲈鱼', 'include_goods' => 1, 'page_size' => 1, 'page_no' => 2]);
        self::assertSame([$direct], array_column((new SalesOrderLists())->lists(), 'id'));

        $this->listRequest(['keyword' => '花鲈', 'include_goods' => 1]);
        $list = new SalesOrderLists();
        $rows = $list->lists();
        self::assertSame(1, $list->count());
        self::assertSame([$current], array_column($rows, 'id'));
        self::assertSame(['水库花鲈'], $rows[0]['matched_goods_names']);

        $this->listRequest(['keyword' => '专供石斑', 'include_goods' => 1]);
        self::assertSame(0, (new SalesOrderLists())->count());

        $this->listRequest(['keyword' => '鲈鱼']);
        self::assertSame(0, (new SalesOrderLists())->count());

        $this->listRequest(['keyword' => '甲客户', 'include_goods' => 1]);
        $rows = (new SalesOrderLists())->lists();
        self::assertSame([$direct], array_column($rows, 'id'));
        self::assertSame([], $rows[0]['matched_goods_names']);

        $this->listRequest(['keyword' => 'S-REPORT-B', 'include_goods' => 1]);
        self::assertSame([$otherWarehouse], array_column((new SalesOrderLists())->lists(), 'id'));
    }

    public function test_statistics_caller_can_use_date_strings_without_goods_search(): void
    {
        $this->sale('S-OLDER', '甲客户', self::SATURDAY_START - 1);
        $atStart = $this->sale('S-SAT-START', '甲客户', self::SATURDAY_START);
        $atEnd = $this->sale('S-SAT-END', '乙客户', self::SATURDAY_END);
        $this->sale('S-NEVER', '乙客户', self::SATURDAY_END + 1);

        $this->listRequest(['start_time' => '2026-12-05 00:00:00', 'end_time' => '2026-12-05 23:59:59']);
        $list = new SalesOrderLists();
        $rows = $list->lists();
        self::assertSame(2, $list->count());
        self::assertSame([$atEnd, $atStart], array_column($rows, 'id'));
        self::assertArrayNotHasKey('matched_goods_names', $rows[0]);
    }

    public function test_trade_list_rejects_a_reversed_range_after_normalizing_both_bounds(): void
    {
        $this->listRequest(['start_time' => '2026-12-05 23:59:59', 'end_time' => self::SATURDAY_START]);
        $this->expectException(HttpResponseException::class);
        new SalesOrderLists();
    }

    public function test_goods_search_treats_quotes_and_like_metacharacters_as_text(): void
    {
        $match = $this->purchase('P-SPECIAL', '甲水产', self::SATURDAY_START, "带'_%!标记的鲈鱼");
        $this->purchase('P-PLAIN', '乙水产', self::SATURDAY_START, "带'!!标记的鲈鱼");

        $this->listRequest(['keyword' => "'_%!", 'include_goods' => 1]);
        $list = new SupplyOrderLists();
        self::assertSame(1, $list->count());
        $rows = $list->lists();
        self::assertSame([$match], array_column($rows, 'id'));
        self::assertSame(["带'_%!标记的鲈鱼"], $rows[0]['matched_goods_names']);
    }

    private function listRequest(array $params): void
    {
        $request = (new Request())->setMethod('GET')->withGet($params);
        $request->tenantId = self::STORE_ID;
        Container::getInstance()->instance('request', $request);
    }

    private function purchase(string $number, string $supplier, int $date, string ...$goods): int
    {
        $id = (int)Db::name('supply_order')->insertGetId([
            'tenant_id' => self::STORE_ID,
            'order_sn' => $number,
            'supplier_name' => $supplier,
            'datetimesingle' => $date,
        ]);
        foreach ($goods as $name) {
            $this->orderGoods($id, 'supply', $name);
        }
        return $id;
    }

    private function sale(string $number, string $customer, int $date, int $warehouse = 0, ?int $report = null, string $status = 'formal'): int
    {
        return (int)Db::name('sales_order')->insertGetId([
            'tenant_id' => self::STORE_ID,
            'order_sn' => $number,
            'customer_name' => $customer,
            'datetimesingle' => $date,
            'warehouse_id' => $warehouse,
            'source_type' => $report === null ? null : 'customer_report',
            'source_id' => $report,
            'settlement_status' => $status,
        ]);
    }

    private function saveTicket(int $reportId, array $lines): void
    {
        $id = (int)Db::name('customer_report_sales_document')->insertGetId([
            'tenant_id' => self::STORE_ID,
            'report_id' => $reportId,
            'order_sn' => 'S-REPORT-A',
            'snapshot' => json_encode(['lines' => $lines], JSON_THROW_ON_ERROR),
            'approval_actor' => '{}',
            'version' => 2,
            'status' => 'issued',
            'accounting_status' => 'posted',
            'create_time' => self::SATURDAY_END,
            'update_time' => self::SATURDAY_END,
        ]);
        Db::name('customer_report_sales_revision')->insert([
            'tenant_id' => self::STORE_ID,
            'document_id' => $id,
            'version' => 1,
            'snapshot' => json_encode(['lines' => [[
                'report_item_id' => 722, 'warehouse_id' => 1, 'ticket_goods_name' => '专供石斑',
            ]]], JSON_THROW_ON_ERROR),
            'reason' => '建立测试票据',
            'actor' => '{}',
            'operation_key' => 'trade-test-first-ticket',
            'fingerprint' => '',
            'create_time' => self::SATURDAY_START,
        ]);
    }

    private function orderGoods(int $id, string $type, string $name, int $sourceLine = 0, int $tenant = self::STORE_ID): void
    {
        Db::name('order_goods')->insert([
            'tenant_id' => $tenant,
            'order_id' => $id,
            'order_type' => $type,
            'name' => $name,
            'source_line_type' => $sourceLine ? 'customer_report_item' : '',
            'source_line_id' => $sourceLine,
        ]);
    }
}
