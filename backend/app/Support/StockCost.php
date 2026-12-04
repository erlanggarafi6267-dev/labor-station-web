<?php

namespace App\Support;

use InvalidArgumentException;
use OverflowException;

final class StockCost
{
    public const MAX_INVENTORY_VALUE_CENTS = 999999999999999;
    public const MAX_UNIT_COST_CENTS = 99999999999999;

    public static function parseMoneyCents(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $raw = trim((string) $value);
        if (!preg_match('/\\A(\\d{1,12})(?:\\.(\\d{1,2}))?\\z/', $raw, $matches)) {
            return null;
        }

        $whole = (int) $matches[1];
        $fraction = str_pad($matches[2] ?? '', 2, '0');

        if ($whole > intdiv(self::MAX_UNIT_COST_CENTS, 100)) {
            return null;
        }

        $cents = ($whole * 100) + (int) $fraction;

        return $cents <= self::MAX_UNIT_COST_CENTS ? $cents : null;
    }

    public static function parseInventoryValueCents(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $raw = trim((string) $value);
        if (!preg_match('/\\A(\\d{1,13})(?:\\.(\\d{1,2}))?\\z/', $raw, $matches)) {
            return null;
        }

        $whole = (int) $matches[1];
        $fraction = str_pad($matches[2] ?? '', 2, '0');

        if ($whole > intdiv(self::MAX_INVENTORY_VALUE_CENTS, 100)) {
            return null;
        }

        $cents = ($whole * 100) + (int) $fraction;

        return $cents <= self::MAX_INVENTORY_VALUE_CENTS ? $cents : null;
    }

    public static function formatMoneyCents(?int $cents): ?string
    {
        if ($cents === null) {
            return null;
        }

        if ($cents < 0 || $cents > self::MAX_INVENTORY_VALUE_CENTS) {
            throw new InvalidArgumentException('Unit cost cents is outside the supported range.');
        }

        return intdiv($cents, 100)
            . '.'
            . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function calculateLineCostCents(
        int $quantityMilli,
        int $unitCostCents
    ): int {
        if (
            $quantityMilli < 0
            || $unitCostCents < 0
            || $unitCostCents > self::MAX_UNIT_COST_CENTS
        ) {
            throw new InvalidArgumentException('Quantity and unit cost are outside the supported range.');
        }

        if ($quantityMilli > StockQuantity::MAX_MILLI) {
            throw new OverflowException('Inventory quantity exceeds the supported stock limit.');
        }

        if ($quantityMilli === 0 || $unitCostCents === 0) {
            return 0;
        }

        if ($quantityMilli > intdiv(PHP_INT_MAX - 500, $unitCostCents)) {
            throw new OverflowException('Inventory cost calculation exceeds integer capacity.');
        }

        $lineCostCents = intdiv(
            ($quantityMilli * $unitCostCents) + 500,
            1000
        );

        if ($lineCostCents > self::MAX_INVENTORY_VALUE_CENTS) {
            throw new OverflowException('Inventory value exceeds the supported accounting limit.');
        }

        return $lineCostCents;
    }

    public static function weightedAverageCostCents(
        int $oldStockMilli,
        ?int $oldAverageCostCents,
        int $incomingQuantityMilli,
        int $incomingUnitCostCents
    ): ?int {
        if (
            $oldStockMilli < 0
            || $incomingQuantityMilli <= 0
            || $incomingUnitCostCents < 0
            || $incomingUnitCostCents > self::MAX_UNIT_COST_CENTS
            || ($oldAverageCostCents !== null
                && ($oldAverageCostCents < 0 || $oldAverageCostCents > self::MAX_UNIT_COST_CENTS))
        ) {
            throw new InvalidArgumentException('Weighted average cost inputs are invalid.');
        }

        if ($oldStockMilli === 0) {
            return $incomingUnitCostCents;
        }

        // Existing stock without a verified cost basis remains explicitly unvalued.
        if ($oldAverageCostCents === null) {
            return null;
        }

        $oldValueCents = self::calculateLineCostCents(
            $oldStockMilli,
            $oldAverageCostCents
        );
        $incomingValueCents = self::calculateLineCostCents(
            $incomingQuantityMilli,
            $incomingUnitCostCents
        );

        if ($incomingValueCents > self::MAX_INVENTORY_VALUE_CENTS - $oldValueCents) {
            throw new OverflowException('Weighted inventory value exceeds the supported accounting limit.');
        }

        $totalValueCents = $oldValueCents + $incomingValueCents;
        $totalStockMilli = $oldStockMilli + $incomingQuantityMilli;

        if ($totalStockMilli > StockQuantity::MAX_MILLI) {
            throw new OverflowException('Weighted inventory quantity exceeds the supported stock limit.');
        }

        if (
            $totalValueCents
            > intdiv(PHP_INT_MAX - intdiv($totalStockMilli, 2), 1000)
        ) {
            throw new OverflowException('Weighted average cost calculation exceeds integer capacity.');
        }

        $averageCostCents = intdiv(
            ($totalValueCents * 1000) + intdiv($totalStockMilli, 2),
            $totalStockMilli
        );

        if ($averageCostCents > self::MAX_UNIT_COST_CENTS) {
            throw new OverflowException('Weighted average unit cost exceeds the supported database limit.');
        }

        return $averageCostCents;
    }

    public static function inventoryValueCents(
        int $stockMilli,
        ?int $averageUnitCostCents
    ): ?int {
        if ($averageUnitCostCents === null) {
            return null;
        }

        return self::calculateLineCostCents($stockMilli, $averageUnitCostCents);
    }
}
