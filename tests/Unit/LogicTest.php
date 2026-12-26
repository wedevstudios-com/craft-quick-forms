<?php

/*
 * Conditions and calculations, held to the cases in tests/fixtures/logic.json, which tests/js/logic.test.mjs holds
 * the front-end core to as well.
 */

use wedevstudios\quickforms\logic\Expression;
use wedevstudios\quickforms\logic\ExpressionError;
use wedevstudios\quickforms\logic\Resolver;
use wedevstudios\quickforms\logic\Values;

function logicFixture(): array
{
    static $fixture;

    return $fixture ??= json_decode((string)file_get_contents(__DIR__ . '/../fixtures/logic.json'), true, 64, JSON_THROW_ON_ERROR);
}

/**
 * Numbers compare by value, so 3 and 3.0 are the same result; everything else exactly.
 */
function sameLogicResult(mixed $actual, mixed $expected): bool
{
    if ((is_int($actual) || is_float($actual)) && (is_int($expected) || is_float($expected))) {
        return (float)$actual === (float)$expected;
    }
    if (is_array($actual) && is_array($expected)) {
        if (array_keys($actual) !== array_keys($expected)) {
            return false;
        }
        foreach ($actual as $key => $value) {
            if (!sameLogicResult($value, $expected[$key])) {
                return false;
            }
        }

        return true;
    }

    return $actual === $expected;
}

dataset('logic expressions', fn() => array_map(fn(array $case) => [$case], array_combine(
    array_map(fn(array $case) => $case['formula'] === '' ? '(empty)' : $case['formula'], logicFixture()['expressions']),
    logicFixture()['expressions'],
)));

it('works out a formula as the shared cases say', function(array $case) {
    try {
        $result = Expression::evaluate(Expression::parse($case['formula']), $case['values'] ?? [], logicFixture()['today']);
        $outcome = ['result' => $result];
    } catch (ExpressionError $error) {
        $outcome = ['error' => $error->kind];
    }
    $expected = array_key_exists('error', $case) ? ['error' => $case['error']] : ['result' => $case['result']];
    expect(sameLogicResult($outcome, $expected))->toBeTrue(json_encode($outcome) . ' is not ' . json_encode($expected));
})->with('logic expressions');

it('tests each condition as the shared cases say', function() {
    foreach (logicFixture()['conditions'] as $case) {
        $holds = Resolver::holds(['operator' => $case['operator'], 'value' => $case['value'] ?? null], $case['answer']);
        expect($holds)->toBe($case['result'], json_encode($case));
    }
    foreach (logicFixture()['groups'] as $case) {
        $values = $case['values'] ?? [];
        $handles = [];
        foreach (array_keys($values) as $handle) {
            $handles["u-$handle"] = $handle;
        }
        expect(Resolver::test($case['group'], $values, $handles))->toBe($case['result'], json_encode($case));
    }
});

dataset('logic forms', fn() => array_map(fn(array $case) => [$case], array_combine(array_column(logicFixture()['forms'], 'name'), logicFixture()['forms'])));

it('works out what a form shows as the shared cases say', function(array $case) {
    $result = Resolver::resolve($case['spec'], $case['values'], logicFixture()['today']);
    expect(sameLogicResult($result, $case['result']))->toBeTrue(json_encode($result));
})->with('logic forms');

it('lists the fields a formula reads', function() {
    expect(Expression::references('sum({guests.age}) + {fee} * {fee} + if({member}, 1, round({x}, 2))'))
        ->toBe(['guests.age', 'fee', 'member', 'x']);
});

it('rounds and writes numbers the same way everywhere', function() {
    expect(Values::round(2.675, 2))->toBe(2.68)
        ->and(Values::round(-1.5))->toBe(-2.0)
        ->and(Values::toText(0.000001))->toBe('0.000001')
        ->and(Values::toText(1.23456789012345))->toBe('1.2345678901')
        ->and(Values::fromDays(Values::toDays('2026-12-26') ?? 0))->toBe('2026-12-26');
});
