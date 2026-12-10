<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

final class InventoryQuantity
{
    public static function toMicros(string $quantity): int
    {
        if (preg_match('/^-?\d+(?:\.\d{1,6})?$/D', $quantity) !== 1) {
            throw new InvalidArgumentException('Inventory quantities must have at most six decimal places.');
        }

        $negative = str_starts_with($quantity, '-');
        $absolute = $negative ? substr($quantity, 1) : $quantity;
        [$whole, $fraction] = array_pad(explode('.', $absolute, 2), 2, '');
        $fraction = str_pad($fraction, 6, '0');
        $micros = ((int) $whole * 1_000_000) + (int) $fraction;

        return $negative ? -$micros : $micros;
    }

    public static function fromMicros(int $micros): string
    {
        $sign = $micros < 0 ? '-' : '';
        $absolute = abs($micros);

        return $sign.intdiv($absolute, 1_000_000).'.'.str_pad(
            (string) ($absolute % 1_000_000),
            6,
            '0',
            STR_PAD_LEFT,
        );
    }
}
