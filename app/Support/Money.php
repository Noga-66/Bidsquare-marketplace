<?php
declare(strict_types=1);

namespace BidSquare\Support;

use BidSquare\Services\CatalogValidationException;

/** Integer piastres inside PHP; canonical EGP DECIMAL strings at the SQL boundary. */
final class Money
{
    public const MAX_CENTS = 999999999999;

    public static function cents(string $value): int
    {
        if (!preg_match('/\A(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?\z/', $value)) {
            throw new CatalogValidationException('Enter a valid EGP amount with at most two decimal places.');
        }
        $parts = explode('.', $value, 2);
        return (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
    }

    public static function decimal(int $cents): string
    {
        if ($cents < 0 || $cents > self::MAX_CENTS) {
            throw new CatalogValidationException('The total exceeds the supported EGP amount.');
        }
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Display only: retain exact piastres and group thousands without floating-point conversion. */
    public static function display(string $value): string
    {
        list($whole, $fraction) = explode('.', self::decimal(self::cents($value)), 2);
        return preg_replace('/\B(?=(?:[0-9]{3})+$)/', ',', $whole) . '.' . $fraction;
    }
}
