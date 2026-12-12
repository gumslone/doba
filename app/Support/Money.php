<?php

declare(strict_types=1);

namespace App\Support;

use NumberFormatter;

/**
 * Money is stored and passed around as integer minor units (§5) and turned
 * into a string only at the edges — here, and in the JSON-LD Offer.
 *
 * Formatting is locale-aware via intl, because "€125.00" in a German page
 * is wrong twice over: the separator and the position of the symbol.
 */
final class Money
{
    public static function format(?int $minor, ?string $currency = null, ?string $locale = null): ?string
    {
        if ($minor === null) {
            return null;
        }

        $currency ??= (string) config('doba.currency', 'EUR');
        $locale ??= app()->getLocale();

        $formatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);

        // Nightly rates are whole euros far more often than not, and a price
        // badge reading "ab 125 €" is easier to scan than "ab 125,00 €".
        if ($minor % 100 === 0) {
            $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, 0);
        }

        return $formatter->formatCurrency($minor / 100, $currency) ?: null;
    }

    /**
     * The same amount with the minor units always shown.
     *
     * Invoices and payment receipts use this: dropping ",00" is a
     * readability choice for a price badge, but on a tax document the
     * columns must align and every figure must be exact.
     */
    /**
     * The amount as a plain decimal string for a spreadsheet: "125.00",
     * "-60.00" — dot, two places, no symbol, no grouping, whatever the
     * locale. Minor units divided by 100, like every other edge here.
     */
    public static function decimal(int $minor): string
    {
        return number_format($minor / 100, 2, '.', '');
    }

    public static function exact(?int $minor, ?string $currency = null, ?string $locale = null): ?string
    {
        if ($minor === null) {
            return null;
        }

        $formatter = new NumberFormatter(
            $locale ?? app()->getLocale(),
            NumberFormatter::CURRENCY,
        );

        return $formatter->formatCurrency(
            $minor / 100,
            $currency ?? (string) config('doba.currency', 'EUR'),
        ) ?: null;
    }

    /**
     * Currencies a card processor counts in whole units: there is no
     * hundredth of a yen. Doba stores every amount in hundredths
     * regardless, so the conversion happens once, at the provider's edge.
     */
    public const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /** And the ones PayPal will not take decimals for. */
    public const WHOLE_AT_PAYPAL = ['HUF', 'JPY', 'TWD'];

    /**
     * Stored hundredths → the smallest unit the provider counts in.
     * 100000 (¥1,000) is 1000 to Stripe; 12500 (€125) is 12500.
     */
    public static function toSmallestUnit(int $minor, string $currency): int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? intdiv($minor, 100) : $minor;
    }

    public static function fromSmallestUnit(int $amount, string $currency): int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? $amount * 100 : $amount;
    }
}
