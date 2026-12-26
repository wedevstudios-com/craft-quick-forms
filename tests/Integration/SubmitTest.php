<?php

use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\SeedProject;
use wedevstudios\quickforms\tests\Support\Visitor;

/**
 * Answers that pass the contact form's checks.
 *
 * @return array<string, mixed>
 */
function goodAnswers(array $changes = []): array
{
    return [
        'firstName' => 'Ada',
        'lastName' => 'Lovelace',
        'email' => 'ada@example.com',
        'topic' => 'support',
        'message' => "Hello,\r\nthere.",
        'people' => '3',
        'interests' => ['support', 'sales'],
        'agree' => '1',
        ...$changes,
    ];
}

/**
 * Sends answers to a form in this process, on the primary site.
 *
 * @param array<string, mixed> $input
 */
function send(Form $form, array $input): SubmitResult
{
    return Plugin::getInstance()->getSubmit()->submit($form, $input + ['qf' => Visitor::qf($form)], Craft::$app->getSites()->getPrimarySite());
}

/**
 * Errors by handle.
 *
 * @return array<string, string[]>
 */
function errorsByHandle(Form $form, SubmitResult $result): array
{
    $errors = [];
    foreach (Plugin::getInstance()->getDocuments()->fieldsOf($form->document) as $field) {
        if (isset($result->errors[$field['uid']])) {
            $errors[$field['handle']] = $result->errors[$field['uid']];
        }
    }

    return $errors;
}

it('stores good answers by field UID, with the form version, site, language and default status', function() {
    $form = Forms::save();
    $result = send($form, goodAnswers(['unknown' => 'ignored', 'action' => 'x']));

    expect($result->success)->toBeTrue()
        ->and($result->errors)->toBe([])
        ->and($result->message)->toBe('Thank you. We’ve received your answers.');
    $submission = Submission::find()->id($result->submission->id)->one();
    $uid = array_column(Plugin::getInstance()->getDocuments()->fieldsOf($form->document), 'uid', 'handle');
    expect($submission)->toBeInstanceOf(Submission::class)
        ->and($submission->formId)->toBe($form->id)
        ->and($submission->formVersion)->toBe($form->version)
        ->and($submission->fromSiteId)->toBe(Craft::$app->getSites()->getPrimarySite()->id)
        ->and($submission->language)->toBe(Craft::$app->getSites()->getPrimarySite()->language)
        ->and($submission->getStatus())->toBe('new')
        ->and($submission->title)->toBe('ada@example.com')
        ->and($submission->getAnswers())->toEqual([
            $uid['firstName'] => 'Ada',
            $uid['lastName'] => 'Lovelace',
            $uid['email'] => 'ada@example.com',
            $uid['topic'] => 'support',
            $uid['message'] => "Hello,\nthere.",
            $uid['people'] => 3,
            // In the order of the choices.
            $uid['interests'] => ['sales', 'support'],
            $uid['agree'] => true,
        ])
        ->and($submission->getMeta())->not->toHaveKey('ip')
        ->and(Submission::find()->formId($form->id)->status('new')->count())->toEqual(1)
        ->and(Submission::find()->formId($form->id)->status('done')->count())->toEqual(0);
});

it('checks each kind of answer', function(int $row, array $field, mixed $answer, ?string $error) {
    $document = Forms::withField($row, $field);
    $form = Plugin::getInstance()->getForms()->save($document, 'console');
    $handle = $document['pages'][0]['rows'][$row]['fields'][0]['handle'];
    $result = send($form, goodAnswers([$handle => $answer]));

    if ($error === null) {
        expect(errorsByHandle($form, $result))->toBe([]);
    } else {
        expect(errorsByHandle($form, $result))->toBe([$handle => [$error]])
            ->and($result->success)->toBeFalse()
            ->and($result->submission)->toBeNull();
    }
})->with([
    'required text' => [0, [], '  ', 'Enter an answer for “First name”.'],
    'text that isn’t text' => [0, [], ['a', 'b'], 'Enter an answer for “First name”.'],
    'text too long' => [0, ['settings' => ['maxLength' => 5]], 'Adalbert', '“First name” can be at most 5 characters long.'],
    'text too short' => [0, ['settings' => ['minLength' => 3]], 'Al', '“First name” must be at least 3 characters long.'],
    'text at most 1,000 characters' => [0, [], str_repeat('a', 1001), '“First name” can be at most 1,000 characters long.'],
    'control characters become spaces' => [0, ['settings' => ['maxLength' => 3]], "a\x00b", null],
    'email' => [1, [], 'ada@', 'Enter an email address for “Email”, like name@example.com.'],
    'email with a name' => [1, [], 'Ada <ada@example.com>', 'Enter an email address for “Email”, like name@example.com.'],
    'international email' => [1, [], 'ada@exämple.com', null],
    'choice not offered' => [2, [], 'billing', 'Choose one of the answers listed for “Topic”.'],
    'required choice' => [2, ['required' => true], '', 'Choose an answer for “Topic”.'],
    'message too long' => [3, ['settings' => ['maxLength' => 10]], str_repeat('x', 11), '“Message” can be at most 10 characters long.'],
    'not a number' => [4, [], '3 people', 'Enter a number for “How many people”.'],
    'number too low' => [4, [], '0', '“How many people” must be at least 1.'],
    'number too high' => [4, [], '21', '“How many people” must be at most 20.'],
    'number off its steps' => [4, [], '2.5', '“How many people” must be in steps of 1.'],
    'decimal comma' => [4, ['settings' => ['min' => 1, 'max' => 20, 'step' => 0.5]], '2,5', null],
    'checkbox not offered' => [5, [], ['sales', 'billing'], 'Choose one of the answers listed for “Interests”.'],
    'too few checkboxes' => [5, ['settings' => ['minChoices' => 2, 'options' => [['label' => 'A', 'value' => 'a'], ['label' => 'B', 'value' => 'b']]]], ['a'], 'Choose at least 2 answers for “Interests”.'],
    'too many checkboxes' => [5, ['settings' => ['maxChoices' => 1, 'options' => [['label' => 'A', 'value' => 'a'], ['label' => 'B', 'value' => 'b']]]], ['a', 'b'], 'Choose at most 1 answer for “Interests”.'],
    'consent not given' => [6, [], null, 'Tick the box for “Privacy” to continue.'],
    'phone' => [0, ['type' => 'phone', 'handle' => 'phone', 'label' => 'Phone', 'settings' => []], '+44 (0)20 7946-0958', null],
    'phone with letters' => [0, ['type' => 'phone', 'handle' => 'phone', 'label' => 'Phone', 'settings' => []], 'call me', 'Enter a phone number for “Phone”, using numbers, spaces and + ( ) - only.'],
    'website without https' => [0, ['type' => 'website', 'handle' => 'homepage', 'label' => 'Website', 'settings' => []], 'example.com/about', null],
    'website of another kind' => [0, ['type' => 'website', 'handle' => 'homepage', 'label' => 'Website', 'settings' => []], 'javascript:alert(1)', 'Enter a web address for “Website”, like https://example.com.'],
    'date' => [0, ['type' => 'date', 'handle' => 'day', 'label' => 'Day', 'settings' => []], '2026-02-30', 'Enter a real date for “Day”.'],
    'date too early' => [0, ['type' => 'date', 'handle' => 'day', 'label' => 'Day', 'settings' => ['min' => '2026-03-01']], '2026-02-28', '“Day” must be on or after March 1, 2026.'],
    'hidden too long' => [0, ['type' => 'hidden', 'handle' => 'campaign', 'label' => 'Campaign', 'required' => false, 'settings' => []], str_repeat('c', 1001), '“Campaign” can be at most 1,000 characters long.'],
]);

it('keeps what was typed when it isn’t valid, to show it again', function() {
    $form = Forms::save();
    $result = send($form, goodAnswers(['people' => 'three', 'email' => ' ada@ ']));
    $uid = array_column(Plugin::getInstance()->getDocuments()->fieldsOf($form->document), 'uid', 'handle');

    expect($result->values[$uid['people']])->toBe('three')
        ->and($result->values[$uid['email']])->toBe('ada@')
        ->and($result->formError)->toBe('There’s a problem with your answers.');
});

it('catches a start stamp that isn’t this form’s, asks for a reload with an old one, and takes a good one', function() {
    $form = Forms::save();
    $other = Forms::save('other');
    $tokens = Plugin::getInstance()->getTokens();
    $good = Visitor::qf($form);

    foreach (['nonsense', $tokens->issue($other->uid, time() - 10), $tokens->issue($form->uid, time() + 3600), substr($good['stamp'], 0, -1) . 'x'] as $stamp) {
        $result = send($form, goodAnswers(['qf' => ['stamp' => $stamp] + $good]));
        expect($result->success)->toBeTrue()
            ->and(array_column($result->spamReasons, 'reason'))->toContain('stamp')
            ->and($result->submission)->toBeNull();
    }
    $stale = $tokens->issue($form->uid, time() - 86400 - 5);
    $result = send($form, goodAnswers(['qf' => ['stamp' => $stale, 'pow' => Visitor::proof(explode('.', $stale)[1])] + $good]));
    expect($result->success)->toBeFalse()
        ->and($result->formError)->toBe('We couldn’t check your answers. Reload the page and try again.')
        ->and($result->isSpam())->toBeFalse();

    expect(send($form, goodAnswers(['qf' => $good]))->success)->toBeTrue()
        ->and(Submission::find()->formId($form->id)->count())->toEqual(1);
});

it('keeps nothing for a form that stores nothing, and no IP address unless the site keeps them', function() {
    $form = Forms::save(overrides: ['settings' => ['storeData' => false]]);
    $result = send($form, goodAnswers());
    expect($result->success)->toBeTrue()->and($result->submission)->toBeNull();

    // With the site's setting on too, posts keep it (WebSubmitTest); without, never.
    $form = Forms::save('withIp', ['settings' => ['storeIp' => true]]);
    expect(send($form, goodAnswers())->submission->getMeta())->not->toHaveKey('ip');
});

it('fills in the success message from the answers, as text', function() {
    $form = Forms::save(overrides: ['settings' => ['successMessage' => "Thanks, {field:firstName}.\nWe’ll write to {field:email}. Reference: {submission.id}"]]);
    $result = send($form, goodAnswers(['firstName' => '<b>Ada</b>']));

    expect($result->message)->toBe("Thanks, <b>Ada</b>.\nWe’ll write to ada@example.com. Reference: {$result->submission->id}");
});

it('sends visitors to an entry or an address, never to another host', function() {
    $entry = SeedProject::element('contact');
    $form = Forms::save(overrides: ['settings' => ['afterSubmit' => 'entry', 'redirectEntry' => $entry->uid]]);
    expect(send($form, goodAnswers())->redirect)->toBe($entry->getUrl());

    $form = Forms::save('toUrl', ['settings' => ['afterSubmit' => 'url', 'redirectUrl' => 'https://example.com/thanks?name={field:firstName}']]);
    expect(send($form, goodAnswers(['firstName' => 'Ada & Co/../x']))->redirect)->toBe('https://example.com/thanks?name=Ada%20%26%20Co%2F..%2Fx');
});

it('checks where an address with answers in it leads', function(string $template, string $answer, ?string $expected) {
    $form = Forms::contact();
    $context = ['document' => $form, 'values' => [$form['pages'][0]['rows'][0]['fields'][0]['uid'] => $answer]];
    expect(Plugin::getInstance()->getSubmit()->redirectUrl($template, $context))->toBe($expected);
})->with([
    'a path' => ['/thanks/{field:firstName}', 'Ada', '/thanks/Ada'],
    'slashes are encoded' => ['/{field:firstName}', '/evil.example', '/%2Fevil.example'],
    'the host stays' => ['https://example.com/{field:firstName}', '@evil.example', 'https://example.com/%40evil.example'],
    'no answer in the host' => ['https://example.com{field:firstName}', '.evil.example', null],
    'not another scheme' => ['javascript:{field:firstName}', 'alert(1)', null],
    'not protocol-relative' => ['//evil.example/{field:firstName}', 'x', null],
]);

it('summarises a submission by its email address, else a name, else text, else the form', function() {
    $submit = Plugin::getInstance()->getSubmit();
    $document = Forms::contact();
    $uid = array_column(Plugin::getInstance()->getDocuments()->fieldsOf($document), 'uid', 'handle');

    expect($submit->summary($document, [$uid['email'] => 'ada@example.com', $uid['firstName'] => 'Ada']))->toBe('ada@example.com')
        ->and($submit->summary($document, [$uid['lastName'] => 'Lovelace', $uid['message'] => 'Hi']))->toBe('Lovelace')
        ->and($submit->summary($document, []))->toBe('Contact us');
});
