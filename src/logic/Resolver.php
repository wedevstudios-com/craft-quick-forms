<?php

namespace wedevstudios\quickforms\logic;

/**
 * Works out what a form shows for a set of answers: which fields, pages and send button its rules show, what its
 * calculations come to, and where its redirect and status rules point. `logic.js` in the front-end core is the same,
 * step for step, so the page and the server agree; the server's result is the one that counts.
 *
 * It reads a form's logic spec ({@see \wedevstudios\quickforms\services\Logic::spec()}):
 *
 * ```
 * {fields: [{uid, handle, page, kind, formula?, format?, decimals?}], pages: [uid, …],
 *  rules: [{target: field|page|submit|redirect|status, of, action: show|hide|goTo|set, when, url?, status?}]}
 * ```
 *
 * `when` is a group, `{match: all|any, conditions: [...]}`, of conditions (`{field, operator, value}`, the field by
 * UID) and further groups.
 */
final class Resolver
{
    /** The operators a condition can use on each kind of answer. */
    public const OPERATORS = [
        'text' => ['is', 'isNot', 'contains', 'notContains', 'startsWith', 'endsWith', 'isEmpty', 'isNotEmpty'],
        'number' => ['is', 'isNot', 'lt', 'lte', 'gt', 'gte', 'isEmpty', 'isNotEmpty'],
        'date' => ['is', 'isNot', 'lt', 'lte', 'gt', 'gte', 'isEmpty', 'isNotEmpty'],
        'choice' => ['is', 'isNot', 'isOneOf', 'isNoneOf', 'isEmpty', 'isNotEmpty'],
        'list' => ['includes', 'excludes', 'isEmpty', 'isNotEmpty'],
        'bool' => ['isNotEmpty', 'isEmpty'],
        'calc' => ['is', 'isNot', 'lt', 'lte', 'gt', 'gte', 'isEmpty', 'isNotEmpty'],
        'items' => ['isNotEmpty', 'isEmpty'],
        'group' => [],
        'none' => [],
    ];

    /** Operators that take no value. */
    public const NO_VALUE = ['isEmpty', 'isNotEmpty'];

    /** Operators that take a list of values. */
    public const LIST_VALUE = ['isOneOf', 'isNoneOf'];

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $values Answers by field handle
     * @return array{fields: array<string, bool>, pages: array<string, bool>, submit: bool, values: array<string, mixed>, redirect: string|null, status: string|null}
     *     Visibility of fields by handle and of pages by UID, and the answers that count by handle: null for hidden
     *     fields, and each calculation's result
     */
    public static function resolve(array $spec, array $values, string $today): array
    {
        $fields = $spec['fields'] ?? [];
        $handles = [];
        foreach ($fields as $field) {
            $handles[$field['uid']] = $field['handle'];
        }
        $rules = ['field' => [], 'page' => [], 'submit' => null];
        foreach ($spec['rules'] ?? [] as $rule) {
            if ($rule['target'] === 'submit') {
                $rules['submit'] ??= $rule;
            } elseif (in_array($rule['target'], ['field', 'page'], true)) {
                $rules[$rule['target']][$rule['of']] ??= $rule;
            }
        }

        $shown = array_fill_keys(array_column($fields, 'handle'), true);
        $pages = array_fill_keys($spec['pages'] ?? [], true);
        $results = [];
        $effective = [];
        $limit = min(100, count($fields) + count($spec['rules'] ?? []) + 2);
        for ($round = 0; $round < $limit; $round++) {
            $effective = [];
            foreach ($fields as $field) {
                $handle = $field['handle'];
                $effective[$handle] = $shown[$handle] ? ($field['kind'] === 'calc' ? ($results[$handle] ?? null) : ($values[$handle] ?? null)) : null;
            }
            $before = $results;
            foreach ($fields as $field) {
                if ($field['kind'] === 'calc') {
                    $result = $shown[$field['handle']] ? self::calculate($field, $effective, $today) : null;
                    $results[$field['handle']] = $effective[$field['handle']] = $result;
                }
            }
            $nextPages = [];
            foreach (array_keys($pages) as $uid) {
                $nextPages[$uid] = self::applies($rules['page'][$uid] ?? null, $effective, $handles);
            }
            $nextShown = [];
            foreach ($fields as $field) {
                $nextShown[$field['handle']] = ($nextPages[$field['page']] ?? true)
                    && self::applies($rules['field'][$field['uid']] ?? null, $effective, $handles);
            }
            $stable = $nextShown === $shown && $nextPages === $pages && self::same($before, $results);
            $shown = $nextShown;
            $pages = $nextPages;
            if ($stable) {
                break;
            }
        }

        $redirect = null;
        $status = null;
        foreach ($spec['rules'] ?? [] as $rule) {
            if ($rule['target'] === 'redirect' && $redirect === null && self::test($rule['when'], $effective, $handles)) {
                $redirect = (string)$rule['url'];
            } elseif ($rule['target'] === 'status' && $status === null && self::test($rule['when'], $effective, $handles)) {
                $status = (string)$rule['status'];
            }
        }

        return [
            'fields' => $shown,
            'pages' => $pages,
            'submit' => self::applies($rules['submit'], $effective, $handles),
            'values' => $effective,
            'redirect' => $redirect,
            'status' => $status,
        ];
    }

    /**
     * Whether a group of conditions holds for the answers.
     *
     * @param array<string, mixed> $group
     * @param array<string, mixed> $values Answers by field handle
     * @param array<string, string> $handles Field handles by UID
     */
    public static function test(array $group, array $values, array $handles): bool
    {
        $any = ($group['match'] ?? 'all') === 'any';
        foreach ($group['conditions'] ?? [] as $condition) {
            $holds = isset($condition['match'])
                ? self::test($condition, $values, $handles)
                : self::holds($condition, $values[$handles[$condition['field'] ?? ''] ?? ''] ?? null);
            if ($holds === $any) {
                return $any;
            }
        }

        return !$any;
    }

    /**
     * Whether one condition holds for an answer.
     *
     * @param array<string, mixed> $condition
     */
    public static function holds(array $condition, mixed $value): bool
    {
        $expected = $condition['value'] ?? null;
        $text = static fn(): string => Values::lower($value);

        return match ($condition['operator'] ?? '') {
            'isEmpty' => Values::isBlank($value),
            'isNotEmpty' => !Values::isBlank($value),
            'is' => self::is($value, $expected),
            'isNot' => !self::is($value, $expected),
            'contains' => str_contains($text(), Values::lower($expected)),
            'notContains' => !str_contains($text(), Values::lower($expected)),
            'startsWith' => str_starts_with($text(), Values::lower($expected)),
            'endsWith' => str_ends_with($text(), Values::lower($expected)),
            'lt' => self::compare($value, $expected) === -1,
            'lte' => in_array(self::compare($value, $expected), [-1, 0], true),
            'gt' => self::compare($value, $expected) === 1,
            'gte' => in_array(self::compare($value, $expected), [1, 0], true),
            'isOneOf' => !Values::isBlank($value) && self::among($value, $expected),
            'isNoneOf' => Values::isBlank($value) || !self::among($value, $expected),
            'includes' => self::among($expected, self::items($value)),
            'excludes' => !self::among($expected, self::items($value)),
            default => false,
        };
    }

    /**
     * A calculation's result, rounded to its decimals, or null when it can't be worked out.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $values
     */
    public static function calculate(array $field, array $values, string $today): mixed
    {
        try {
            $result = Expression::evaluate(Expression::parse((string)($field['formula'] ?? '')), $values, $today);
        } catch (ExpressionError) {
            return null;
        }
        if (($field['format'] ?? 'number') === 'text') {
            return $result === null || is_array($result) ? null : Values::toText($result);
        }
        $number = is_array($result) || (is_string($result) && !Values::isNumeric($result)) ? null : Values::toNumber($result);
        if ($result === null || $number === null) {
            return null;
        }

        return Values::round($number, (int)($field['decimals'] ?? 2));
    }

    /**
     * @param array<string, mixed>|null $rule
     * @param array<string, mixed> $values
     * @param array<string, string> $handles
     */
    private static function applies(?array $rule, array $values, array $handles): bool
    {
        if ($rule === null) {
            return true;
        }
        $holds = self::test($rule['when'], $values, $handles);

        return $rule['action'] === 'hide' ? !$holds : $holds;
    }

    private static function is(mixed $value, mixed $expected): bool
    {
        if (is_array($value)) {
            return self::among($expected, $value);
        }
        if (Values::isNumeric($value) && Values::isNumeric($expected)) {
            return Values::toNumber($value) === Values::toNumber($expected);
        }

        return Values::lower($value) === Values::lower($expected);
    }

    /**
     * -1, 0 or 1, comparing numbers as numbers and dates as dates; null when they can't be compared.
     */
    private static function compare(mixed $value, mixed $expected): ?int
    {
        if (Values::isNumeric($value) && Values::isNumeric($expected)) {
            return Values::toNumber($value) <=> Values::toNumber($expected);
        }
        $a = Values::toDays($value);
        $b = Values::toDays($expected);

        return $a !== null && $b !== null ? $a <=> $b : null;
    }

    /**
     * Whether a value is one of a list, without regard to case.
     */
    private static function among(mixed $value, mixed $list): bool
    {
        if (!is_array($list)) {
            return false;
        }
        $needle = Values::lower($value);
        foreach ($list as $item) {
            if (Values::lower($item) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<mixed>
     */
    private static function items(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        return Values::isBlank($value) ? [] : [$value];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function same(array $a, array $b): bool
    {
        return json_encode($a) === json_encode($b);
    }
}
