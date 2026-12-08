<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\FinanceSetupLogic;
use PHPUnit\Framework\TestCase;
use think\facade\Config;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

/** bootstrap 持有隔离库租约，所有资料仅使用专用测试门店。 */
final class FinanceOpeningCompactWorkflowTest extends TestCase
{
    use CustomerReportTestSupport;
    private int $sequence=0;

    protected function setUp(): void
    {
        $this->prepareCustomerReportRequestContext();
        $this->ensureCustomerReportTables();
        foreach (['20260907_000001_finance_preparation.sql','20260907_000002_finance_opening.sql','20260907_000003_finance_opening_details.sql','20260907_000004_finance_business.sql','20260907_000014_finance_cost.sql','20261012_000002_finance_purchase_legacy_source.sql','20261130_000002_finance_opening_compact.sql'] as $migration) {
            $this->runStatements($this->prepareMigration((string)file_get_contents(dirname(__DIR__,2).'/database/migrations/'.$migration)));
        }
        $this->clean();
        Config::set(['activation_mode'=>'all','activation_tenant_ids'=>[]],'finance');
    }

    protected function tearDown(): void { $this->prepareCustomerReportRequestContext(); $this->clean(); }

    public function test_receipt_editor_save_and_publish_preserves_remark_without_creating_money(): void
    {
        $customer=$this->createCustomer('六类期初客户');
        $guide=FinanceSetupLogic::startOpening($this->command(0)+['mode'=>'carryover','activation_date'=>'2026-09-01']);
        self::assertNotFalse($guide,FinanceSetupLogic::getError());
        self::assertSame(['inventory','payment','receipt','recovery'],array_column($guide['cards'],'category'));
        $version=(int)$guide['opening']['version'];
        $form=['subject_id'=>$customer,'amount'=>'125.00','entry_contract'=>2,'remark'=>"月末再核对\n原单在店里",'details'=>[]];
        $draft=FinanceSetupLogic::openingAction('editor',$this->command($version)+['category'=>'receipt','form'=>$form]);
        self::assertNotFalse($draft,FinanceSetupLogic::getError());
        self::assertSame($form['remark'],$draft['editor_drafts']['receipt']['form']['remark']);
        $saveCommand=$this->command((int)$draft['version'])+['category'=>'receipt']+$form;
        $saved=FinanceSetupLogic::openingAction('item',$saveCommand);
        self::assertNotFalse($saved,FinanceSetupLogic::getError());
        self::assertSame('receipt',$saved['items'][0]['category']);
        self::assertSame($form['remark'],$saved['items'][0]['remark']);
        $replay=FinanceSetupLogic::openingAction('item',$saveCommand);
        self::assertSame('receipt',$replay['items'][0]['category']);
        self::assertSame($form['remark'],$replay['items'][0]['remark']);
        $audit=json_decode(Db::name('finance_setup_action')->where('tenant_id',self::TENANT_ID)->where('idempotency_key',$saveCommand['idempotency_key'])->value('result_data'),true);
        self::assertSame('receipt',$audit['items'][0]['category']);
        $cleared=FinanceSetupLogic::openingAction('editor',$this->command((int)$saved['version'])+['category'=>'receipt','clear'=>true]);
        self::assertNotFalse($cleared,FinanceSetupLogic::getError());
        $review=FinanceSetupLogic::saveGuideCard($this->command((int)$cleared['version'])+['category'=>'receipt','choice'=>'complete','evidence'=>'已核对旧账']);
        self::assertNotFalse($review,FinanceSetupLogic::getError());
        $started=FinanceSetupLogic::startOperating($this->command((int)$review['opening']['version']));
        self::assertNotFalse($started,FinanceSetupLogic::getError());
        $source=Db::name('finance_opening_source')->where('tenant_id',self::TENANT_ID)->where('category','receipt')->find();
        self::assertNotNull($source);
        self::assertSame($form['remark'],json_decode($source['source_snapshot'],true)['remark']);
        self::assertSame(0,Db::name('finance_money_transaction')->where('tenant_id',self::TENANT_ID)->count());
    }

    public function test_each_expense_keeps_its_own_remark_and_publishes_only_its_balance(): void
    {
        $vendor=(int)Db::name('vendor')->insertGetId(['tenant_id'=>self::TENANT_ID,'supplier_name'=>'旧账供方']);
        $guide=FinanceSetupLogic::startOpening($this->command(0)+['mode'=>'carryover','activation_date'=>'2026-09-01']);
        self::assertNotFalse($guide,FinanceSetupLogic::getError());
        $version=(int)$guide['opening']['version'];
        $expense = ['category'=>'payment','subject_id'=>$vendor,'entry_contract'=>2];
        $details = ['purpose'=>'expense_payable'];
        foreach ([['800.00','冷库电费','暂养池夜间增氧'], ['500.00','配送费','周末两趟送货']] as [$amount,$description,$remark]) {
            $saved=FinanceSetupLogic::openingAction('item',$this->command($version)+$expense+
                ['amount'=>$amount,'remark'=>$remark,'details'=>$details+['business_description'=>$description]]);
            self::assertNotFalse($saved,FinanceSetupLogic::getError());
            $version=(int)$saved['version'];
        }
        self::assertSame(['暂养池夜间增氧','周末两趟送货'],array_column($saved['items'],'remark'));
        $saved=FinanceSetupLogic::openingAction('item',$this->command($version)+$expense+
            ['id'=>$saved['items'][0]['id'],'amount'=>'800.00','remark'=>"修改增氧用途\n复核原文",'details'=>$details+['business_description'=>'冷库电费']]);
        self::assertNotFalse($saved,FinanceSetupLogic::getError());
        self::assertSame(["修改增氧用途\n复核原文",'周末两趟送货'],array_column($saved['items'],'remark'));
        $payment=array_column($saved['categories'],null,'key')['payment'];
        self::assertSame('1300.00',array_column($payment['variants'],null,'entry_type')['payment:expense_payable']['total']);
        $review=FinanceSetupLogic::saveGuideCard($this->command((int)$saved['version'])+
            ['category'=>'payment','details'=>$details,'choice'=>'complete']);
        self::assertNotFalse($review,FinanceSetupLogic::getError());
        $started=FinanceSetupLogic::startOperating($this->command((int)$review['opening']['version']));
        self::assertNotFalse($started,FinanceSetupLogic::getError());
        $sources=Db::name('finance_opening_source')->where('tenant_id',self::TENANT_ID)->order('id')->select()->toArray();
        self::assertCount(2,$sources);
        $snapshots=array_map(static fn(array $source): array => json_decode($source['source_snapshot'],true),$sources);
        self::assertSame(["修改增氧用途\n复核原文",'周末两趟送货'],array_column($snapshots,'remark'));
        self::assertSame(['payment:expense_payable','payment:expense_payable'],array_column($snapshots,'entry_type'));
        self::assertSame(0,Db::name('finance_money_transaction')->where('tenant_id',self::TENANT_ID)->count());
    }

    public function test_retired_unissued_rows_and_drafts_remain_saved_without_counting_or_publishing(): void
    {
        $guide=FinanceSetupLogic::startOpening($this->command(0)+['mode'=>'carryover','activation_date'=>'2026-09-01']);
        self::assertNotFalse($guide,FinanceSetupLogic::getError());
        $tenant=['tenant_id'=>self::TENANT_ID];
        $item=(int)Db::name('finance_opening_item')->insertGetId($tenant+
            ['category'=>'payment','subject_id'=>0,'amount'=>'55.00','source_mode'=>'detail','source_reference'=>'原借款','evidence'=>'']);
        Db::name('finance_opening_item_detail')->insert($tenant+['opening_item_id'=>$item,'details'=>'{"purpose":"loan","counterparty":"原出借人"}']);
        $issued=(int)Db::name('finance_opening_item')->insertGetId($tenant+
            ['category'=>'payment','subject_id'=>0,'amount'=>'80.00','source_mode'=>'detail','source_reference'=>'已经启用的旧借款','evidence'=>'']);
        Db::name('finance_opening_item_detail')->insert($tenant+
            ['opening_item_id'=>$issued,'details'=>'{"purpose":"loan","counterparty":"另一原出借人"}']);
        Db::name('finance_opening_source')->insert($tenant+['opening_item_id'=>$issued,'category'=>'payment','subject_id'=>0,
            'amount'=>'80.00','activation_date'=>'2026-09-01','source_snapshot'=>'{"details":{"purpose":"loan"}}','create_time'=>1]);
        $reviews=json_decode(Db::name('finance_opening_book')->where($tenant)->value('reviews'),true);
        $reviews['_editors']['user:7']['refund:in:purchase']['form']=
            ['category'=>'refund','details'=>['purpose'=>'purchase','refund_direction'=>'in'],'remark'=>'原来暂存的资料'];
        Db::name('finance_opening_book')->where($tenant)->update(['reviews'=>json_encode($reviews)]);
        $guide=FinanceSetupLogic::openingGuide();
        self::assertNotFalse($guide,FinanceSetupLogic::getError());
        self::assertSame([], $guide['opening']['items']);
        self::assertSame([
            ['title'=>'尚未还清的借款','kind'=>'item','id'=>$item,'amount'=>'55.00'],
            ['title'=>'供应商待退款','kind'=>'draft'],
        ],$guide['opening']['retired_preparation_records']);
        self::assertFalse(FinanceSetupLogic::openingAction('remove',$this->command((int)$guide['opening']['version'])+['id'=>$item]));
        $review=FinanceSetupLogic::saveGuideCard($this->command((int)$guide['opening']['version'])+
            ['categories'=>['inventory','payment','receipt','recovery'],'choice'=>'none']);
        self::assertNotFalse($review,FinanceSetupLogic::getError());
        self::assertSame(['completed'=>5,'total'=>5,'pending'=>0],$review['progress']);
        $pending=FinanceSetupLogic::openingAction('submit',$this->command((int)$review['opening']['version']));
        self::assertNotFalse($pending,FinanceSetupLogic::getError());
        $active=FinanceSetupLogic::openingAction('confirm',$this->command((int)$pending['version']));
        self::assertNotFalse($active,FinanceSetupLogic::getError());
        self::assertSame('active',$active['status']);
        self::assertCount(2,$active['retired_preparation_records']);
        self::assertSame(0,Db::name('finance_opening_source')->where($tenant+['opening_item_id'=>$item])->count());
        self::assertSame('80.00',Db::name('finance_opening_source')->where($tenant+['opening_item_id'=>$issued])->value('amount'));
        self::assertSame('55.00',Db::name('finance_opening_item')->where($tenant+['id'=>$item])->value('amount'));
        self::assertStringContainsString('refund:in:purchase',Db::name('finance_opening_book')->where($tenant)->value('reviews'));
    }

    public function test_separate_cutoff_change_invalidates_all_canonical_review_variants(): void
    {
        $guide=FinanceSetupLogic::startOpening($this->command(0)+['mode'=>'carryover','activation_date'=>'2026-09-01']);
        self::assertNotFalse($guide,FinanceSetupLogic::getError());
        $review=FinanceSetupLogic::saveGuideCard($this->command((int)$guide['opening']['version'])+['categories'=>['payment','receipt'],'choice'=>'none']);
        self::assertNotFalse($review,FinanceSetupLogic::getError());
        $preparation=FinanceSetupLogic::preparation();
        $changed=FinanceSetupLogic::savePreparation($this->command((int)$preparation['version'])+['activation_date'=>'2026-10-01']);
        self::assertNotFalse($changed,FinanceSetupLogic::getError());
        $stored=json_decode(Db::name('finance_opening_book')->where('tenant_id',self::TENANT_ID)->value('reviews'),true);
        foreach (['payment:supplier_payable','payment:expense_payable','receipt'] as $key) {
            self::assertSame('unknown',$stored[$key]['state'],$key);
            self::assertNull($stored[$key]['choice'],$key);
            self::assertArrayNotHasKey('candidate_basis',$stored[$key],$key);
        }
    }

    public function test_all_five_reviewed_items_can_submit_and_confirm_with_a_payment_account(): void
    {
        self::assertNotFalse(FinanceSetupLogic::saveAccount($this->command(0)+['name'=>'收款账户','account_type'=>'cash']));
        $guide=FinanceSetupLogic::startOpening($this->command(0)+['mode'=>'carryover','activation_date'=>'2026-09-01']);
        self::assertNotFalse($guide,FinanceSetupLogic::getError());
        $review=FinanceSetupLogic::saveGuideCard($this->command((int)$guide['opening']['version'])+['categories'=>['inventory','payment','receipt','recovery'],'choice'=>'none']);
        self::assertNotFalse($review,FinanceSetupLogic::getError());
        self::assertSame(['completed'=>5,'total'=>5,'pending'=>0],$review['progress']);
        $pending=FinanceSetupLogic::openingAction('submit',$this->command((int)$review['opening']['version']));
        self::assertNotFalse($pending,FinanceSetupLogic::getError());
        $active=FinanceSetupLogic::openingAction('confirm',$this->command((int)$pending['version']));
        self::assertNotFalse($active,FinanceSetupLogic::getError());
        self::assertSame('active',$active['status']);
        self::assertSame(0,Db::name('finance_money_transaction')->where('tenant_id',self::TENANT_ID)->count());
    }

    private function command(int $version): array
    {
        return ['expected_tenant_id'=>self::TENANT_ID,'expected_version'=>$version,'idempotency_key'=>'compact-opening-'.(++$this->sequence)];
    }

    private function clean(): void
    {
        $this->cleanCustomerReportData();
        foreach (['finance_opening_item_detail','finance_opening_source','finance_opening_item','finance_opening_book','finance_setup_action','finance_money_transaction','finance_account','finance_preparation'] as $table) {
            Db::name($table)->where('tenant_id',self::TENANT_ID)->delete();
        }
    }
}
