<?php

namespace wedevstudios\quickforms\logic;

/**
 * How conditions and calculations read values. `logic.js` in the front-end core does the same, step for step, and
 * `tests/fixtures/logic.json` holds both to the same results.
 *
 * Values are `null`, booleans, numbers, strings, lists of them, and objects (a group's answers). Dates are strings
 * such as `2026-12-26`. Numbers are always floats here, so a result is the same whichever way it was reached.
 */
final class Values
{
    public const NUMERIC = '/^[+-]?(\d+(\.\d*)?|\.\d+)\z/';
    public const DATE = '/^(\d{4})-(\d{2})-(\d{2})(?:\z|T)/';

    /**
     * A value as a number, or null when it isn't one. Nothing (`null`, empty text) is 0.
     */
    public static function toNumber(mixed $value): ?float
    {
        return match (true) {
            $value === null => 0.0,
            is_bool($value) => $value ? 1.0 : 0.0,
            is_int($value), is_float($value) => is_finite((float)$value) ? (float)$value : null,
            is_string($value) => trim($value) === '' ? 0.0 : (preg_match(self::NUMERIC, trim($value)) === 1 ? (float)trim($value) : null),
            default => null,
        };
    }

    /**
     * Whether a value is a number or text that is one. Nothing isn't.
     */
    public static function isNumeric(mixed $value): bool
    {
        return is_int($value) || is_float($value) || (is_string($value) && preg_match(self::NUMERIC, trim($value)) === 1);
    }

    /**
     * A value as text: whole numbers without decimals, others with at most ten, lists joined by commas.
     */
    public static function toText(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            $number = (float)$value;
            if (!is_finite($number) || $number == 0) {
                return '0';
            }
            if (floor($number) === $number && abs($number) < 1e21) {
                return number_format($number, 0, '.', '');
            }
            $text = rtrim(number_format(self::round($number, 10), 10, '.', ''), '0');

            return rtrim($text, '.') === '-0' ? '0' : rtrim($text, '.');
        }

        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value) => $value,
            is_array($value) && array_is_list($value) => implode(', ', array_map(self::toText(...), $value)),
            default => '',
        };
    }

    /**
     * Whether a value counts as yes: anything but nothing, false, 0, blank text and an empty list.
     */
    public static function truthy(mixed $value): bool
    {
        return match (true) {
            $value === null => false,
            is_bool($value) => $value,
            is_int($value), is_float($value) => $value != 0,
            is_string($value) => trim($value) !== '',
            is_array($value) => $value !== [],
            default => false,
        };
    }

    /**
     * Whether a value is no answer: nothing, blank text, an empty list or an unticked box.
     */
    public static function isBlank(mixed $value): bool
    {
        return $value === null || $value === false || $value === [] || (is_string($value) && trim($value) === '');
    }

    /**
     * Rounds half away from zero to a number of decimals (0 to 10), the same in PHP and JavaScript. A number
     * just under a half because of binary fractions (1.005) counts as a half.
     */
    public static function round(float $number, int $decimals = 0): float
    {
        $decimals = max(0, min(10, $decimals));
        $factor = 10 ** $decimals;
        $scaled = abs($number) * $factor;
        $whole = floor($scaled);
        if ($scaled - $whole >= 0.5 - 1e-9) {
            $whole += 1;
        }
        if ($whole == 0) {
            return 0.0;
        }

        return ($number < 0 ? -$whole : $whole) / $factor;
    }

    /**
     * Text in lower case, for comparing answers without regard to case.
     */
    public static function lower(mixed $value): string
    {
        return mb_strtolower(trim(self::toText($value)));
    }

    /**
     * Compares two values for `==`: as numbers when both are, else as text.
     */
    public static function equals(mixed $a, mixed $b): bool
    {
        if (self::isNumeric($a) && self::isNumeric($b)) {
            return self::toNumber($a) === self::toNumber($b);
        }

        return self::toText($a) === self::toText($b);
    }

    /**
     * Orders two values for `<` and the like: -1, 0 or 1, or null when they can't be ordered (one is nothing).
     */
    public static function order(mixed $a, mixed $b): ?int
    {
        if (self::isNumeric($a) && self::isNumeric($b)) {
            return self::toNumber($a) <=> self::toNumber($b);
        }
        if (self::isBlank($a) || self::isBlank($b) || is_array($a) || is_array($b)) {
            return null;
        }

        return strcmp(self::toText($a), self::toText($b)) <=> 0;
    }

    /**
     * A date (`2026-12-26`, or the date of `2026-12-26T10:30`) as days since 1970-01-01, or null.
     */
    public static function toDays(mixed $value): ?int
    {
        if (!is_string($value) || preg_match(self::DATE, $value, $match) !== 1) {
            return null;
        }
        [$year, $month, $day] = [(int)$match[1], (int)$match[2], (int)$match[3]];
        if ($year < 1000 || $month < 1 || $month > 12 || $day < 1 || $day > self::daysInMonth($year, $month)) {
            return null;
        }
        // Howard Hinnant's days_from_civil, for years from 1000.
        $year -= $month <= 2 ? 1 : 0;
        $era = intdiv($year, 400);
        $yearOfEra = $year - $era * 400;
        $dayOfYear = intdiv(153 * ($month + ($month > 2 ? -3 : 9)) + 2, 5) + $day - 1;
        $dayOfEra = $yearOfEra * 365 + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100) + $dayOfYear;

        return $era * 146097 + $dayOfEra - 719468;
    }

    /**
     * Days since 1970-01-01 as a date, or null outside the years 1000 to 9999.
     */
    public static function fromDays(int $days): ?string
    {
        $days += 719468;
        if ($days < 0 || $days > 4000000) {
            return null;
        }
        $era = intdiv($days, 146097);
        $dayOfEra = $days - $era * 146097;
        $yearOfEra = intdiv($dayOfEra - intdiv($dayOfEra, 1460) + intdiv($dayOfEra, 36524) - intdiv($dayOfEra, 146096), 365);
        $year = $yearOfEra + $era * 400;
        $dayOfYear = $dayOfEra - (365 * $yearOfEra + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100));
        $monthPart = intdiv(5 * $dayOfYear + 2, 153);
        $day = $dayOfYear - intdiv(153 * $monthPart + 2, 5) + 1;
        $month = $monthPart < 10 ? $monthPart + 3 : $monthPart - 9;
        $year += $month <= 2 ? 1 : 0;
        if ($year < 1000 || $year > 9999) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private static function daysInMonth(int $year, int $month): int
    {
        if ($month === 2) {
            return ($year % 4 === 0 && $year % 100 !== 0) || $year % 400 === 0 ? 29 : 28;
        }

        return in_array($month, [4, 6, 9, 11], true) ? 30 : 31;
    }
}
