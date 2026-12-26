<?php

namespace wedevstudios\quickforms\compat\craft6;

use craft\elements\db\ElementQueryInterface;

/**
 * Craft 6 only: an element query takes one column and a direction per call, and each call adds to the order.
 */
final class Ordering
{
    /**
     * @template T of ElementQueryInterface
     * @param T $query
     * @param array<string, int> $columns `column => SORT_ASC|SORT_DESC`
     * @return T
     */
    public static function by(ElementQueryInterface $query, array $columns): ElementQueryInterface
    {
        foreach ($columns as $column => $direction) {
            $query = $query->orderBy($column, $direction === SORT_ASC ? 'asc' : 'desc');
        }

        return $query;
    }
}
