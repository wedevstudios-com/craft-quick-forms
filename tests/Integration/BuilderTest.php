<?php

use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Starters;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Inert;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * The builder's server side: saving a document, with its conflicts and errors; the preview; the history; the form
 * settings screens; starters; and limited users, whose changes to advanced settings the server refuses whatever the
 * builder shows them.
 */

const BUILDER_EDITOR = [Permissions::VIEW_FORMS, Permissions::CREATE_FORMS, Permissions::EDIT_FORMS];
const BUILDER_ADVANCED = [...BUILDER_EDITOR, Permissions::EDIT_ADVANCED];

/**
 * Posts to a builder action as a user, the way the builder does: a form with the document as JSON text.
 *
 * @param array<string, mixed> $data
 * @return array{int, array<string, mixed>}
 */
function builderPost(string $username, string $action, array $data): array
{
    $response = Web::cp($username, "actions/quick-forms/$action", form: $data, headers: ['Accept' => 'application/json']);

    return [$response->getStatusCode(), json_decode((string)$response->getBody(), true) ?? []];
}

/**
 * @param array<string, mixed> $document
 * @return array{int, array<string, mixed>}
 */
function builderSave(string $username, wedevstudios\quickforms\models\Form $form, array $document, ?int $version = null, bool $overwrite = false): array
{
    return builderPost($username, 'builder/save', [
        'formId' => $form->id,
        'version' => $version ?? $form->version,
        'document' => json_encode($document),
        ...($overwrite ? ['overwrite' => '1'] : []),
    ]);
}

/**
 * A test that posts to the server: it sees only committed rows, so forms are removed after it.
 */
function withSavedForm(callable $callback): void
{
    Forms::removeAll();
    try {
        $callback(Forms::save());
    } finally {
        Forms::removeAll();
    }
}

describe('advanced changes', function() {
    $documents = fn() => Plugin::getInstance()->getDocuments();

    it('finds none in a change of labels, order or new fields', function() use ($documents) {
        $old = Forms::contact();
        $new = $old;
        $new['name'] = 'Get in touch';
        $new['pages'][0]['label'] = 'About you';
        $new['pages'][0]['rows'][0]['fields'][0]['label'] = 'Given name';
        $new['pages'][0]['rows'] = array_reverse($new['pages'][0]['rows']);
        $new['pages'][0]['rows'][] = ['uid' => craft\helpers\StringHelper::UUID(), 'fields' => [Forms::field('text', 'company', 'Company')]];
        $new['settings']['submitLabel'] = 'Send';

        expect($documents()->advancedChanges($old, $new))->toBe([]);
    });

    it('finds the form’s handle, advanced settings and saved fields’ handles', function() use ($documents) {
        $old = Forms::contact();
        $new = $old;
        $new['handle'] = 'getInTouch';
        $new['settings']['honeypot'] = false;
        $new['settings']['redirectUrl'] = '/thanks';
        $new['pages'][0]['rows'][0]['fields'][0]['handle'] = 'givenName';
        $uid = $old['pages'][0]['rows'][0]['fields'][0]['uid'];

        expect($documents()->advancedChanges($old, $new))->toBe(['handle', 'settings.redirectUrl', 'settings.honeypot', "fields.$uid.handle"]);
    });

    it('finds hidden fields added, changed or removed', function() use ($documents) {
        $hidden = Forms::field('hidden', 'source', 'Source', ['default' => 'web']);
        $old = Forms::contact();
        $with = $old;
        $with['pages'][0]['rows'][] = ['uid' => craft\helpers\StringHelper::UUID(), 'fields' => [$hidden]];
        $changed = $with;
        $last = count($changed['pages'][0]['rows']) - 1;
        $changed['pages'][0]['rows'][$last]['fields'][0]['settings']['default'] = 'print';

        expect($documents()->advancedChanges($old, $with))->toBe(["fields.{$hidden['uid']}"])
            ->and($documents()->advancedChanges($with, $changed))->toBe(["fields.{$hidden['uid']}"])
            ->and($documents()->advancedChanges($with, $old))->toBe(["fields.{$hidden['uid']}"]);
    });
});

it('saves a document and says when nothing changed', function() {
    $this->withoutTransaction();
    withSavedForm(function($form) {
        asUser(BUILDER_EDITOR, function(string $name) use ($form) {
            $document = $form->document;
            $document['pages'][0]['rows'][0]['fields'][0]['label'] = 'Given name';
            [$status, $data] = builderSave($name, $form, $document);
            [$again, $same] = builderSave($name, $form, $data['document'], $data['version']);

            expect($status)->toBe(200)
                ->and($data['version'])->toBe($form->version + 1)
                ->and($data['document']['pages'][0]['rows'][0]['fields'][0]['label'])->toBe('Given name')
                ->and(Forms::storedDocument($form->id)['pages'][0]['rows'][0]['fields'][0]['label'])->toBe('Given name')
                ->and($again)->toBe(200)
                ->and($same['message'])->toBe('Nothing has changed.')
                ->and($same['version'])->toBe($data['version']);
        });
    });
});

it('refuses a document with errors, and says where they are', function() {
    $this->withoutTransaction();
    withSavedForm(function($form) {
        asUser(BUILDER_EDITOR, function(string $name) use ($form) {
            $unlabelled = $form->document;
            $unlabelled['pages'][0]['rows'][0]['fields'][0]['label'] = '';
            $twice = $form->document;
            $twice['pages'][0]['rows'][0]['fields'][1]['handle'] = $twice['pages'][0]['rows'][0]['fields'][0]['handle'];
            [$status, $data] = builderSave($name, $form, $unlabelled);
            [$again, $more] = builderSave($name, $form, $twice);

            expect($status)->toBe(400)
                ->and(array_keys($data['errors']))->toBe(['pages.0.rows.0.fields.0.label'])
                ->and($again)->toBe(400)
                ->and(array_keys($more['errors']))->toBe(['pages.0.rows.0.fields.1.handle'])
                ->and(Forms::storedDocument($form->id))->toEqual($form->document);
        });
    });
});

it('refuses another form’s document and text that isn’t one', function() {
    $this->withoutTransaction();
    withSavedForm(function($form) {
        asUser(BUILDER_EDITOR, function(string $name) use ($form) {
            $other = Forms::contact('other');
            [$wrong] = builderSave($name, $form, $other);
            [$text] = builderPost($name, 'builder/save', ['formId' => $form->id, 'version' => $form->version, 'document' => '[1, 2]']);
            [$missing] = builderPost($name, 'builder/save', ['formId' => 999999, 'version' => 1, 'document' => json_encode($form->document)]);

            expect([$wrong, $text, $missing])->toBe([400, 400, 404]);
        });
    });
});

it('refuses a save over someone else’s, unless asked to overwrite it', function() {
    $this->withoutTransaction();
    withSavedForm(function($form) {
        asUser(BUILDER_EDITOR, function(string $name) use ($form) {
            $theirs = $form->document;
            $theirs['name'] = 'Theirs';
            builderSave($name, $form, $theirs);
            $mine = $form->document;
            $mine['name'] = 'Mine';
            [$conflict, $data] = builderSave($name, $form, $mine);
            [$overwritten] = builderSave($name, $form, $mine, overwrite: true);

            expect($conflict)->toBe(409)
                ->and($data['version'])->toBe($form->version + 1)
                ->and($overwritten)->toBe(200)
                ->and(Forms::storedDocument($form->id)['name'])->toBe('Mine');
        });
    });
});

it('refuses a limited user’s advanced changes, and lets them change the rest', function(callable $change) {
    $this->withoutTransaction();
    withSavedForm(function($form) use ($change) {
        $advanced = $change($form->document);
        $plain = $form->document;
        $plain['pages'][0]['rows'][0]['fields'][0]['label'] = 'Given name';

        asUser(BUILDER_EDITOR, function(string $name) use ($form, $advanced, $plain) {
            [$refused, $data] = builderSave($name, $form, $advanced);
            expect($refused)->toBe(403)
                ->and($data['changes'])->not->toBe([])
                ->and(Forms::storedDocument($form->id))->toEqual($form->document);
            [$allowed] = builderSave($name, $form, $plain);
            expect($allowed)->toBe(200);
        });
        // With the permission, the same change is saved.
        asUser(BUILDER_ADVANCED, function(string $name) use ($form, $advanced) {
            [$saved] = builderSave($name, $form, $advanced, overwrite: true);
            expect($saved)->toBe(200);
        });
    });
})->with([
    // Each is a change to make to the saved document.
    'the form’s handle' => fn(array $document) => ['handle' => 'getInTouch'] + $document,
    'a field’s handle' => fn(array $document) => array_replace_recursive($document, ['pages' => [['rows' => [['fields' => [['handle' => 'givenName']]]]]]]),
    'a spam setting' => fn(array $document) => array_replace_recursive($document, ['settings' => ['proofOfWork' => false]]),
    'a redirect' => fn(array $document) => array_replace_recursive($document, ['settings' => ['afterSubmit' => 'url', 'redirectUrl' => '/thanks']]),
    'retention' => fn(array $document) => array_replace_recursive($document, ['settings' => ['retentionDays' => 30]]),
    'a hidden field' => function(array $document) {
        $document['pages'][0]['rows'][] = ['uid' => craft\helpers\StringHelper::UUID(), 'fields' => [Forms::field('hidden', 'source', 'Source', ['default' => 'web'])]];

        return $document;
    },
]);

it('previews a document without saving it, with nothing that runs', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    try {
        $form = Plugin::getInstance()->getForms()->save(Inert::document(), 'console');
        asUser(BUILDER_EDITOR, function(string $name) use ($form) {
            $document = $form->document;
            $document['pages'][0]['label'] = 'Not saved yet';
            [$status, $data] = builderPost($name, 'builder/preview', ['formId' => $form->id, 'document' => json_encode($document)]);

            expect($status)->toBe(200)
                ->and($data['html'])->toStartWith('<!doctype html>')
                ->and($data['html'])->toContain(htmlspecialchars('<script>alert(1)</script>', ENT_QUOTES))
                ->and(Inert::ranIn($data['html']))->toBe([])
                ->and(Forms::storedDocument($form->id))->toEqual($form->document);
        });
    } finally {
        Forms::removeAll();
    }
});

it('lists the versions for the history', function() {
    $this->withoutTransaction();
    withSavedForm(function($form) {
        asUser(BUILDER_EDITOR, function(string $name) use ($form) {
            $document = $form->document;
            $document['name'] = 'Renamed';
            builderSave($name, $form, $document);
            [$status, $data] = builderPost($name, 'builder/versions', ['formId' => $form->id]);

            expect($status)->toBe(200)
                ->and($data['current'])->toBe(2)
                ->and(array_column($data['versions'], 'num'))->toBe([2, 1])
                ->and($data['versions'][0]['by'])->toBe($name)
                ->and($data['versions'][1]['by'])->toBe('Console');
        });
    });
});

it('refuses a limited user’s restore that would change advanced settings', function() {
    $this->withoutTransaction();
    withSavedForm(function($form) {
        $document = $form->document;
        $document['handle'] = 'getInTouch';
        Plugin::getInstance()->getForms()->save($document, 'console');

        asUser(BUILDER_EDITOR, function(string $name) use ($form) {
            [$status] = builderPost($name, 'forms/restore-version', ['formId' => $form->id, 'num' => 1]);
            expect($status)->toBe(403)
                ->and(Forms::storedDocument($form->id)['handle'])->toBe('getInTouch');
        });
        asUser(BUILDER_ADVANCED, function(string $name) use ($form) {
            [$status] = builderPost($name, 'forms/restore-version', ['formId' => $form->id, 'num' => 1]);
            expect($status)->toBe(200)
                ->and(Forms::storedDocument($form->id)['handle'])->toBe('contact');
        });
    });
});

it('opens the builder with the form and every text it needs', function() {
    $this->withoutTransaction();
    withSavedForm(function($form) {
        asUser(BUILDER_EDITOR, function(string $name) use ($form) {
            // Craft 6 sends the screen's HTML inside JSON.
            $html = Inert::readable((string)Web::cp($name, "quick-forms/forms/{$form->id}")->getBody());
            preg_match('/data-builder="([^"]+)"/', $html, $match);
            $config = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);

            expect($config['document'])->toEqual($form->document)
                ->and($config['advanced'])->toBeFalse()
                ->and($config['advancedTypes'])->toBe(['hidden', 'payment'])
                ->and(array_keys($config['types']))->toContain('text', 'hidden', 'heading')
                ->and($config['messages'])->toHaveKey('Accessibility check')
                ->and($config['reserved'])->toContain('action', 'craft_csrf_token');
        });
    });
});

it('saves a section of the settings, and only that section', function() {
    $this->withoutTransaction();
    withSavedForm(function($form) {
        asUser(BUILDER_EDITOR, function(string $name) use ($form) {
            $response = Web::cp($name, 'actions/quick-forms/forms/save-settings', form: [
                'formId' => $form->id,
                'section' => 'after',
                'settings' => ['submitLabel' => 'Send it', 'successMessage' => 'Thanks', 'errorMessage' => 'Oops', 'afterSubmit' => 'message', 'redirectUrl' => '', 'honeypot' => ''],
            ], headers: ['Accept' => 'application/json']);
            $stored = Forms::storedDocument($form->id)['settings'];

            expect($response->getStatusCode())->toBe(200)
                ->and($stored['submitLabel'])->toBe('Send it')
                ->and($stored['successMessage'])->toBe('Thanks')
                // Not in this section: left as it was.
                ->and($stored['honeypot'])->toBeTrue();
        });
    });
});

it('refuses a limited user the advanced sections and the advanced settings of the others', function() {
    $this->withoutTransaction();
    withSavedForm(function($form) {
        asUser(BUILDER_EDITOR, function(string $name) use ($form) {
            $screen = Web::cp($name, "quick-forms/forms/{$form->id}/settings/spam")->getStatusCode();
            $general = (string)Web::cp($name, "quick-forms/forms/{$form->id}/settings")->getBody();
            $post = static fn(string $section, array $settings, array $more = []): int => Web::cp($name, 'actions/quick-forms/forms/save-settings', form: [
                'formId' => $form->id,
                'section' => $section,
                'settings' => $settings,
                ...$more,
            ], headers: ['Accept' => 'application/json'])->getStatusCode();

            expect($screen)->toBe(403)
                ->and($general)->not->toContain('settings/spam')
                ->and($post('spam', ['honeypot' => '']))->toBe(403)
                ->and($post('after', ['submitLabel' => 'Send', 'successMessage' => 'Thanks', 'errorMessage' => 'Oops', 'afterSubmit' => 'url', 'redirectUrl' => '/thanks']))->toBe(403)
                ->and($post('general', ['description' => ''], ['name' => 'Contact us', 'handle' => 'getInTouch', 'enabled' => '1']))->toBe(403)
                ->and(Forms::storedDocument($form->id))->toEqual($form->document);
        });
    });
});

it('starts new forms from the starters', function(string $starter, int $fields) {
    $document = Plugin::getInstance()->getStarters()->document($starter, 'New', 'newForm');

    expect(Plugin::getInstance()->getDocuments()->check($document))->toBe([])
        ->and(count(Plugin::getInstance()->getDocuments()->fieldsOf($document)))->toBe($fields);
})->with([
    'blank' => [Starters::BLANK, 0],
    'contact' => ['contact', 6],
    'feedback' => ['feedback', 4],
    'event' => ['event', 6],
    'newsletter' => ['newsletter', 3],
]);

it('creates a form from a starter, and refuses one that doesn’t exist', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    try {
        asUser(BUILDER_EDITOR, function(string $name) {
            $create = static fn(string $starter, string $handle): int => Web::cp($name, 'actions/quick-forms/forms/create', form: [
                'name' => 'Sign up',
                'handle' => $handle,
                'starter' => $starter,
            ], headers: ['Accept' => 'application/json'])->getStatusCode();

            expect($create('newsletter', 'signUp'))->toBe(200)
                ->and(Plugin::getInstance()->getForms()->getByHandle('signUp')?->fieldCount())->toBe(3)
                ->and($create('nothing', 'signUpAgain'))->toBe(400);
        });
    } finally {
        Forms::removeAll();
    }
});
