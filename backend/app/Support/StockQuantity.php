<?php

namespace App\Support;

final class StockQuantity
{
    public const MAX_MILLI = 99999999999999;

    /**
     * Parse DECIMAL(14,3) into exact integer milli-units.
     * Returns null when the input is not a valid non-negative stock value.
     */
    public static function parse(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }

        $value = trim((string) $value);

        if (!preg_match('/\A(\d{1,11})(?:\.(\d{1,3}))?\z/', $value, $matches)) {
            return null;
        }

        $whole = (int) $matches[1];
        $fraction = str_pad($matches[2] ?? '', 3, '0');
        $milliUnits = ($whole * 1000) + (int) $fraction;

        return $milliUnits <= self::MAX_MILLI ? $milliUnits : null;
    }

    public static function format(int $milliUnits): string
    {
        if ($milliUnits < 0 || $milliUnits > self::MAX_MILLI) {
            throw new \InvalidArgumentException(
                'Stock quantity is outside DECIMAL(14,3) capacity.'
            );
        }

        $whole = intdiv($milliUnits, 1000);
        $fraction = $milliUnits % 1000;

        return $whole . '.' . str_pad(
            (string) $fraction,
            3,
            '0',
            STR_PAD_LEFT
        );
    }
}
