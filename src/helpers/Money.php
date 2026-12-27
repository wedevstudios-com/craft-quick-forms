<?php

namespace wedevstudios\quickforms\helpers;

use Craft;
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use NumberFormatter;

/**
 * Amounts of money as whole minor units (cents), and the ISO 4217 data behind them (moneyphp/money, which Craft
 * brings). Decimal strings are read and written without floats or bcmath.
 */
final class Money
{
    private static ?ISOCurrencies $iso = null;

    public static function isCurrency(?string $code): bool
    {
        return $code !== null && preg_match('/^[A-Z]{3}$/', $code) === 1 && (self::$iso ??= new ISOCurrencies())->contains(new Currency($code));
    }

    /**
     * How many decimal places a currency has: 2 for EUR, 0 for JPY, 3 for KWD.
     */
    public static function digits(string $currency): int
    {
        return (self::$iso ??= new ISOCurrencies())->subunitFor(new Currency(strtoupper($currency)));
    }

    /**
     * A decimal string, such as "19.99" or "1500", in minor units, rounded half up to the currency's digits. Null
     * for anything that isn't a plain non-negative decimal.
     */
    public static function toMinor(string $decimal, int $digits): ?int
    {
        $decimal = trim($decimal);
        if (preg_match('/^(\d{1,13})(?:\.(\d{1,12}))?$/', $decimal, $m) !== 1) {
            return null;
        }
        $fraction = str_pad($m[2] ?? '', $digits + 1, '0');
        $minor = (int)$m[1] * (10 ** $digits) + (int)substr($fraction, 0, $digits);

        return (int)$fraction[$digits] >= 5 ? $minor + 1 : $minor;
    }

    /**
     * A number a calculation or a number field came to, in minor units. Null for one that isn't a finite,
     * non-negative number.
     */
    public static function fromNumber(int|float|string|null $value, int $digits): ?int
    {
        if (is_string($value)) {
            return self::toMinor($value, $digits);
        }
        if ($value === null || !is_finite((float)$value) || $value < 0 || $value > 1e13) {
            return null;
        }

        // Rounded to the currency first, so 59.970000000001 is 59.97.
        return self::toMinor(number_format(round((float)$value, $digits), $digits, '.', ''), $digits);
    }

    /**
     * Minor units as a decimal string with the currency's digits: 1999 is "19.99".
     */
    public static function decimal(int $minor, int $digits): string
    {
        if ($digits === 0) {
            return (string)$minor;
        }
        $text = str_pad((string)abs($minor), $digits + 1, '0', STR_PAD_LEFT);

        return ($minor < 0 ? '-' : '') . substr($text, 0, -$digits) . '.' . substr($text, -$digits);
    }

    /**
     * An amount for people, such as "€19.99" or "19,99 €", in the language of the request.
     */
    public static function format(int $minor, string $currency, ?string $locale = null): string
    {
        $digits = self::isCurrency($currency) ? self::digits($currency) : 2;
        $formatter = new NumberFormatter($locale ?? Craft::$app->language, NumberFormatter::CURRENCY);
        $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $digits);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $digits);
        $text = $formatter->formatCurrency((float)self::decimal($minor, $digits), $currency);

        return $text !== false ? $text : self::decimal($minor, $digits) . ' ' . $currency;
    }
}
