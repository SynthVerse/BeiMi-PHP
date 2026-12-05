<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\CustomerReportCandidateLogic;
use app\api\jxc\logic\CustomerReportLogic;
use app\api\jxc\logic\SalesOrderLogic;
use tests\unit\WarehouseSkuBalanceForGoodsTestAdapter as WarehouseGoodsBalanceService;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

final class CustomerReportWorkflowTest extends TestCase
{
    use CustomerReportTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareCustomerReportRequestContext();
        $this->ensureCustomerReportTables();
        $this->cleanCustomerReportData();
        $this->createCustomerReportUnit('斤');
        $this->createCustomerReportUnit('条');
        $this->createCustomerReportUnit('件');
    }

    protected function tearDown(): void
    {
        $this->cleanCustomerReportData();
        parent::tearDown();
    }

    public function test_submit_recomputes_count_weight_partially_reserves_and_is_idempotent(): void
    {
        $customerId = $this->createCustomer('客户甲');
        $goodsId = $this->createCustomerReportGoods('桂鱼', 'CR-GUIYU');
        $warehouseId = $this->createCustomerReportWarehouse('客户报货仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '2.0000'));

        $payload = $this->submitPayload($customerId, $goodsId, $warehouseId, 'idem-guiyu', '2', '1.00', '1.50');
        $first = CustomerReportLogic::submit($payload);
        self::assertNotFalse($first, CustomerReportLogic::getError());
        self::assertSame('submitted_shortage', $first['status']);
        self::assertSame('3.0000', (string)$first['total_base_qty']);
        self::assertSame('2.0000', (string)$first['reserved_base_qty']);
        self::assertSame('1.0000', (string)$first['shortage_base_qty']);
        self::assertNotEmpty($first['task_group']['tasks']);
        self::assertSame((int)$first['id'], (int)$first['task_group']['tasks'][0]['report_id']);
        self::assertArrayHasKey('status', $first['task_group']['tasks'][0]);

        $again = CustomerReportLogic::submit($payload);
        self::assertNotFalse($again, CustomerReportLogic::getError());
        self::assertSame((int)$first['id'], (int)$again['id']);
        self::assertSame(1, Db::name('customer_report')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame('2.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
        self::assertSame('2.0000', WarehouseGoodsBalanceService::onHand($warehouseId, $goodsId));
        self::assertSame(1, CustomerReportLogic::lists([])['count']);
        self::assertSame('0.0000', CustomerReportLogic::availability(['warehouse_id' => $warehouseId, 'sku_id' => $this->customerReportSkuId($goodsId)])['available_base_qty']);

        $different = $payload; $different['items'][0]['piece_weight_max'] = '1.60';
        self::assertFalse(CustomerReportLogic::submit($different));
        self::assertSame('幂等键已用于不同的报货内容', CustomerReportLogic::getError());
    }

    public function test_candidate_only_returns_choices_and_never_creates_a_report_or_reservation(): void
    {
        $customerId = $this->createCustomer('客户甲');
        $childId = $this->createCustomer('客户甲门店', $customerId);
        $this->createCustomerReportUnit('斤');
        $goodsId = $this->createCustomerReportGoods('桂鱼', 'CR-CANDIDATE');
        $candidate = CustomerReportCandidateLogic::recognize('客户甲门店 桂鱼 2斤 8头 去鳞');

        self::assertSame('needs_confirmation', $candidate['lines'][0]['status']);
        self::assertSame($childId, (int)$candidate['lines'][0]['customer']['selected']['id']);
        self::assertSame($customerId, (int)$candidate['lines'][0]['customer']['selected']['main_customer']['id']);
        self::assertSame('客户甲', $candidate['lines'][0]['customer']['selected']['main_customer']['name']);
        self::assertSame($childId, (int)$candidate['lines'][0]['customer']['selected']['delivery_customer']['id']);
        self::assertSame($goodsId, (int)$candidate['lines'][0]['goods']['selected']['id']);
        self::assertSame('missing', $candidate['lines'][0]['attributes']['specification']['status']);
        self::assertSame([], $candidate['lines'][0]['attributes']['processing']);
        self::assertSame('missing', $candidate['lines'][0]['quantity']['status']);
        self::assertSame('2斤 8头 去鳞', $candidate['lines'][0]['line_remark']);
        self::assertSame(0, Db::name('customer_report')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(0, Db::name('customer_report_reservation')->where('tenant_id', self::TENANT_ID)->count());
    }

    public function test_grouped_submit_rolls_back_every_report_and_retries_idempotently(): void
    {
        $mainCustomerId = $this->createCustomer('统一代报总店');
        $childCustomerId = $this->createCustomer('统一代报分店', $mainCustomerId);
        $goodsId = $this->createCustomerReportGoods('分组桂鱼', 'CR-GROUPED');
        $warehouseId = $this->createCustomerReportWarehouse('分组报货仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '10.0000'));

        $main = $this->submitPayload($mainCustomerId, $goodsId, $warehouseId, 'grouped-main', '2', '1.00', '1.00');
        $child = $this->submitPayload($mainCustomerId, $goodsId, $warehouseId, 'grouped-child', '3', '1.00', '1.00');
        $child['items'][0]['delivery_customer_id'] = 999999;

        self::assertFalse(CustomerReportLogic::submitGrouped([
            'idempotency_key' => 'grouped-batch',
            'groups' => [$main, $child],
        ]));
        self::assertSame('配送客户必须是该主客户或其一级子客户', CustomerReportLogic::getError());
        self::assertSame(0, Db::name('customer_report')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame('0.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));

        $otherMainCustomerId = $this->createCustomer('另一结算主体');
        $other = $this->submitPayload($otherMainCustomerId, $goodsId, $warehouseId, 'grouped-other-main', '1', '1.00', '1.00');
        self::assertFalse(CustomerReportLogic::submitGrouped([
            'idempotency_key' => 'grouped-cross-main',
            'groups' => [$main, $other],
        ]));
        self::assertSame('一次统一代报只能属于同一个主客户', CustomerReportLogic::getError());
        self::assertSame(0, Db::name('customer_report')->where('tenant_id', self::TENANT_ID)->count());

        $child['items'][0]['delivery_customer_id'] = $childCustomerId;
        $payload = ['idempotency_key' => 'grouped-batch', 'groups' => [$main, $child]];
        $created = CustomerReportLogic::submitGrouped($payload);
        self::assertNotFalse($created, CustomerReportLogic::getError());
        self::assertCount(2, $created['reports']);
        self::assertSame([$mainCustomerId, $childCustomerId], array_map(
            static fn(array $report): int => (int)$report['items'][0]['delivery_customer_id'],
            $created['reports']
        ));
        self::assertSame('5.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));

        $retried = CustomerReportLogic::submitGrouped($payload);
        self::assertNotFalse($retried, CustomerReportLogic::getError());
        self::assertSame(array_column($created['reports'], 'id'), array_column($retried['reports'], 'id'));
        self::assertSame(2, Db::name('customer_report')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame('5.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
        self::assertSame(1, Db::name('customer_report_grouped_submission')->where('tenant_id', self::TENANT_ID)->count());

        $changed = $payload;
        $changed['groups'][1]['idempotency_key'] = 'grouped-child-altered';
        self::assertFalse(CustomerReportLogic::submitGrouped($changed));
        self::assertSame('幂等键已用于不同的分组报货内容', CustomerReportLogic::getError());
        self::assertSame(2, Db::name('customer_report')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame('5.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
    }

    public function test_duplicate_child_customer_names_require_parent_aware_confirmation(): void
    {
        $firstMainId = $this->createCustomer('大学城总店');
        $firstChildId = $this->createCustomer('采购部', $firstMainId);
        $secondMainId = $this->createCustomer('海鲜城总店');
        $secondChildId = $this->createCustomer('采购部', $secondMainId);
        $this->createCustomerReportUnit('斤');
        $this->createCustomerReportGoods('桂鱼', 'CR-DUPLICATE-CHILD');

        $candidate = CustomerReportCandidateLogic::recognize('采购部 桂鱼 2斤');
        $customer = $candidate['lines'][0]['customer'];

        self::assertSame('ambiguous', $customer['status']);
        self::assertNull($customer['selected']);
        self::assertSame([$firstChildId, $secondChildId], array_column($customer['candidates'], 'id'));
        self::assertSame(
            ['大学城总店 / 采购部', '海鲜城总店 / 采购部'],
            array_column($customer['candidates'], 'display_name')
        );
    }

    public function test_identical_customer_display_names_include_stable_distinguishing_fields(): void
    {
        $firstMainId = $this->createCustomer('同名总店', 0, '13800000001', '海珠区一号');
        $firstChildId = $this->createCustomer('采购部', $firstMainId, '13900000001', '一楼档口');
        $secondMainId = $this->createCustomer('同名总店', 0, '13800000002', '番禺区二号');
        $secondChildId = $this->createCustomer('采购部', $secondMainId, '13900000002', '二楼档口');
        $this->createCustomerReportGoods('桂鱼', 'CR-SAME-DISPLAY-CUSTOMER');

        $customer = CustomerReportCandidateLogic::recognize('采购部 桂鱼 2斤')['lines'][0]['customer'];

        self::assertSame('ambiguous', $customer['status']);
        self::assertSame([$firstChildId, $secondChildId], array_column($customer['candidates'], 'id'));
        self::assertSame(['同名总店 / 采购部', '同名总店 / 采购部'], array_column($customer['candidates'], 'display_name'));
        self::assertSame(
            ['C' . str_pad((string)$firstChildId, 8, '0', STR_PAD_LEFT), 'C' . str_pad((string)$secondChildId, 8, '0', STR_PAD_LEFT)],
            array_column($customer['candidates'], 'customer_no')
        );
        self::assertSame(['13900000001', '13900000002'], array_column($customer['candidates'], 'phone'));
        self::assertSame(['一楼档口', '二楼档口'], array_column($customer['candidates'], 'address'));
        self::assertSame('13800000001', $customer['candidates'][0]['main_customer']['phone']);
        self::assertSame('海珠区一号', $customer['candidates'][0]['main_customer']['address']);
    }

    public function test_recognition_uniquely_matches_canonical_name_and_alias_and_preserves_the_remainder(): void
    {
        $customerId = $this->createCustomer('客户甲');
        $goodsId = $this->createCustomerReportGoods('桂鱼', 'CR-RECOGNITION');
        $this->createCustomerReportAlias($goodsId, '鳜鱼');

        foreach (['桂鱼', '鳜鱼'] as $recognizedName) {
            $candidate = CustomerReportCandidateLogic::recognize(
                '客户甲 ' . $recognizedName . '15斤一条打氧'
            );
            $line = $candidate['lines'][0];

            self::assertSame('unique', $line['goods']['status']);
            self::assertSame($goodsId, (int)$line['goods']['selected']['id']);
            self::assertSame('桂鱼', $line['goods']['selected']['name']);
            self::assertSame($recognizedName, $line['goods']['selected']['matched_name']);
            self::assertSame('15斤一条打氧', $line['line_remark']);
            self::assertSame('missing', $line['quantity']['status']);
            self::assertSame('needs_confirmation', $line['status']);
        }
        self::assertSame($customerId, (int)$candidate['lines'][0]['customer']['selected']['id']);

        $unicodeWhitespace = CustomerReportCandidateLogic::recognize('客户甲 鳜　鱼打氧')['lines'][0];
        self::assertSame('unique', $unicodeWhitespace['goods']['status']);
        self::assertSame($goodsId, (int)$unicodeWhitespace['goods']['selected']['id']);
        self::assertSame('打氧', $unicodeWhitespace['line_remark']);
    }

    public function test_recognition_keeps_conflicting_name_and_alias_matches_ambiguous(): void
    {
        $canonicalGoodsId = $this->createCustomerReportGoods('桂鱼', 'CR-CANONICAL-MATCH');
        $aliasGoodsId = $this->createCustomerReportGoods('鳜鱼', 'CR-ALIAS-MATCH');
        $this->createCustomerReportAlias($aliasGoodsId, '桂鱼');

        $line = CustomerReportCandidateLogic::recognize('桂鱼15斤')['lines'][0];

        self::assertSame('ambiguous', $line['goods']['status']);
        self::assertNull($line['goods']['selected']);
        self::assertEqualsCanonicalizing(
            [$canonicalGoodsId, $aliasGoodsId],
            array_map(static fn(array $goods): int => (int)$goods['id'], $line['goods']['candidates'])
        );
        self::assertSame('needs_confirmation', $line['status']);
        self::assertFalse($line['can_submit']);

        $withoutQuantityBoundary = CustomerReportCandidateLogic::recognize('桂鱼打氧')['lines'][0];
        self::assertSame('ambiguous', $withoutQuantityBoundary['goods']['status']);
        self::assertSame('打氧', $withoutQuantityBoundary['line_remark']);
    }

    public function test_recognition_suggests_a_name_only_before_a_number_and_active_tenant_unit(): void
    {
        $this->createCustomerReportUnit('箱');
        $this->createCustomerReportUnit('袋', 0);
        $fuzzyGoodsId = $this->createCustomerReportGoods('石斑鱼干', 'CR-FUZZY-CANDIDATE');
        $singleCharacterFuzzyGoodsId = $this->createCustomerReportGoods('草鱼', 'CR-SINGLE-FUZZY');

        $activeUnit = CustomerReportCandidateLogic::recognize('石斑鱼12箱加冰')['lines'][0];
        self::assertSame('unique', $activeUnit['goods']['status']);
        self::assertContains(
            $fuzzyGoodsId,
            array_map(static fn(array $goods): int => (int)$goods['id'], $activeUnit['goods']['candidates'])
        );
        self::assertNull($activeUnit['suggested_goods_name']);
        self::assertSame('12箱加冰', $activeUnit['line_remark']);

        $singleCharacter = CustomerReportCandidateLogic::recognize('鱼12箱')['lines'][0];
        self::assertSame('ambiguous', $singleCharacter['goods']['status']);
        self::assertContains(
            $singleCharacterFuzzyGoodsId,
            array_map(static fn(array $goods): int => (int)$goods['id'], $singleCharacter['goods']['candidates'])
        );
        self::assertNull($singleCharacter['suggested_goods_name']);

        $disabledUnit = CustomerReportCandidateLogic::recognize('青斑12袋加冰')['lines'][0];
        self::assertSame('none', $disabledUnit['goods']['status']);
        self::assertNull($disabledUnit['suggested_goods_name']);
        self::assertSame('', $disabledUnit['line_remark']);
    }

    public function test_recognition_limits_the_number_of_lines_processed_per_request(): void
    {
        $this->createCustomerReportGoods('桂鱼', 'CR-LINE-LIMIT');

        $candidate = CustomerReportCandidateLogic::recognize(
            implode("\n", array_fill(0, 101, '桂鱼'))
        );

        self::assertCount(100, $candidate['lines']);
        self::assertSame(101, $candidate['total_lines']);
        self::assertSame(100, $candidate['processed_lines']);
        self::assertSame(100, $candidate['line_limit']);
        self::assertTrue($candidate['truncated']);

        $withHeader = CustomerReportCandidateLogic::recognize(
            "大学\n" . implode("\n", array_fill(0, 101, '桂鱼20斤'))
        );
        self::assertNotNull($withHeader['header']);
        self::assertCount(100, $withHeader['lines']);
        self::assertSame(101, $withHeader['total_lines']);
        self::assertTrue($withHeader['truncated']);
    }

    public function test_candidate_uses_an_exact_first_line_customer_as_the_report_header(): void
    {
        $customerId = $this->createCustomer('客户1');
        $goodsId = $this->createCustomerReportGoods('桂鱼', 'CR-FIRST-LINE-CUSTOMER');

        $candidate = CustomerReportCandidateLogic::recognize("客户1\n桂鱼20斤2斤1条");

        self::assertCount(1, $candidate['lines']);
        self::assertSame('桂鱼20斤2斤1条', $candidate['lines'][0]['source_text']);
        self::assertSame('needs_confirmation', $candidate['lines'][0]['status']);
        self::assertSame($customerId, (int)$candidate['lines'][0]['customer']['selected']['id']);
        self::assertSame($goodsId, (int)$candidate['lines'][0]['goods']['selected']['id']);
        self::assertSame('missing', $candidate['lines'][0]['quantity']['status']);
        self::assertNull($candidate['lines'][0]['quantity']['value']);
        self::assertNull($candidate['lines'][0]['quantity']['unit']);
        self::assertSame('20斤2斤1条', $candidate['lines'][0]['line_remark']);
    }

    public function test_candidate_keeps_an_unmatched_leading_label_as_a_pending_customer_header_instead_of_a_goods_line(): void
    {
        $goodsId = $this->createCustomerReportGoods('桂鱼', 'CR-PENDING-FIRST-LINE-CUSTOMER');

        $candidate = CustomerReportCandidateLogic::recognize("大学\n桂鱼20斤");

        self::assertNotNull($candidate['header']);
        self::assertSame('customer_header', $candidate['header']['type']);
        self::assertSame('大学', $candidate['header']['source_text']);
        self::assertSame('none', $candidate['header']['status']);
        self::assertSame('none', $candidate['header']['customer']['status']);
        self::assertNull($candidate['header']['customer']['selected']);
        self::assertSame('needs_customer_confirmation', $candidate['header']['handling']);
        self::assertCount(1, $candidate['lines']);
        self::assertSame('桂鱼20斤', $candidate['lines'][0]['source_text']);
        self::assertSame($goodsId, (int)$candidate['lines'][0]['goods']['selected']['id']);
    }

    public function test_candidate_applies_a_unique_partial_customer_match_from_the_first_line(): void
    {
        $customerId = $this->createCustomer('城南大学食堂');
        $goodsId = $this->createCustomerReportGoods('桂鱼', 'CR-PARTIAL-FIRST-LINE-CUSTOMER');

        $candidate = CustomerReportCandidateLogic::recognize("大学\n桂鱼20斤");

        self::assertSame('unique', $candidate['header']['status']);
        self::assertSame($customerId, (int)$candidate['header']['customer']['selected']['id']);
        self::assertSame('applied_to_lines', $candidate['header']['handling']);
        self::assertCount(1, $candidate['lines']);
        self::assertSame('needs_confirmation', $candidate['lines'][0]['status']);
        self::assertSame($customerId, (int)$candidate['lines'][0]['customer']['selected']['id']);
        self::assertSame($goodsId, (int)$candidate['lines'][0]['goods']['selected']['id']);
    }

    public function test_candidate_keeps_a_standalone_goods_name_as_a_goods_line(): void
    {
        $firstGoodsId = $this->createCustomerReportGoods('桂鱼', 'CR-FIRST-LINE-GOODS');
        $this->createCustomerReportGoods('鲈鱼', 'CR-SECOND-LINE-GOODS');

        $candidate = CustomerReportCandidateLogic::recognize("桂鱼\n鲈鱼20斤");

        self::assertNull($candidate['header']);
        self::assertCount(2, $candidate['lines']);
        self::assertSame('桂鱼', $candidate['lines'][0]['source_text']);
        self::assertSame($firstGoodsId, (int)$candidate['lines'][0]['goods']['selected']['id']);
        self::assertSame('needs_confirmation', $candidate['lines'][0]['status']);
        self::assertContains('quantity', $candidate['lines'][0]['missing_fields']);
    }

    public function test_candidate_does_not_override_an_explicit_ambiguous_customer_with_the_header_customer(): void
    {
        $main = $this->createCustomer('客户1');
        $this->createCustomer('客户甲', $main);
        $this->createCustomer('客户乙', $main);
        $this->createCustomerReportGoods('桂鱼', 'CR-AMBIGUOUS-LINE-CUSTOMER');

        $candidate = CustomerReportCandidateLogic::recognize("客户1\n客户：客户 桂鱼20斤");

        self::assertCount(1, $candidate['lines']);
        self::assertSame('ambiguous', $candidate['lines'][0]['customer']['status']);
        self::assertNull($candidate['lines'][0]['customer']['selected']);
    }

    public function test_only_direct_or_first_level_child_can_receive_the_report(): void
    {
        $main = $this->createCustomer('主客户');
        $other = $this->createCustomer('其他主客户');
        $invalidChild = $this->createCustomer('错误子客户', $other);
        $goodsId = $this->createCustomerReportGoods('8头鲍鱼', 'CR-ABALONE');
        $warehouseId = $this->createCustomerReportWarehouse('层级校验仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '10.0000'));
        $payload = $this->submitPayload($main, $goodsId, $warehouseId, 'hierarchy-reject', '2', '1.00', '1.00');
        $payload['items'][0]['delivery_customer_id'] = $invalidChild;

        self::assertFalse(CustomerReportLogic::submit($payload));
        self::assertSame('配送客户必须是该主客户或其一级子客户', CustomerReportLogic::getError());
        self::assertSame('0.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
    }

    public function test_direct_weight_uses_the_direct_quantity_and_priced_line_requires_an_explicit_pricing_unit(): void
    {
        $customerId = $this->createCustomer('按斤客户');
        $goodsId = $this->createCustomerReportGoods('基围虾', 'CR-DIRECT');
        Db::name('goods')->where('tenant_id', self::TENANT_ID)->where('id', $goodsId)->update(['units' => '斤']);
        $warehouseId = $this->createCustomerReportWarehouse('按斤报货仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '10.0000'));
        $payload = $this->submitPayload($customerId, $goodsId, $warehouseId, 'direct-weight', '2', '99.00', '99.00');
        $payload['items'][0]['unit_name'] = '斤';
        $payload['items'][0]['piece_weight_confirmed'] = 0;
        $report = CustomerReportLogic::submit($payload);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        self::assertSame('2.0000', (string)$report['total_base_qty']);

        $invalid = $payload; $invalid['idempotency_key'] = 'direct-priced'; $invalid['items'][0]['price_status'] = 'priced'; $invalid['items'][0]['price'] = '12.00';
        self::assertFalse(CustomerReportLogic::submit($invalid));
        self::assertSame('确认单价时必须同时填写计价单位', CustomerReportLogic::getError());

        $unconfirmedAttribute = $payload; $unconfirmedAttribute['idempotency_key'] = 'direct-attribute'; $unconfirmedAttribute['items'][0]['specification'] = '8头';
        self::assertFalse(CustomerReportLogic::submit($unconfirmedAttribute));
        self::assertSame('规格必须从当前商品已维护的属性中选择', CustomerReportLogic::getError());
    }

    public function test_attribute_value_must_match_its_quality_or_specification_dimension(): void
    {
        $customerId = $this->createCustomer('属性客户');
        $goodsId = $this->createCustomerReportGoods('属性桂鱼', 'CR-ATTRIBUTE');
        $warehouseId = $this->createCustomerReportWarehouse('属性仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '2.0000'));
        $templateId = (int)Db::name('goods_spec_template')->insertGetId(['tenant_id' => self::TENANT_ID, 'code' => 'aquatic_quality', 'name' => '水产属性', 'status' => 1, 'create_time' => time(), 'update_time' => time()]);
        $qualityDimension = (int)Db::name('goods_spec')->insertGetId(['tenant_id' => self::TENANT_ID, 'template_id' => $templateId, 'code' => 'quality_status', 'name' => '品质', 'status' => 1, 'create_time' => time(), 'update_time' => time()]);
        $specificationDimension = (int)Db::name('goods_spec')->insertGetId(['tenant_id' => self::TENANT_ID, 'template_id' => $templateId, 'code' => 'weight_grade', 'name' => '规格', 'status' => 1, 'create_time' => time(), 'update_time' => time()]);
        $qualityValue = (int)Db::name('goods_spec_value')->insertGetId(['tenant_id' => self::TENANT_ID, 'goods_id' => $goodsId, 'spec_id' => $qualityDimension, 'name' => '活鲜', 'code' => 'fresh', 'status' => 1, 'create_time' => time(), 'update_time' => time()]);
        $specificationValue = (int)Db::name('goods_spec_value')->insertGetId(['tenant_id' => self::TENANT_ID, 'goods_id' => $goodsId, 'spec_id' => $specificationDimension, 'name' => '8头', 'code' => 'eight', 'status' => 1, 'create_time' => time(), 'update_time' => time()]);
        $payload = $this->submitPayload($customerId, $goodsId, $warehouseId, 'attribute-type', '1', '1.00', '1.00');
        $payload['items'][0]['quality_id'] = $specificationValue;
        self::assertFalse(CustomerReportLogic::submit($payload));
        self::assertSame('品质不属于当前商品或属性类型不匹配', CustomerReportLogic::getError());

        $payload['idempotency_key'] = 'attribute-type-ready';
        $payload['items'][0]['quality_id'] = $qualityValue;
        $payload['items'][0]['spec_id'] = $specificationValue;
        $report = CustomerReportLogic::submit($payload);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        self::assertSame('活鲜', $report['items'][0]['quality_snapshot']);
        self::assertSame('8头', $report['items'][0]['specification_snapshot']);
    }

    public function test_retry_reserves_new_stock_then_cancel_releases_it(): void
    {
        $customerId = $this->createCustomer('重试客户');
        $goodsId = $this->createCustomerReportGoods('黄花鱼', 'CR-RETRY');
        $warehouseId = $this->createCustomerReportWarehouse('补预留仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '2.0000'));
        $report = CustomerReportLogic::submit($this->submitPayload($customerId, $goodsId, $warehouseId, 'retry-cancel', '2', '1.00', '1.50'));
        self::assertNotFalse($report, CustomerReportLogic::getError());
        self::assertSame('submitted_shortage', $report['status']);
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '1.0000'));

        $retried = CustomerReportLogic::retry(['id' => $report['id'], 'version' => $report['version']]);
        self::assertNotFalse($retried, CustomerReportLogic::getError());
        self::assertSame('submitted_ready', $retried['status']);
        self::assertSame('3.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));

        $cancelled = CustomerReportLogic::cancel(['id' => $retried['id'], 'version' => $retried['version'], 'reason' => '客户取消整单']);
        self::assertNotFalse($cancelled, CustomerReportLogic::getError());
        self::assertSame('cancelled', $cancelled['status']);
        self::assertSame('0.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
    }

    public function test_pending_list_count_is_filtered_on_the_server_before_pagination(): void
    {
        $customerId = $this->createCustomer('待处理计数客户');
        $goodsId = $this->createCustomerReportGoods('待处理计数商品', 'CR-PENDING-COUNT');
        $unitId = $this->createCustomerReportUnit('件');
        Db::name('goods')->where('id', $goodsId)->update(['unit_id' => $unitId]);
        Db::name('goods_sku')->where('id', $this->customerReportSkuId($goodsId))->update(['base_unit_id' => $unitId]);
        $warehouseId = $this->createCustomerReportWarehouse('待处理计数仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '2.0000'));

        foreach (['pending-count-a', 'pending-count-b'] as $key) {
            $payload = $this->submitPayload($customerId, $goodsId, $warehouseId, $key, '1', '1.00', '1.00');
            $payload['items'][0]['unit_id'] = $unitId;
            self::assertNotFalse(CustomerReportLogic::submit($payload), CustomerReportLogic::getError());
        }

        $pending = CustomerReportLogic::lists([
            'status_scope' => 'pending',
            'page_no' => 1,
            'page_size' => 1,
        ]);

        self::assertSame(2, $pending['count']);
        self::assertCount(1, $pending['lists']);
        self::assertContains($pending['lists'][0]['status'], ['submitted_ready', 'submitted_shortage']);
    }

    public function test_pending_list_puts_the_selected_date_first_before_paginating_all_dates(): void
    {
        $query = [
            'status_scope' => 'pending',
            'priority_delivery_date' => '2026-11-19',
            'page_size' => 20,
        ];
        $empty = CustomerReportLogic::lists($query);
        self::assertSame(0, $empty['count']);
        self::assertSame([], $empty['delivery_date_counts']);

        $addReport = static fn(string $key, string $status, ?string $date, int $tenant = self::TENANT_ID, ?int $deletedAt = null): int =>
            (int)Db::name('customer_report')->insertGetId([
                'tenant_id' => $tenant,
                'sn' => $key,
                'idempotency_key' => $key,
                'status' => $status,
                'delivery_date' => $date,
                'delete_time' => $deletedAt,
            ]);

        $selectedId = $addReport('pending-selected', 'submitted_pending_measurement', '2026-11-19');
        for ($i = 0; $i < 24; $i++) {
            $addReport('pending-other-' . $i, 'submitted_shortage', '2026-11-18');
        }
        $addReport('pending-other-tenant', 'submitted_ready', '2026-11-20', self::OTHER_TENANT_ID);
        $addReport('pending-completed', 'completed', '2026-11-19');
        $addReport('pending-cancelled', 'cancelled', '2026-11-18');
        $addReport('pending-deleted', 'submitted_ready', '2026-11-18', self::TENANT_ID, time());

        $first = CustomerReportLogic::lists($query);
        $second = CustomerReportLogic::lists($query + ['page_no' => 2]);

        self::assertSame(25, $first['count']);
        self::assertSame([
            ['delivery_date' => '2026-11-19', 'count' => 1],
            ['delivery_date' => '2026-11-18', 'count' => 24],
        ], $first['delivery_date_counts']);
        self::assertSame($first['delivery_date_counts'], $second['delivery_date_counts']);
        self::assertCount(20, $first['lists']);
        self::assertSame($selectedId, (int)$first['lists'][0]['id']);
        self::assertSame(array_fill(0, 5, '2026-11-18'), array_column($second['lists'], 'delivery_date'));
        self::assertSame([], array_intersect(array_column($first['lists'], 'id'), array_column($second['lists'], 'id')));

        Db::name('customer_report')->where('id', $selectedId)->update(['status' => 'completed']);
        $addReport('pending-same-date', 'submitted_ready', '2026-11-18');
        $sameDate = CustomerReportLogic::lists($query);
        self::assertSame(25, $sameDate['count']);
        self::assertSame([['delivery_date' => '2026-11-18', 'count' => 25]], $sameDate['delivery_date_counts']);
    }

    public function test_edit_uses_new_version_and_releases_the_reservation_delta(): void
    {
        $customerId = $this->createCustomer('编辑客户');
        $goodsId = $this->createCustomerReportGoods('海鲈鱼', 'CR-EDIT-DELTA');
        $warehouseId = $this->createCustomerReportWarehouse('编辑仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '10.0000'));
        $report = CustomerReportLogic::submit($this->submitPayload($customerId, $goodsId, $warehouseId, 'edit-delta', '2', '2.00', '2.00'));
        self::assertNotFalse($report, CustomerReportLogic::getError());
        self::assertSame('4.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));

        $item = $report['items'][0];
        $editedLine = $this->fulfillmentPayload($customerId, $goodsId, $warehouseId, 'edit-delta-line', '2', '')['items'][0];
        $editedLine = array_replace($editedLine, [
            'id' => $item['id'],
            'piece_weight_min' => '1.00',
            'piece_weight_max' => '1.00',
        ]);
        $edited = CustomerReportLogic::edit([
            'id' => $report['id'], 'version' => $report['version'], 'main_customer_id' => $customerId, 'remark' => '',
            'items' => [$editedLine],
        ]);
        self::assertNotFalse($edited, CustomerReportLogic::getError());
        self::assertSame('2.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
        self::assertSame('10.0000', WarehouseGoodsBalanceService::onHand($warehouseId, $goodsId));
    }

    public function test_edit_can_move_a_line_to_another_warehouse_and_remove_a_line(): void
    {
        $customerId = $this->createCustomer('编辑换仓客户');
        $goodsA = $this->createCustomerReportGoods('编辑商品甲', 'CR-EDIT-A');
        $goodsB = $this->createCustomerReportGoods('编辑商品乙', 'CR-EDIT-B');
        $warehouseA = $this->createCustomerReportWarehouse('编辑原仓');
        $warehouseB = $this->createCustomerReportWarehouse('编辑新仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseA, $goodsA, '2.0000'));
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseA, $goodsB, '2.0000'));
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseB, $goodsA, '2.0000'));
        $firstPayload = $this->fulfillmentPayload($customerId, $goodsA, $warehouseA, 'edit-move-line-a', '1', '');
        $secondPayload = $this->fulfillmentPayload($customerId, $goodsB, $warehouseA, 'edit-move-line-b', '1', '');
        $report = CustomerReportLogic::submit([
            'main_customer_id' => $customerId,
            'delivery_date' => '2026-09-30',
            'idempotency_key' => 'edit-move-delete',
            'items' => [$firstPayload['items'][0], $secondPayload['items'][0]],
        ]);
        self::assertNotFalse($report, CustomerReportLogic::getError());
        $itemA = array_values(array_filter($report['items'], static fn(array $item): bool => (int)$item['goods_id'] === $goodsA))[0];
        $editedLine = $this->fulfillmentPayload($customerId, $goodsA, $warehouseB, 'edit-move-line-edit', '1', '')['items'][0];
        $editedLine['id'] = $itemA['id'];
        $edited = CustomerReportLogic::edit([
            'id' => $report['id'], 'version' => $report['version'], 'main_customer_id' => $customerId, 'remark' => '',
            'items' => [$editedLine],
        ]);
        self::assertNotFalse($edited, CustomerReportLogic::getError());
        self::assertCount(1, $edited['items']);
        self::assertSame($warehouseB, (int)$edited['items'][0]['warehouse_id']);
        self::assertSame('0.0000', WarehouseGoodsBalanceService::reserved($warehouseA, $goodsA));
        self::assertSame('0.0000', WarehouseGoodsBalanceService::reserved($warehouseA, $goodsB));
        self::assertSame('1.0000', WarehouseGoodsBalanceService::reserved($warehouseB, $goodsA));
    }

    public function test_quantity_migration_preserves_four_decimal_stock_facts_and_two_decimal_prices(): void
    {
        $expected = [
            'la_customer_report' => ['total_base_qty', 'reserved_base_qty', 'shortage_base_qty'],
            'la_customer_report_item' => ['expected_base_qty', 'reserved_base_qty', 'shortage_base_qty', 'fulfilled_base_qty', 'piece_weight_min', 'piece_weight_max', 'price'],
            'la_customer_report_reservation' => ['reserved_base_qty', 'consumed_base_qty', 'released_base_qty'],
        ];
        foreach ($expected as $table => $fields) {
            $types = array_column(Db::query("SHOW COLUMNS FROM `{$table}`"), 'Type', 'Field');
            foreach ($fields as $field) {
                $scale = in_array($field, ['piece_weight_min', 'piece_weight_max', 'price'], true) ? 2 : 4;
                self::assertSame('decimal(18,' . $scale . ')', strtolower((string)$types[$field]), $table . '.' . $field);
            }
        }
    }

    public function test_customer_vehicle_arrangement_is_snapshotted_for_report_detail_and_task_group(): void
    {
        $customerId = $this->createCustomer('车辆快照客户');
        $goodsId = $this->createVehicleReportGoods('车辆快照桂鱼', 'CR-DELIVERY-SNAPSHOT');
        $warehouseId = $this->createCustomerReportWarehouse('车辆快照仓');
        $now = time();
        $vehicleId = (int)Db::name('customer_delivery_vehicle')->insertGetId([
            'tenant_id' => self::TENANT_ID,
            'customer_id' => $customerId,
            'earliest_delivery_time' => '06:00',
            'plate_number' => '辽A12345',
            'vehicle_location' => '东门停车区',
            'driver_phone' => '13800000001',
            'sort' => 10,
            'is_enabled' => 1,
            'operator_id' => self::ADMIN_ID,
            'version' => 1,
            'create_time' => $now,
            'update_time' => $now,
            'delete_time' => null,
        ]);

        $earlierVehicleId = (int)Db::name('customer_delivery_vehicle')->insertGetId([
            'tenant_id' => self::TENANT_ID,
            'customer_id' => $customerId,
            'earliest_delivery_time' => '05:00',
            'plate_number' => '辽A23456',
            'sort' => 20,
            'is_enabled' => 1,
            'version' => 1,
        ]);
        $payload = $this->vehicleReportPayload($customerId, $goodsId, $warehouseId, 'delivery-snapshot');
        $submitted = CustomerReportLogic::submit($payload);
        self::assertNotFalse($submitted, CustomerReportLogic::getError());
        self::assertSame([
            'delivery_method' => 'report_handoff',
            'status' => 'ready',
            'delivery_date' => '2026-08-10',
            'delivery_customer_id' => $customerId,
            'source_vehicle_id' => $vehicleId,
            'source_vehicle_version' => 1,
            'earliest_delivery_time' => '06:00',
            'vehicle_sort_time' => '06:00',
            'sort_time_override' => '',
            'plate_number' => '辽A12345',
            'vehicle_location' => '',
            'driver_phone' => '',
            'missing_fields' => [],
        ], $submitted['delivery_arrangement']);
        self::assertSame($submitted['delivery_arrangement'], $submitted['task_group']['delivery_arrangement']);
        $switched = $this->vehicleReportPayload($customerId, $goodsId, $warehouseId, 'delivery-switch');
        $switched['delivery_arrangement'] = ['source_vehicle_id' => $earlierVehicleId];
        $other = CustomerReportLogic::submit($switched);
        self::assertNotFalse($other, CustomerReportLogic::getError());
        self::assertSame('05:00', $other['delivery_arrangement']['earliest_delivery_time']);
        self::assertSame('辽A23456', $other['delivery_arrangement']['plate_number']);

        Db::name('customer_delivery_vehicle')->where('tenant_id', self::TENANT_ID)->where('id', $vehicleId)->update([
            'earliest_delivery_time' => '08:00',
            'plate_number' => '辽A99999',
            'vehicle_location' => '西门新地点',
            'driver_phone' => '',
            'version' => 2,
            'update_time' => time(),
        ]);
        $detail = CustomerReportLogic::detail(['id' => (int)$submitted['id']]);
        self::assertNotFalse($detail, CustomerReportLogic::getError());
        self::assertSame('06:00', $detail['delivery_arrangement']['earliest_delivery_time']);
        self::assertSame('辽A12345', $detail['delivery_arrangement']['plate_number']);
    }

    public function test_customer_vehicle_arrangement_allows_one_time_override_and_rejects_another_customer_vehicle(): void
    {
        $customerId = $this->createCustomer('临时安排客户');
        $otherCustomerId = $this->createCustomer('其他车辆客户');
        $goodsId = $this->createVehicleReportGoods('临时安排鲈鱼', 'CR-DELIVERY-OVERRIDE');
        $warehouseId = $this->createCustomerReportWarehouse('临时安排仓');
        $now = time();
        $vehicleId = (int)Db::name('customer_delivery_vehicle')->insertGetId([
            'tenant_id' => self::TENANT_ID,
            'customer_id' => $customerId,
            'earliest_delivery_time' => '05:00',
            'plate_number' => '辽B11111',
            'vehicle_location' => '默认地点',
            'driver_phone' => '',
            'sort' => 0,
            'is_enabled' => 1,
            'operator_id' => self::ADMIN_ID,
            'version' => 1,
            'create_time' => $now,
            'update_time' => $now,
            'delete_time' => null,
        ]);
        $otherVehicleId = (int)Db::name('customer_delivery_vehicle')->insertGetId([
            'tenant_id' => self::TENANT_ID,
            'customer_id' => $otherCustomerId,
            'earliest_delivery_time' => '06:00',
            'plate_number' => '辽B22222',
            'vehicle_location' => '其他地点',
            'driver_phone' => '',
            'sort' => 0,
            'is_enabled' => 1,
            'operator_id' => self::ADMIN_ID,
            'version' => 1,
            'create_time' => $now,
            'update_time' => $now,
            'delete_time' => null,
        ]);

        $payload = $this->vehicleReportPayload($customerId, $goodsId, $warehouseId, 'delivery-override');
        $payload['delivery_arrangement'] = [
            'source_vehicle_id' => $vehicleId,
            'sort_time_override' => '04:45',
            'plate_number' => '辽B临时01',
            'vehicle_location' => '本次临时交接点',
            'driver_phone' => '13900000002',
        ];
        $submitted = CustomerReportLogic::submit($payload);
        self::assertNotFalse($submitted, CustomerReportLogic::getError());
        self::assertSame('04:45', $submitted['delivery_arrangement']['earliest_delivery_time']);
        self::assertSame('05:00', $submitted['delivery_arrangement']['vehicle_sort_time']);
        self::assertSame('辽B11111', $submitted['delivery_arrangement']['plate_number']);
        self::assertSame('', $submitted['delivery_arrangement']['vehicle_location']);
        self::assertSame('', $submitted['delivery_arrangement']['driver_phone']);

        $invalid = $this->vehicleReportPayload($customerId, $goodsId, $warehouseId, 'delivery-wrong-customer');
        $invalid['delivery_arrangement'] = [
            'delivery_method' => 'customer_vehicle',
            'source_vehicle_id' => $otherVehicleId,
        ];
        self::assertFalse(CustomerReportLogic::submit($invalid));
        self::assertSame('所选客户候选车辆不属于本次实际收货客户', CustomerReportLogic::getError());
    }

    public function test_report_can_be_submitted_without_vehicle_or_with_only_a_sort_time(): void
    {
        $customerId = $this->createCustomer('配送方式客户');
        $goodsId = $this->createVehicleReportGoods('排序时间多宝鱼', 'CR-DELIVERY-TIME');
        $warehouseId = $this->createCustomerReportWarehouse('配送方式仓');

        $missingDate = $this->vehicleReportPayload($customerId, $goodsId, $warehouseId, 'delivery-date-required');
        unset($missingDate['delivery_date']);
        self::assertFalse(CustomerReportLogic::submit($missingDate));
        self::assertSame('请选择明确的送货日期', CustomerReportLogic::getError());

        foreach (['', '05:30'] as $override) {
            $payload = $this->vehicleReportPayload($customerId, $goodsId, $warehouseId, 'optional-vehicle-' . $override);
            $payload['delivery_arrangement'] = ['source_vehicle_id' => 0, 'sort_time_override' => $override];
            $report = CustomerReportLogic::submit($payload);
            self::assertNotFalse($report, CustomerReportLogic::getError());
            self::assertSame('ready', $report['delivery_arrangement']['status']);
            self::assertSame([], $report['delivery_arrangement']['missing_fields']);
            self::assertSame(0, $report['delivery_arrangement']['source_vehicle_id']);
            self::assertSame('', $report['delivery_arrangement']['plate_number']);
            self::assertSame($override, $report['delivery_arrangement']['earliest_delivery_time']);
        }

        $invalid = $this->vehicleReportPayload($customerId, $goodsId, $warehouseId, 'invalid-sort-time');
        $invalid['delivery_arrangement'] = ['sort_time_override' => '24:01'];
        self::assertFalse(CustomerReportLogic::submit($invalid));
        self::assertSame('排序时间格式应为 HH:MM', CustomerReportLogic::getError());
    }

    private function createVehicleReportGoods(string $name, string $code): int
    {
        $goodsId = $this->createCustomerReportGoods($name, $code);
        $unitId = (int)Db::name('goods_unit')->where(['tenant_id' => self::TENANT_ID, 'name' => '件'])->value('id');
        Db::name('goods')->where('id', $goodsId)->update(['unit_id' => $unitId]);
        Db::name('goods_sku')->where('id', $this->customerReportSkuId($goodsId))->update(['base_unit_id' => $unitId]);
        Db::name('goods_units_binding')->insert([
            'tenant_id' => self::TENANT_ID, 'goods_id' => $goodsId, 'unit_id' => $unitId,
            'unit_name' => '件', 'is_base_unit' => 1, 'status' => 1,
        ]);
        return $goodsId;
    }

    private function vehicleReportPayload(int $customerId, int $goodsId, int $warehouseId, string $key): array
    {
        return [
            'main_customer_id' => $customerId,
            'delivery_date' => '2026-08-10',
            'idempotency_key' => $key,
            'items' => [[
                'goods_id' => $goodsId,
                'sku_id' => $this->customerReportSkuId($goodsId),
                'warehouse_id' => $warehouseId,
                'unit_id' => (int)Db::name('goods')->where('id', $goodsId)->value('unit_id'),
                'unit_name' => '件',
                'order_qty' => '1',
                'price_status' => 'unpriced',
            ]],
        ];
    }

    public function test_submission_rejects_mixed_actual_receiving_customers_without_side_effects(): void
    {
        $mainCustomerId = $this->createCustomer('连锁酒楼');
        $firstChildId = $this->createCustomer('城北店', $mainCustomerId);
        $secondChildId = $this->createCustomer('城南店', $mainCustomerId);
        $goodsId = $this->createCustomerReportGoods('多宝鱼', 'CR-SINGLE-RECEIVER');
        $warehouseId = $this->createCustomerReportWarehouse('单一收货对象仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '2.0000'));

        $payload = $this->submitPayload(
            $mainCustomerId,
            $goodsId,
            $warehouseId,
            'mixed-actual-receivers',
            '1',
            '1.00',
            '1.00'
        );
        $payload['items'][0]['delivery_customer_id'] = $firstChildId;
        $secondLine = $payload['items'][0];
        $secondLine['delivery_customer_id'] = $secondChildId;
        $payload['items'][] = $secondLine;

        self::assertFalse(CustomerReportLogic::submit($payload));
        self::assertSame('一张报货单只能对应一个实际收货客户', CustomerReportLogic::getError());
        self::assertSame(0, Db::name('customer_report')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(0, Db::name('customer_report_reservation')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame('0.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
    }

    public function test_submission_rolls_back_report_reservation_and_tasks_when_a_late_write_fails(): void
    {
        $customerId = $this->createCustomer('事务回滚客户');
        $goodsId = $this->createCustomerReportGoods('事务回滚鲈鱼', 'CR-ROLLBACK');
        $warehouseId = $this->createCustomerReportWarehouse('事务回滚仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '1.0000'));
        $tableName = (string)config('database.connections.mysql.prefix') . 'customer_report_item';
        $autoIncrement = Db::query(
            'SELECT `AUTO_INCREMENT` FROM `information_schema`.`TABLES` '
            . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :table_name',
            ['table_name' => $tableName]
        );
        $nextItemId = (int)($autoIncrement[0]['AUTO_INCREMENT'] ?? 1);
        $fakeReservationId = (int)Db::name('customer_report_reservation')->insertGetId([
            'tenant_id' => self::TENANT_ID,
            'report_id' => 0,
            'report_item_id' => $nextItemId,
            'warehouse_id' => $warehouseId,
            'goods_id' => $goodsId,
            'sku_id' => $this->customerReportSkuId($goodsId),
            'reserved_base_qty' => '0.00',
            'consumed_base_qty' => '0.00',
            'released_base_qty' => '0.00',
            'status' => 'fault_injection',
            'create_time' => time(),
            'update_time' => time(),
        ]);

        try {
            $payload = $this->submitPayload(
                $customerId,
                $goodsId,
                $warehouseId,
                'late-write-rollback',
                '1',
                '1.00',
                '1.00'
            );
            self::assertFalse(CustomerReportLogic::submit($payload));
            self::assertSame(0, Db::name('customer_report')->where('tenant_id', self::TENANT_ID)->count());
            self::assertSame(0, Db::name('customer_report_item')->where('tenant_id', self::TENANT_ID)->count());
            self::assertSame(1, Db::name('customer_report_reservation')->where('id', $fakeReservationId)->count());
            self::assertSame(0, Db::name('customer_report_reservation')->where('tenant_id', self::TENANT_ID)->where('report_id', '>', 0)->count());
            self::assertSame(0, Db::name('fulfillment_task_group')->where('tenant_id', self::TENANT_ID)->count());
            self::assertSame('0.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
            self::assertSame('1.0000', WarehouseGoodsBalanceService::onHand($warehouseId, $goodsId));
        } finally {
            Db::name('customer_report_reservation')->where('id', $fakeReservationId)->delete();
        }
    }

    public function test_cross_tenant_customer_and_report_ids_cannot_cross_the_submission_boundary(): void
    {
        $mainCustomerId = $this->createCustomer('租户甲主客户');
        $goodsId = $this->createCustomerReportGoods('租户甲石斑鱼', 'CR-TENANT-BOUNDARY');
        $warehouseId = $this->createCustomerReportWarehouse('租户甲报货仓');
        $otherTenantCustomerId = (int)Db::name('customer')->insertGetId([
            'tenant_id' => self::OTHER_TENANT_ID,
            'customer_name' => '租户乙猜测客户',
            'parent_id' => 0,
            'is_disabled' => 0,
            'create_time' => time(),
            'update_time' => time(),
        ]);

        try {
            $guessedCustomerPayload = $this->submitPayload(
                $mainCustomerId,
                $goodsId,
                $warehouseId,
                'cross-tenant-customer-id',
                '1',
                '1.00',
                '1.00'
            );
            $guessedCustomerPayload['items'][0]['delivery_customer_id'] = $otherTenantCustomerId;
            self::assertFalse(CustomerReportLogic::submit($guessedCustomerPayload));
            self::assertSame('配送客户必须是该主客户或其一级子客户', CustomerReportLogic::getError());

            $validPayload = $guessedCustomerPayload;
            $validPayload['idempotency_key'] = 'tenant-a-valid-report';
            $validPayload['items'][0]['delivery_customer_id'] = $mainCustomerId;
            $report = CustomerReportLogic::submit($validPayload);
            self::assertNotFalse($report, CustomerReportLogic::getError());

            $this->prepareCustomerReportRequestContext(self::OTHER_TENANT_ID);
            self::assertFalse(CustomerReportLogic::detail(['id' => (int)$report['id']]));
            self::assertFalse(CustomerReportLogic::cancel([
                'id' => (int)$report['id'],
                'version' => (int)$report['version'],
                'reason' => '跨租户猜测取消',
            ]));

            $this->prepareCustomerReportRequestContext();
            $unchanged = CustomerReportLogic::detail(['id' => (int)$report['id']]);
            self::assertNotFalse($unchanged, CustomerReportLogic::getError());
            self::assertSame('submitted_shortage', $unchanged['status']);
        } finally {
            $this->prepareCustomerReportRequestContext();
            Db::name('customer')->where('tenant_id', self::OTHER_TENANT_ID)->where('id', $otherTenantCustomerId)->delete();
        }
    }

    public function test_two_concurrent_submissions_cannot_over_reserve_one_warehouse_balance(): void
    {
        $customerId = $this->createCustomer('并发客户');
        $goodsId = $this->createCustomerReportGoods('并发桂鱼', 'CR-CONCURRENT');
        $warehouseId = $this->createCustomerReportWarehouse('并发仓');
        self::assertNotFalse(WarehouseGoodsBalanceService::inbound($warehouseId, $goodsId, '1.0000'));
        $paths = [];
        $startPath = tempnam(sys_get_temp_dir(), 'customer-report-start-');
        unlink($startPath);
        try {
            $processes = [];
            foreach (['concurrent-a', 'concurrent-b'] as $key) {
                $inputPath = tempnam(sys_get_temp_dir(), 'customer-report-input-');
                $outputPath = tempnam(sys_get_temp_dir(), 'customer-report-output-');
                $paths[] = $inputPath; $paths[] = $outputPath;
                file_put_contents($inputPath, json_encode([
                    'tenant_id' => self::TENANT_ID, 'admin_id' => self::ADMIN_ID,
                    'report' => $this->submitPayload($customerId, $goodsId, $warehouseId, $key, '1', '1.00', '1.00'),
                ], JSON_UNESCAPED_UNICODE));
                $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/customer_report_submit_worker.php') . ' ' . escapeshellarg($inputPath) . ' ' . escapeshellarg($outputPath) . ' ' . escapeshellarg($startPath);
                $processes[] = [proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes, $outputPath];
            }
            usleep(100_000);
            touch($startPath);
            foreach ($processes as $index => [$process, $pipes]) {
                self::assertIsResource($process);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]); fclose($pipes[2]);
                $processes[$index][3] = $stdout;
                $processes[$index][4] = $stderr;
                $exitCode = proc_close($process);
                self::assertSame(
                    0,
                    $exitCode,
                    '并发报货工作进程失败：stdout=' . $stdout . '; stderr=' . $stderr
                );
            }
            $responses = array_map(
                static function (array $process): array {
                    $response = json_decode((string)file_get_contents($process[2]), true) ?: [];
                    $response['_stdout'] = (string)($process[3] ?? '');
                    $response['_stderr'] = (string)($process[4] ?? '');
                    return $response;
                },
                $processes
            );
            $statuses = array_map(static function (array $response): string {
                return (string)($response['result']['status'] ?? '');
            }, $responses);
            $diagnostic = json_encode($responses, JSON_UNESCAPED_UNICODE);
            self::assertContains('submitted_ready', $statuses, $diagnostic);
            self::assertContains('submitted_shortage', $statuses, $diagnostic);
            self::assertSame('1.0000', WarehouseGoodsBalanceService::reserved($warehouseId, $goodsId));
            self::assertSame('0.0000', WarehouseGoodsBalanceService::available($warehouseId, $goodsId));
            self::assertSame(2, CustomerReportLogic::lists([])['count']);
        } finally {
            if (is_file($startPath)) { unlink($startPath); }
            foreach ($paths as $path) { if (is_file($path)) { unlink($path); } }
        }
    }

    private function submitPayload(int $customerId, int $goodsId, int $warehouseId, string $key, string $quantity, string $minimum, string $maximum): array
    {
        $payload = $this->fulfillmentPayload($customerId, $goodsId, $warehouseId, $key, $quantity, '');
        $payload['delivery_date'] = '2026-09-30';
        $payload['items'][0]['piece_weight_min'] = $minimum;
        $payload['items'][0]['piece_weight_max'] = $maximum;
        return $payload;
    }

}
