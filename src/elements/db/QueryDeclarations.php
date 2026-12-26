<?php

namespace wedevstudios\quickforms\elements\db;

/**
 * What an element query of this plugin declares, independently of the Craft version.
 *
 * Conditions are small arrays that both query bases translate:
 * - `['=', 'table.column', $valueOrValues]`, `['<', …]`, `['<=', …]`, `['>', …]`, `['>=', …]`
 * - `['null', 'table.column']`, `['notNull', 'table.column']`
 * - `['and', $condition, …]`, `['or', $condition, …]`, `['not', $condition]`
 * - `['yii', $condition]`: a condition in Yii's array syntax, such as `Compat::jsonCondition()` gives, which Craft 6
 *   builds as SQL with Craft's Yii connection
 *
 * Filters apply a query param with Craft's param syntax (`'not 5'`, `['and', '>= 1', '< 9']`, …):
 * `[kind, 'table.column', $value]`, where kind is `param`, `paramCi` (case-insensitive), `numeric`,
 * `date` or `bool`. Filters whose value is null are skipped.
 */
trait QueryDeclarations
{
    /**
     * The element's own table, without prefix or braces.
     */
    abstract protected static function declaredTable(): string;

    /**
     * Columns of the element's table to select, as `property => column`.
     *
     * @return array<string, string>
     */
    abstract protected function declaredColumns(): array;

    /**
     * @return array<int, array{0: string, 1: string, 2: mixed}>
     */
    protected function declaredFilters(): array
    {
        return [];
    }

    /**
     * Conditions that always apply.
     *
     * @return array<int, array<int, mixed>>
     */
    protected function declaredConditions(): array
    {
        return [];
    }

    /**
     * The condition for one of the element type's own statuses, or null to let Craft handle it
     * (enabled, disabled, archived).
     *
     * @return array<int, mixed>|null
     */
    protected function declaredStatusCondition(string $status): ?array
    {
        return null;
    }

    /**
     * Craft lowercases the statuses a query is given; this finds the element type's own spelling
     * (`partiallypaid` is `partiallyPaid`).
     */
    protected function declaredStatusName(string $status): string
    {
        $class = $this->elementType;
        if (is_subclass_of($class, \craft\base\ElementInterface::class) && $class::hasStatuses()) {
            foreach (array_keys($class::statuses()) as $key) {
                if (strcasecmp((string)$key, $status) === 0) {
                    return (string)$key;
                }
            }
        }

        return $status;
    }
}
