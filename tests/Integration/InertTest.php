<?php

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
