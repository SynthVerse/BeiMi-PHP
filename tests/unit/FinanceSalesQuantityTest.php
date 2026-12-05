<?php

declare(strict_types=1);

namespace tests\unit;

use app\api\jxc\logic\FinanceSalesQuantity;
use app\api\jxc\logic\FinanceSalesPrecision;
use app\api\jxc\logic\FinanceCustomerReturns;
use PHPUnit\Framework\TestCase;

final class FinanceSalesQuantityTest extends TestCase
{
    private function source(?string $weight = '8.7000'): array
    {
        return ['source_version' => 'revision-one', 'actual_weight' => $weight, 'pricing_units' => [
            ['id' => 11, 'name' => '斤', 'kind' => 'weight', 'precision' => 4, 'quantity' => $weight, 'jin_factor' => '1'],
            ['id' => 12, 'name' => '瓶', 'kind' => 'count', 'precision' => 0, 'quantity' => '3.0000', 'jin_factor' => null],
            ['id' => 13, 'name' => '只', 'kind' => 'count', 'precision' => 0, 'quantity' => null, 'jin_factor' => null],
        ]];
    }

    private function input(int $unit, string $quantity): array
    {
        return ['fact_version' => 2, 'source_version' => 'revision-one', 'price_unit_id' => $unit, 'settlement_quantity' => $quantity];
    }

    public function test_three_bottles_with_unknown_weight_cost_36_without_manufacturing_weight(): void
    {
        $result = FinanceSalesQuantity::price($this->source(null), $this->input(12, '3'));
        self::assertSame('36.00', FinanceSalesPrecision::amount($result['settlement_quantity'], '12.00', 'cents')['amount']);
        self::assertNull($result['settlement_weight']); self::assertNull($result['covered_weight']);
    }

    public function test_box_count_does_not_invent_piece_count(): void
    {
        $this->expectException(\DomainException::class); $this->expectExceptionMessage('缺少');
        FinanceSalesQuantity::price($this->source(), $this->input(13, '12'));
    }

    public function test_unknown_weight_cannot_price_as_weight(): void
    {
        $this->expectException(\DomainException::class); $this->expectExceptionMessage('待确认');
        FinanceSalesQuantity::price($this->source(null), $this->input(11, '3'));
    }

    public function test_count_variance_changes_billing_and_preserves_all_packed_units(): void
    {
        $source = $this->source(null);
        foreach (['1' => '-2.0000', '3' => '0.0000', '4' => '1.0000'] as $settlement => $difference) {
            $result = FinanceSalesQuantity::price($source, $this->input(12, (string)$settlement));
            self::assertSame('3.0000', $result['packed_quantity']);
            self::assertSame($difference, $result['quantity_difference']);
            self::assertNull($result['weight_difference']);
            self::assertNull($result['covered_weight']);
        }
    }

    public function test_difference_amount_uses_the_line_precision_for_both_signs(): void
    {
        self::assertSame('490.00', FinanceSalesPrecision::quantityDifferenceAmount('50', '9.80', 'cents'));
        self::assertSame('-0.01', FinanceSalesPrecision::quantityDifferenceAmount('-0.5', '0.01', 'cents'));
        self::assertSame('-2.00', FinanceSalesPrecision::quantityDifferenceAmount('-0.5', '3.00', 'integer'));
        self::assertSame('0.00', FinanceSalesPrecision::quantityDifferenceAmount('-0.1', '0.01', 'cents'));
    }

    public function test_manually_agreed_count_with_only_weighed_stock_keeps_comparison_unknown(): void
    {
        $source = $this->source();
        $source['pricing_units'][2]['manual_pricing_available'] = true;
        $result = FinanceSalesQuantity::price($source, $this->input(13, '15') + ['quantity_mode' => 'manual']);
        self::assertSame('15.0000', $result['settlement_quantity']);
        self::assertNull($result['packed_quantity']);
        self::assertNull($result['quantity_difference']);
        self::assertNull($result['weight_difference']);
        self::assertSame('8.7000', $result['covered_weight']);
        self::assertNull($result['settlement_weight']);

        $source['pricing_units'][2]['manual_pricing_available'] = false;
        $this->expectException(\DomainException::class);
        FinanceSalesQuantity::price($source, $this->input(13, '15') + ['quantity_mode' => 'manual']);
    }

    public function test_whole_bottle_precision_rejects_fraction(): void
    {
        $this->expectException(\DomainException::class); $this->expectExceptionMessage('精度');
        FinanceSalesQuantity::price($this->source(), $this->input(12, '2.5'));
    }

    public function test_stale_facts_cannot_be_reused(): void
    {
        $this->expectException(\DomainException::class); $this->expectExceptionMessage('已变化');
        FinanceSalesQuantity::price($this->source(), array_replace($this->input(12, '3'), ['source_version' => 'old']));
    }

    public function test_weight_price_uses_unrounded_measurement_and_retains_difference(): void
    {
        $result = FinanceSalesQuantity::price($this->source('0.6660'), $this->input(11, '0.666'));
        self::assertSame('13.32', FinanceSalesPrecision::amount($result['settlement_quantity'], '20.00', 'cents')['amount']);
        self::assertSame('0.0000', $result['weight_difference']);
    }

    public function test_return_requires_explicit_saleable_inspection(): void
    {
        self::assertSame('loss', FinanceCustomerReturns::disposition(['disposition' => 'loss']));
        $this->expectException(\DomainException::class);
        FinanceCustomerReturns::disposition(['disposition' => 'resalable', 'received_verified' => 1]);
    }
}
