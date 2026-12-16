<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\FinanceOpeningAssets;
use app\api\jxc\logic\FinanceOpeningService;
use app\api\jxc\logic\FinanceSetupLogic;
use PHPUnit\Framework\TestCase;
use think\facade\Config;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';
require_once __DIR__ . '/FinanceOpeningLegacyFixture.php';

final class FinanceOpeningWorkflowTest extends TestCase
{
    use CustomerReportTestSupport;
    private int $sequence = 0;

    protected function setUp(): void
    {
        $this->prepareCustomerReportRequestContext();
        $this->ensureCustomerReportTables();
        foreach (['20260907_000001_finance_preparation.sql', '20260907_000002_finance_opening.sql', '20260907_000003_finance_opening_details.sql',
            '20260907_000004_finance_business.sql', '20260907_000014_finance_cost.sql', '20261130_000002_finance_opening_compact.sql'] as $migration) {
            $this->runStatements($this->prepareMigration(file_get_contents(dirname(__DIR__, 2) . '/database/migrations/' . $migration)));
        }
        Db::execute('CREATE TABLE IF NOT EXISTS la_vendor (id int unsigned AUTO_INCREMENT PRIMARY KEY, tenant_id int unsigned NOT NULL, supplier_name varchar(100) NOT NULL) ENGINE=InnoDB');
        $this->clean();
        Config::set(['activation_mode' => 'allowlist', 'activation_tenant_ids' => []], 'finance');
    }

    protected function tearDown(): void
    {
        $this->prepareCustomerReportRequestContext();
        $this->clean();
        Config::set(['activation_mode' => 'all', 'activation_tenant_ids' => []], 'finance');
    }

    public function test_complete_opening_confirms_once_and_never_creates_current_period_transactions(): void
    {
        $account = FinanceSetupLogic::saveAccount($this->command(0) + ['name' => '期初银行', 'account_type' => 'bank']);
        self::assertNotFalse($account);
        $customer = $this->createCustomer('期初客户');
        $supplier = (int)Db::name('vendor')->insertGetId(['tenant_id' => self::TENANT_ID, 'supplier_name' => '期初供应商']);
        $this->action('item', $this->item('receipt', $customer, '800.20'));
        $this->action('item', $this->item('payable', $supplier, '600.10'));
        self::assertSame('draft', $this->ready()['status']);
        self::assertSame(0, Db::name('finance_opening_source')->where('tenant_id', self::TENANT_ID)->count());
        $pending = FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        $key = $this->command((int)$pending['version']);
        self::assertFalse(FinanceSetupLogic::openingAction('confirm', $key));
        self::assertStringContainsString('迁移验收', FinanceSetupLogic::getError());
        Config::set(['activation_tenant_ids' => [self::TENANT_ID]], 'finance');
        $beforeSales = Db::name('sales_order')->where('tenant_id', self::TENANT_ID)->count();
        $active = FinanceSetupLogic::openingAction('confirm', $key);
        self::assertNotFalse($active, FinanceSetupLogic::getError());
        self::assertSame('active', $active['status']);
        self::assertSame($active, FinanceSetupLogic::openingAction('confirm', $key));
        self::assertSame($active, FinanceSetupLogic::opening());
        self::assertSame(2, Db::name('finance_opening_source')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame($beforeSales, Db::name('sales_order')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(0, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame('0.00', Db::name('customer')->where('id', $customer)->value('order_receivable'));
        self::assertNull($active['items'][1]['historical_date']);
        $this->runStatements($this->prepareMigration(file_get_contents(dirname(__DIR__, 2) . '/database/migrations/20260907_000002_finance_opening.sql')));
        self::assertSame($active, FinanceSetupLogic::opening());
        foreach (['item', 'remove', 'review', 'reopen', 'confirm'] as $action) {
            self::assertFalse(FinanceSetupLogic::openingAction($action, $this->command((int)$active['version'])));
        }
        self::assertFalse(FinanceSetupLogic::savePreparation($this->command(1) + ['activation_date' => '2026-10-01']));
        Db::name('customer')->where('id', $customer)->update(['customer_name' => '后续改名']);
        self::assertSame($active, FinanceSetupLogic::opening(), '确认快照不随档案改名覆盖');
    }

    public function test_all_activation_mode_confirms_an_opening_without_a_tenant_allowlist_entry(): void
    {
        $this->ready();
        $pending = FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        Config::set(['activation_mode' => 'all', 'activation_tenant_ids' => []], 'finance');

        $active = FinanceSetupLogic::openingAction('confirm', $this->command((int)$pending['version']));

        self::assertNotFalse($active, FinanceSetupLogic::getError());
        self::assertSame('active', $active['status']);
    }

    public function test_unfinished_editor_is_actor_scoped_and_cannot_silently_enable(): void
    {
        $saved = $this->action('editor', ['category' => 'inventory', 'form' => ['amount' => '12.34', 'subject_id' => 0, 'entry_contract' => 2]]);
        self::assertSame('12.34', $saved['editor_drafts']['inventory']['form']['amount']);
        self::assertSame([], $saved['items']);
        self::assertSame([], (new FinanceOpeningService(self::TENANT_ID, ['type' => 'user', 'id' => 998877]))->snapshot()['editor_drafts']);
        $this->prepare();
        foreach (FinanceOpeningService::CATEGORIES as $key => $title) { $this->action('review', ['category' => $key, 'state' => 'none', 'evidence' => '测试无余额']); }
        $opening = FinanceSetupLogic::opening();
        self::assertContains('opening_editor_unfinished', array_column($opening['blocker_details'], 'code'));
        self::assertFalse(FinanceSetupLogic::openingAction('confirm', $this->command((int)$opening['version'])));
        $cleared = $this->action('editor', ['category' => 'inventory', 'clear' => true, 'form' => []]);
        self::assertSame([], $cleared['editor_drafts']);
        Config::set(['activation_tenant_ids' => [self::TENANT_ID]], 'finance');
        FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        self::assertSame('active', $this->action('confirm')['status']);
    }

    public function test_owner_can_save_a_balance_without_inventing_an_old_document_or_evidence(): void
    {
        $customer = $this->createCustomer('老板核实旧欠款');
        $params = $this->command(0) + ['entry_contract' => 2, 'category' => 'receipt', 'subject_id' => $customer, 'amount' => null];
        $saved = FinanceSetupLogic::openingAction('item', $params);
        self::assertNotFalse($saved, FinanceSetupLogic::getError());
        $item = $saved['items'][0];
        self::assertNull($item['amount']);
        self::assertSame('', $item['evidence']);
        self::assertNull($item['historical_date']);
        self::assertSame('summary', $item['source_mode']);
        self::assertSame('owner_manual', $item['details']['_capture']['origin']);
        self::assertNotSame('', $item['source_reference']);
        self::assertSame($saved, FinanceSetupLogic::openingAction('item', $params));
        $updated = $this->action('item', ['entry_contract' => 2, 'id' => $item['id'], 'category' => 'receipt', 'subject_id' => $customer, 'amount' => '60']);
        self::assertSame($item['source_reference'], $updated['items'][0]['source_reference']);
        self::assertSame('60.00', $updated['items'][0]['amount']);
        self::assertSame(0, Db::name('finance_money_transaction')->where('tenant_id', self::TENANT_ID)->count());
    }

    public function test_remark_round_trips_without_rewriting_generated_or_legacy_source_identity(): void
    {
        foreach (['', '原真实旧账编号'] as $reference) {
            $customer = $this->createCustomer('说明回显客户' . ($reference === '' ? '一' : '二'));
            $saved = $this->action('item', ['entry_contract' => 2, 'category' => 'receipt', 'subject_id' => $customer, 'amount' => '100', 'source_mode' => 'summary', 'source_reference' => $reference, 'remark' => '老板初次说明']);
            $item = array_values(array_filter($saved['items'], static fn(array $row): bool => $row['subject_id'] === $customer))[0];
            self::assertSame('老板初次说明', $item['remark']);
            $updated = $this->action('item', ['entry_contract' => 2, 'id' => $item['id'], 'category' => 'receipt', 'subject_id' => $customer, 'amount' => '100', 'source_mode' => 'detail', 'source_reference' => '不应覆盖原身份', 'remark' => '9月旧账，老板已核实']);
            $reopened = array_values(array_filter(FinanceSetupLogic::opening()['items'], static fn(array $row): bool => $row['id'] === $item['id']))[0];
            self::assertSame($item['source_reference'], $reopened['source_reference']);
            self::assertSame('9月旧账，老板已核实', $reopened['remark']);
            self::assertSame('detail', $reopened['source_mode']);
        }
    }

    public function test_unknown_amount_review_conflicts_block_activation_and_accounts_have_no_opening_requirement(): void
    {
        $customer = $this->createCustomer('未知金额客户');
        $result = $this->action('item', $this->item('receipt', $customer, null));
        self::assertNull($result['items'][0]['amount']);
        self::assertNull(array_column($result['categories'], null, 'key')['receipt']['total']);
        $this->action('review', ['category' => 'receipt', 'state' => 'none', 'evidence' => '测试冲突']);
        $result = FinanceSetupLogic::opening();
        self::assertStringContainsString('标记无余额', implode('；', $result['blockers']));
        self::assertStringContainsString('金额尚未核实', implode('；', $result['blockers']));
        FinanceSetupLogic::saveAccount($this->command(0) + ['name' => '未核实现金', 'account_type' => 'cash']);
        self::assertStringNotContainsString('缺少核实余额', implode('；', FinanceSetupLogic::opening()['blockers']));
        self::assertFalse(FinanceSetupLogic::openingAction('confirm', $this->command((int)$result['version'])));
    }

    public function test_edit_resets_category_review_and_stale_version_or_changed_retry_cannot_overwrite(): void
    {
        $customer = $this->createCustomer('并发客户');
        $data = $this->item('receipt', $customer, '20.10');
        $payload = $this->command(0) + $data;
        $first = FinanceSetupLogic::openingAction('item', $payload);
        self::assertNotFalse($first);
        self::assertSame($first, FinanceSetupLogic::openingAction('item', $payload));
        $payload['amount'] = '99.00';
        self::assertFalse(FinanceSetupLogic::openingAction('item', $payload));
        self::assertStringContainsString('同一提交标识', FinanceSetupLogic::getError());
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command(0) + $data));
        self::assertStringContainsString('已更新', FinanceSetupLogic::getError());
        $this->action('review', ['category' => 'receipt', 'state' => 'complete', 'evidence' => '已逐笔核对']);
        $result = $this->action('item', array_merge($data, ['id' => $first['items'][0]['id'], 'amount' => '30.15']));
        self::assertSame('unknown', array_column($result['categories'], null, 'key')['receipt']['review']['state']);
        self::assertSame('30.15', array_column($result['categories'], null, 'key')['receipt']['total']);
        $this->action('review', ['category' => 'receipt', 'state' => 'complete', 'evidence' => '重新核对']);
        $result = $this->action('remove', ['id' => $first['items'][0]['id']]);
        self::assertSame([], $result['items']);
        self::assertSame('unknown', array_column($result['categories'], null, 'key')['receipt']['review']['state']);
    }

    public function test_removing_saved_opening_preserves_its_editor_until_explicit_discard_or_save_as_new(): void
    {
        $customer = $this->createCustomer('误录后核对客户');
        $first = $this->action('item', array_merge($this->item('receipt', $customer, '20'), ['source_reference' => '旧单一']));
        $firstId = $first['items'][0]['id'];
        $second = $this->action('item', array_merge($this->item('receipt', $customer, '30'), ['source_reference' => '旧单二']));
        $secondId = $second['items'][1]['id'];
        $this->action('editor', ['category' => 'receipt', 'form' => ['id' => $firstId, 'amount' => '20', 'details' => []]]);
        $this->action('editor', ['category' => 'inventory', 'form' => ['id' => 0, 'amount' => '', 'details' => []]]);
        $version = (int)FinanceSetupLogic::opening()['version'];
        self::assertFalse(FinanceSetupLogic::openingAction('remove', $this->command($version - 1) + ['id' => $firstId]));
        self::assertCount(2, FinanceSetupLogic::opening()['items']);
        $removed = $this->action('remove', ['id' => $firstId]);
        self::assertSame($firstId, $removed['editor_drafts']['receipt']['form']['id']);
        self::assertSame($firstId, $removed['editor_drafts']['receipt']['base_item']['id']);
        self::assertArrayHasKey('inventory', $removed['editor_drafts']);
        $this->action('remove', ['id' => $secondId]);
        $summary = $this->action('item', ['entry_contract' => 2, 'category' => 'receipt', 'subject_id' => $customer, 'amount' => '50', 'source_mode' => 'summary']);
        self::assertCount(1, $summary['items']);
        self::assertSame('50.00', array_column($summary['categories'], null, 'key')['receipt']['total']);
    }

    public function test_editor_retains_server_baseline_across_other_actor_changes_and_explicitly_rebases(): void
    {
        $customer = $this->createCustomer('恢复基线客户');
        $first = $this->action('item', ['entry_contract' => 2, 'category' => 'receipt',
            'subject_id' => $customer, 'amount' => '20', 'details' => ['origin_reference' => '原凭据']]);
        $id = $first['items'][0]['id'];
        $baseVersion = $first['version'];
        $draft = $this->action('editor', ['category' => 'receipt', 'form' => ['id' => $id,
            'entry_contract' => 2, 'subject_id' => $customer, 'amount' => '25', 'details' => ['origin_reference' => '我修改的凭据']]]);
        self::assertSame($baseVersion, $draft['editor_drafts']['receipt']['base_version']);
        self::assertSame('20.00', $draft['editor_drafts']['receipt']['base_item']['amount']);
        request()->adminId = 992649;
        request()->userId = 992649;
        $latest = $this->action('item', ['id' => $id, 'entry_contract' => 2, 'category' => 'receipt',
            'subject_id' => $customer, 'amount' => '30', 'details' => ['origin_reference' => '同事新凭据']]);
        $this->prepareCustomerReportRequestContext();
        $restored = FinanceSetupLogic::opening();
        self::assertSame('25', $restored['editor_drafts']['receipt']['form']['amount']);
        self::assertSame('20.00', $restored['editor_drafts']['receipt']['base_item']['amount']);
        self::assertSame('30.00', $restored['items'][0]['amount']);
        $retained = $this->action('editor', ['category' => 'receipt', 'form' => $restored['editor_drafts']['receipt']['form']]);
        self::assertSame($baseVersion, $retained['editor_drafts']['receipt']['base_version']);
        $rebased = $this->action('editor', ['category' => 'receipt', 'rebase_version' => $retained['version'],
            'form' => $restored['editor_drafts']['receipt']['form']]);
        self::assertSame('30.00', $rebased['editor_drafts']['receipt']['base_item']['amount']);
        self::assertSame($retained['version'], $rebased['editor_drafts']['receipt']['base_version']);
        self::assertFalse(FinanceSetupLogic::openingAction('editor', $this->command($rebased['version']) +
            ['category' => 'receipt', 'rebase_version' => $baseVersion, 'form' => $restored['editor_drafts']['receipt']['form']]));
    }

    public function test_opening_removal_is_rejected_without_permission_and_after_submission(): void
    {
        $customer = $this->createCustomer('移除边界客户');
        $saved = $this->action('item', $this->item('receipt', $customer, '50'));
        $id = $saved['items'][0]['id'];
        request()->adminInfo = ['root' => 0, 'tenant_id' => self::TENANT_ID];
        request()->jxcFromUserToken = true; request()->userId = 996925; request()->adminId = 0;
        self::assertFalse(FinanceSetupLogic::openingAction('remove', $this->command((int)$saved['version']) + ['id' => $id]));
        $this->prepareCustomerReportRequestContext();
        self::assertCount(1, FinanceSetupLogic::opening()['items']);
        $this->ready();
        $pending = FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        self::assertFalse(FinanceSetupLogic::openingAction('remove', $this->command((int)$pending['version']) + ['id' => $id]));
        self::assertSame('pending', FinanceSetupLogic::opening()['status']);
        self::assertCount(1, FinanceSetupLogic::opening()['items']);
    }

    public function test_pending_date_changes_require_reopen_and_non_owner_cannot_confirm(): void
    {
        $this->ready();
        $pending = FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        Config::set(['activation_tenant_ids' => [self::TENANT_ID]], 'finance');
        self::assertFalse(FinanceSetupLogic::savePreparation($this->command(1) + ['activation_date' => '2026-09-02']));
        self::assertStringContainsString('退回草稿', FinanceSetupLogic::getError());
        self::assertSame('2026-09-01', FinanceSetupLogic::preparation()['activation_date']);
        $this->action('reopen');
        $pending = FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        request()->adminInfo = ['root' => 0, 'tenant_id' => self::TENANT_ID];
        request()->jxcFromUserToken = true; request()->userId = 996927; request()->adminId = 0;
        self::assertFalse(FinanceSetupLogic::opening());
        self::assertFalse(FinanceSetupLogic::openingAction('confirm', $this->command((int)$pending['version'])));
        $this->prepareCustomerReportRequestContext();
        self::assertSame('pending', FinanceSetupLogic::opening()['status']);
    }

    public function test_subjects_are_tenant_scoped_primary_customers_paginated_and_summary_cannot_mix(): void
    {
        $customer = $this->createCustomer('主客户');
        $child = $this->createCustomer('收货点', $customer);
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command(0) + $this->item('receipt', $child, '10')));
        $this->prepareCustomerReportRequestContext(self::OTHER_TENANT_ID);
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command(0) + $this->item('receipt', $customer, '10')));
        self::assertSame([], FinanceSetupLogic::opening(['category' => 'receipt'], true)['lists']);
        $this->prepareCustomerReportRequestContext();
        $this->action('item', $this->item('receipt', $customer, '10'));
        $mixed = array_merge($this->item('receipt', $customer, '20'), ['source_reference' => '另一汇总', 'source_mode' => 'summary']);
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command(1) + $mixed));
        self::assertStringContainsString('不能混用', FinanceSetupLogic::getError());
        for ($i = 0; $i < 22; $i++) { $this->createCustomer('分页客户' . $i); }
        $first = FinanceSetupLogic::opening(['category' => 'receipt', 'keyword' => '分页客户', 'page' => 1], true);
        $second = FinanceSetupLogic::opening(['category' => 'receipt', 'keyword' => '分页客户', 'page' => 2], true);
        self::assertCount(20, $first['lists']); self::assertCount(2, $second['lists']);
    }

    /** @dataProvider invalidAmounts */
    public function test_invalid_amounts_are_rejected(mixed $amount): void
    {
        $customer = $this->createCustomer('金额格式');
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command(0) + $this->item('receipt', $customer, $amount)));
        self::assertSame([], FinanceSetupLogic::opening()['items']);
    }
    public static function invalidAmounts(): array { return [[-1], ['-1'], ['1e3'], ['0'], ['1.001'], [1.1], ['1000000000000'], [[]]]; }

    public function test_retired_categories_and_invalid_dates_cannot_be_silently_accepted(): void
    {
        self::assertFalse(FinanceSetupLogic::openingAction('review', $this->command(0) + ['category' => 'excluded', 'state' => 'unresolved', 'evidence' => '范围外资料']));
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command(0) + $this->item('excluded', 1, '10')));
        $customer = $this->createCustomer('日期客户');
        $this->prepare();
        $data = $this->item('receipt', $customer, '10');
        $data['historical_date'] = '2026-09-01';
        $result = $this->action('item', $data);
        self::assertStringContainsString('必须早于', implode('；', $result['blockers']));
        $data['historical_date'] = '2026-02-30';
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command((int)$result['version']) + $data));
    }

    private function ready(): array
    {
        $this->prepare();
        foreach (array_merge(...array_column(FinanceSetupLogic::opening()['categories'], 'variants')) as $category) {
            $this->action('review', ['category' => $category['key'], 'entry_type' => $category['entry_type'], 'state' => $category['count'] ? 'complete' : 'none', 'evidence' => '按统一截点核对账本与真实流水']);
        }
        return FinanceSetupLogic::opening();
    }

    public function test_nonzero_legacy_balances_keep_their_source_type_and_do_not_recreate_income_or_expenses(): void
    {
        $customer = $this->createCustomer('往来客户');
        $vendor = (int)Db::name('vendor')->insertGetId(['tenant_id' => self::TENANT_ID, 'supplier_name' => '费用与采购往来方']);
        $entries = [
            ['recovery', $customer, '1000.00'],
            ['payable', $vendor, '200.00'], ['expense_payable', $vendor, '400.00'],
        ];
        foreach ($entries as [$category, $subject, $amount]) {
            $this->action('item', $this->extendedItem($category, $subject, $amount));
        }
        $this->ready();
        FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        Config::set(['activation_tenant_ids' => [self::TENANT_ID]], 'finance');
        $active = $this->action('confirm');
        self::assertCount(3, $active['items']);
        self::assertSame(0, Db::name('sales_order')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame(0, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame('0.00', Db::name('customer')->where('id', $customer)->value('order_receivable'));
        foreach ($entries as [$category, $subject, $amount]) {
            $type=$this->openingPayload(['category'=>$category]);
            $sources=Db::name('finance_opening_source')->where('tenant_id', self::TENANT_ID)->where('category', $type['category'])->select()->toArray();
            $source=array_values(array_filter($sources, static fn($row)=>json_decode($row['source_snapshot'],true)['entry_type']===($type['entry_type'] ?? $type['category'])))[0];
            self::assertSame($amount, $source['amount']);
            $snapshot = json_decode($source['source_snapshot'], true);
            self::assertSame('原合法来源-' . $category, $snapshot['details']['origin_reference'] ?? $snapshot['source_reference']);
        }
        self::assertSame(0, Db::name('finance_opening_source')->where('tenant_id', self::TENANT_ID)->where('category', 'account')->count());
        $this->runStatements($this->prepareMigration(file_get_contents(dirname(__DIR__, 2) . '/database/migrations/20260907_000003_finance_opening_details.sql')));
        self::assertSame($active, FinanceSetupLogic::opening());
    }

    public function test_recovery_requires_primary_customer_and_detail_sources(): void
    {
        $customer = $this->createCustomer('往来主客户');
        $child = $this->createCustomer('收货点', $customer);
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command(0) + $this->extendedItem('recovery', $child, '10')));
        $summary = array_replace($this->extendedItem('recovery', $customer, '10'), ['source_mode' => 'summary']);
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command(0) + $summary));
        self::assertStringContainsString('逐笔合法来源', FinanceSetupLogic::getError());
        $subjects = FinanceSetupLogic::opening(['category' => 'recovery'], true)['lists'];
        self::assertCount(1, $subjects);
        self::assertSame($customer, (int)$subjects[0]['id']);
        $data = $this->extendedItem('recovery', $customer, '1000'); $data['details']['receivable_reference'] = '';
        self::assertStringContainsString('原应收凭据尚未核实', implode('；', $this->action('item', $data)['blockers']));
    }

    public function test_recovery_incomplete_details_save_but_only_complete_once_both_review_fields_are_known(): void
    {
        $customer = $this->createCustomer('坏账追讨核对客户');
        $started = FinanceSetupLogic::startOpening($this->command(0) + ['mode' => 'carryover', 'activation_date' => '2026-09-01']);
        self::assertNotFalse($started, FinanceSetupLogic::getError());
        $other = FinanceSetupLogic::saveGuideCard($this->command((int)FinanceSetupLogic::opening()['version']) + ['category' => 'payment', 'entry_type' => 'payment:expense_payable', 'choice' => 'none']);
        self::assertNotFalse($other, FinanceSetupLogic::getError());
        $id = 0;
        foreach ([
            [[], ['原应收凭据', '已作坏账的事项']],
            [['receivable_reference' => '旧账本8月第53笔'], ['已作坏账的事项']],
            [['business_description' => '8月货款已作坏账，继续追讨'], ['原应收凭据']],
            [['receivable_reference' => "\u{3000}", 'business_description' => " \t\n"], ['原应收凭据', '已作坏账的事项']],
            [['receivable_reference' => "\u{0085}", 'business_description' => "\u{FEFF}"], ['原应收凭据', '已作坏账的事项']],
            [['receivable_reference' => '旧账本8月第53笔', 'business_description' => '8月货款已作坏账，继续追讨'], []],
        ] as [$details, $missing]) {
            $saved = $this->action('item', ['id' => $id, 'entry_contract' => 2, 'category' => 'recovery', 'subject_id' => $customer,
                'amount' => '10000.00', 'details' => $details]);
            $record = array_values(array_filter($saved['items'], static fn(array $row): bool => $row['category'] === 'recovery'))[0];
            $id = (int)$record['id'];
            self::assertSame('', $record['details']['origin_reference']);
            $blockers = array_values(array_filter($saved['blocker_details'], static fn(array $row): bool => $row['category'] === 'recovery' && $row['entity_type'] === 'opening_item'));
            self::assertCount(count($missing), $blockers, '每个缺项只产生一条阻断');
            foreach ($missing as $index => $label) { self::assertStringContainsString($label, $blockers[$index]['message']); }
            $result = FinanceSetupLogic::saveGuideCard($this->command((int)$saved['version']) + ['category' => 'recovery', 'choice' => 'complete']);
            if ($missing) {
                self::assertFalse($result);
                self::assertStringContainsString($missing[0], FinanceSetupLogic::getError());
                self::assertSame($saved['version'], FinanceSetupLogic::opening()['version'], '核清拒绝不升版');
            } else {
                self::assertNotFalse($result, FinanceSetupLogic::getError());
                $cards = array_column(array_merge(...array_column($result['cards'], 'variants')), null, 'entry_type');
                self::assertSame('complete', $cards['recovery']['state']);
                self::assertSame('none', $cards['payment:expense_payable']['state']);
            }
        }
    }

    private function extendedItem(string $category, int $subject, string $amount): array
    {
        return array_replace($this->item($category, $subject, $amount), ['source_reference' => '原合法来源-' . $category]) + ['details' => ['benefit_month' => '2026-08',
            'origin_reference' => '原合法来源-' . $category, 'receivable_reference' => '原已核销应收'] + ($category === 'recovery' ? ['business_description' => '历史货款已作坏账，继续追讨'] : [])];
    }

    public function test_account_rename_after_submit_does_not_create_an_opening_balance(): void
    {
        $account = FinanceSetupLogic::saveAccount($this->command(0) + ['name' => '零余额现金', 'account_type' => 'cash']);
        $this->ready();
        $pending = FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        Config::set(['activation_tenant_ids' => [self::TENANT_ID]], 'finance');
        self::assertNotFalse(FinanceSetupLogic::saveAccount($this->command(1) + ['id' => $account['id'], 'name' => '现金新名称', 'account_type' => 'cash']));
        $active = $this->action('confirm');
        self::assertSame([], $active['items']);
        self::assertSame('active', $active['status']);
    }

    public function test_source_insert_failure_rolls_back_all_new_sources_and_confirmation(): void
    {
        $firstCustomer = $this->createCustomer('回滚甲');
        $secondCustomer = $this->createCustomer('回滚乙');
        $this->action('item', $this->item('receipt', $firstCustomer, '10'));
        $this->action('item', $this->item('receipt', $secondCustomer, '20'));
        $this->ready();
        $pending = FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        Config::set(['activation_tenant_ids' => [self::TENANT_ID]], 'finance');
        // 提交后出现正式来源，先验证准备快照已经失效。
        Db::name('finance_opening_source')->insert(['tenant_id' => self::TENANT_ID, 'opening_item_id' => $pending['items'][1]['id'],
            'category' => 'receipt', 'subject_id' => $secondCustomer, 'amount' => '20.00',
            'activation_date' => '2026-09-01', 'source_snapshot' => '{}', 'create_time' => time()]);
        self::assertFalse(FinanceSetupLogic::openingAction('confirm', $this->command((int)$pending['version'])));
        self::assertStringContainsString('来源已变化', FinanceSetupLogic::getError());
        self::assertSame('pending', FinanceSetupLogic::opening()['status']);
        self::assertSame($pending['version'], FinanceSetupLogic::opening()['version']);
        self::assertSame(1, Db::name('finance_opening_source')->where('tenant_id', self::TENANT_ID)->count());

        // 重新提交记录当前来源，此时确认才能进入插入循环并在第二笔触发唯一约束。
        $this->action('reopen');
        $pending = FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        $failure = null;
        try { FinanceSetupLogic::openingAction('confirm', $this->command((int)$pending['version'])); }
        catch (\Throwable $error) { $failure = $error; }
        self::assertNotNull($failure, '确认应在第二笔正式来源触发数据库约束');
        self::assertStringContainsString('uk_opening_source', $failure->getMessage());
        self::assertSame(1, Db::name('finance_opening_source')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame('pending', FinanceSetupLogic::opening()['status']);
        self::assertSame($pending['version'], FinanceSetupLogic::opening()['version']);
        self::assertSame(0, Db::name('finance_setup_action')->where('tenant_id', self::TENANT_ID)->where('action_type', 'opening.confirm')->count());
    }
    public function test_equipment_opening_cannot_be_registered_as_a_payment(): void
    {
        $supplier = (int)Db::name('vendor')->insertGetId(['tenant_id' => self::TENANT_ID, 'supplier_name' => '设备商']);
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command(0) + [
            'category' => 'payment', 'entry_type' => 'payment:equipment', 'subject_id' => $supplier, 'amount' => '8000.00',
        ]));
        self::assertSame([], FinanceSetupLogic::opening()['items']);
    }

    public function test_first_physical_inventory_is_only_projected_on_confirmation_once(): void
    {
        $warehouse = $this->createCustomerReportWarehouse('首次盘存仓库');
        $goods = $this->createCustomerReportGoods('现实已有苹果', 'OPEN-FIRST');
        $sku = $this->customerReportSkuId($goods);
        $saved = $this->action('item', ['entry_contract' => 2, 'category' => 'inventory', 'subject_id' => 0, 'amount' => '246.90',
            'details' => ['inventory_entry' => 'first_record', 'warehouse_id' => (string)$warehouse, 'sku_id' => (string)$sku, 'quantity' => '12.345']]);
        self::assertSame(0, (int)$saved['items'][0]['subject_id']);
        self::assertSame(0, Db::name('warehouse_sku_balance')->where('tenant_id', self::TENANT_ID)->where('sku_id', $sku)->count());
        $this->ready(); Config::set(['activation_tenant_ids' => [self::TENANT_ID]], 'finance');
        $pending = FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        $params = $this->command((int)$pending['version']);
        $active = FinanceSetupLogic::openingAction('confirm', $params);
        self::assertNotFalse($active, FinanceSetupLogic::getError());
        self::assertSame('12.3450', Db::name('warehouse_sku_balance')->where('tenant_id', self::TENANT_ID)->where('sku_id', $sku)->value('on_hand_qty'));
        self::assertSame($active, FinanceSetupLogic::openingAction('confirm', $params));
        self::assertGreaterThan(0, $active['items'][0]['subject_id']);
        $cost = (new \app\api\jxc\logic\FinanceCostLedger(self::TENANT_ID))->balance($warehouse, $sku);
        self::assertSame(0, bccomp('12.3450', $cost['quantity'], 4));
        self::assertSame(0, bccomp('246.90', $cost['value'], 2));
        self::assertSame(0, Db::name('finance_money_transaction')->where('tenant_id', self::TENANT_ID)->count());
    }

    public function test_first_inventory_rejects_sku_from_another_selected_goods_without_stock_changes(): void
    {
        $warehouse = $this->createCustomerReportWarehouse('商品归属盘存仓库');
        $oldGoods = $this->createCustomerReportGoods('原商品', 'OPEN-OLD-GOODS');
        $newGoods = $this->createCustomerReportGoods('新商品', 'OPEN-NEW-GOODS');
        $sku = $this->customerReportSkuId($oldGoods);
        $version = (int)FinanceSetupLogic::opening()['version'];
        $params = $this->command($version) + ['entry_contract' => 2, 'category' => 'inventory', 'subject_id' => 0, 'amount' => '100.00',
            'details' => ['inventory_entry' => 'first_record', 'warehouse_id' => (string)$warehouse, 'goods_id' => (string)$newGoods, 'sku_id' => (string)$sku, 'quantity' => '2']];
        self::assertFalse(FinanceSetupLogic::openingAction('item', $params));
        self::assertSame($version, (int)FinanceSetupLogic::opening()['version']);
        self::assertSame([], FinanceSetupLogic::opening()['items']);
        self::assertSame(0, Db::name('warehouse_sku_balance')->where('tenant_id', self::TENANT_ID)->count());
    }

    public function test_zero_first_physical_inventory_is_blocked_before_submit_without_changing_stock(): void
    {
        $warehouse = $this->createCustomerReportWarehouse('零实物盘存仓库');
        $goods = $this->createCustomerReportGoods('零实物商品', 'OPEN-FIRST-ZERO');
        $sku = $this->customerReportSkuId($goods);
        $saved = $this->action('item', ['entry_contract' => 2, 'category' => 'inventory', 'subject_id' => 0, 'amount' => '0.00',
            'details' => ['inventory_entry' => 'first_record', 'warehouse_id' => (string)$warehouse, 'goods_id' => (string)$goods, 'sku_id' => (string)$sku, 'quantity' => '0']]);
        self::assertStringContainsString('首次实物数量须大于零', implode('；', $saved['blockers']));
        $this->prepare();
        foreach (FinanceOpeningService::CATEGORIES as $key => $title) { $this->action('review', ['category' => $key, 'state' => $key === 'inventory' ? 'complete' : 'none', 'evidence' => '核实截点']); }
        $opening = FinanceSetupLogic::opening();
        self::assertFalse(FinanceSetupLogic::openingAction('confirm', $this->command((int)$opening['version'])));
        self::assertStringContainsString('首次实物数量须大于零', implode('；', $opening['blockers']));
        self::assertSame('draft', $opening['status']);
        self::assertSame(0, Db::name('warehouse_sku_balance')->where('tenant_id', self::TENANT_ID)->count());
    }

    public function test_existing_zero_inventory_is_carried_over_without_a_new_physical_inbound(): void
    {
        $warehouse = $this->createCustomerReportWarehouse('已有零余额仓库');
        $goods = $this->createCustomerReportGoods('已有零余额商品', 'OPEN-EXISTING-ZERO');
        $sku = $this->customerReportSkuId($goods);
        $stockId = (int)Db::name('warehouse_sku_balance')->insertGetId(['tenant_id' => self::TENANT_ID, 'warehouse_id' => $warehouse, 'goods_id' => $goods, 'sku_id' => $sku, 'on_hand_qty' => '0', 'available_qty' => '0']);
        $saved = $this->action('item', ['entry_contract' => 2, 'category' => 'inventory', 'subject_id' => $stockId, 'amount' => '0', 'details' => ['quantity' => '0']]);
        self::assertStringNotContainsString('首次实物数量须大于零', implode('；', $saved['blockers']));
        $this->ready(); Config::set(['activation_tenant_ids' => [self::TENANT_ID]], 'finance');
        FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        $active = $this->action('confirm');
        self::assertSame('active', $active['status']);
        self::assertSame($stockId, (int)$active['items'][0]['subject_id']);
        self::assertSame(0, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->count());
        self::assertSame('0.0000', Db::name('warehouse_sku_balance')->where('id', $stockId)->value('on_hand_qty'));
    }

    public function test_inventory_opening_carries_quantity_and_value_without_adding_physical_stock(): void
    {
        $warehouse = $this->createCustomerReportWarehouse('期初仓库');
        $goods = $this->createCustomerReportGoods('期初商品', 'OPEN-STOCK');
        $sku = $this->customerReportSkuId($goods);
        $stockId = (int)Db::name('warehouse_sku_balance')->insertGetId(['tenant_id' => self::TENANT_ID,
            'warehouse_id' => $warehouse, 'goods_id' => $goods, 'sku_id' => $sku, 'on_hand_qty' => '12.3456', 'available_qty' => '12.3456']);
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command((int)FinanceSetupLogic::opening()['version']) + ['entry_contract' => 2, 'category' => 'inventory', 'subject_id' => $stockId, 'amount' => '246.91', 'details' => ['inventory_entry' => 'first_record', 'warehouse_id' => (string)$warehouse, 'sku_id' => (string)$sku, 'quantity' => '12.3456']]));
        self::assertStringContainsString('库存对象与仓库、规格不一致', FinanceSetupLogic::getError());
        $subjects = FinanceSetupLogic::opening(['category' => 'inventory'], true);
        self::assertNotFalse($subjects);
        self::assertSame($stockId, (int)$subjects['lists'][0]['id']);
        self::assertStringContainsString('期初仓库', $subjects['lists'][0]['name']);
        $data = $this->item('inventory', $stockId, '246.91') + ['details' => ['quantity' => '12.3456', 'origin_reference' => '盘点及成本核对']];
        $saved = $this->action('item', $data);
        self::assertFalse(FinanceSetupLogic::openingAction('item', $this->command((int)$saved['version']) + array_merge($data, ['source_reference' => '另一份重复盘点'])));
        $this->ready(); Config::set(['activation_tenant_ids' => [self::TENANT_ID]], 'finance');
        FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        $active = $this->action('confirm');
        self::assertSame('12.3456', $active['items'][0]['details']['quantity']);
        self::assertSame('12.3456', Db::name('warehouse_sku_balance')->where('id', $stockId)->value('on_hand_qty'));
        self::assertSame(0, Db::name('stock_flow')->where('tenant_id', self::TENANT_ID)->count());
    }

    public function test_inventory_names_preserve_the_joined_id_and_name_aliases(): void
    {
        $warehouse = $this->createCustomerReportWarehouse('名称映射仓库');
        $goods = $this->createCustomerReportGoods('名称映射商品', 'NAME-MAP');
        $sku = $this->customerReportSkuId($goods);
        $stockId = (int)Db::name('warehouse_sku_balance')->insertGetId(['tenant_id' => self::TENANT_ID,
            'warehouse_id' => $warehouse, 'goods_id' => $goods, 'sku_id' => $sku, 'on_hand_qty' => '1.0000', 'available_qty' => '1.0000']);

        self::assertSame(['' . $stockId => '名称映射仓库 / 名称映射商品'], FinanceOpeningAssets::inventoryNames(self::TENANT_ID, [$stockId]));
    }

    public function test_missing_inventory_opening_exposes_a_structured_direct_entry(): void
    {
        $this->prepare();
        $warehouse = $this->createCustomerReportWarehouse('待承接仓库');
        $goods = $this->createCustomerReportGoods('待承接商品', 'TODO-STOCK');
        $sku = $this->customerReportSkuId($goods);
        $stockId = (int)Db::name('warehouse_sku_balance')->insertGetId(['tenant_id' => self::TENANT_ID,
            'warehouse_id' => $warehouse, 'goods_id' => $goods, 'sku_id' => $sku, 'on_hand_qty' => '5.0000', 'available_qty' => '5.0000']);

        $opening = FinanceSetupLogic::opening();
        $blocker = array_values(array_filter($opening['blocker_details'], static fn(array $detail): bool => $detail['code'] === 'opening_inventory_subject_missing'))[0];

        self::assertSame('inventory', $blocker['category']);
        self::assertSame('opening_subject', $blocker['entity_type']);
        self::assertSame($stockId, $blocker['entity_id']);
        self::assertStringContainsString('待承接仓库', $blocker['entity_name']);
        self::assertStringContainsString('截点实物库存 #' . $stockId, $blocker['message']);
    }

    public function test_inventory_cutoff_reverses_later_movements_and_does_not_omit_sold_out_sku(): void
    {
        $this->prepare();
        $warehouse = $this->createCustomerReportWarehouse('截点仓库');
        foreach (['8.0000', '0.0000'] as $current) {
            $goods = $this->createCustomerReportGoods('截点商品' . $current, 'CUT');
            $sku = $this->customerReportSkuId($goods);
            $id = (int)Db::name('warehouse_sku_balance')->insertGetId(['tenant_id' => self::TENANT_ID,
                'warehouse_id' => $warehouse, 'goods_id' => $goods, 'sku_id' => $sku, 'on_hand_qty' => $current, 'available_qty' => $current]);
            Db::name('stock_flow')->insert(['tenant_id' => self::TENANT_ID, 'warehouse_id' => $warehouse, 'goods_id' => $goods,
                'sku_id' => $sku, 'before_stock' => '10.0000', 'after_stock' => $current, 'quantity' => bcsub('10', $current, 4),
                'flow_type' => 2, 'order_type' => 'sales', 'order_id' => 98527, 'create_time' => strtotime('2026-09-02 12:00:00')]);
            self::assertStringContainsString('截点实物库存 #' . $id, implode('；', FinanceSetupLogic::opening()['blockers']));
            $saved = $this->action('item', $this->item('inventory', $id, '200') + ['details' => ['quantity' => '10', 'origin_reference' => '8月31日盘存']]);
            self::assertStringNotContainsString('期初数量与启用截点库存不一致', implode('；', $saved['blockers']));
            $item = $saved['items'][count($saved['items']) - 1];
            self::assertSame('10.0000', $item['subject_snapshot']['cutoff_qty']);
            if ($current !== '0.0000') {
                $wrong = $this->action('item', array_merge($item, ['details' => array_merge($item['details'], ['quantity' => $current])]));
                self::assertStringContainsString('期初数量与启用截点库存不一致', implode('；', $wrong['blockers']));
                $this->action('item', $item);
            }
        }
        foreach (FinanceOpeningService::CATEGORIES as $key => $title) { $this->action('review', ['category' => $key, 'state' => $key === 'inventory' ? 'complete' : 'none', 'evidence' => '截点核实']); }
        Config::set(['activation_tenant_ids' => [self::TENANT_ID]], 'finance');
        FinanceOpeningLegacyFixture::pending(self::TENANT_ID, self::ADMIN_ID);
        $active = $this->action('confirm');
        self::assertCount(2, $active['items']);
        self::assertSame('400.00', array_values(array_filter($active['categories'], static fn(array $row): bool => $row['key'] === 'inventory'))[0]['total']);
    }

    public function test_opening_stock_lock_blocks_the_shared_sku_lock_even_before_a_balance_exists(): void
    {
        $goods = $this->createCustomerReportGoods('确认锁商品', 'OPEN-LOCK');
        $sku = $this->customerReportSkuId($goods);
        $config = config('database.connections.mysql');
        $connection = new \PDO('mysql:host=' . $config['hostname'] . ';port=' . $config['hostport'] . ';dbname=' . $config['database'], $config['username'], $config['password']);
        $connection->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $connection->exec('SET SESSION innodb_lock_wait_timeout=1');
        Db::startTrans();
        try {
            \app\api\jxc\logic\FinanceOpeningAssets::lockInventory(self::TENANT_ID);
            $blocked = false;
            try { $connection->query('SELECT id FROM la_goods_sku WHERE id=' . $sku . ' FOR UPDATE'); }
            catch (\PDOException $exception) { $blocked = ($exception->errorInfo[1] ?? 0) === 1205; }
            self::assertTrue($blocked, '权威库存写入口所需SKU锁须等待期初确认结束，未创建余额也不能绕过');
        } finally { Db::rollback(); }
        self::assertSame((string)$sku, (string)$connection->query('SELECT id FROM la_goods_sku WHERE id=' . $sku . ' FOR UPDATE')->fetchColumn());
    }

    private function prepare(string $date = '2026-09-01', int $version = 0): void
    {
        self::assertNotFalse(FinanceSetupLogic::savePreparation($this->command($version) + ['activation_date' => $date,
            'inventory_cost_reviewed' => 1, 'legacy_settlement_reviewed' => 1]), FinanceSetupLogic::getError());
    }
    private function action(string $action, array $data = []): array
    {
        $version = (int)FinanceSetupLogic::opening()['version'];
        $result = FinanceSetupLogic::openingAction($action, $this->command($version) + $this->openingPayload($data));
        self::assertNotFalse($result, FinanceSetupLogic::getError());
        return $result;
    }
    private function item(string $category, int $subject, mixed $amount): array
    {
        return $this->openingPayload(['category' => $category, 'subject_id' => $subject, 'amount' => $amount,
            'historical_date' => null, 'due_date' => null, 'source_mode' => 'detail', 'source_reference' => '旧账期初凭据', 'evidence' => '已核实截至8月31日的未结余额']);
    }
    /** 测试资料按业务用途命名，但所有真实请求均使用当前公共契约。 */
    private function openingPayload(array $data): array
    {
        $entries = ['receivable'=>['receipt','receipt'], 'payable'=>['payment','payment:supplier_payable'],
            'expense_payable'=>['payment','payment:expense_payable']];
        if (isset($entries[$data['category'] ?? ''])) { [$data['category'],$data['entry_type']]=$entries[$data['category']]; }
        return $data;
    }
    private function command(int $version): array
    {
        return ['expected_tenant_id' => self::TENANT_ID, 'expected_version' => $version, 'idempotency_key' => 'opening-workflow-' . ++$this->sequence];
    }
    private function clean(): void
    {
        foreach (['finance_cost_effect', 'finance_cost_event', 'finance_cost_shortage', 'finance_cost_position', 'finance_cost_origin', 'finance_period'] as $table) {
            Db::name($table)->whereIn('tenant_id', [self::TENANT_ID, self::OTHER_TENANT_ID])->delete();
        }
        foreach (['finance_opening_item_detail', 'finance_opening_source', 'finance_opening_item', 'finance_opening_book', 'finance_setup_action', 'finance_account', 'finance_preparation', 'vendor'] as $table) {
            Db::name($table)->whereIn('tenant_id', [self::TENANT_ID, self::OTHER_TENANT_ID])->delete();
        }
        $this->cleanCustomerReportData();
    }
}
