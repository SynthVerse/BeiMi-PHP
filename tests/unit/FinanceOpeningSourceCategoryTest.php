<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\FinanceOpeningSourceCategory;
use PHPUnit\Framework\TestCase;

final class FinanceOpeningSourceCategoryTest extends TestCase
{
    public function test_daily_settlement_reads_the_opening_facts_without_merging_purposes(): void
    {
        $customer = ['category' => 'receipt', 'source_snapshot' => '{"category":"receipt","remark":"与客户对账"}'];
        $equipment = ['category' => 'payment', 'source_snapshot' => '{"details":{"purpose":"equipment"}}'];
        $refund = ['category' => 'refund', 'source_snapshot' => '{"details":{"purpose":"purchase","refund_direction":"in"}}'];

        self::assertSame('receivable', FinanceOpeningSourceCategory::semantic($customer));
        self::assertSame('equipment', FinanceOpeningSourceCategory::semantic($equipment));
        self::assertSame('supplier_refund', FinanceOpeningSourceCategory::semantic($refund));
        self::assertSame('', FinanceOpeningSourceCategory::semantic(['category' => 'refund', 'details' => ['purpose' => 'purchase', 'refund_direction' => 'out']]));
        self::assertSame('', FinanceOpeningSourceCategory::semantic(['category' => 'supplier_advance']));
    }
}
