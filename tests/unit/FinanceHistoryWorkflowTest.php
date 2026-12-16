<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\CustomerLogic;
use app\api\jxc\logic\FinanceBusinessLogic;
use app\api\jxc\logic\FinanceCostLedger;
use app\api\jxc\logic\FinanceHistory;
use app\api\jxc\logic\FinanceHistoryPayment;
use app\api\jxc\logic\FinanceIntegration;
use app\api\jxc\logic\FinanceLedger;
use app\api\jxc\logic\GoodsLogic;
use app\api\jxc\logic\GoodsOperations;
use app\api\jxc\logic\StockService;
use app\api\jxc\logic\WarehouseSkuBalanceService;
use app\common\service\jxc\StoreFinanceStart;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

final class FinanceHistoryWorkflowTest extends TestCase
{
    use CustomerReportTestSupport;

    protected function setUp(): void
    {
        $this->prepareCustomerReportRequestContext();
        $this->ensureCustomerReportTables();
        foreach (glob(dirname(__DIR__, 2) . '/database/migrations/202609*_finance_*.sql') as $migration) {
            if (str_contains(file_get_contents($migration), 'ALTER TABLE')) {
                continue;
            }
            $this->runStatements($this->prepareMigration(file_get_contents($migration)));
        }
        $this->runStatements($this->prepareMigration(file_get_contents(dirname(__DIR__, 2) .
            '/database/migrations/20261023_000001_master_creation_receipt.sql')));
        $this->clearHistory();
        Db::transaction(fn() => StoreFinanceStart::initialize(self::TENANT_ID, time(), self::ADMIN_ID));
    }

    protected function tearDown(): void
    {
        $this->clearHistory();
    }

    public function test_store_can_use_finance_and_correct_prior_debt_without_current_revenue_or_duplicate_registration(): void
    {
        self::assertTrue(FinanceIntegration::active());
        $customer = $this->createCustomer('旧欠款客户');
        $params = ['category' => 'receivable', 'subject_id' => $customer, 'mode' => 'opening', 'amount' => '1000'];
        $first = $this->confirm($params, 'begin');
        self::assertSame('1000.00', $first['recorded_amount']);
        self::assertSame('1000.00', (new FinanceLedger(self::TENANT_ID))->source($first['rows'][0]['reference'])['balance']);
        $change = $this->confirm(array_replace($params, ['amount' => '700']), 'change');
        self::assertSame('700.00', $change['recorded_amount']);
        self::assertSame('700.00', (new FinanceLedger(self::TENANT_ID))->categoryBalance('receivable', $customer));
        self::assertSame(0, Db::name('finance_entry')->where('tenant_id', self::TENANT_ID)->whereIn('metric', ['revenue', 'cash'])->count());
    }

    public function test_splitting_historical_debt_replaces_only_the_summary_balance(): void
    {
        $customer = $this->createCustomer('旧合计拆分客户');
        $scope = ['category' => 'receivable', 'subject_id' => $customer];
        $summary = $this->confirm($scope + ['mode' => 'opening', 'amount' => '1000'], 'split-summary');
        self::assertTrue($summary['rows'][0]['can_split']);
        $command = $scope + ['mode' => 'split', 'source_id' => $summary['rows'][0]['id'], 'split_rows' => [
            ['amount' => '300', 'business_date' => date('Y-m-d', strtotime('-2 days')), 'remark' => '第一笔旧货款'],
            ['amount' => '700', 'business_date' => date('Y-m-d', strtotime('-1 day'))],
        ]];
        $result = $this->confirm($command, 'split-details');
        self::assertSame('1000.00', $result['recorded_amount']);
        self::assertSame(['0.00', '300.00', '700.00'], array_column($result['rows'], 'remaining_amount'));
        self::assertSame(['summary', 'detail', 'detail'], array_column($result['rows'], 'source_mode'));
        self::assertSame([false, false, false], array_column($result['rows'], 'can_split'));
        self::assertFalse(FinanceHistory::preview($command)['can_confirm']);
        self::assertSame('1000.00', (new FinanceLedger(self::TENANT_ID))->categoryBalance('receivable', $customer));
        self::assertSame(0, Db::name('finance_entry')->where('tenant_id', self::TENANT_ID)->whereIn('metric', ['revenue', 'cash'])->count());
    }

    public function test_existing_empty_store_starts_on_creation_date_without_operator_setup(): void
    {
        Db::startTrans();
        try {
            $created = strtotime('-3 days');
            $tenant = (int)Db::name('tenant')->insertGetId(['sn' => 'HIST' . bin2hex(random_bytes(6)),
                'name' => '以前创建的空店', 'create_time' => $created, 'update_time' => $created]);
            $this->prepareCustomerReportRequestContext($tenant);
            $vendor = (int)Db::name('vendor')->insertGetId(['tenant_id' => $tenant, 'supplier_name' => '空店第一笔付款']);
            $payment = FinanceBusinessLogic::action('record', [
                'expected_tenant_id' => $tenant, 'expected_version' => 0, 'idempotency_key' => 'history-empty-first-payment',
                'type' => 'supplier_payment', 'payload' => ['subject_id' => $vendor, 'amount' => '20', 'actual_date' => date('Y-m-d'),
                    'pending_history_amount' => '20', 'pending_history_category' => 'payable'],
            ]);
            self::assertIsArray($payment, FinanceBusinessLogic::getError());
            $newBook = Db::name('finance_opening_book')->where('tenant_id', $tenant)->find();
            self::assertIsArray($newBook);
            self::assertSame('active', $newBook['status']);
            self::assertSame(date('Y-m-d', $created), Db::name('finance_preparation')->where('tenant_id', $tenant)->value('activation_date'));
            self::assertTrue(FinanceIntegration::active());
        } finally {
            Db::rollback();
            $this->prepareCustomerReportRequestContext();
        }
    }

    public function test_inventory_can_be_counted_first_and_priced_later_without_adding_quantity_again(): void
    {
        $goods = $this->createInventoryGoods('草鱼');
        $warehouse = $this->createCustomerReportWarehouse('水产一号仓');
        $sku = $this->customerReportSkuId($goods);
        $params = ['category' => 'inventory', 'subject_id' => $goods, 'warehouse_id' => $warehouse, 'sku_id' => $sku,
            'mode' => 'opening', 'amount' => '100', 'cost_total' => null];
        $first = $this->confirm($params, 'inventory');
        self::assertSame('100.0000', $first['recorded_amount']);
        self::assertSame('pending', $first['cost_status']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($warehouse, $sku));
        $priced = $this->confirm(array_replace($params, ['mode' => 'cost', 'cost_total' => '600']), 'cost');
        self::assertSame('confirmed', $priced['cost_status']);
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($warehouse, $sku));
        self::assertSame('600.000000', (new FinanceCostLedger(self::TENANT_ID))->balance($warehouse, $sku)['value']);
    }

    public function test_current_stock_after_first_sale_calculates_prior_stock_and_prices_the_sold_share(): void
    {
        $goods = $this->createInventoryGoods('先卖的草鱼');
        $warehouse = $this->createCustomerReportWarehouse('水产二号仓');
        $sku = $this->customerReportSkuId($goods);
        Db::transaction(function () use ($warehouse, $goods, $sku): void {
            $movement = WarehouseSkuBalanceService::deliverAttributedWithinTransaction($warehouse, $sku, '30', '0');
            self::assertIsArray($movement);
            $writeFlow = new \ReflectionMethod(StockService::class, 'writeFlow');
            $writeFlow->invoke(null, [
                'warehouse_id' => $warehouse, 'goods_id' => $goods, 'sku_id' => $sku, 'batch_id' => 0,
                'order_id' => 0, 'order_type' => 'sales', 'order_sn' => '历史测试',
                'flow_type' => \app\common\model\jxc\StockFlow::FLOW_OUT, 'quantity' => '30', 'remark' => '先卖后补',
            ], $movement);
        });
        self::assertSame('-30.0000', WarehouseSkuBalanceService::onHand($warehouse, $sku));
        $scope = ['category' => 'inventory', 'subject_id' => $goods, 'warehouse_id' => $warehouse, 'sku_id' => $sku,
            'mode' => 'as_of', 'as_of' => date('Y-m-d'), 'amount' => '70', 'period_complete' => 1, 'cost_total' => '600'];
        $preview = FinanceHistory::preview($scope);
        self::assertSame('100.0000', $preview['opening_amount']);
        self::assertSame('-30.0000', $preview['movement_amount']);
        $this->confirm($scope, 'sold-fish');
        self::assertSame('70.0000', WarehouseSkuBalanceService::onHand($warehouse, $sku));
        self::assertSame('420.000000', (new FinanceCostLedger(self::TENANT_ID))->balance($warehouse, $sku)['value']);
    }

    public function test_new_customer_and_all_historical_records_commit_together(): void
    {
        $params = [
            'customer_name' => '新客户顺手登记',
            'expected_tenant_id' => self::TENANT_ID,
            'idempotency_key' => 'history-test-master',
            'history_records' => [['amount' => '100.00'], ['amount' => '200.00', 'business_date' => date('Y-m-d')]],
        ];
        self::assertFalse(CustomerLogic::add($params));
        self::assertSame(0, Db::name('customer')->where(['tenant_id' => self::TENANT_ID, 'customer_name' => $params['customer_name']])->count());
        self::assertSame(0, Db::name('finance_opening_source')->where('tenant_id', self::TENANT_ID)->count());

        unset($params['history_records'][1]['business_date']);
        $created = CustomerLogic::add($params);
        self::assertIsArray($created, CustomerLogic::getError());
        self::assertSame($created, CustomerLogic::add($params));
        $history = FinanceHistory::records(['category' => 'receivable', 'subject_id' => $created['id']]);
        self::assertSame('300.00', $history['recorded_amount']);
        self::assertCount(2, $history['rows']);
    }

    public function test_pay_supplier_before_registering_old_debt_and_link_without_another_payment(): void
    {
        $vendor = (int)Db::name('vendor')->insertGetId(['tenant_id' => self::TENANT_ID, 'supplier_name' => '先付后补供应商']);
        $payment = ['expected_tenant_id' => self::TENANT_ID, 'expected_version' => 0, 'idempotency_key' => 'history-supplier-payment',
            'type' => 'supplier_payment', 'payload' => ['subject_id' => $vendor, 'amount' => '300', 'actual_date' => date('Y-m-d')]];
        self::assertFalse(FinanceBusinessLogic::action('record', $payment));
        $payment['payload'] += ['pending_history_amount' => '300', 'pending_history_category' => 'payable'];
        $paid = FinanceBusinessLogic::action('record', $payment);
        self::assertIsArray($paid, FinanceBusinessLogic::getError());
        $scope = ['subject_id' => $vendor, 'category' => 'payable'];
        $available = FinanceHistoryPayment::sources($scope);
        self::assertSame('300.00', $available['payments'][0]['remaining_amount']);
        $asOf = FinanceHistory::preview($scope + ['mode' => 'as_of', 'as_of' => date('Y-m-d'),
            'amount' => '700', 'period_complete' => 1]);
        self::assertFalse($asOf['can_confirm'], '先付但未关联时不能把核对日净额直接当旧欠款');
        $registered = $this->confirm($scope + ['mode' => 'opening', 'amount' => '1000'], 'supplier-historical');
        $allocation = $scope + ['expected_tenant_id' => self::TENANT_ID, 'idempotency_key' => 'history-payment-allocation',
            'payment_reference' => $available['payments'][0]['reference'], 'source_reference' => $registered['rows'][0]['reference'],
            'amount' => '300'];
        $result = FinanceHistoryPayment::allocate($allocation);
        self::assertSame('0.00', $result['pending_amount']);
        self::assertSame('700.00', $result['source_balance']);
        self::assertSame($result, FinanceHistoryPayment::allocate($allocation));
        self::assertSame([], FinanceHistoryPayment::sources($scope)['payments']);
        self::assertSame(1, Db::name('finance_entry')->where('tenant_id', self::TENANT_ID)->where('metric', 'cash')->count());
    }

    public function test_goods_creation_rolls_back_with_invalid_historical_stock_and_replays_without_second_inbound(): void
    {
        $warehouse = $this->createCustomerReportWarehouse('商品建档仓');
        $unit = $this->createCustomerReportUnit('斤');
        $params = [
            'name' => '新商品顺手登记', 'units' => '斤', 'unit_id' => $unit, 'price' => '8.50',
            'history_records' => [
                ['sku_key' => '__default__', 'warehouse_id' => $warehouse, 'amount' => '100.0000', 'cost_total' => null],
                ['sku_key' => 'removed=invalid', 'warehouse_id' => $warehouse, 'amount' => '20.0000', 'cost_total' => '120.00'],
            ],
            'expected_tenant_id' => self::TENANT_ID,
            'idempotency_key' => 'history-test-goods',
        ];
        self::assertFalse(GoodsLogic::add($params));
        self::assertSame(0, Db::name('goods')->where(['tenant_id' => self::TENANT_ID, 'name' => $params['name']])->count());
        self::assertSame(0, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->count());

        array_pop($params['history_records']);
        $created = GoodsLogic::add($params);
        self::assertIsArray($created, GoodsLogic::getError());
        self::assertTrue($created['history_saved']);
        self::assertSame($created, GoodsLogic::add($params));
        $sku = (int)Db::name('goods_sku')->where(['tenant_id' => self::TENANT_ID, 'goods_id' => $created['id']])->value('id');
        self::assertSame('100.0000', WarehouseSkuBalanceService::onHand($warehouse, $sku));
        self::assertSame(1, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->count());
        $operations = new GoodsOperations(self::TENANT_ID, true);
        $summary = $operations->summary($created['id']);
        self::assertSame('pending', $summary['stock']['rows'][0]['cost_status']);
        self::assertNull($summary['prices']['average']);
        $records = $operations->records($created['id'], $warehouse, 'stock', 1, 5, $sku);
        self::assertSame('history_inventory', $records['rows'][0]['source_type']);
        self::assertSame('100.0000', $records['rows'][0]['balance']);
    }

    private function createInventoryGoods(string $name): int
    {
        $goods = GoodsLogic::add([
            'name' => $name,
            'units' => '斤',
            'unit_id' => $this->createCustomerReportUnit('斤'),
            'price' => '8.50',
        ]);
        self::assertIsArray($goods, GoodsLogic::getError());
        return (int)$goods['id'];
    }

    private function confirm(array $params, string $key): array
    {
        $preview = FinanceHistory::preview($params);
        self::assertTrue($preview['can_confirm'], $preview['reason']);
        $command = $params + ['expected_tenant_id' => self::TENANT_ID,
            'preview_version' => $preview['preview_version'], 'idempotency_key' => 'history-test-' . $key];
        $response = FinanceHistory::confirm($command);
        self::assertSame($response, FinanceHistory::confirm($command));
        return $response;
    }

    private function clearHistory(): void
    {
        $this->cleanCustomerReportData();
        foreach (['finance_preparation', 'finance_setup_action', 'finance_opening_book', 'finance_opening_source',
            'finance_opening_item', 'finance_entry', 'finance_source', 'finance_document', 'finance_period',
            'finance_cost_event', 'finance_cost_effect', 'finance_cost_origin', 'finance_cost_position', 'finance_cost_shortage',
            'master_creation_receipt', 'finance_command', 'finance_money_transaction', 'vendor'] as $table) {
            Db::name($table)->where('tenant_id', self::TENANT_ID)->delete();
        }
    }
}
