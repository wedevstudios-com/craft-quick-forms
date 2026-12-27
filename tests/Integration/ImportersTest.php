<?php

use craft\db\Query;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\events\RegisterImportersEvent;
use wedevstudios\quickforms\importers\ImportedForm;
use wedevstudios\quickforms\importers\Importer;
use wedevstudios\quickforms\importers\Source;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Importers;
use wedevstudios\quickforms\tests\Support\FixtureSource;
use wedevstudios\quickforms\tests\Support\Forms;
use yii\base\Event;

/**
 * Imports one of the captured fixtures.
 *
 * @param list<string>|null $keys
 * @return array<string, array<string, mixed>> The reports by the source form's handle
 */
function importFixture(string $importer, string $fixture, bool $dryRun = false, ?array $keys = null, ?FixtureSource $source = null): array
{
    $importers = Plugin::getInstance()->getImporters();
    $reports = $importers->run($importers->get($importer), $source ?? FixtureSource::load($fixture), $keys, $dryRun);
    $byHandle = [];
    foreach ($reports as $report) {
        $byHandle[$report['sourceHandle']] = $report;
    }

    return $byHandle;
}

/** @return array{forms: int, submissions: int, uploads: int, imports: int} */
function importCounts(): array
{
    return [
        'forms' => (int)(new Query())->from(Table::FORMS)->count(),
        'submissions' => (int)(new Query())->from(Table::SUBMISSIONS)->count(),
        'uploads' => (int)(new Query())->from(Table::UPLOADS)->count(),
        'imports' => (int)(new Query())->from(Table::IMPORTS)->count(),
    ];
}

/** @return array<string, mixed> */
function importedField(Form $form, string $handle): array
{
    return Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, $handle) ?? throw new RuntimeException("No field $handle.");
}

/**
 * The answers of a form's submissions, oldest first, by field handle.
 *
 * @return list<array<string, mixed>>
 */
function importedAnswers(Form $form): array
{
    $handles = [];
    foreach (Plugin::getInstance()->getDocuments()->fieldsOf($form->document) as $field) {
        $handles[$field['uid']] = $field['handle'];
    }
    $answers = [];
    foreach (Submission::find()->formId($form->id)->orderBy(['dateCreated' => SORT_ASC, 'elements.id' => SORT_ASC])->all() as $submission) {
        $row = ['_date' => $submission->dateCreated->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), '_status' => $submission->statusUid];
        foreach ($submission->getAnswers() as $uid => $value) {
            $row[$handles[$uid] ?? $uid] = $value;
        }
        $answers[] = $row;
    }

    return $answers;
}

beforeEach(function() {
    useUploadsVolume();
});

it('finds each plugin’s forms in its tables, and only there', function() {
    $importers = Plugin::getInstance()->getImporters();
    $found = [];
    foreach (['formie', 'freeform', 'wheelform', 'contactform'] as $fixture) {
        $source = FixtureSource::load($fixture);
        foreach ($importers->all() as $handle => $importer) {
            if ($importer->isPresent($source)) {
                $found[$fixture][$handle] = array_map(static fn(array $form): string => $form['handle'] . ':' . $form['submissions'], $importer->forms($source));
            }
        }
    }

    expect($found)->toBe([
        'formie' => ['formie' => ['contactUs:14', 'eventRegistration:14']],
        'freeform' => ['freeform' => ['feedback:28', 'requestQuote:28']],
        'wheelform' => ['wheelform' => ['newsletterSignup:10', 'callbackRequest:10']],
        'contactform' => ['contact-form' => ['quote:6', 'contact:6']],
    ]);
});

it('says when a form showed or sent things only under conditions, which aren’t imported', function() {
    $note = 'It showed fields, pages or buttons, or sent notifications, only under conditions. Conditions aren’t imported: add them as rules in the builder.';
    $plain = importFixture('formie', 'formie', true);
    $conditional = importFixture('formie', 'formie', true, source: FixtureSource::load('formie')->with(function(array $tables): array {
        $tables['formie_notifications'][0]['enableConditions'] = 1;

        return $tables;
    }));
    $formId = (int)FixtureSource::load('formie')->rows('formie_notifications')[0]['formId'];
    $handle = array_column(FixtureSource::load('formie')->rows('formie_forms'), 'handle', 'id')[$formId];

    expect(array_filter($plain, static fn(array $report): bool => in_array($note, $report['notes'], true)))->toBe([])
        ->and($conditional[$handle]['notes'])->toContain($note);
});

it('says what an import would do in a dry run, and keeps nothing', function() {
    $before = importCounts();
    $reports = [
        ...importFixture('formie', 'formie', true),
        ...importFixture('freeform', 'freeform', true),
        ...importFixture('wheelform', 'wheelform', true),
        ...importFixture('contact-form', 'contactform', true),
    ];

    $counts = array_map(static fn(array $report): array => [$report['action'], $report['notifications'], $report['submissions']['imported'], $report['submissions']['spam'], $report['submissions']['incomplete'], $report['files']['copied']], $reports);
    expect($counts)->toBe([
        'contactUs' => ['created', 2, 12, 2, 0, 3],
        'eventRegistration' => ['created', 0, 11, 2, 1, 0],
        'feedback' => ['created', 0, 24, 4, 0, 0],
        'requestQuote' => ['created', 1, 24, 4, 0, 0],
        'newsletterSignup' => ['created', 1, 10, 0, 0, 0],
        'callbackRequest' => ['created', 1, 10, 0, 0, 1],
        'quote' => ['created', 0, 5, 1, 0, 0],
        'contact' => ['created', 0, 5, 1, 0, 0],
    ])
        ->and(importCounts())->toBe($before);
});

it('imports Formie forms, notifications, submissions and files as they were', function() {
    $before = importCounts();
    $reports = importFixture('formie', 'formie');

    expect($reports['contactUs']['submissions'])->toBe(['imported' => 12, 'already' => 0, 'failed' => 0, 'spam' => 2, 'incomplete' => 0, 'trashed' => 0])
        ->and($reports['contactUs']['files'])->toBe(['copied' => 3, 'left' => 0])
        ->and($reports['eventRegistration']['submissions']['imported'])->toBe(11)
        ->and(importCounts())->toBe(['forms' => $before['forms'] + 2, 'submissions' => $before['submissions'] + 23, 'uploads' => $before['uploads'] + 3, 'imports' => $before['imports'] + 25]);

    $forms = Plugin::getInstance()->getForms();
    $contact = $forms->getByHandle('contactUs');
    $types = array_values(array_map(static fn(array $field): string => "{$field['handle']}:{$field['type']}", Plugin::getInstance()->getDocuments()->fieldsOf($contact->document)));
    expect($contact->name)->toBe('Contact us')
        ->and($types)->toBe(['yourName:text', 'email:email', 'phone:phone', 'topic:dropdown', 'message:textarea', 'attachment:file', 'privacy:consent'])
        ->and(array_column(importedField($contact, 'topic')['settings']['options'], 'value'))->toBe(['sales', 'support', 'press'])
        ->and(importedField($contact, 'attachment')['settings'])->toMatchArray(['maxSize' => 5, 'maxFiles' => 2])
        ->and(importedField($contact, 'privacy')['settings']['text'])->toBe('I agree to the privacy policy.')
        ->and($contact->document['settings']['successMessage'])->toBe('Thanks, we will reply within two days.')
        ->and($contact->document['settings']['retentionDays'])->toBe(3650);

    // Formie's references became placeholders; its sender of the site's name is the site's.
    [$team, $thanks] = $contact->document['notifications'];
    expect($team)->toMatchArray([
        'name' => 'Email to the team',
        'enabled' => true,
        'to' => 'office@example.test, sales@example.test',
        'replyTo' => '{field:email}',
        'fromName' => '',
        'subject' => 'New message from {field:yourName}',
        'attachFiles' => true,
    ])
        ->and($team['body'])->toContain('{form.name}')->toContain('{allAnswers}')->toContain('{field:topic}')
        ->and($thanks)->toMatchArray(['enabled' => false, 'to' => '{field:email}', 'subject' => 'Thanks, {field:yourName}']);

    // Answers, by the new handles, with the dates they were sent on.
    $source = FixtureSource::load('formie');
    $kept = array_values(array_filter($source->rows('formie_submissions', ['formId' => 2]), static fn(array $row): bool => !$row['isSpam'] && !$row['isIncomplete']));
    $dates = array_map(static fn(array $row): string => $row['dateCreated'], $kept);
    sort($dates);
    $answers = importedAnswers($contact);
    expect(array_column($answers, '_date'))->toBe($dates);
    $kenji = array_values(array_filter($answers, static fn(array $row): bool => $row['email'] === 'kenji@example.test'))[0];
    expect($kenji)->toMatchArray(['yourName' => 'Kenji Watanabe', 'phone' => '+81 3-1234-5678', 'topic' => 'press', 'privacy' => true])
        ->and($kenji['message'])->toContain('مرحبا');
    $withFiles = array_values(array_filter($answers, static fn(array $row): bool => ($row['attachment'] ?? []) !== []));
    expect($withFiles)->toHaveCount(3)
        ->and($withFiles[0]['attachment'][0])->toMatchArray(['name' => 'brief.pdf', 'mimeType' => 'application/pdf']);

    // Two pages, a two-part name of Formie's own, and a date picked in parts.
    $event = $forms->getByHandle('eventRegistration');
    expect(array_column($event->document['pages'], 'label'))->toBe(['You', 'Your place']);
    $zoe = array_values(array_filter(importedAnswers($event), static fn(array $row): bool => $row['email'] === 'zoe.oneil@example.test'))[0];
    expect($zoe)->toMatchArray(['firstName' => 'Zoë', 'lastName' => 'O’Neil', 'guests' => 2, 'dietary' => ['vegetarian'], 'arrival' => '2027-01-14', 'session' => 'morning']);
});

it('imports Freeform forms with their notification templates, statuses and answers', function() {
    $statuses = Plugin::getInstance()->getStatuses();
    expect(array_column($statuses->all(), 'handle'))->not->toContain('open');
    $reports = importFixture('freeform', 'freeform');
    $forms = Plugin::getInstance()->getForms();
    $quote = $forms->getByHandle('requestQuote');
    $feedback = $forms->getByHandle('feedback');

    expect($reports['requestQuote']['submissions']['imported'])->toBe(24)
        ->and($reports['feedback']['submissions']['imported'])->toBe(24)
        ->and(importedField($feedback, 'rating'))->toMatchArray(['type' => 'scale'])
        ->and(importedField($feedback, 'rating')['settings'])->toMatchArray(['to' => 5, 'style' => 'stars'])
        ->and(importedField($quote, 'brief')['settings']['extensions'])->toBe('pdf');

    // The template's Twig: what a placeholder means became one, the rest is plain text and in the notes.
    $notification = $quote->document['notifications'][0];
    expect($notification)->toMatchArray([
        'to' => 'quotes@example.test',
        'replyTo' => '{field:email}',
        'fromEmail' => 'noreply@example.test',
        'fromName' => '',
        'subject' => 'Quote request from {field:firstName} {field:lastName}',
    ])
        ->and($notification['body'])->toContain('{field:firstName} asked for a quote for {field:service}.')->toContain('{allAnswers}')->toContain('{% if budget > 1000 %}')
        ->and(implode("\n", $reports['requestQuote']['notes']))->toContain('{% if budget > 1000 %}');

    // Freeform's statuses are added, and each submission keeps its own.
    $source = FixtureSource::load('freeform');
    $handles = [];
    foreach ($source->rows('freeform_statuses') as $status) {
        $handles[$status['id']] = $status['handle'];
    }
    $expected = [];
    foreach ($source->rows('freeform_submissions', ['formId' => 3]) as $row) {
        if (!$row['isSpam']) {
            $expected[$row['dateCreated']] = $handles[$row['statusId']];
        }
    }
    ksort($expected);
    $got = [];
    foreach (importedAnswers($quote) as $row) {
        $got[$row['_date']] = $statuses->get($row['_status'])['handle'];
    }
    expect($got)->toBe($expected)
        ->and(implode("\n", array_merge(...array_column($reports, 'notes'))))->toContain('Added the statuses');

    // Lists stored as JSON come back as lists.
    $liked = array_filter(array_column(importedAnswers($feedback), 'liked'));
    expect($liked)->not->toBeEmpty()
        ->and(array_is_list(reset($liked)))->toBeTrue();
});

it('imports Wheel Form forms and Contact Form messages', function() {
    importFixture('wheelform', 'wheelform');
    importFixture('contact-form', 'contactform');
    $forms = Plugin::getInstance()->getForms();

    // `name` is Craft's own word, so the field is `yourName`.
    $newsletter = $forms->getByHandle('newsletterSignup');
    expect(array_values(array_column(Plugin::getInstance()->getDocuments()->fieldsOf($newsletter->document), 'handle')))->toBe(['email', 'yourName', 'interests', 'consent'])
        ->and($newsletter->document['notifications'][0])->toMatchArray(['to' => 'office@example.test', 'body' => '{allAnswers}']);
    $ann = array_values(array_filter(importedAnswers($newsletter), static fn(array $row): bool => $row['email'] === 'ann.becker@example.test'))[0];
    expect($ann)->toMatchArray(['yourName' => 'Ann Becker', 'interests' => ['News', 'Offers', 'Events'], 'consent' => true]);

    $callback = $forms->getByHandle('callbackRequest');
    $files = array_values(array_filter(array_column(importedAnswers($callback), 'cv')));
    expect($files)->toHaveCount(1)
        ->and($files[0][0]['name'])->toBe('brief.pdf');

    // Each part of a Contact Form message is a field of its own.
    $quote = $forms->getByHandle('quote');
    expect(array_values(array_column(Plugin::getInstance()->getDocuments()->fieldsOf($quote->document), 'handle')))->toBe(['fromName', 'fromEmail', 'subject', 'Company', 'Budget', 'body']);
    $lars = array_values(array_filter(importedAnswers($quote), static fn(array $row): bool => $row['fromEmail'] === 'lars@example.test'))[0];
    expect($lars)->toMatchArray(['fromName' => 'Lars Øvergaard', 'Company' => 'Øvergaard Ltd', 'Budget' => '7000', 'subject' => 'Question about pricing'])
        ->and($forms->getByHandle('contact')->document['notifications'])->toBe([]);
});

it('changes nothing when it runs again, and brings what’s new', function() {
    importFixture('formie', 'formie');
    importFixture('freeform', 'freeform');
    $after = importCounts();
    $versions = array_map(static fn(Form $form): int => $form->version, Plugin::getInstance()->getForms()->all());

    $again = [...importFixture('formie', 'formie'), ...importFixture('freeform', 'freeform')];
    expect(importCounts())->toBe($after)
        ->and(array_map(static fn(Form $form): int => $form->version, Plugin::getInstance()->getForms()->all()))->toBe($versions)
        ->and(array_unique(array_column($again, 'action')))->toBe(['exists'])
        ->and(array_sum(array_map(static fn(array $report): int => $report['submissions']['imported'], $again)))->toBe(0)
        ->and($again['contactUs']['submissions']['already'])->toBe(12);

    // A submission that came in since is brought on its own.
    $source = FixtureSource::load('formie')->with(static function(array $tables): array {
        $row = $tables['formie_submissions'][0];
        $row['id'] = 9999;
        $row['uid'] = 'a1b2c3d4-0000-4000-8000-000000000001';
        $row['isSpam'] = false;
        $row['isIncomplete'] = false;
        $row['formId'] = 2;
        $tables['formie_submissions'][] = $row;
        $tables['elements'][] = ['id' => 9999, 'enabled' => true, 'dateDeleted' => null];

        return $tables;
    });
    $reports = importFixture('formie', 'formie', false, ['contactUs'], $source);
    expect($reports['contactUs']['submissions']['imported'])->toBe(1)
        ->and($reports['contactUs']['submissions']['already'])->toBe(12);
});

it('makes a form deleted since again, and gives a taken handle a number', function() {
    Plugin::getInstance()->getForms()->save(Forms::contact('contactUs'), 'console');
    $reports = importFixture('formie', 'formie', false, ['contactUs']);
    expect($reports['contactUs']['handle'])->toBe('contactUs2')
        ->and(implode("\n", $reports['contactUs']['notes']))->toContain('contactUs2');

    $forms = Plugin::getInstance()->getForms();
    $imported = $forms->getByHandle('contactUs2');
    foreach (Submission::find()->formId($imported->id)->all() as $submission) {
        Craft::$app->getElements()->deleteElement($submission, true);
    }
    $forms->delete($imported);
    $reports = importFixture('formie', 'formie', false, ['contactUs']);
    expect($reports['contactUs']['action'])->toBe('created')
        ->and($reports['contactUs']['submissions']['imported'])->toBe(12);
});

it('leaves files out, and says so, when no volume for uploads is chosen', function() {
    importFixture('formie', 'formie', false, ['eventRegistration']);
    Plugin::getInstance()->getSettings()->uploadVolume = '';
    $reports = importFixture('wheelform', 'wheelform', false, ['newsletterSignup']);
    expect($reports['newsletterSignup']['action'])->toBe('created');

    // A form with a file field can't be made without one.
    $reports = importFixture('wheelform', 'wheelform', true, ['callbackRequest']);
    expect($reports['callbackRequest']['action'])->toBe('failed')
        ->and(implode(' ', $reports['callbackRequest']['notes']))->toContain('volume for uploads');
});

it('takes importers other plugins add', function() {
    $importer = new class() extends Importer {
        public function handle(): string
        {
            return 'other';
        }

        public function name(): string
        {
            return 'Other forms';
        }

        public function isPresent(Source $source): bool
        {
            return $source->hasTable('other_forms');
        }

        public function forms(Source $source): array
        {
            return array_map(static fn(array $row): array => ['key' => (string)$row['id'], 'name' => $row['name'], 'handle' => $row['handle'], 'submissions' => 1], $source->rows('other_forms'));
        }

        public function read(Source $source, string $key): ImportedForm
        {
            $this->startForm();
            $row = $source->rows('other_forms', ['id' => (int)$key])[0];
            $field = $this->field('text', 'who', 'Who');
            $document = self::document($row['name'], $row['handle'], [self::page('', [[$field]])], [], []);

            return new ImportedForm($key, $document, true, [], static fn(): iterable => [[
                'key' => "$key-1", 'date' => '2024-02-03 04:05:06', 'siteId' => null, 'status' => null, 'ip' => null, 'userId' => null,
                'values' => ['who' => 'Grace'], 'files' => [],
            ]]);
        }
    };
    Event::on(Importers::class, Importers::EVENT_REGISTER_IMPORTERS, static function(RegisterImportersEvent $event) use ($importer): void {
        $event->importers[] = $importer;
    });
    $importers = new Importers();
    $reports = $importers->run($importers->get('other'), new FixtureSource(['other_forms' => [['id' => 1, 'name' => 'Guests', 'handle' => 'guests']]]));
    Event::off(Importers::class, Importers::EVENT_REGISTER_IMPORTERS);

    $form = Plugin::getInstance()->getForms()->getByHandle('guests');
    expect($reports[0]['submissions']['imported'])->toBe(1)
        ->and(importedAnswers($form)[0])->toMatchArray(['_date' => '2024-02-03 04:05:06', 'who' => 'Grace']);
});
