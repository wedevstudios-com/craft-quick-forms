<?php

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Deliveries;
use wedevstudios\quickforms\tests\Support\Calls;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Inert;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * The Integrations tab, the integration status screen and a call's page, through the control panel: what each kind
 * of user may see and do. These requests see only committed rows, so each test removes its forms afterwards (their
 * calls go with them).
 */

const INTEG_EDITOR = [Permissions::VIEW_FORMS, Permissions::CREATE_FORMS, Permissions::EDIT_FORMS];

/**
 * @return array{int, array<string, mixed>}
 */
function integPost(string $username, string $action, array $data): array
{
    $response = Web::cp($username, "actions/quick-forms/$action", form: $data, headers: ['Accept' => 'application/json']);

    return [$response->getStatusCode(), json_decode((string)$response->getBody(), true) ?? []];
}

/**
 * The screen's builder config, from its HTML (inside JSON on Craft 6).
 *
 * @return array<string, mixed>
 */
function integScreenConfig(string $body): array
{
    // Craft 6 puts the screen's HTML in a JSON string in the page; Inert::readable() would drop the backslashes the
    // config's patterns hold, so that string is decoded as JSON.
    if (preg_match('/data-builder="([^"]+)"/', $body, $match) !== 1 && preg_match('/data-builder=\\\\"(.*?)\\\\"/', $body, $escaped) === 1) {
        $match = [1 => json_decode('"' . $escaped[1] . '"')];
    }

    return json_decode(html_entity_decode((string)($match[1] ?? ''), ENT_QUOTES), true) ?? [];
}

/**
 * A committed form with a webhook whose address isn't set, so its calls fail without a request.
 */
function withIntegratedForm(callable $callback): void
{
    Forms::removeAll();
    try {
        $form = Plugin::getInstance()->getForms()->save(Forms::contact('contact', ['integrations' => [[
            'uid' => 'b6a9e4c3-0d1f-4a8e-9c47-2f61d5e3a710',
            'name' => 'To our CRM',
            'enabled' => true,
            'type' => 'webhook',
            'settings' => ['url' => '$QF_TEST_UNSET_WEB_URL', 'secret' => ''],
            'mapping' => [],
            'when' => null,
        ]]]), 'console');
        $callback($form, $form->document['integrations'][0]);
    } finally {
        Forms::removeAll();
    }
}

it('shows a form’s integrations in the builder, without the site’s sections to non-admins', function() {
    $this->withoutTransaction();
    withIntegratedForm(function($form) {
        asUser(INTEG_EDITOR, function(string $name) use ($form) {
            $response = Web::cp($name, "quick-forms/forms/{$form->id}/integrations");
            $config = integScreenConfig((string)$response->getBody());

            expect($response->getStatusCode())->toBe(200)
                ->and($config['view'])->toBe('integrations')
                ->and($config['advanced'])->toBeFalse()
                ->and($config['admin'])->toBeFalse()
                ->and($config['sources'])->toBe([])
                ->and(count($config['providers']))->toBe(count(Plugin::getInstance()->getIntegrations()->providers()))
                ->and($config['canSeeCalls'])->toBeFalse()
                ->and($config['recentCalls'])->toBe([])
                ->and(array_column($config['document']['integrations'], 'name'))->toBe(['To our CRM']);
        });
    });
});

it('says where an unsaved integration sends the answers, to people who may change it', function() {
    $this->withoutTransaction();
    withIntegratedForm(function($form, $integration) {
        $document = $form->document;
        $document['integrations'][0]['settings']['url'] = 'https://hooks.example.org/in';
        $data = ['formId' => $form->id, 'document' => json_encode($document), 'integration' => $integration['uid']];
        asUser([...INTEG_EDITOR, Permissions::EDIT_ADVANCED], function(string $name) use ($data) {
            [$status, $answer] = integPost($name, 'builder/integration-summary', $data);
            expect($status)->toBe(200)
                ->and($answer['text'])->toStartWith('All the answers go to hooks.example.org');

            [$status] = integPost($name, 'builder/integration-summary', ['integration' => '0f0f0f0f-0d1f-4a8e-9c47-2f61d5e3a710'] + $data);
            expect($status)->toBe(404);
        });
        // Changing an integration is an advanced setting: the summary is checked as a save would be, so it can't
        // resolve a variable for someone who couldn't save it.
        asUser(INTEG_EDITOR, function(string $name) use ($data, $integration) {
            [$status, $answer] = integPost($name, 'builder/integration-summary', $data);
            expect($status)->toBe(403)
                ->and($answer['changes'] ?? [])->toContain('integrations.' . $integration['uid']);
        });
    });
});

it('shows forms’ integrations to form editors and calls to people who may see answers, on the status screen', function() {
    $this->withoutTransaction();
    withIntegratedForm(function($form) {
        Calls::submit($form);
        Calls::deliver();

        asUser(INTEG_EDITOR, function(string $name) {
            $html = Inert::readable((string)Web::cp($name, 'quick-forms/integrations')->getBody());
            expect($html)->toContain('To our CRM')
                ->and($html)->toContain('Failing')
                ->and($html)->toContain('Standard Webhooks 1.0')
                ->and($html)->not->toContain('id="qf-int-calls"');
        });
        asUser([Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS], function(string $name) {
            $html = Inert::readable((string)Web::cp($name, 'quick-forms/integrations')->getBody());
            expect($html)->toContain('id="qf-int-calls"')
                ->and($html)->toContain('Set these environment variables: QF_TEST_UNSET_WEB_URL')
                ->and($html)->not->toContain('id="qf-int-used"');
        });
        asUser([Permissions::VIEW_FORMS], function(string $name) {
            expect(Web::cp($name, 'quick-forms/integrations')->getStatusCode())->toBe(403);
        });
    });
});

it('shows a call, tries it now, sends it again, and turns a stopped integration on again, each for whom it may', function() {
    $this->withoutTransaction();
    withIntegratedForm(function($form, $integration) {
        Calls::submit($form);
        $id = (int)(new Query())->select(['id'])->from(Table::DELIVERIES)->where(['formId' => $form->id])->scalar();
        Db::update(Table::DELIVERIES, ['state' => Deliveries::RETRYING, 'nextAttemptAt' => Db::prepareDateForDb(new DateTime('+1 hour'))], ['id' => $id]);

        asUser([Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS], function(string $name) use ($id) {
            $html = Inert::readable((string)Web::cp($name, "quick-forms/integrations/calls/$id")->getBody());
            expect($html)->toContain('ada@example.com')
                ->and($html)->not->toContain('name="deliveryId"');
            [$status] = integPost($name, 'integrations/try-now', ['deliveryId' => $id]);
            expect($status)->toBe(403);
        });
        asUser([Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS], function(string $name) use ($id) {
            expect(Inert::readable((string)Web::cp($name, "quick-forms/integrations/calls/$id")->getBody()))->toContain('Try now');
            [$status] = integPost($name, 'integrations/try-now', ['deliveryId' => $id]);
            expect($status)->toBe(200)
                ->and(Plugin::getInstance()->getDeliveries()->one($id)['nextAttemptAt'])->toBeNull();
            // It's waiting for its job now, not for a time: once more is refused.
            Db::update(Table::DELIVERIES, ['state' => Deliveries::QUEUED], ['id' => $id]);
            [$status] = integPost($name, 'integrations/try-now', ['deliveryId' => $id]);
            expect($status)->toBe(400);

            Db::update(Table::DELIVERIES, ['state' => Deliveries::FAILED], ['id' => $id]);
            [$status, $answer] = integPost($name, 'integrations/resend', ['deliveryId' => $id]);
            expect($status)->toBe(200)
                ->and(Plugin::getInstance()->getDeliveries()->one($answer['deliveryId'])['resendOf'])->toBe($id);
        });

        $integrations = Plugin::getInstance()->getIntegrations();
        $integrations->noteResult($form->id, $integration['uid'], false, 'Gone', true);
        asUser(INTEG_EDITOR, function(string $name) use ($form, $integration) {
            [$status] = integPost($name, 'integrations/restart', ['formId' => $form->id, 'integration' => $integration['uid']]);
            expect($status)->toBe(403);
        });
        asUser([...INTEG_EDITOR, Permissions::EDIT_ADVANCED], function(string $name) use ($form, $integration, $integrations) {
            expect(Inert::readable((string)Web::cp($name, 'quick-forms/integrations')->getBody()))->toContain('Turn on again');
            [$status] = integPost($name, 'integrations/restart', ['formId' => $form->id, 'integration' => $integration['uid']]);
            expect($status)->toBe(200)
                ->and($integrations->isStopped($form->id, $integration['uid']))->toBeFalse();
        });
    });
});

it('connects Constant Contact for admins only, and only with a connection started here', function() {
    $this->withoutTransaction();
    asUser([Permissions::MANAGE_SETTINGS], function(string $name) {
        expect(Web::cp($name, 'quick-forms/integrations/constant-contact')->getStatusCode())->toBe(403);
    });

    $name = 'qf-test-admin-' . bin2hex(random_bytes(4));
    $admin = new User(['username' => $name, 'email' => "$name@example.test", 'active' => true, 'admin' => true]);
    Craft::$app->getElements()->saveElement($admin, false);
    try {
        $html = Inert::readable((string)Web::cp($name, 'quick-forms/integrations/constant-contact')->getBody());
        // The redirect address to register: without Craft's site parameter.
        expect($html)->toMatch('#<code>https?://[^<?]+/quick-forms/integrations/constant-contact</code>#');

        // An unset variable: nothing leaves the site.
        $html = Inert::readable((string)Web::cp($name, 'quick-forms/integrations/constant-contact', form: [
            'action' => 'quick-forms/integrations/constant-contact',
            'clientId' => '$QF_TEST_UNSET_CC_CLIENT',
        ])->getBody());
        expect($html)->toContain('environment variable that holds the app’s API key');

        // An answer for a connection nobody started.
        expect(Web::cp($name, 'quick-forms/integrations/constant-contact?code=abc&state=def')->getStatusCode())->toBe(400);
    } finally {
        Craft::$app->getElements()->deleteElement($admin, true);
    }
});
