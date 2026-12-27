<?php

namespace wedevstudios\quickforms\helpers;

/**
 * Answers cut to a size a row can hold, for what's kept of posts that weren't checked: saved and partial answers,
 * and the spam folder. A post that is checked is held to its fields' own limits instead.
 */
final class Bounded
{
    /** The most characters one answer keeps: a paragraph field's highest limit. */
    public const TEXT = 100000;

    /** The most items a list keeps. */
    public const ITEMS = 200;

    /** About the most bytes of text all the answers keep together. */
    public const TOTAL = 1000000;

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    public static function answers(array $values): array
    {
        $budget = self::TOTAL;

        return self::cut($values, $budget, 0);
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function cut(array $values, int &$budget, int $depth): array
    {
        $kept = [];
        foreach (array_slice($values, 0, self::ITEMS, true) as $key => $value) {
            if (is_string($value)) {
                $value = mb_substr($value, 0, max(0, min(self::TEXT, $budget)));
                $budget -= strlen($value);
            } elseif (is_array($value)) {
                // Groups, repeaters and tables go a few levels deep, no more.
                $value = $depth < 4 ? self::cut($value, $budget, $depth + 1) : [];
            }
            $kept[$key] = $value;
        }

        return $kept;
    }
}
