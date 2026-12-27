<?php

use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Renderer;
use wedevstudios\quickforms\services\TranslationFiles;
use wedevstudios\quickforms\tests\Support\Dom;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Inert;
use wedevstudios\quickforms\tests\Support\SeedProject;
use wedevstudios\quickforms\tests\Support\Visitor;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * A form in other languages: every text listed for translators, the form and its emails on a second-language site,
 * XLIFF and CSV files out and back in, and the translation screen.
 */

/** The contact form with a notification and a success message. */
function translatedForm(string $handle = 'contact'): Form
{
    return Plugin::getInstance()->getForms()->save(Forms::contact($handle, [
        'settings' => ['submitLabel' => 'Send message', 'successMessage' => 'Thanks, {field:firstName}.'],
        'notifications' => [[
            'uid' => StringHelper::UUID(),
            'name' => 'To the team',
            'to' => 'team@example.com',
            'subject' => 'New message from {field:firstName}',
            'body' => "Someone wrote:\n\n{allAnswers}",
        ]],
    ]), 'console');
}

/** @return array<string, string> The form's keys by a short name, for the tests */
function translationKeys(Form $form): array
{
    $documents = Plugin::getInstance()->getDocuments();
    $field = static fn(string $handle): string => $documents->fieldByHandle($form->document, $handle)['uid'];
    $notification = $form->document['notifications'][0]['uid'];

    return [
        'submit' => "{$form->uid}.settings.submitLabel",
        'success' => "{$form->uid}.settings.successMessage",
        'firstName' => $field('firstName') . '.label',
        'topic' => $field('topic') . '.label',
        'sales' => $field('topic') . '.options.sales',
        'subject' => "$notification.subject",
        'body' => "$notification.body",
    ];
}

/** German texts for the contact form. */
function germanTexts(Form $form): array
{
    $keys = translationKeys($form);

    return [
        $keys['submit'] => 'Nachricht senden',
        $keys['success'] => 'Danke, {field:firstName}.',
        $keys['firstName'] => 'Vorname',
        $keys['topic'] => 'Thema',
        $keys['sales'] => 'Vertrieb',
        $keys['subject'] => 'Neue Nachricht von {field:firstName}',
        $keys['body'] => "Jemand schrieb:\n\n{allAnswers}",
    ];
}

function germanSite(): craft\models\Site
{
    return Craft::$app->getSites()->getSiteByHandle(SeedProject::SITE_DE) ?? throw new RuntimeException('The test project has no German site.');
}

beforeEach(function() {
    Plugin::getInstance()->set('renderer', Renderer::class);
});

it('lists every text of a form with what it is, for translators', function() {
    $form = translatedForm();
    $groups = array_column(Plugin::getInstance()->getTranslationFiles()->described($form->document), 'texts', 'title');
    $labels = static fn(string $title): array => array_column($groups[$title] ?? [], 'label', 'source');

    expect(array_keys($groups))->toContain('The form', 'Dropdown “Topic”', 'Checkboxes “Interests”', 'Notification “To the team”')
        ->and($labels('The form'))->toMatchArray(['Send message' => 'Send button', 'Thanks, {field:firstName}.' => 'Message after sending'])
        ->and($labels('Dropdown “Topic”'))->toBe(['Topic' => 'Label', 'Sales' => 'Choice “sales”', 'Support' => 'Choice “support”'])
        ->and($labels('Notification “To the team”'))->toBe(['New message from {field:firstName}' => 'Subject', "Someone wrote:\n\n{allAnswers}" => 'Message'])
        ->and(array_column($groups['Notification “To the team”'], 'long', 'label'))->toBe(['Subject' => false, 'Message' => true]);
});

it('shows a form, its message and its emails in the language of a second-language site', function() {
    $form = translatedForm();
    $de = germanSite();
    Plugin::getInstance()->getTranslations()->set($form->id, null, 'de', germanTexts($form));
    $sites = Craft::$app->getSites();
    $primary = $sites->getCurrentSite();
    $sites->setCurrentSite($de);
    try {
        // A request to the site would set the language from it.
        $dom = new Dom((string)Compat::withLanguage($de->language, static fn() => Plugin::getInstance()->getRenderer()->render('contact', ['includeJs' => false, 'includeCss' => false])));
        expect(Dom::text($dom->one("//label[@for='qf-contact-firstName']")))->toBe('Vorname *')
            ->and(Dom::text($dom->one("//select[@name='topic']/option[@value='sales']")))->toBe('Vertrieb')
            ->and(Dom::text($dom->one('//button[@type="submit"]')))->toBe('Nachricht senden')
            // The plugin's own words come from its German messages.
            ->and(Dom::text($dom->one('//p[@data-qf-required-note]')))->toBe('Mit * markierte Felder sind Pflichtfelder.');

        $result = Plugin::getInstance()->getSubmit()->submit($form, [
            'firstName' => 'Ada', 'email' => 'ada@example.com', 'topic' => 'sales', 'message' => 'Hallo.', 'agree' => '1', 'qf' => Visitor::qf($form),
        ], $de);
    } finally {
        $sites->setCurrentSite($primary);
    }
    expect($result->success)->toBeTrue()
        ->and($result->message)->toBe('Danke, Ada.')
        ->and($result->submission->language)->toBe('de-DE');

    $email = Plugin::getInstance()->getEmails()->find(['submissionId' => $result->submission->id])[0];
    $html = Plugin::getInstance()->getEmails()->readBody($email['htmlBody']);
    expect($email['subject'])->toBe('Neue Nachricht von Ada')
        ->and($email['language'])->toBe('de-DE')
        ->and($html)->toContain('Jemand schrieb:')
        ->and($html)->toContain('Vorname')
        ->and($html)->toContain('Vertrieb')
        ->and($html)->toContain('lang="de-DE"');
});

it('sends a released spam post’s emails in the language of the site it came from', function() {
    $form = Plugin::getInstance()->getForms()->save(['settings' => ['submitLabel' => 'Send message', 'spamResponse' => 'success']] + translatedForm()->document, 'console');
    Plugin::getInstance()->getTranslations()->set($form->id, null, 'de', germanTexts($form));
    $caught = Plugin::getInstance()->getSubmit()->submit($form, [
        'firstName' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hallo.', 'agree' => '1', 'qf' => ['url' => 'https://spam.example'] + Visitor::qf($form),
    ], germanSite());
    expect($caught->isSpam())->toBeTrue();
    $id = (int)(new craft\db\Query())->select(['id'])->from(Table::SPAM)->where(['formId' => $form->id])->scalar();

    $submission = Plugin::getInstance()->getSpam()->promote($id);
    $email = Plugin::getInstance()->getEmails()->find(['submissionId' => $submission->id])[0];
    expect($email['subject'])->toBe('Neue Nachricht von Ada');
});

it('exports XLIFF and CSV with the form’s texts and a site’s translations, and reads them back', function() {
    $form = translatedForm();
    $keys = translationKeys($form);
    $files = Plugin::getInstance()->getTranslationFiles();
    $german = germanTexts($form);

    $xliff = $files->export($form->document, TranslationFiles::XLIFF, 'de', 'de', [$keys['submit'] => 'Nachricht senden']);
    $xml = simplexml_load_string($xliff['body']);
    $xml->registerXPathNamespace('x', 'urn:oasis:names:tc:xliff:document:1.2');
    $unit = static fn(string $key) => $xml->xpath("//x:trans-unit[@id='$key']")[0];
    expect($xliff['name'])->toBe('translations-contact-de.xlf')
        ->and((string)$xml->xpath('//x:file')[0]['target-language'])->toBe('de')
        ->and((string)$unit($keys['submit'])->source)->toBe('Send message')
        ->and((string)$unit($keys['submit'])->target)->toBe('Nachricht senden')
        ->and((string)$unit($keys['sales'])->target['state'])->toBe('needs-translation')
        ->and((string)$unit($keys['sales'])->note)->toBe('Dropdown “Topic”: Choice “sales”');

    // A translator fills in the targets; the file comes back.
    $filled = $xliff['body'];
    foreach ($german as $key => $text) {
        $filled = (string)preg_replace('~(<trans-unit id="' . preg_quote($key, '~') . '".*?<target)[^>]*(?:/>|>.*?</target>)~s', '$1>' . htmlspecialchars($text, ENT_XML1) . '</target>', $filled);
    }
    $filled = str_replace('</body>', '<trans-unit id="gone.label"><source>Old</source><target>Alt</target></trans-unit></body>', $filled);
    $read = $files->read($form->document, $filled);
    expect($read['texts'])->toBe(array_intersect_key($german, $read['texts']))
        ->and(count($read['texts']))->toBe(count($german))
        ->and($read['skipped'])->toBe(1);

    // CSV: what a spreadsheet would take for a formula is kept as text both ways.
    $csv = $files->export($form->document, TranslationFiles::CSV, 'de', 'de', [$keys['submit'] => '=Senden']);
    expect($csv['body'])->toStartWith("\u{FEFF}key,context,source,translation\n")
        ->and($csv['body'])->toContain($keys['submit'] . ',"The form: Send button","Send message",\'=Senden');
    $read = $files->read($form->document, $csv['body'] . "{$keys['topic']},,,Thema\nunknown.key,,,x\n");
    expect($read['texts'])->toBe([$keys['submit'] => '=Senden', $keys['topic'] => 'Thema'])
        ->and($read['skipped'])->toBe(1);
});

it('refuses files that aren’t XLIFF or CSV, and XML that declares entities', function() {
    $form = translatedForm();
    $files = Plugin::getInstance()->getTranslationFiles();
    $refused = static function(string $contents) use ($files, $form): string {
        try {
            $files->read($form->document, $contents);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return '';
    };

    expect($refused('<?xml version="1.0"?><!DOCTYPE xliff [<!ENTITY x SYSTEM "file:///etc/passwd">]><xliff><file><body><trans-unit id="a"><target>&x;</target></trans-unit></body></file></xliff>'))
        ->toBe('This isn’t an XLIFF file.')
        ->and($refused('<html><body>Hello</body></html>'))->toBe('This isn’t an XLIFF file.')
        ->and($refused("name,text\na,b\n"))->toBe('The CSV file needs a “key” and a “translation” column.')
        ->and($refused("key,translation\n" . str_repeat('x', TranslationFiles::MAX_BYTES)))->toBe('Choose a file of 2 MB at most.')
        ->and($refused("key,translation\na,\xC3\x28\n"))->toBe('The file must be in UTF-8.');
});

it('shows the translation screen to people who may edit forms, and saves, exports and imports there', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    $form = translatedForm('translationsWeb');
    $keys = translationKeys($form);
    $de = germanSite();
    try {
        asUser([Permissions::VIEW_FORMS], function(string $name) use ($form) {
            expect(Web::cp($name, "quick-forms/forms/$form->id/translations")->getStatusCode())->toBe(403)
                ->and(Web::cp($name, 'actions/quick-forms/translations/save', form: ['formId' => $form->id, 'target' => 'language:de', 'texts' => []])->getStatusCode())->toBe(403);
        });
        asUser([Permissions::VIEW_FORMS, Permissions::EDIT_FORMS], function(string $name) use ($form, $keys, $de) {
            $screen = Web::cp($name, "quick-forms/forms/$form->id/translations?target=site:$de->id");
            $html = Inert::readable((string)$screen->getBody());
            expect($screen->getStatusCode())->toBe(200)
                ->and($html)->toContain('Translations of “Contact us”')
                ->and($html)->toContain('Notification “To the team”')
                ->and($html)->toContain('Download XLIFF');

            $saved = Web::cp($name, 'actions/quick-forms/translations/save', form: ['formId' => $form->id, 'target' => 'language:de', 'texts' => [$keys['submit'] => 'Nachricht senden', $keys['topic'] => '']], headers: ['Accept' => 'application/json']);
            expect($saved->getStatusCode())->toBe(200)
                ->and(Plugin::getInstance()->getTranslations()->stored($form->id, null, 'de'))->toBe([$keys['submit'] => 'Nachricht senden']);

            // The site's screen shows the language's text as a hint in its empty box.
            $html = Inert::readable((string)Web::cp($name, "quick-forms/forms/$form->id/translations?target=site:$de->id")->getBody());
            expect($html)->toContain('Empty shows the language’s: Nachricht senden');

            $refused = Web::cp($name, 'actions/quick-forms/translations/save', form: ['formId' => $form->id, 'target' => 'language:de', 'texts' => ['nope.label' => 'x']], headers: ['Accept' => 'application/json']);
            expect($refused->getStatusCode())->toBe(400);

            $download = Web::cp($name, "actions/quick-forms/translations/export?formId=$form->id&target=language:de&format=csv");
            expect($download->getStatusCode())->toBe(200)
                ->and($download->getHeaderLine('Content-Disposition'))->toContain('translations-translationsWeb-de.csv')
                ->and((string)$download->getBody())->toContain('Nachricht senden');

            $imported = Web::cp($name, 'actions/quick-forms/translations/import', headers: ['Accept' => 'application/json'], multipart: [
                ['name' => 'formId', 'contents' => (string)$form->id],
                ['name' => 'target', 'contents' => "site:$de->id"],
                ['name' => 'file', 'contents' => "key,translation\n{$keys['topic']},Thema\nold.key,Alt\n", 'filename' => 'de.csv'],
            ]);
            $data = json_decode((string)$imported->getBody(), true);
            expect($imported->getStatusCode())->toBe(200)
                ->and($data['imported'] ?? null)->toBe(1)
                ->and($data['skipped'] ?? null)->toBe(1)
                ->and(Plugin::getInstance()->getTranslations()->stored($form->id, $de->id, null))->toBe([$keys['topic'] => 'Thema']);
        });
    } finally {
        Forms::removeAll();
    }
});
