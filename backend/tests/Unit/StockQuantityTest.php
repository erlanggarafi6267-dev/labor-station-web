<?php

namespace Tests\Unit;

use App\Support\StockQuantity;
use PHPUnit\Framework\TestCase;

class StockQuantityTest extends TestCase
{
    public function test_decimal_stock_values_are_parsed_without_floating_point_arithmetic(): void
    {
        $this->assertSame(12345, StockQuantity::parse('12.345'));
        $this->assertSame(1000, StockQuantity::parse('1'));
        $this->assertSame(10, StockQuantity::parse('0.010'));
        $this->assertSame(
            StockQuantity::MAX_MILLI,
            StockQuantity::parse('99999999999.999')
        );
    }

    public function test_invalid_precision_sign_and_exponent_notation_are_rejected(): void
    {
        $this->assertNull(StockQuantity::parse('1.0000'));
        $this->assertNull(StockQuantity::parse('-0.001'));
        $this->assertNull(StockQuantity::parse('1e3'));
        $this->assertNull(StockQuantity::parse(0.1 + 0.2));
        $this->assertNull(StockQuantity::parse('100000000000.000'));
        $this->assertNull(StockQuantity::parse(''));
    }

    public function test_milli_units_are_formatted_to_three_decimal_places(): void
    {
        $this->assertSame('12.345', StockQuantity::format(12345));
        $this->assertSame('0.010', StockQuantity::format(10));
        $this->assertSame('0.000', StockQuantity::format(0));
    }

    public function test_format_rejects_values_outside_decimal_capacity(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        StockQuantity::format(StockQuantity::MAX_MILLI + 1);
    }
}
