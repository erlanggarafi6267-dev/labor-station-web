<?php

namespace Tests\Unit;

use App\Support\StockCost;
use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\TestCase;

class StockCostTest extends TestCase
{
    public function test_money_values_are_parsed_as_integer_cents_without_float_conversion(): void
    {
        $this->assertSame(0, StockCost::parseMoneyCents('0'));
        $this->assertSame(100, StockCost::parseMoneyCents('1'));
        $this->assertSame(12345, StockCost::parseMoneyCents('123.45'));
        $this->assertSame(1200, StockCost::parseMoneyCents('12.0'));
        $this->assertSame(99999999999999, StockCost::parseMoneyCents('999999999999.99'));
    }

    public function test_money_parser_rejects_negative_exponent_float_and_excess_precision(): void
    {
        $this->assertNull(StockCost::parseMoneyCents('-1.00'));
        $this->assertNull(StockCost::parseMoneyCents('1.001'));
        $this->assertNull(StockCost::parseMoneyCents('1e3'));
        $this->assertNull(StockCost::parseMoneyCents(0.1 + 0.2));
        $this->assertNull(StockCost::parseMoneyCents('1000000000000.00'));
    }

    public function test_inventory_value_parser_accepts_full_accounting_limit(): void
    {
        $this->assertSame(
            StockCost::MAX_INVENTORY_VALUE_CENTS,
            StockCost::parseInventoryValueCents('9999999999999.99')
        );
        $this->assertNull(
            StockCost::parseInventoryValueCents('10000000000000.00')
        );
    }

    public function test_line_cost_uses_integer_half_up_rounding(): void
    {
        $this->assertSame(12500, StockCost::calculateLineCostCents(1250, 10000));
        $this->assertSame(1, StockCost::calculateLineCostCents(1, 500));
        $this->assertSame(0, StockCost::calculateLineCostCents(1, 499));
        $this->assertSame(0, StockCost::calculateLineCostCents(0, 10000));
    }

    public function test_weighted_average_cost_uses_old_and_incoming_stock_value(): void
    {
        $this->assertSame(
            406667,
            StockCost::weightedAverageCostCents(
                5000,
                10000,
                2500,
                1200000
            )
        );
    }

    public function test_weighted_average_keeps_unknown_opening_stock_unvalued(): void
    {
        $this->assertNull(
            StockCost::weightedAverageCostCents(
                5000,
                null,
                2500,
                1200000
            )
        );
    }

    public function test_first_receipt_establishes_cost_basis_for_zero_stock(): void
    {
        $this->assertSame(
            1200000,
            StockCost::weightedAverageCostCents(
                0,
                null,
                2500,
                1200000
            )
        );
    }

    public function test_inventory_value_uses_verified_average_cost_only(): void
    {
        $this->assertSame(100000, StockCost::inventoryValueCents(10000, 10000));
        $this->assertNull(StockCost::inventoryValueCents(10000, null));
    }

    public function test_negative_inputs_and_overflow_are_rejected(): void
    {
        try {
            StockCost::calculateLineCostCents(-1, 100);
            $this->fail('Negative quantity must be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $this->expectException(OverflowException::class);
        StockCost::calculateLineCostCents(
            StockCost::MAX_INVENTORY_VALUE_CENTS,
            StockCost::MAX_UNIT_COST_CENTS
        );
    }

    public function test_unit_cost_above_supported_database_precision_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        StockCost::calculateLineCostCents(
            1,
            StockCost::MAX_UNIT_COST_CENTS + 1
        );
    }

    public function test_quantity_above_supported_stock_precision_is_rejected(): void
    {
        $this->expectException(OverflowException::class);

        StockCost::calculateLineCostCents(
            \App\Support\StockQuantity::MAX_MILLI + 1,
            100
        );
    }

}
