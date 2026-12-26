<?php

use craft\helpers\StringHelper;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\tests\Support\Forms;

/**
 * The contact form with rules, and a calculation field in a row of its own at the end.
 *
 * @param list<array<string, mixed>> $rules
 * @return array<string, mixed>
 */
function withRules(array $rules, string $formula = '{people} * 2'): array
{
    $document = Forms::contact();
    $document['pages'][0]['rows'][] = ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('calculation', 'double', 'Double', ['formula' => $formula])]];
    $document['rules'] = $rules;

    return $document;
}

/**
 * A field's UID in the contact form document.
 *
 * @param array<string, mixed> $document
 */
function uidOf(array $document, string $handle): string
{
    return array_column(Plugin::getInstance()->getDocuments()->fieldsOf($document), 'uid', 'handle')[$handle];
}

/**
 * @param array<string, mixed> $document
 * @param array<string, mixed> $changes
 * @return array<string, mixed>
 */
function showRule(array $document, string $of, array $conditions, array $changes = []): array
{
    return [
        'uid' => StringHelper::UUID(),
        'target' => 'field',
        'of' => uidOf($document, $of),
        'action' => 'show',
        'when' => ['match' => 'all', 'conditions' => $conditions],
        ...$changes,
    ];
}

it('accepts rules on every kind of answer', function() {
    $document = withRules([]);
    $document['rules'] = [
        showRule($document, 'lastName', [
            ['field' => uidOf($document, 'firstName'), 'operator' => 'startsWith', 'value' => 'A'],
            ['field' => uidOf($document, 'people'), 'operator' => 'gte', 'value' => 2],
            ['field' => uidOf($document, 'topic'), 'operator' => 'isOneOf', 'value' => ['sales']],
            ['match' => 'any', 'conditions' => [
                ['field' => uidOf($document, 'interests'), 'operator' => 'includes', 'value' => 'support'],
                ['field' => uidOf($document, 'agree'), 'operator' => 'isNotEmpty'],
                ['field' => uidOf($document, 'double'), 'operator' => 'gt', 'value' => '4.5'],
            ]],
        ]),
        ['uid' => StringHelper::UUID(), 'target' => 'submit', 'action' => 'hide', 'when' => ['match' => 'all', 'conditions' => [
            ['field' => uidOf($document, 'email'), 'operator' => 'endsWith', 'value' => '@example.invalid'],
        ]]],
    ];

    expect(Plugin::getInstance()->getDocuments()->check($document))->toBe([]);
});

it('refuses rules that can’t work, and says where', function(callable $change, string $path, string $message) {
    $document = withRules([]);
    $document['rules'] = [$change($document)];
    $errors = Plugin::getInstance()->getDocuments()->check($document);

    expect($errors)->toHaveKey($path)
        ->and($errors[$path])->toContain($message);
})->with([
    'unknown field' => [fn(array $d) => showRule($d, 'lastName', [['field' => StringHelper::UUID(), 'operator' => 'is', 'value' => 'x']]), 'rules.0.when.conditions.0.field', 'Choose a field with an answer.'],
    'its own answer' => [fn(array $d) => showRule($d, 'lastName', [['field' => uidOf($d, 'lastName'), 'operator' => 'is', 'value' => 'x']]), 'rules.0.when.conditions.0.field', 'can’t depend on its own answer'],
    'wrong operator' => [fn(array $d) => showRule($d, 'lastName', [['field' => uidOf($d, 'interests'), 'operator' => 'gt', 'value' => 1]]), 'rules.0.when.conditions.0.operator', 'This must be one of: includes'],
    'not a number' => [fn(array $d) => showRule($d, 'lastName', [['field' => uidOf($d, 'people'), 'operator' => 'gt', 'value' => 'many']]), 'rules.0.when.conditions.0.value', 'This must be a number.'],
    'value for isEmpty' => [fn(array $d) => showRule($d, 'lastName', [['field' => uidOf($d, 'email'), 'operator' => 'isEmpty', 'value' => 'x']]), 'rules.0.when.conditions.0.value', 'This must be empty.'],
    'no choices' => [fn(array $d) => showRule($d, 'lastName', [['field' => uidOf($d, 'topic'), 'operator' => 'isOneOf', 'value' => []]]), 'rules.0.when.conditions.0.value', 'Choose at least one answer.'],
    'no conditions' => [fn(array $d) => showRule($d, 'lastName', []), 'rules.0.when.conditions', 'Add at least one condition.'],
    'too deep' => [fn(array $d) => showRule($d, 'lastName', [['match' => 'all', 'conditions' => [['match' => 'all', 'conditions' => [['match' => 'all', 'conditions' => [
        ['field' => uidOf($d, 'email'), 'operator' => 'isEmpty'],
    ]]]]]]]), 'rules.0.when.conditions.0.conditions.0.conditions.0', 'Groups of conditions can go 3 deep at most.'],
    'missing part' => [fn(array $d) => showRule($d, 'lastName', [['field' => uidOf($d, 'email'), 'operator' => 'isEmpty']], ['of' => StringHelper::UUID()]), 'rules.0.of', 'isn’t there'],
    'bad action' => [fn(array $d) => showRule($d, 'lastName', [['field' => uidOf($d, 'email'), 'operator' => 'isEmpty']], ['action' => 'goTo']), 'rules.0.action', 'This must be one of: show, hide'],
    'bad redirect' => [fn(array $d) => ['uid' => StringHelper::UUID(), 'target' => 'redirect', 'action' => 'goTo', 'url' => 'javascript:alert(1)', 'when' => ['match' => 'all', 'conditions' => [['field' => uidOf($d, 'email'), 'operator' => 'isEmpty']]]], 'rules.0.url', 'Give an address'],
    'unknown status' => [fn(array $d) => ['uid' => StringHelper::UUID(), 'target' => 'status', 'action' => 'set', 'status' => StringHelper::UUID(), 'when' => ['match' => 'all', 'conditions' => [['field' => uidOf($d, 'email'), 'operator' => 'isEmpty']]]], 'rules.0.status', 'Choose a status.'],
]);

it('refuses a second show or hide rule for the same field', function() {
    $document = withRules([]);
    $condition = [['field' => uidOf($document, 'email'), 'operator' => 'isEmpty']];
    $document['rules'] = [showRule($document, 'lastName', $condition), showRule($document, 'lastName', $condition, ['action' => 'hide'])];

    expect(Plugin::getInstance()->getDocuments()->check($document))->toHaveKey('rules.1.of');
});

it('refuses calculations that can’t be worked out', function(string $formula, string $message) {
    $errors = Plugin::getInstance()->getDocuments()->check(withRules([], $formula));
    $path = 'pages.0.rows.7.fields.0.settings.formula';

    expect($errors)->toHaveKey($path)
        ->and($errors[$path])->toContain($message);
})->with([
    'unknown handle' => ['{nobody} + 1', 'There’s no field with the handle “nobody”'],
    'its own result' => ['{double} + 1', 'can’t use its own result'],
    'syntax' => ['{people} * ', ''],
    'unknown function' => ['sqrt({people})', 'sqrt'],
]);

it('refuses calculations that depend on each other in a circle', function() {
    $document = withRules([], '{other} + 1');
    $document['pages'][0]['rows'][7]['fields'][] = Forms::field('calculation', 'other', 'Other', ['formula' => '{double} * 2']);
    $errors = Plugin::getInstance()->getDocuments()->check($document);

    expect(implode(' ', $errors))->toContain('depends on its own result through');
});

it('keeps redirect and status rules for those who may change advanced settings', function() {
    $document = withRules([]);
    $rule = ['uid' => StringHelper::UUID(), 'target' => 'redirect', 'action' => 'goTo', 'url' => '/thanks', 'when' => ['match' => 'all', 'conditions' => [
        ['field' => uidOf($document, 'email'), 'operator' => 'isEmpty'],
    ]]];
    $before = Plugin::getInstance()->getDocuments()->normalize($document);
    $after = Plugin::getInstance()->getDocuments()->normalize([...$document, 'rules' => [$rule]]);

    expect(Plugin::getInstance()->getDocuments()->advancedChanges($before, $after))->toBe(["rules.{$rule['uid']}"]);
});
