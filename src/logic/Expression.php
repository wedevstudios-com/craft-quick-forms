<?php

namespace wedevstudios\quickforms\logic;

/**
 * The language of calculations: a small, safe expression language, never PHP, Twig or JavaScript. `logic.js` in
 * the front-end core is the same language, step for step.
 *
 * ```
 * {price} * {quantity}                  answers by field handle; {guests.age} is a list of a repeater's ages
 * round({total} * 1.2, 2)               numbers, + - * / % ^, and functions
 * {nights} >= 7 ? {total} * 0.9 : {total}
 * {first} & " " & {last}                & joins text
 * days({arrival}, {departure})          dates are text such as "2026-12-26"
 * ```
 *
 * A formula is parsed into a tree of plain arrays ({@see parse()}), which {@see evaluate()} walks. Anything that
 * can't be worked out (text that isn't a number, division by zero, a date that isn't one) makes the whole result
 * null: an empty answer, never a wrong one.
 */
final class Expression
{
    public const MAX_LENGTH = 1000;
    public const MAX_DEPTH = 32;

    /** Functions and how many arguments each takes: [least, most], most null for any number. */
    public const FUNCTIONS = [
        'abs' => [1, 1], 'addDays' => [2, 2], 'age' => [1, 1], 'avg' => [1, null], 'ceil' => [1, 1],
        'contains' => [2, 2], 'count' => [1, 1], 'day' => [1, 1], 'days' => [2, 2], 'floor' => [1, 1], 'if' => [3, 3],
        'length' => [1, 1], 'max' => [1, null], 'min' => [1, null], 'month' => [1, 1], 'number' => [1, 1],
        'round' => [1, 2], 'sum' => [1, null], 'today' => [0, 0], 'weekday' => [1, 1], 'year' => [1, 1],
    ];

    private const KEYWORDS = ['and', 'or', 'not', 'true', 'false', 'null'];

    /** @var list<array{0: string, 1: mixed, 2: int}> */
    private array $list = [];
    private int $at = 0;
    private int $depth = 0;

    /** @var array<string, array<mixed>> Parsed formulas, by text */
    private static array $parsed = [];

    /**
     * A formula as a tree.
     *
     * @return array<mixed>
     * @throws ExpressionError
     */
    public static function parse(string $formula): array
    {
        if (isset(self::$parsed[$formula])) {
            return self::$parsed[$formula];
        }
        if (trim($formula) === '') {
            throw new ExpressionError('empty');
        }
        if (mb_strlen($formula) > self::MAX_LENGTH) {
            throw new ExpressionError('tooLong', ['max' => self::MAX_LENGTH]);
        }
        $parser = new self();
        $parser->list = self::tokenize($formula);
        $tree = $parser->ternary();
        $token = $parser->list[$parser->at];
        if ($token[0] !== 'end') {
            throw new ExpressionError('unexpected', ['token' => (string)$token[1]], $token[2]);
        }
        if (count(self::$parsed) > 200) {
            self::$parsed = [];
        }

        return self::$parsed[$formula] = $tree;
    }

    /**
     * The field handles a formula reads, as `handle` or `handle.sub`.
     *
     * @return string[]
     * @throws ExpressionError
     */
    public static function references(string $formula): array
    {
        $found = [];
        $walk = static function(array $node) use (&$walk, &$found): void {
            if ($node[0] === 'ref') {
                $found[] = $node[2] !== null ? "$node[1].$node[2]" : $node[1];
            } elseif ($node[0] === 'call') {
                array_map($walk, $node[2]);
            } else {
                foreach (array_slice($node, 1) as $part) {
                    if (is_array($part)) {
                        $walk($part);
                    }
                }
            }
        };
        $walk(self::parse($formula));

        return array_values(array_unique($found));
    }

    /**
     * Works out a tree with the given answers.
     *
     * @param array<mixed> $node From {@see parse()}
     * @param array<string, mixed> $values Answers by field handle
     * @param string $today The date for `today()` and `age()`
     * @throws ExpressionError When the result can't be worked out
     */
    public static function evaluate(array $node, array $values, string $today): mixed
    {
        $run = static fn(array $child): mixed => self::evaluate($child, $values, $today);

        switch ($node[0]) {
            case 'num':
            case 'str':
            case 'bool':
                return $node[1];
            case 'null':
                return null;
            case 'ref':
                $value = $values[$node[1]] ?? null;
                if ($node[2] === null) {
                    return $value;
                }
                if (is_array($value) && array_is_list($value)) {
                    return array_map(static fn($item) => is_array($item) ? ($item[$node[2]] ?? null) : null, $value);
                }

                return is_array($value) ? ($value[$node[2]] ?? null) : null;
            case 'neg':
                return -self::number($run($node[1]));
            case 'not':
                return !Values::truthy($run($node[1]));
            case 'and':
                return Values::truthy($run($node[1])) && Values::truthy($run($node[2]));
            case 'or':
                return Values::truthy($run($node[1])) || Values::truthy($run($node[2]));
            case 'if':
                return Values::truthy($run($node[1])) ? $run($node[2]) : $run($node[3]);
            case 'bin':
                return self::binary($node[1], $run($node[2]), $run($node[3]));
            case 'call':
                return self::call($node[1], $node[2], $values, $today);
        }

        throw new ExpressionError('unexpected', ['token' => (string)$node[0]]);
    }

    /**
     * @throws ExpressionError
     */
    private static function binary(string $operator, mixed $a, mixed $b): mixed
    {
        switch ($operator) {
            case '&':
                return Values::toText($a) . Values::toText($b);
            case '==':
                return Values::equals($a, $b);
            case '!=':
                return !Values::equals($a, $b);
            case '<':
            case '<=':
            case '>':
            case '>=':
                $order = Values::order($a, $b);

                return $order !== null && match ($operator) {
                    '<' => $order < 0,
                    '<=' => $order <= 0,
                    '>' => $order > 0,
                    default => $order >= 0,
                };
        }
        $x = self::number($a);
        $y = self::number($b);
        $result = match ($operator) {
            '+' => $x + $y,
            '-' => $x - $y,
            '*' => $x * $y,
            '/' => $y == 0 ? throw new ExpressionError('divisionByZero') : $x / $y,
            '%' => $y == 0 ? throw new ExpressionError('divisionByZero') : fmod($x, $y),
            default => $x ** $y,
        };

        return self::finite((float)$result);
    }

    /**
     * @param list<array<mixed>> $args
     * @param array<string, mixed> $values
     * @throws ExpressionError
     */
    private static function call(string $name, array $args, array $values, string $today): mixed
    {
        if ($name === 'if') {
            return Values::truthy(self::evaluate($args[0], $values, $today))
                ? self::evaluate($args[1], $values, $today)
                : self::evaluate($args[2], $values, $today);
        }
        $a = array_map(static fn(array $arg): mixed => self::evaluate($arg, $values, $today), $args);

        switch ($name) {
            case 'round':
                return Values::round(self::number($a[0]), isset($a[1]) ? (int)max(0, min(10, floor(self::number($a[1])))) : 0);
            case 'floor':
                return floor(self::number($a[0]));
            case 'ceil':
                return ceil(self::number($a[0]));
            case 'abs':
                return abs(self::number($a[0]));
            case 'number':
                return self::number($a[0]);
            case 'sum':
            case 'avg':
            case 'min':
            case 'max':
                $numbers = [];
                foreach (self::flatten($a) as $item) {
                    if (!Values::isBlank($item)) {
                        $numbers[] = self::number($item);
                    }
                }
                if ($name === 'sum') {
                    return self::finite(array_sum($numbers));
                }
                if ($numbers === []) {
                    return null;
                }

                return match ($name) {
                    'avg' => self::finite(array_sum($numbers) / count($numbers)),
                    'min' => min($numbers),
                    default => max($numbers),
                };
            case 'count':
                return (float)count(array_filter(self::flatten([$a[0]]), static fn($item) => !Values::isBlank($item)));
            case 'length':
                return (float)mb_strlen(Values::toText($a[0]));
            case 'contains':
                if (is_array($a[0]) && array_is_list($a[0])) {
                    foreach ($a[0] as $item) {
                        if (Values::lower($item) === Values::lower($a[1])) {
                            return true;
                        }
                    }

                    return false;
                }

                return str_contains(Values::lower($a[0]), Values::lower($a[1]));
            case 'today':
                return $today;
            case 'days':
                return (float)(self::days($a[1]) - self::days($a[0]));
            case 'addDays':
                $add = floor(self::number($a[1]));

                return (abs($add) <= 4000000 ? Values::fromDays(self::days($a[0]) + (int)$add) : null) ?? throw new ExpressionError('date');
            case 'year':
            case 'month':
            case 'day':
                $date = Values::fromDays(self::days($a[0])) ?? throw new ExpressionError('date');

                return (float)(int)explode('-', $date)[['year' => 0, 'month' => 1, 'day' => 2][$name]];
            case 'weekday':
                return (float)((self::days($a[0]) % 7 + 10) % 7 + 1);
            case 'age':
                $born = Values::fromDays(self::days($a[0])) ?? throw new ExpressionError('date');
                $now = Values::fromDays(self::days($today)) ?? throw new ExpressionError('date');
                $years = (int)substr($now, 0, 4) - (int)substr($born, 0, 4);

                return (float)(strcmp(substr($now, 5), substr($born, 5)) < 0 ? $years - 1 : $years);
        }

        throw new ExpressionError('unknownFunction', ['name' => $name]);
    }

    /**
     * @throws ExpressionError
     */
    private static function number(mixed $value): float
    {
        return Values::toNumber($value) ?? throw new ExpressionError('notNumber');
    }

    /**
     * @throws ExpressionError
     */
    private static function finite(float|int $value): float
    {
        return is_finite((float)$value) ? (float)$value : throw new ExpressionError('notNumber');
    }

    /**
     * @throws ExpressionError
     */
    private static function days(mixed $value): int
    {
        return Values::toDays($value) ?? throw new ExpressionError('date');
    }

    /**
     * @param array<mixed> $values
     * @return list<mixed>
     */
    private static function flatten(array $values): array
    {
        $flat = [];
        foreach ($values as $value) {
            if (is_array($value) && array_is_list($value)) {
                array_push($flat, ...self::flatten($value));
            } else {
                $flat[] = $value;
            }
        }

        return $flat;
    }

    /**
     * @return list<array{0: string, 1: mixed, 2: int}> Kind, value and position of each token, ending with `end`
     * @throws ExpressionError
     */
    private static function tokenize(string $text): array
    {
        $tokens = [];
        $length = strlen($text);
        $i = 0;
        while ($i < $length) {
            $char = $text[$i];
            if (ctype_space($char)) {
                $i++;
                continue;
            }
            $start = $i;
            if (preg_match('/\G\d+(\.\d+)?/', $text, $match, 0, $i) === 1) {
                $tokens[] = ['num', (float)$match[0], $start];
                $i += strlen($match[0]);
            } elseif ($char === '"' || $char === "'") {
                $value = '';
                $i++;
                while (true) {
                    if ($i >= $length) {
                        throw new ExpressionError('unclosedText', [], $start);
                    }
                    if ($text[$i] === '\\' && $i + 1 < $length) {
                        $value .= $text[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ($text[$i] === $char) {
                        $i++;
                        break;
                    }
                    $value .= $text[$i++];
                }
                $tokens[] = ['str', $value, $start];
            } elseif ($char === '{') {
                if (preg_match('/\G\{\s*([A-Za-z][A-Za-z0-9_]*)(?:\.([A-Za-z][A-Za-z0-9_]*))?\s*\}/', $text, $match, 0, $i) !== 1) {
                    throw new ExpressionError('badReference', [], $start);
                }
                $tokens[] = ['ref', [$match[1], ($match[2] ?? '') !== '' ? $match[2] : null], $start];
                $i += strlen($match[0]);
            } elseif (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $text, $match, 0, $i) === 1) {
                $word = $match[0];
                $tokens[] = [in_array($word, self::KEYWORDS, true) ? $word : 'name', $word, $start];
                $i += strlen($word);
            } elseif (preg_match('/\G(==|!=|<>|<=|>=|&&|\|\||[-+*\/%^()<>,?:!&=])/', $text, $match, 0, $i) === 1) {
                $operator = match ($match[0]) {
                    '=' => '==',
                    '<>' => '!=',
                    '&&' => 'and',
                    '||' => 'or',
                    '!' => 'not',
                    default => $match[0],
                };
                $tokens[] = [in_array($operator, ['and', 'or', 'not'], true) ? $operator : 'op', $operator, $start];
                $i += strlen($match[0]);
            } else {
                throw new ExpressionError('unexpected', ['token' => mb_substr(substr($text, $i), 0, 1)], $start);
            }
            if (count($tokens) > 500) {
                throw new ExpressionError('tooLong', ['max' => self::MAX_LENGTH]);
            }
        }
        $tokens[] = ['end', '', $length];

        return $tokens;
    }

    /**
     * @return array<mixed>
     * @throws ExpressionError
     */
    private function ternary(): array
    {
        if (++$this->depth > self::MAX_DEPTH) {
            throw new ExpressionError('tooDeep');
        }
        $condition = $this->logical('or');
        if ($this->accept('op', '?')) {
            $then = $this->ternary();
            $this->expect(':');
            $else = $this->ternary();
            $condition = ['if', $condition, $then, $else];
        }
        $this->depth--;

        return $condition;
    }

    /**
     * @return array<mixed>
     * @throws ExpressionError
     */
    private function logical(string $kind): array
    {
        $left = $kind === 'or' ? $this->logical('and') : $this->negation();
        while ($this->accept($kind)) {
            $right = $kind === 'or' ? $this->logical('and') : $this->negation();
            $left = [$kind, $left, $right];
        }

        return $left;
    }

    /**
     * @return array<mixed>
     * @throws ExpressionError
     */
    private function negation(): array
    {
        if ($this->accept('not')) {
            if (++$this->depth > self::MAX_DEPTH) {
                throw new ExpressionError('tooDeep');
            }
            $node = ['not', $this->negation()];
            $this->depth--;

            return $node;
        }

        return $this->comparison();
    }

    /**
     * @return array<mixed>
     * @throws ExpressionError
     */
    private function comparison(): array
    {
        $left = $this->joined();
        $token = $this->list[$this->at];
        if ($token[0] === 'op' && in_array($token[1], ['==', '!=', '<', '<=', '>', '>='], true)) {
            $this->at++;
            $left = ['bin', $token[1], $left, $this->joined()];
        }

        return $left;
    }

    /**
     * @return array<mixed>
     * @throws ExpressionError
     */
    private function joined(): array
    {
        $left = $this->additive();
        while ($this->accept('op', '&')) {
            $left = ['bin', '&', $left, $this->additive()];
        }

        return $left;
    }

    /**
     * @return array<mixed>
     * @throws ExpressionError
     */
    private function additive(): array
    {
        $left = $this->multiplicative();
        while (($token = $this->list[$this->at])[0] === 'op' && in_array($token[1], ['+', '-'], true)) {
            $this->at++;
            $left = ['bin', $token[1], $left, $this->multiplicative()];
        }

        return $left;
    }

    /**
     * @return array<mixed>
     * @throws ExpressionError
     */
    private function multiplicative(): array
    {
        $left = $this->unary();
        while (($token = $this->list[$this->at])[0] === 'op' && in_array($token[1], ['*', '/', '%'], true)) {
            $this->at++;
            $left = ['bin', $token[1], $left, $this->unary()];
        }

        return $left;
    }

    /**
     * @return array<mixed>
     * @throws ExpressionError
     */
    private function unary(): array
    {
        if ($this->accept('op', '-')) {
            if (++$this->depth > self::MAX_DEPTH) {
                throw new ExpressionError('tooDeep');
            }
            $node = ['neg', $this->unary()];
            $this->depth--;

            return $node;
        }
        if ($this->accept('op', '+')) {
            return $this->unary();
        }

        return $this->power();
    }

    /**
     * @return array<mixed>
     * @throws ExpressionError
     */
    private function power(): array
    {
        $base = $this->primary();
        if ($this->accept('op', '^')) {
            return ['bin', '^', $base, $this->unary()];
        }

        return $base;
    }

    /**
     * @return array<mixed>
     * @throws ExpressionError
     */
    private function primary(): array
    {
        $token = $this->list[$this->at++];
        switch ($token[0]) {
            case 'num':
            case 'str':
                return [$token[0], $token[1]];
            case 'true':
            case 'false':
                return ['bool', $token[0] === 'true'];
            case 'null':
                return ['null'];
            case 'ref':
                return ['ref', $token[1][0], $token[1][1]];
            case 'name':
                $name = (string)$token[1];
                if (!isset(self::FUNCTIONS[$name])) {
                    throw new ExpressionError('unknownFunction', ['name' => $name], $token[2]);
                }
                $this->expect('(');
                $args = [];
                if (!$this->accept('op', ')')) {
                    do {
                        $args[] = $this->ternary();
                    } while ($this->accept('op', ','));
                    $this->expect(')');
                }
                [$least, $most] = self::FUNCTIONS[$name];
                if (count($args) < $least || ($most !== null && count($args) > $most)) {
                    throw new ExpressionError('arguments', ['name' => $name], $token[2]);
                }

                return ['call', $name, $args];
            case 'op':
                if ($token[1] === '(') {
                    $node = $this->ternary();
                    $this->expect(')');

                    return $node;
                }
        }
        if ($token[0] === 'end') {
            throw new ExpressionError('incomplete', [], $token[2]);
        }

        throw new ExpressionError('unexpected', ['token' => (string)$token[1]], $token[2]);
    }

    private function accept(string $kind, ?string $value = null): bool
    {
        $token = $this->list[$this->at];
        if ($token[0] === $kind && ($value === null || $token[1] === $value)) {
            $this->at++;

            return true;
        }

        return false;
    }

    /**
     * @throws ExpressionError
     */
    private function expect(string $operator): void
    {
        if (!$this->accept('op', $operator)) {
            $token = $this->list[$this->at];
            throw $token[0] === 'end'
                ? new ExpressionError('incomplete', [], $token[2])
                : new ExpressionError('expected', ['token' => $operator], $token[2]);
        }
    }
}
