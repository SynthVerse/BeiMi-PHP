<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\GoodsOperations;
use app\api\jxc\logic\WarehouseSkuBalanceService;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

final class GoodsOperationsTest extends TestCase
{
    use CustomerReportTestSupport;

    protected function setUp(): void
    {
        $this->prepareCustomerReportRequestContext();
        $this->ensureCustomerReportTables();
        $this->cleanCustomerReportData();
    }

    protected function tearDown(): void
    {
        $this->prepareCustomerReportRequestContext();
        $this->cleanCustomerReportData();
    }

    public function test_summary_uses_warehouse_sku_balances_and_never_deducts_reservation_twice(): void
    {
        $goods = $this->createCustomerReportGoods('草鱼', 'PRODUCT-OPERATIONS', '斤');
        $sku = (int)Db::name('goods_sku')->where('tenant_id', self::TENANT_ID)->where('goods_id', $goods)->value('id');
        $first = $this->createCustomerReportWarehouse('一号仓');
        $second = $this->createCustomerReportWarehouse('二号仓');
        self::assertNotFalse(WarehouseSkuBalanceService::inbound($first, $sku, '100.0000'));
        self::assertNotFalse(WarehouseSkuBalanceService::reserve($first, $sku, '46.5000'));
        self::assertNotFalse(WarehouseSkuBalanceService::inbound($second, $sku, '86.5000'));

        $operations = new GoodsOperations(self::TENANT_ID);
        $stock = $operations->summary($goods)['stock'];
        self::assertSame('186.5000', $stock['on_hand']);
        self::assertSame('46.5000', $stock['reserved']);
        self::assertSame('140.0000', $stock['available']);
        self::assertCount(2, $stock['rows']);
        self::assertSame('53.5000', $operations->summary($goods, $first)['stock']['available']);
    }

    public function test_a_foreign_warehouse_cannot_be_used_to_query_goods_operations(): void
    {
        $goods = $this->createCustomerReportGoods('草鱼', 'PRODUCT-SCOPE', '斤');
        $warehouse = $this->createCustomerReportWarehouse('外部门店仓');
        Db::name('warehouse')->where('id', $warehouse)->update(['tenant_id' => self::OTHER_TENANT_ID]);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('仓库不在当前门店');

        (new GoodsOperations(self::TENANT_ID))->records($goods, $warehouse, 'stock', 1, 5);
    }

    public function test_trade_records_use_the_billing_unit_and_filter_unconfirmed_sales_and_foreign_lines(): void
    {
        $goods = $this->createCustomerReportGoods('草鱼', 'TRADE-UNIT', '斤');
        $sku = (int)Db::name('goods_sku')->where('tenant_id', self::TENANT_ID)->where('goods_id', $goods)->value('id');
        $warehouse = $this->createCustomerReportWarehouse('一号仓');
        $line = ['tenant_id' => self::TENANT_ID, 'goods_id' => $goods, 'sku_id' => $sku, 'units' => '斤',
            'number' => '10.0000', 'price' => '8.30', 'amount' => '83.00', 'pricing_unit_name' => '条', 'order_type' => 'sales'];
        foreach (['formal', 'pending'] as $i => $status) {
            $order = (int)Db::name('sales_order')->insertGetId([
                'tenant_id' => self::TENANT_ID, 'warehouse_id' => $warehouse, 'order_sn' => 'OPERATIONS-' . $i,
                'customer_name' => '王记餐厅', 'settlement_status' => $status, 'datetimesingle' => time() + $i,
                'source_type' => 'manual', 'source_id' => $i + 1,
            ]);
            Db::name('order_goods')->insert(['order_id' => $order] + $line);
            Db::name('order_goods')->insert(array_replace($line, ['order_id' => $order, 'tenant_id' => self::OTHER_TENANT_ID]));
        }
        $operations = new GoodsOperations(self::TENANT_ID);
        $sale = $operations->records($goods, $warehouse, 'sale', 1, 1);
        self::assertFalse($sale['has_more']);
        self::assertCount(1, $sale['rows']);
        self::assertSame('条', $sale['rows'][0]['unit']);
        self::assertSame('10.0000', $sale['rows'][0]['quantity']);
        self::assertSame('8.30', $operations->summary($goods)['prices']['sale']['price']);
    }
}
