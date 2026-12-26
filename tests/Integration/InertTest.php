<?php

use craft\db\Table as CraftTable;
use craft\helpers\Db;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Forms as FormsService;
use wedevstudios\quickforms\services\Placeholders;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Inert;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * Twig, HTML and script in every text property of a form stay text: stored as written, exported as written, and
 * shown escaped. Each channel that shows or sends a form's text gets a case here as it's built.
 */

/**
 * The inert form, saved, with every translatable text translated to the payload too.
 */
function inertForm(): wedevstudios\quickforms\models\Form
{
    $plugin = Plugin::getInstance();
    $form = $plugin->getForms()->save(Inert::document(), FormsService::SOURCE_CONSOLE, Inert::PAYLOAD);
    $texts = array_map(static fn(): string => Inert::PAYLOAD, $plugin->getTranslations()->keys($form->document));
    $plugin->getTranslations()->set($form->id, null, 'de', $texts);

    return $form;
}

it('accepts the payload in every text property', function() {
    expect(Plugin::getInstance()->getDocuments()->check(Inert::document()))->toBe([]);
});

it('stores every text as it was written', function() {
    $form = inertForm();
    $written = Inert::strings(Plugin::getInstance()->getDocuments()->normalize(Inert::document()));
    $stored = Inert::strings(Forms::storedDocument($form->id));
    $payloads = array_filter($written, static fn(string $text): bool => str_contains($text, '<'));

    expect(count($payloads))->toBeGreaterThan(30)
        ->and(array_intersect_key($stored, $payloads))->toEqual($payloads)
        ->and(array_column(Plugin::getInstance()->getTranslations()->all($form->id), 'text'))->each->toBe(Inert::PAYLOAD);
});

it('exports every text as it was written', function() {
    $form = inertForm();
    $file = json_decode(Plugin::getInstance()->getFormFiles()->export($form), true);

    expect($file['form'])->toBe($form->document)
        ->and($file['form']['name'])->toBe(Inert::PAYLOAD)
        ->and(array_column($file['translations'], 'text'))->each->toBe(Inert::PAYLOAD);
});

it('fills placeholders without reading the payload again', function() {
    $form = inertForm();
    $text = Plugin::getInstance()->getPlaceholders()->resolve('{form.name}', ['document' => $form->document]);

    expect($text)->toBe(Inert::PAYLOAD)
        ->and(Plugin::getInstance()->getPlaceholders()->resolve($form->document['settings']['successMessage'], ['document' => $form->document]))
        ->toBe(str_replace('{form.name}', Inert::PAYLOAD, Inert::PAYLOAD));
});

it('shows the payload as text in the control panel', function(string $screen) {
    $this->withoutTransaction();
    Forms::removeAll();
    try {
        $form = inertForm();
        $copy = Plugin::getInstance()->getForms()->duplicate($form);
        Plugin::getInstance()->getForms()->delete($copy);
        $path = strtr($screen, ['{id}' => (string)$form->id]);

        asUser(['quick-forms:viewforms', 'quick-forms:editforms', 'quick-forms:deleteforms', 'quick-forms:createforms'], function(string $name) use ($path) {
            $response = Web::cp($name, $path);
            $html = (string)$response->getBody();

            expect($response->getStatusCode())->toBe(200)
                ->and(Inert::readable($html))->toContain(htmlspecialchars('<script>alert(1)</script>', ENT_QUOTES))
                ->and(Inert::ranIn($html))->toBe([]);
        });
    } finally {
        Forms::removeAll();
    }
})->with([
    'forms' => 'quick-forms/forms',
    'trash' => 'quick-forms/forms/trash',
    'versions' => 'quick-forms/forms/{id}/versions',
    'builder' => 'quick-forms/forms/{id}',
    'settings' => 'quick-forms/forms/{id}/settings',
    'settings after sending' => 'quick-forms/forms/{id}/settings/after',
]);

it('downloads the export as a file, not a page', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    try {
        $form = inertForm();
        asUser(['quick-forms:viewforms', 'quick-forms:editforms'], function(string $name) use ($form) {
            $response = Web::cp($name, "actions/quick-forms/forms/export?formId={$form->id}");

            expect($response->getStatusCode())->toBe(200)
                ->and($response->getHeaderLine('Content-Type'))->toStartWith('application/json')
                ->and($response->getHeaderLine('Content-Disposition'))->toStartWith('attachment')
                ->and(json_decode((string)$response->getBody(), true)['form']['name'])->toBe(Inert::PAYLOAD);
        });
    } finally {
        Forms::removeAll();
    }
});

it('keeps answers that look like placeholders as they are', function() {
    $document = Plugin::getInstance()->getDocuments()->normalize(Forms::contact());
    $uid = array_key_first(Plugin::getInstance()->getDocuments()->fieldsOf($document));
    $context = ['document' => $document, 'values' => [$uid => Inert::PAYLOAD]];

    expect(Plugin::getInstance()->getPlaceholders()->resolve('{field:firstName}', $context))->toBe(Inert::PAYLOAD)
        ->and(Plugin::getInstance()->getPlaceholders()->resolve('{field:firstName}', $context, Placeholders::URL))->toBe(rawurlencode(Inert::PAYLOAD));
});

it('shows the payload as text in a rendered form, with its errors and its message', function(string $site) {
    $this->withoutTransaction();
    Forms::removeAll();
    try {
        $form = inertForm();
        $page = "https://test.example.test/{$site}qf/form?form=inert";
        $headers = ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://test.example.test'];
        $answers = static fn(array $more): array => [
            ...(Compat::isCraft6() ? [] : ['action' => 'quick-forms/submit']),
            'qf' => ['form' => $form->uid],
            ...array_fill_keys(['text', 'textarea', 'hidden', 'dropdown', 'radios'], Inert::PAYLOAD),
            'checkboxes' => [Inert::PAYLOAD],
            ...$more,
        ];
        $responses = [
            'form' => Web::get($page, [], 'visitors'),
            'errors' => Web::get($page, $headers, 'visitors', 'POST', ['form_params' => $answers(['email' => Inert::PAYLOAD])]),
            'message' => Web::get($page, $headers, 'visitors', 'POST', ['form_params' => $answers(['email' => ''])]),
            'spam' => Web::get($page, $headers, 'visitors', 'POST', ['form_params' => $answers(['email' => '', 'qf' => ['form' => $form->uid, 'url' => 'x']])]),
        ];

        foreach ($responses as $case => $response) {
            $html = (string)$response->getBody();
            expect($response->getStatusCode())->toBe(200, $case)
                ->and(str_contains($html, htmlspecialchars('<script>alert(1)</script>', ENT_QUOTES)))->toBeTrue($case)
                ->and(Inert::ranIn($html))->toBe([], $case);
        }
        expect((string)$responses['errors']->getBody())->toContain('data-qf-summary-list')
            ->and((string)$responses['message']->getBody())->toContain('data-qf-success')
            ->and((string)$responses['spam']->getBody())->not->toContain('data-qf-success')
            ->and(Plugin::getInstance()->getSpam()->find($form->id))->toHaveCount(1);
    } finally {
        Db::delete(CraftTable::ELEMENTS, ['type' => Submission::class]);
        Forms::removeAll();
    }
})->with([
    'the primary site' => '',
    'a translated site' => 'de/',
]);

it('stores answers as they were sent, and answers with them as text', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    try {
        $form = inertForm();
        $response = Web::get('https://test.example.test/qf/form?form=inert', ['Sec-Fetch-Site' => 'same-origin', 'Accept' => 'application/json'], 'visitors', 'POST', ['form_params' => [
            ...(Compat::isCraft6() ? [] : ['action' => 'quick-forms/submit']),
            'qf' => ['form' => $form->uid],
            'text' => Inert::PAYLOAD,
            'textarea' => Inert::PAYLOAD . "\n" . Inert::PAYLOAD,
            'hidden' => Inert::PAYLOAD,
            'checkboxes' => [Inert::PAYLOAD],
        ]]);
        $submission = Submission::find()->formId($form->id)->one();
        $uid = array_column(Plugin::getInstance()->getDocuments()->fieldsOf($form->document), 'uid', 'handle');

        expect($response->getStatusCode())->toBe(200)
            ->and(json_decode((string)$response->getBody(), true)['message'])->toBe(str_replace('{form.name}', Inert::PAYLOAD, Inert::PAYLOAD))
            ->and($submission->title)->toBe(Inert::PAYLOAD)
            ->and($submission->getAnswers()[$uid['text']])->toBe(Inert::PAYLOAD)
            ->and($submission->getAnswers()[$uid['textarea']])->toBe(Inert::PAYLOAD . "\n" . Inert::PAYLOAD)
            ->and($submission->getAnswers()[$uid['hidden']])->toBe(Inert::PAYLOAD)
            ->and($submission->getAnswers()[$uid['checkboxes']])->toBe([Inert::PAYLOAD]);
    } finally {
        Db::delete(CraftTable::ELEMENTS, ['type' => Submission::class]);
        Forms::removeAll();
    }
});
