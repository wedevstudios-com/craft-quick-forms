<?php

use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Documents;
use wedevstudios\quickforms\tests\Support\Forms;

function documents(): Documents
{
    return Plugin::getInstance()->getDocuments();
}

it('accepts a new form and the contact form', function() {
    expect(documents()->check(documents()->blank('Contact', 'contact')))->toBe([])
        ->and(documents()->check(Forms::contact()))->toBe([]);
});

it('fills in what a document leaves out, in a fixed order', function() {
    $document = documents()->normalize(Forms::contact());
    $email = $document['pages'][0]['rows'][1]['fields'][0];

    expect(array_keys($document))->toBe(['schema', 'uid', 'handle', 'name', 'settings', 'pages', 'rules', 'notifications', 'integrations'])
        ->and($document['schema'])->toBe(Documents::SCHEMA_VERSION)
        ->and($document['settings']['submitLabel'])->toBe('Send message')
        ->and($document['settings']['storeIp'])->toBeFalse()
        ->and(array_keys($email))->toBe(['uid', 'type', 'handle', 'label', 'instructions', 'required', 'hideLabel', 'prefill', 'settings'])
        ->and($email['settings'])->toBe(['placeholder' => '', 'default' => '', 'autocomplete' => 'email', 'encrypt' => false])
        ->and(documents()->normalize($document))->toBe($document);
});

it('refuses reserved handles, whatever their case', function(string $handle) {
    $errors = documents()->check(Forms::withField(0, ['handle' => $handle]));

    expect($errors)->toHaveKey('pages.0.rows.0.fields.0.handle')
        ->and($errors['pages.0.rows.0.fields.0.handle'])->toContain('reserved');
})->with(['action', 'redirect', 'token', 'site', 'notes', 'Action', 'REDIRECT', 'title', 'id', 'uid', 'slug', 'enabled', 'dateCreated', 'CRAFT_CSRF_TOKEN', 'form', 'submission']);

it('refuses handles that aren’t handles', function(string $handle) {
    expect(documents()->check(Forms::withField(0, ['handle' => $handle])))->toHaveKey('pages.0.rows.0.fields.0.handle');
})->with(['', '1name', 'first-name', 'first name', 'naïve', str_repeat('a', 65), '{{x}}']);

it('refuses two fields with one handle, whatever their case', function() {
    $errors = documents()->check(Forms::withField(0, ['handle' => 'EMAIL']));

    expect($errors)->toHaveKey('pages.0.rows.1.fields.0.handle');
});

it('refuses UIDs that aren’t unique or aren’t UIDs', function() {
    $document = Forms::contact();
    $document['pages'][0]['rows'][1]['fields'][0]['uid'] = strtoupper($document['pages'][0]['rows'][0]['fields'][0]['uid']);
    expect(documents()->check($document))->toHaveKey('pages.0.rows.1.fields.0.uid')
        ->and(documents()->check(Forms::withField(0, ['uid' => 'not-a-uid'])))->toHaveKey('pages.0.rows.0.fields.0.uid');
});

it('only takes field types from the registry', function() {
    $errors = documents()->check(Forms::withField(0, ['type' => 'craft\\fields\\PlainText']));

    expect($errors['pages.0.rows.0.fields.0.type'] ?? '')->toContain('craft\\fields\\PlainText');
});

it('refuses keys and settings it doesn’t know, and values of the wrong type', function() {
    $document = Forms::contact();
    $document['template'] = '{{ craft.app.config }}';
    $document['settings']['twig'] = true;
    $document['pages'][0]['rows'][0]['fields'][0]['onclick'] = 'x';
    $document['pages'][0]['rows'][0]['fields'][0]['settings']['class'] = 'x';
    $document['pages'][0]['rows'][0]['fields'][1]['required'] = 'yes';
    $document['pages'][0]['rows'][3]['fields'][0]['settings']['rows'] = '6';

    expect(array_keys(documents()->check($document)))->toEqualCanonicalizing([
        'template',
        'settings.twig',
        'pages.0.rows.0.fields.0.onclick',
        'pages.0.rows.0.fields.0.settings.class',
        'pages.0.rows.0.fields.1.required',
        'pages.0.rows.3.fields.0.settings.rows',
    ]);
});

it('keeps forms within their limits', function() {
    $document = Forms::contact();
    $page = $document['pages'][0];
    $tooManyPages = [...$document, 'pages' => array_fill(0, Documents::MAX_PAGES + 1, $page)];
    $row = $document['pages'][0]['rows'][0];
    $row['fields'] = array_merge($row['fields'], $row['fields'], [$row['fields'][0]]);
    $wideRow = $document;
    $wideRow['pages'][0]['rows'][0] = $row;
    $options = array_map(static fn(int $i): array => ['label' => "Option $i", 'value' => "o$i"], range(1, 1001));

    expect(documents()->check($tooManyPages))->toHaveKey('pages')
        ->and(documents()->check($wideRow))->toHaveKey('pages.0.rows.0.fields')
        ->and(documents()->check(Forms::withField(2, ['settings' => ['options' => $options]])))->toHaveKey('pages.0.rows.2.fields.0.settings.options')
        ->and(documents()->check(Forms::withField(0, ['label' => str_repeat('x', 256)])))->toHaveKey('pages.0.rows.0.fields.0.label')
        ->and(documents()->check(Forms::withField(0, ['label' => "Two\nlines"])))->toHaveKey('pages.0.rows.0.fields.0.label')
        ->and(documents()->check([...$document, 'name' => '']))->toHaveKey('name')
        ->and(documents()->check([...$document, 'pages' => []]))->toHaveKey('pages')
        ->and(documents()->check([...$document, 'schema' => 2]))->toHaveKey('schema')
        ->and(documents()->check([...$document, 'rules' => [['when' => 'x']]]))->toHaveKey('rules.0.target')
        ->and(documents()->check([...$document, 'rules' => ['x' => []]]))->toHaveKey('rules')
        ->and(documents()->check([...$document, 'notifications' => [['to' => 'x']]]))->toHaveKey('notifications.0.name')
        ->and(documents()->check([...$document, 'notifications' => ['x' => []]]))->toHaveKey('notifications')
        ->and(documents()->check([...$document, 'integrations' => [['x' => 1]]]))->toHaveKey('integrations.0.x')
        ->and(documents()->check([...$document, 'integrations' => ['x' => []]]))->toHaveKey('integrations')
        ->and(documents()->check('{"handle":"x"}'))->toHaveKey('')
        ->and(documents()->check([1, 2]))->toHaveKey('');
});

it('checks settings that depend on each other', function() {
    expect(documents()->check(Forms::withField(4, ['settings' => ['min' => 10, 'max' => 5]])))->toHaveKey('pages.0.rows.4.fields.0.settings.max')
        ->and(documents()->check(Forms::withField(2, ['settings' => ['options' => [
            ['label' => 'A', 'value' => 'a', 'selected' => true],
            ['label' => 'B', 'value' => 'b', 'selected' => true],
        ]]])))->toHaveKey('pages.0.rows.2.fields.0.settings.options')
        ->and(documents()->check(Forms::withField(2, ['settings' => ['options' => [
            ['label' => 'A', 'value' => 'a'],
            ['label' => 'B', 'value' => 'a'],
        ]]])))->toHaveKey('pages.0.rows.2.fields.0.settings.options')
        ->and(documents()->check([...Forms::contact(), 'settings' => ['afterSubmit' => 'url', 'redirectUrl' => 'javascript:alert(1)']]))->toHaveKey('settings.redirectUrl')
        ->and(documents()->check([...Forms::contact(), 'settings' => ['afterSubmit' => 'url', 'redirectUrl' => '//evil.example']]))->toHaveKey('settings.redirectUrl')
        ->and(documents()->check([...Forms::contact(), 'settings' => ['afterSubmit' => 'url', 'redirectUrl' => '/thanks?topic={field:topic}']]))->toBe([])
        ->and(documents()->check([...Forms::contact(), 'settings' => ['successMessage' => 'Thanks {field:nobody}']]))->toHaveKey('settings.successMessage')
        ->and(documents()->check(Forms::withField(0, ['type' => 'heading', 'settings' => [], 'required' => true])))->toHaveKey('pages.0.rows.0.fields.0.required');
});

it('gives a copy new UIDs throughout', function() {
    $document = documents()->normalize(Forms::contact());
    $copy = documents()->withNewUids($document, $map);
    $uids = static fn(array $doc): array => [$doc['uid'], ...array_keys(documents()->fieldsOf($doc)), $doc['pages'][0]['uid']];

    expect(array_intersect($uids($document), $uids($copy)))->toBe([])
        ->and($map)->toHaveCount(1 + 1 + 7 + 8)
        ->and(documents()->check($copy))->toBe([])
        ->and(array_column(documents()->fieldsOf($copy), 'handle'))->toBe(array_column(documents()->fieldsOf($document), 'handle'));
});

it('encodes a document the same way every time', function() {
    $document = documents()->normalize(Forms::contact());
    $json = documents()->encode($document);

    expect(documents()->encode(documents()->decode($json)))->toBe($json)
        ->and(documents()->decode('[1]'))->toBeNull()
        ->and(documents()->decode('{'))->toBeNull();
});
