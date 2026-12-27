<?php

use craft\db\Query;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Emails;
use wedevstudios\quickforms\tests\Support\CapturedMail;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Inert;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * The notifications screen and the email log, through the control panel: what each kind of user may see, preview,
 * test and send again. These requests see only committed rows, so each test removes its forms afterwards.
 */

const NOTIFY_EDITOR = [Permissions::VIEW_FORMS, Permissions::CREATE_FORMS, Permissions::EDIT_FORMS];
const NOTIFY_ADVANCED = [...NOTIFY_EDITOR, Permissions::EDIT_ADVANCED];

/**
 * @return array{int, array<string, mixed>}
 */
function notifyPost(string $username, string $action, array $data): array
{
    $response = Web::cp($username, "actions/quick-forms/$action", form: $data, headers: ['Accept' => 'application/json']);

    return [$response->getStatusCode(), json_decode((string)$response->getBody(), true) ?? []];
}

function withNotifiedForm(callable $callback): void
{
    Forms::removeAll();
    try {
        $document = Forms::contact('contact', ['notifications' => [[
            'name' => 'To the team',
            'to' => 'team@example.com',
            'replyTo' => '{field:email}',
            'subject' => 'New message from {field:firstName}',
            'body' => "{allAnswers}",
        ]]]);
        $callback(Plugin::getInstance()->getForms()->save($document, 'console'));
    } finally {
        Forms::removeAll();
    }
}

it('shows a form’s notifications in the builder', function() {
    $this->withoutTransaction();
    withNotifiedForm(function($form) {
        asUser(NOTIFY_EDITOR, function(string $name) use ($form) {
            $response = Web::cp($name, "quick-forms/forms/{$form->id}/notifications");
            // Craft 6 sends the screen's HTML inside JSON.
            $html = Inert::readable((string)$response->getBody());
            preg_match('/data-builder="([^"]+)"/', $html, $match);
            $config = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);

            expect($response->getStatusCode())->toBe(200)
                ->and($config['view'])->toBe('notifications')
                ->and($config['advanced'])->toBeFalse()
                ->and($config['canSeeAnswers'])->toBeFalse()
                ->and($config['myEmail'])->toBe("$name@example.test")
                ->and(array_column($config['document']['notifications'], 'name'))->toBe(['To the team'])
                ->and($html)->toContain('Notifications');
        });
    });
});

it('previews with made-up answers for people who may not see submissions', function() {
    $this->withoutTransaction();
    withNotifiedForm(function($form) {
        $uid = $form->document['notifications'][0]['uid'];
        sendContactAsVisitor($form);
        $post = fn(string $name) => notifyPost($name, 'builder/notification-preview', [
            'formId' => $form->id,
            'document' => json_encode($form->document),
            'notification' => $uid,
        ]);

        asUser(NOTIFY_EDITOR, function(string $name) use ($post) {
            [$status, $preview] = $post($name);
            expect($status)->toBe(200)
                ->and($preview['source'])->toBe('With made-up answers.')
                ->and($preview['subject'])->not->toContain('Grace')
                ->and($preview['to'])->toBe(['team@example.com']);
        });
        asUser([...NOTIFY_EDITOR, Permissions::VIEW_SUBMISSIONS], function(string $name) use ($post) {
            [$status, $preview] = $post($name);
            expect($status)->toBe(200)
                ->and($preview['source'])->toStartWith('With the answers of submission ')
                ->and($preview['subject'])->toBe('New message from Grace')
                ->and($preview['html'])->toContain('Grace');
        });
    });
});

it('sends a test only to the person who asks', function() {
    $this->withoutTransaction();
    withNotifiedForm(function($form) {
        asUser(NOTIFY_EDITOR, function(string $name, $user) use ($form) {
            $data = ['formId' => $form->id, 'document' => json_encode($form->document), 'notification' => $form->document['notifications'][0]['uid']];
            [$status, $answer] = notifyPost($name, 'builder/test-email', $data);
            $row = Plugin::getInstance()->getEmails()->one($answer['emailId']);

            expect($status)->toBe(200)
                ->and($row['kind'])->toBe(Emails::KIND_TEST)
                ->and(array_column($row['recipients'], 'email'))->toBe(["$name@example.test"])
                ->and($row['subject'])->toStartWith('Test: New message from');

            Plugin::getInstance()->getEmails()->send($answer['emailId']);
            expect(CapturedMail::addresses(CapturedMail::only()->getTo()))->toBe(["$name@example.test"]);
        });
    });
});

it('lets only people who may change advanced settings change who gets emails', function() {
    $this->withoutTransaction();
    withNotifiedForm(function($form) {
        $changed = function(array $changes) use ($form): string {
            $document = $form->document;
            $document['notifications'][0] = [...$document['notifications'][0], ...$changes];

            return json_encode($document);
        };
        asUser(NOTIFY_EDITOR, function(string $name) use ($form, $changed) {
            [$status, $answer] = notifyPost($name, 'builder/save', ['formId' => $form->id, 'version' => $form->version, 'document' => $changed(['to' => 'me@example.com'])]);
            expect($status)->toBe(403)
                ->and($answer['message'])->toContain('who gets emails');

            [$status] = notifyPost($name, 'builder/save', ['formId' => $form->id, 'version' => $form->version, 'document' => $changed(['subject' => 'Another subject'])]);
            expect($status)->toBe(200);
        });
        asUser(NOTIFY_ADVANCED, function(string $name) use ($form, $changed) {
            // The editor's save made a new version.
            $version = (int)(new Query())->select(['version'])->from(Table::FORMS)->where(['id' => $form->id])->scalar();
            [$status] = notifyPost($name, 'builder/save', ['formId' => $form->id, 'version' => $version, 'document' => $changed(['to' => 'me@example.com'])]);
            expect($status)->toBe(200);
        });
    });
});

it('lets only admins put an environment variable in a notification’s sender, in a save, preview, test or sender check', function() {
    $this->withoutTransaction();
    withNotifiedForm(function($form) {
        // A secret the test site has: Craft 6 keeps its key in APP_KEY.
        $variable = Compat::isCraft6() ? 'APP_KEY' : 'CRAFT_SECURITY_KEY';
        $key = (string)getenv($variable);
        expect(strlen($key))->toBeGreaterThan(20);
        $document = $form->document;
        $document['notifications'][0]['fromName'] = '$' . $variable;
        $data = ['formId' => $form->id, 'version' => $form->version, 'document' => json_encode($document), 'notification' => $document['notifications'][0]['uid']];

        asUser(NOTIFY_ADVANCED, function(string $name) use ($data, $key, $variable) {
            foreach (['builder/notification-preview', 'builder/test-email', 'builder/save'] as $action) {
                [$status, $answer] = notifyPost($name, $action, $data);
                expect($status)->toBe(403)
                    ->and(json_encode($answer))->not->toContain($key)
                    ->and($answer['changes'] ?? [])->toContain('notifications.' . $data['notification'] . '.from');
            }
            [$status, $answer] = notifyPost($name, 'builder/sender-check', ['email' => '$' . $variable]);
            expect($status)->toBe(200)
                ->and(json_encode($answer))->not->toContain(substr($key, -12));
        });
    });
});

it('lists emails, shows one in a sandboxed frame, and sends it again', function() {
    $this->withoutTransaction();
    withNotifiedForm(function($form) {
        sendContactAsVisitor($form);
        $id = (int)(new Query())->select(['id'])->from(Table::EMAILS)->where(['formId' => $form->id])->scalar();
        Plugin::getInstance()->getEmails()->send($id);

        asUser([Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS], function(string $name) use ($id) {
            $list = Inert::readable((string)Web::cp($name, 'quick-forms/emails')->getBody());
            $view = Inert::readable((string)Web::cp($name, "quick-forms/emails/$id")->getBody());

            expect($list)->toContain('New message from Grace')
                ->and($view)->toContain('<iframe')
                ->and($view)->toMatch('/<iframe[^>]+sandbox(=""|\s|>)/')
                ->and($view)->not->toContain('name="emailId"');
            [$status] = notifyPost($name, 'emails/resend', ['emailId' => $id]);
            expect($status)->toBe(403);
        });
        asUser([Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS], function(string $name) use ($id) {
            [$status, $answer] = notifyPost($name, 'emails/resend', ['emailId' => $id]);
            $copy = Plugin::getInstance()->getEmails()->one($answer['emailId']);

            expect($status)->toBe(200)
                ->and($copy['resendOf'])->toBe($id)
                ->and($copy['state'])->toBe(Emails::QUEUED);
        });
    });
});

/**
 * A submission of the contact form, sent the way a visitor's is, so it is committed.
 */
function sendContactAsVisitor($form): void
{
    $result = Plugin::getInstance()->getSubmit()->submit($form, [
        'firstName' => 'Grace',
        'lastName' => 'Hopper',
        'email' => 'grace@example.com',
        'message' => 'Hello.',
        'agree' => '1',
        'qf' => wedevstudios\quickforms\tests\Support\Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
    expect($result->success)->toBeTrue();
}
