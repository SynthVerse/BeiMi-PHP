<?php

declare(strict_types=1);

use app\api\jxc\logic\FinanceOpeningContract;
use PHPUnit\Framework\TestCase;

final class FinanceOpeningCompactContractTest extends TestCase
{
    public function test_receipt_contract_preserves_remark_without_treating_it_as_evidence(): void
    {
        $input = FinanceOpeningContract::input(['category' => 'receipt', 'subject_id' => 7, 'amount' => '125.00', 'remark' => '月底对账\n保留原说明', 'evidence' => '旧账本']);
        self::assertSame('receivable', $input['category']);
        $output = FinanceOpeningContract::record($input);
        self::assertSame('receipt', $output['category']);
        self::assertSame('月底对账\n保留原说明', $output['remark']);
        self::assertSame('旧账本', $output['evidence']);
    }

    /** @dataProvider obsoleteCategories */
    public function test_old_category_is_not_accepted_as_a_public_input_alias(string $category): void
    {
        $this->expectException(DomainException::class);
        FinanceOpeningContract::input(['category' => $category]);
    }

    public static function obsoleteCategories(): array
    {
        return array_map(static fn($category)=>[$category],['account','receivable','payable','advance','supplier_advance','salary','reimbursement','deferred','transit','unclaimed','capital','excluded']);
    }

    /** @dataProvider retiredInputs */
    public function test_retired_variants_cannot_be_requested(array $input): void
    {
        $this->expectException(DomainException::class);
        FinanceOpeningContract::input($input);
    }

    public static function retiredInputs(): array
    {
        return [
            [['category'=>'payment','details'=>['purpose'=>'equipment']]],
            [['category'=>'payment','entry_type'=>'payment:loan']],
            [['category'=>'refund','entry_type'=>'refund:out:sales']],
            [['category'=>'refund','entry_type'=>'refund:in:purchase']],
            [['category'=>'refund','entry_type'=>'refund:in:expense']],
            [['category'=>'refund','entry_type'=>'refund:in:equipment']],
            [['categories'=>['refund'],'choice'=>'none']],
        ];
    }

    public function test_payment_group_cannot_hide_an_unconfirmed_purpose(): void
    {
        $guide=FinanceOpeningContract::guide(['opening'=>['categories'=>[]],'start_status'=>'reviewing','cards'=>[
            ['key'=>'payable','category'=>'payable','state'=>'complete','count'=>1,'candidate_count'=>0],
            ['key'=>'expense_payable','category'=>'expense_payable','state'=>'pending_choice','count'=>0,'candidate_count'=>0],
            ['key'=>'loan','category'=>'loan','state'=>'complete','count'=>1,'candidate_count'=>0],
        ]]);
        self::assertSame('payment',$guide['cards'][0]['category']);
        self::assertSame('pending_review',$guide['cards'][0]['state']);
        self::assertSame(['completed'=>1,'total'=>5,'pending'=>4],$guide['progress']);
        self::assertCount(2,$guide['cards'][0]['variants']);
    }

    public function test_review_and_editor_roundtrip_uses_entry_types_and_keeps_remark(): void
    {
        $reviews=['receivable'=>['state'=>'none'],'_guide'=>['published_categories'=>['payable'=>true],'current_card'=>'loan'],
            '_editors'=>['user:7'=>['supplier_refund'=>['form'=>['category'=>'supplier_refund','remark'=>'收到后对账','details'=>[]]]]]];
        $stored=FinanceOpeningContract::reviews($reviews,true);
        self::assertArrayHasKey('receipt',$stored);
        self::assertSame('payment:loan',$stored['_guide']['current_card']);
        self::assertSame('refund',$stored['_editors']['user:7']['refund:in:purchase']['form']['category']);
        $restored=FinanceOpeningContract::reviews($stored,false);
        self::assertSame('收到后对账',$restored['_editors']['user:7']['supplier_refund']['form']['remark']);
    }

    public function test_get_subject_entry_type_cannot_disagree_with_post_details(): void
    {
        self::assertSame('payable',FinanceOpeningContract::input(['category'=>'payment','entry_type'=>'payment:supplier_payable'])['category']);
        $this->expectException(DomainException::class);
        FinanceOpeningContract::input(['category'=>'payment','entry_type'=>'payment:supplier_payable','details'=>['purpose'=>'loan']]);
    }

    public function test_historical_sources_decode_and_are_excluded_from_public_preparation(): void
    {
        $source = ['id'=>17,'category'=>'refund','entry_type'=>'refund:in:purchase','details'=>['refund_direction'=>'in','purpose'=>'purchase']];
        $internal = FinanceOpeningContract::snapshot(['items'=>[$source]],false);
        self::assertSame('supplier_refund',$internal['items'][0]['category']);
        self::assertSame('refund:in:purchase',FinanceOpeningContract::snapshot($internal)['items'][0]['entry_type']);
        self::assertSame([],FinanceOpeningContract::publicSnapshot($internal)['items']);
    }
}
