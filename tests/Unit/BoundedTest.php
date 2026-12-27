<?php

use wedevstudios\quickforms\helpers\Bounded;

/*
 * What's kept of answers that weren't checked (saved and partial answers, caught spam) fits in a row.
 */

it('cuts long answers, long lists and deep nesting, and keeps the rest as it is', function() {
    $answers = Bounded::answers([
        'a' => str_repeat('x', Bounded::TEXT + 10),
        'b' => array_fill(0, Bounded::ITEMS + 50, 'pick'),
        'c' => [[[[[['too deep']]]]]],
        'd' => 5,
        'e' => true,
        'f' => 'short',
    ]);

    expect(mb_strlen($answers['a']))->toBe(Bounded::TEXT)
        ->and($answers['b'])->toHaveCount(Bounded::ITEMS)
        ->and($answers['c'])->toBe([[[[[]]]]])
        ->and($answers['d'])->toBe(5)
        ->and($answers['e'])->toBeTrue()
        ->and($answers['f'])->toBe('short');
});

it('keeps about a megabyte of text in all', function() {
    $answers = Bounded::answers(array_fill(0, 50, str_repeat('y', 90000)));

    expect(strlen((string)json_encode($answers)))->toBeLessThan(Bounded::TOTAL + 10000);
});
