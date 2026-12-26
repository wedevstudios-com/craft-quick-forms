<?php

use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Placeholders;
use wedevstudios\quickforms\tests\Support\Forms;

/**
 * The contact form's answers, by field UID.
 *
 * @param array<string, mixed> $document
 * @param array<string, mixed> $answers By handle
 * @return array<string, mixed>
 */
function answers(array $document, array $answers): array
{
    $values = [];
    foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $uid => $field) {
        if (array_key_exists($field['handle'], $answers)) {
            $values[$uid] = $answers[$field['handle']];
        }
    }

    return $values;
}

it('fills in answers, the form, the site and the submission', function() {
    $document = Plugin::getInstance()->getDocuments()->normalize(Forms::contact());
    $site = Craft::$app->getSites()->getPrimarySite();
    $context = [
        'document' => $document,
        'values' => answers($document, ['firstName' => 'Ada', 'topic' => 'support', 'interests' => ['sales', 'support'], 'agree' => true]),
        'site' => $site,
        'submission' => ['id' => 42, 'uid' => 'abc'],
    ];
    $template = '{field:firstName} asked {form.name} ({form.handle}) on {site.name} about {field:topic}, {field:interests}. #{submission.id} {submission.uid} {field:agree} {field:message}.';

    expect(Plugin::getInstance()->getPlaceholders()->resolve($template, $context))
        ->toBe("Ada asked Contact us (contact) on {$site->getName()} about Support, Sales, Support. #42 abc Yes .");
});

it('reads what it fills in only once, and runs nothing', function() {
    $document = Plugin::getInstance()->getDocuments()->normalize(Forms::contact());
    $context = ['document' => $document, 'values' => answers($document, ['firstName' => '{form.name} {{ 7*7 }} {% exit %}'])];

    expect(Plugin::getInstance()->getPlaceholders()->resolve('Hi {field:firstName} {{ 1+1 }}', $context))
        ->toBe('Hi {form.name} {{ 7*7 }} {% exit %} {{ 1+1 }}');
});

it('encodes answers in addresses and keeps headers to one line', function() {
    $document = Plugin::getInstance()->getDocuments()->normalize(Forms::contact());
    $context = ['document' => $document, 'values' => answers($document, ['firstName' => "a&b=c/d?\r\nBcc: x@example.test"])];
    $placeholders = Plugin::getInstance()->getPlaceholders();

    expect($placeholders->resolve('/thanks?name={field:firstName}', $context, Placeholders::URL))->toBe('/thanks?name=a%26b%3Dc%2Fd%3F%0D%0ABcc%3A%20x%40example.test')
        ->and($placeholders->resolve("Message from {field:firstName}\n", $context, Placeholders::HEADER))->toBe('Message from a&b=c/d? Bcc: x@example.test');
});

it('names the placeholders that don’t exist', function() {
    $document = Plugin::getInstance()->getDocuments()->normalize(Forms::contact());

    expect(Plugin::getInstance()->getPlaceholders()->unknown('{field:email} {field:EMAIL} {form.name} {field:nobody} {entry.title} {nope}', $document))
        ->toBe(['field:nobody', 'entry.title', 'nope']);
});
