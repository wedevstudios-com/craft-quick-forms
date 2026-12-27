<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\providers\Webhook;
use wedevstudios\quickforms\integrations\Refused;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Deliveries;
use wedevstudios\quickforms\services\Integrations;
use wedevstudios\quickforms\tests\Support\Calls;
use wedevstudios\quickforms\tests\Support\Forms;

/*
 * The integration framework: what a form's integrations may say, how a submission queues a delivery without
 * calling anyone, how a delivery is sent, retried, stopped and resent, the guard that keeps calls off private
 * networks, secrets kept out of everything written down, and Standard Webhooks.
 */

beforeEach(function() {
    // Every host the tests call is on the public internet, unless a test says otherwise.
    Deliveries::$resolver = static fn(string $host): array => ['93.184.215.14'];
});

/** @return array<string, mixed> */
function integWebhook(array $changes = []): array
{
    return [
        'uid' => StringHelper::UUID(),
        'name' => 'To our CRM',
        'enabled' => true,
        'type' => 'webhook',
        'settings' => ['url' => 'https://hooks.example.com/forms', 'secret' => ''],
        'mapping' => [],
        'when' => null,
        ...$changes,
    ];
}

/** @param list<array<string, mixed>> $integrations */
function integDocument(array $integrations, array $settings = [], string $handle = 'contact'): array
{
    return Forms::contact($handle, ['integrations' => $integrations, 'settings' => ['submitLabel' => 'Send message', ...$settings]]);
}

/** @param list<array<string, mixed>> $integrations */
function integForm(array $integrations, array $settings = [], string $handle = 'contact'): Form
{
    return Plugin::getInstance()->getForms()->save(integDocument($integrations, $settings, $handle), 'console');
}

function integFieldUid(array $document, string $handle): string
{
    return array_column(array_values(Plugin::getInstance()->getDocuments()->fieldsOf($document)), 'uid', 'handle')[$handle];
}

function integErrors(array $integration): array
{
    return Plugin::getInstance()->getDocuments()->check(integDocument([$integration]));
}

describe('what an integration may say', function() {
    it('takes integrations that are in order', function() {
        Calls::env('QF_TEST_HUBSPOT', 'pat-na1-00000000');
        $hubspot = integWebhook([
            'name' => 'Leads',
            'type' => 'hubspot',
            'settings' => ['token' => '$QF_TEST_HUBSPOT'],
            'mapping' => [['to' => 'email', 'from' => '{field:email}'], ['to' => 'firstname', 'from' => '{field:firstName}'], ['to' => 'lifecyclestage', 'from' => 'lead'], ['to' => 'favourite_colour', 'from' => '{field:topic}']],
        ]);

        expect(integErrors(integWebhook()))->toBe([])
            ->and(integErrors(integWebhook(['settings' => ['url' => '$QF_HOOK_URL', 'secret' => '$QF_HOOK_SECRET']])))->toBe([])
            ->and(integErrors($hubspot))->toBe([])
            ->and(integErrors(integWebhook(['type' => 'slack', 'settings' => ['url' => '$SLACK_WEBHOOK_URL', 'message' => '{form.name}: {allAnswers}']])))->toBe([]);
    });

    it('refuses what an integration can’t have', function(array $changes, string $path) {
        expect(integErrors(integWebhook($changes)))->toHaveKey($path);
    })->with([
        'a secret written out' => [['settings' => ['url' => 'https://hooks.example.com/x', 'secret' => 'whsec_dGVzdC1zZWNyZXQ=']], 'integrations.0.settings.secret'],
        'an address that isn’t https' => [['settings' => ['url' => 'http://hooks.example.com/x', 'secret' => '']], 'integrations.0.settings.url'],
        'no address' => [['settings' => ['url' => '', 'secret' => '']], 'integrations.0.settings.url'],
        'an unknown kind' => [['type' => 'carrier-pigeon'], 'integrations.0.type'],
        'an unknown key' => [['colour' => 'red'], 'integrations.0.colour'],
        'no name' => [['name' => ' '], 'integrations.0.name'],
        'a UID that isn’t one' => [['uid' => 'x'], 'integrations.0.uid'],
        'an unknown placeholder' => [['mapping' => [['to' => 'who', 'from' => '{field:nobody}']]], 'integrations.0.mapping.0.from'],
        'a mapping line without its parts' => [['mapping' => [['to' => 'who']]], 'integrations.0.mapping.0'],
        'a field filled twice' => [['mapping' => [['to' => 'who', 'from' => 'a'], ['to' => 'who', 'from' => 'b']]], 'integrations.0.mapping.1.to'],
        'a Zapier address that isn’t Zapier’s' => [['type' => 'zapier', 'settings' => ['url' => 'https://hooks.example.com/x', 'secret' => '']], 'integrations.0.settings.url'],
        'a Slack address written out' => [['type' => 'slack', 'settings' => ['url' => 'https://hooks.slack.com/services/T0/B0/x', 'message' => 'Hi']], 'integrations.0.settings.url'],
        'a HubSpot contact without an email' => [['type' => 'hubspot', 'settings' => ['token' => '$QF_TEST_HUBSPOT'], 'mapping' => [['to' => 'firstname', 'from' => '{field:firstName}']]], 'integrations.0.mapping'],
        'a field Slack doesn’t have' => [['type' => 'slack', 'settings' => ['url' => '$SLACK_WEBHOOK_URL', 'message' => 'Hi'], 'mapping' => [['to' => 'text', 'from' => 'x']]], 'integrations.0.mapping.0.to'],
        'a condition on a field that doesn’t exist' => [['when' => ['match' => 'all', 'conditions' => [['field' => '00000000-0000-4000-8000-000000000000', 'operator' => 'isNotEmpty']]]], 'integrations.0.when.conditions.0.field'],
    ]);

    it('refuses more integrations than a form can have, and two with one UID', function() {
        $many = array_map(static fn(): array => integWebhook(), range(1, 21));
        $twice = integWebhook();

        expect(Plugin::getInstance()->getDocuments()->check(integDocument($many)))->toHaveKey('integrations')
            ->and(Plugin::getInstance()->getDocuments()->check(integDocument([$twice, $twice])))->toHaveKey('integrations.1.uid');
    });

    it('counts any change to integrations as advanced, and changes to entry or user integrations as admin-only', function() {
        $documents = Plugin::getInstance()->getDocuments();
        $hook = integWebhook();
        $old = integDocument([$hook]);
        $entry = integWebhook(['type' => 'user', 'name' => 'Members', 'settings' => ['groups' => '', 'activate' => true], 'mapping' => [['to' => 'email', 'from' => '{field:email}']]]);

        expect($documents->advancedChanges($old, $old))->toBe([])
            ->and($documents->advancedChanges($old, ['integrations' => [[...$hook, 'name' => 'Renamed']]] + $old))->toBe(["integrations.{$hook['uid']}"])
            ->and($documents->adminChanges($old, ['integrations' => [[...$hook, 'name' => 'Renamed']]] + $old))->toBe([])
            ->and($documents->adminChanges($old, ['integrations' => [$hook, $entry]] + $old))->toBe(["integrations.{$entry['uid']}"])
            ->and($documents->adminChanges(['integrations' => [$hook, $entry]] + $old, $old))->toBe(["integrations.{$entry['uid']}"]);
    });

    it('refuses a non-admin’s import that adds an integration that registers users', function() {
        $document = integDocument([integWebhook(['type' => 'user', 'name' => 'Members', 'settings' => ['groups' => '', 'activate' => true], 'mapping' => [['to' => 'email', 'from' => '{field:email}']]])]);
        $json = json_encode(['quickForms' => \wedevstudios\quickforms\services\FormFiles::FORMAT_VERSION, 'status' => 'enabled', 'group' => null, 'form' => $document, 'translations' => []]);
        $files = Plugin::getInstance()->getFormFiles();

        expect(fn() => $files->import($json, true, null, false))->toThrow(\wedevstudios\quickforms\errors\InvalidFormException::class)
            ->and($files->import($json, true, null, true)['result'])->toBe('created');
    });

    it('keeps only references to environment variables in a form’s export', function() {
        Calls::env('QF_TEST_HOOK_SECRET', 'whsec_bXVzdC1ub3QtbGVhaw==');
        $form = integForm([integWebhook(['settings' => ['url' => 'https://hooks.example.com/forms', 'secret' => '$QF_TEST_HOOK_SECRET']])]);
        $export = Plugin::getInstance()->getFormFiles()->export($form);
        $config = json_encode(Craft::$app->getProjectConfig()->get(Plugin::PROJECT_CONFIG_PATH));

        expect($export)->toContain('$QF_TEST_HOOK_SECRET')
            ->not->toContain('bXVzdC1ub3QtbGVhaw')
            ->and((string)$config)->not->toContain('bXVzdC1ub3QtbGVhaw');
    });

    it('says where the data goes', function() {
        $document = Plugin::getInstance()->getDocuments()->normalize(integDocument([]));
        $integrations = Plugin::getInstance()->getIntegrations();
        $agree = integFieldUid($document, 'agree');
        $hubspot = $integrations->normalize([integWebhook([
            'type' => 'hubspot',
            'settings' => ['token' => '$HUBSPOT_TOKEN'],
            'mapping' => [['to' => 'email', 'from' => '{field:email}'], ['to' => 'firstname', 'from' => '{field:firstName}'], ['to' => 'lifecyclestage', 'from' => 'lead']],
            'when' => ['match' => 'all', 'conditions' => [['field' => $agree, 'operator' => 'isNotEmpty']]],
        ])])[0];

        expect($integrations->whereDataGoes($document, $integrations->normalize([integWebhook()])[0]))
            ->toBe('All the answers go to hooks.example.com (Webhook). Failed calls are tried again for 3 days.')
            ->and($integrations->whereDataGoes($document, $hubspot))
            ->toBe('Email and First name go to api.hubapi.com (HubSpot, United States or the EU, by account) when “Privacy” is ticked. Failed calls are tried again for 3 days.');
    });
});

describe('queueing', function() {
    it('writes a row per integration and queues it, without calling anyone while the visitor waits', function() {
        $form = integForm([integWebhook(), integWebhook(['name' => 'Off', 'enabled' => false])]);
        $jobs = Calls::jobs();
        // Offline: a request now would throw, and the submission would show it.
        $result = Calls::submit($form);
        $rows = Calls::rows(['formId' => $form->id]);

        expect($result->success)->toBeTrue()
            ->and($rows)->toHaveCount(1)
            ->and($rows[0]['state'])->toBe(Deliveries::QUEUED)
            ->and($rows[0]['provider'])->toBe('webhook')
            ->and($rows[0]['target'])->toBe('hooks.example.com')
            ->and($rows[0]['submissionId'])->toBe((int)$result->submission->id)
            ->and($rows[0]['payload']['answers'])->toMatchArray(['firstName' => 'Ada', 'email' => 'ada@example.com', 'topic' => 'sales'])
            ->and(Calls::jobs())->toBe($jobs + 1);
    });

    it('queues an integration only when its conditions hold', function() {
        $document = integDocument([]);
        $topic = integFieldUid($document, 'topic');
        $document['integrations'] = [integWebhook(['when' => ['match' => 'all', 'conditions' => [['field' => $topic, 'operator' => 'is', 'value' => 'sales']]]])];
        $form = Plugin::getInstance()->getForms()->save($document, 'console');

        Calls::submit($form, ['topic' => 'support']);
        expect(Calls::rows(['formId' => $form->id]))->toBe([]);
        Calls::submit($form, ['topic' => 'sales']);
        expect(Calls::rows(['formId' => $form->id]))->toHaveCount(1);
    });

    it('queues a submission marked not spam', function() {
        $form = integForm([integWebhook()]);
        // A post without the page's script is caught.
        $result = Plugin::getInstance()->getSubmit()->submit($form, [
            'firstName' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hi', 'agree' => '1',
            'qf' => ['form' => $form->uid],
        ], Craft::$app->getSites()->getPrimarySite());
        $caught = Plugin::getInstance()->getSpam()->find($form->id);

        expect($result->spamReasons)->not->toBe([])
            ->and(Calls::rows(['formId' => $form->id]))->toBe([]);
        Plugin::getInstance()->getSpam()->promote((int)$caught[0]['id']);
        expect(Calls::rows(['formId' => $form->id]))->toHaveCount(1);
    });
});

describe('delivery', function() {
    it('sends a delivery once, as Standard Webhooks, and notes the good call', function() {
        Calls::env('QF_TEST_HOOK_SECRET', 'whsec_dGVzdC1zZWNyZXQ=');
        $form = integForm([$hook = integWebhook(['settings' => ['url' => 'https://hooks.example.com/forms', 'secret' => '$QF_TEST_HOOK_SECRET']])]);
        Calls::submit($form);
        $log = Calls::record([new Response(204)]);
        Calls::deliver();
        Calls::deliver();
        $row = Calls::rows(['formId' => $form->id])[0];
        /** @var Request $request */
        $request = $log[0]['request'];
        $body = (string)$request->getBody();
        $data = json_decode($body, true);

        expect($log)->toHaveCount(1)
            ->and($row['state'])->toBe(Deliveries::DONE)
            ->and($row['responseCode'])->toBe(204)
            ->and($row['summary'])->toBe('Delivered')
            ->and($row['attempts'])->toBe(1)
            ->and((string)$request->getUri())->toBe('https://hooks.example.com/forms')
            ->and($request->getHeaderLine('webhook-id'))->toBe('msg_' . str_replace('-', '', (new Query())->select(['uid'])->from(Table::DELIVERIES)->where(['id' => $row['id']])->scalar()))
            ->and($request->getHeaderLine('webhook-signature'))->toBe(Webhook::signature('whsec_dGVzdC1zZWNyZXQ=', $request->getHeaderLine('webhook-id'), (int)$request->getHeaderLine('webhook-timestamp'), $body))
            ->and(abs((int)$request->getHeaderLine('webhook-timestamp') - time()))->toBeLessThan(60)
            ->and($request->getHeaderLine('User-Agent'))->toStartWith('QuickForms/')
            ->and($data['type'])->toBe('form.submitted')
            ->and($data['data']['form']['handle'])->toBe('contact')
            ->and($data['data']['answers'])->toMatchArray(['firstName' => 'Ada', 'email' => 'ada@example.com'])
            ->and(Plugin::getInstance()->getIntegrations()->states([$form->id])[$form->id][$hook['uid']]['lastOkAt'])->not->toBeNull();
    });

    it('signs as the Standard Webhooks specification describes', function() {
        expect(Webhook::signature('whsec_dGVzdC1zZWNyZXQ=', 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}'))
            ->toBe('v1,Zu6/LKRCAhy76Yq1pt+GL5RXIljyNNopCXJqlQEQ/UQ=');
    });

    it('sends only the mapped answers when there are some, and no signature without a secret', function() {
        $form = integForm([integWebhook(['mapping' => [['to' => 'who', 'from' => '{field:firstName} {field:lastName}'], ['to' => 'source', 'from' => 'website']]])]);
        Calls::submit($form);
        $log = Calls::record([new Response(200)]);
        Calls::deliver();
        $request = $log[0]['request'];

        expect(json_decode((string)$request->getBody(), true)['data']['answers'])->toBe(['who' => 'Ada Lovelace', 'source' => 'website'])
            ->and($request->hasHeader('webhook-signature'))->toBeFalse();
    });

    it('tries again later after a server error or no answer, backing off, and then sends it', function() {
        $form = integForm([integWebhook()]);
        Calls::submit($form);
        Calls::record([new Response(503, [], 'Down for maintenance'), new ConnectException('Connection timed out', new Request('POST', 'https://hooks.example.com/forms')), new Response(200)]);
        $jobs = Calls::jobs();
        Calls::deliver();
        $row = Calls::rows(['formId' => $form->id])[0];
        $wait = (new DateTime($row['nextAttemptAt'] . ' UTC'))->getTimestamp() - time();

        expect($row['state'])->toBe(Deliveries::RETRYING)
            ->and($row['responseCode'])->toBe(503)
            ->and($row['summary'])->toBe('hooks.example.com answered 503: Down for maintenance')
            ->and($wait)->toBeGreaterThan(50)->toBeLessThanOrEqual(60)
            ->and(Calls::jobs())->toBe($jobs + 1);

        // Not yet due: nothing happens.
        Calls::deliver();
        expect(Calls::rows(['formId' => $form->id])[0]['attempts'])->toBe(1);

        expect(Plugin::getInstance()->getDeliveries()->tryNow($row['id']))->toBeTrue();
        Calls::deliver();
        $row = Calls::rows(['formId' => $form->id])[0];
        $wait = (new DateTime($row['nextAttemptAt'] . ' UTC'))->getTimestamp() - time();
        expect($row['state'])->toBe(Deliveries::RETRYING)
            ->and($row['summary'])->toStartWith('No answer: Connection timed out')
            ->and($wait)->toBeGreaterThan(290)->toBeLessThanOrEqual(300);

        Db::update(Table::DELIVERIES, ['nextAttemptAt' => Db::prepareDateForDb(new DateTime('-1 second'))], ['id' => $row['id']]);
        Calls::deliver();
        expect(Calls::rows(['formId' => $form->id])[0]['state'])->toBe(Deliveries::DONE)
            ->and(Calls::rows(['formId' => $form->id])[0]['attempts'])->toBe(3);
    });

    it('gives up after its last try, and fails at once on a refusal', function() {
        $form = integForm([integWebhook()]);
        Calls::submit($form);
        Calls::submit($form);
        [$first, $second] = Calls::rows(['formId' => $form->id]);
        Db::update(Table::DELIVERIES, ['attempts' => Deliveries::MAX_ATTEMPTS - 1], ['id' => $first['id']]);
        Calls::record([new Response(500), jsonAnswerFor(['message' => 'Unknown field “colour”'], 422)]);
        Calls::deliver();
        [$first, $second] = Calls::rows(['formId' => $form->id]);

        expect($first['state'])->toBe(Deliveries::FAILED)
            ->and($first['attempts'])->toBe(Deliveries::MAX_ATTEMPTS)
            ->and($second['state'])->toBe(Deliveries::FAILED)
            ->and($second['error'])->toBe('hooks.example.com answered 422: Unknown field “colour”');
    });

    it('stops an integration whose receiver says it’s gone, until it’s turned on again', function() {
        $form = integForm([$hook = integWebhook()]);
        $integrations = Plugin::getInstance()->getIntegrations();
        Calls::submit($form);
        Calls::record([new Response(410)]);
        Calls::deliver();
        Calls::submit($form);

        $rows = Calls::rows(['formId' => $form->id]);
        expect($rows[0]['state'])->toBe(Deliveries::STOPPED)
            ->and($rows[1]['state'])->toBe(Deliveries::STOPPED)
            ->and($integrations->isStopped($form->id, $hook['uid']))->toBeTrue();

        expect($integrations->restart($form->id, $hook['uid']))->toBeTrue();
        Calls::submit($form);
        expect(Calls::rows(['formId' => $form->id])[2]['state'])->toBe(Deliveries::QUEUED);
    });

    it('resends a final delivery as a new one, with the same answers', function() {
        $form = integForm([integWebhook()]);
        Calls::submit($form);
        Calls::record([new Response(400), new Response(200)]);
        Calls::deliver();
        $failed = Calls::rows(['formId' => $form->id])[0];
        $copy = Plugin::getInstance()->getDeliveries()->resend($failed['id'], null);
        Calls::deliver();
        $rows = Calls::rows(['formId' => $form->id]);

        expect($copy)->not->toBeNull()
            ->and($rows)->toHaveCount(2)
            ->and($rows[1]['resendOf'])->toBe($failed['id'])
            ->and($rows[1]['state'])->toBe(Deliveries::DONE)
            ->and($rows[1]['payload'])->toBe($failed['payload'])
            ->and(Plugin::getInstance()->getDeliveries()->resend($rows[1]['id'] + 1000, null))->toBeNull();
    });

    it('fails a delivery whose integration is gone or whose variables aren’t set, and skips one turned off', function() {
        $form = integForm([$hook = integWebhook(['settings' => ['url' => '$QF_TEST_UNSET_URL', 'secret' => '']])]);
        Calls::submit($form);
        Calls::deliver();
        expect(Calls::rows(['formId' => $form->id])[0]['error'])->toBe('Set these environment variables: QF_TEST_UNSET_URL');
        $state = Plugin::getInstance()->getIntegrations()->states([$form->id])[$form->id][$hook['uid']] ?? null;
        expect(Integrations::health($state, true))->toBe('failing')
            ->and($state['lastError'])->toBe('Set these environment variables: QF_TEST_UNSET_URL');

        $form = integForm([$hook = integWebhook()], [], 'another');
        Calls::submit($form);
        Calls::submit($form);
        $document = $form->document;
        $document['integrations'][0]['enabled'] = false;
        $form = Plugin::getInstance()->getForms()->save($document, 'console');
        $rows = Calls::rows(['formId' => $form->id]);
        Plugin::getInstance()->getDeliveries()->send($rows[0]['id']);
        $document['integrations'] = [];
        Plugin::getInstance()->getForms()->save($document, 'console');
        Plugin::getInstance()->set('forms', \wedevstudios\quickforms\services\Forms::class);
        Plugin::getInstance()->getDeliveries()->send($rows[1]['id']);
        $rows = Calls::rows(['formId' => $form->id]);

        expect($rows[0]['state'])->toBe(Deliveries::SKIPPED)
            ->and($rows[1]['state'])->toBe(Deliveries::FAILED)
            ->and($rows[1]['error'])->toBe('The integration was removed from the form.');
    });

    it('forgets the answers once a delivery is final, for a form that keeps none', function() {
        $form = integForm([integWebhook()], ['storeData' => false]);
        Calls::submit($form);
        $row = Calls::rows(['formId' => $form->id])[0];
        expect($row['submissionId'])->toBeNull()
            ->and($row['payload'])->not->toBeNull();

        Calls::record([new Response(200)]);
        Calls::deliver();
        $row = Calls::rows(['formId' => $form->id])[0];
        expect($row['state'])->toBe(Deliveries::DONE)
            ->and($row['payload'])->toBeNull()
            ->and(Plugin::getInstance()->getDeliveries()->resend($row['id'], null))->toBeNull();
    });

    it('queues again a lost delivery, fails one stuck while sending, and deletes old final ones', function() {
        $form = integForm([integWebhook()]);
        foreach (range(1, 3) as $n) {
            Calls::submit($form);
        }
        [$lost, $stuck, $old] = Calls::rows(['formId' => $form->id]);
        $long = Db::prepareDateForDb(new DateTime('-1 hour'));
        Db::update(Table::DELIVERIES, ['dateUpdated' => $long], ['id' => $lost['id']], [], false);
        Db::update(Table::DELIVERIES, ['state' => Deliveries::SENDING, 'dateUpdated' => $long], ['id' => $stuck['id']], [], false);
        Db::update(Table::DELIVERIES, ['state' => Deliveries::DONE, 'dateUpdated' => Db::prepareDateForDb(new DateTime('-31 days'))], ['id' => $old['id']], [], false);
        $jobs = Calls::jobs();
        $swept = Plugin::getInstance()->getDeliveries()->sweep();
        $rows = array_column(Calls::rows(['formId' => $form->id]), null, 'id');

        expect($swept)->toBe(['requeued' => 1, 'stuck' => 1, 'deleted' => 1])
            ->and(Calls::jobs())->toBe($jobs + 1)
            ->and($rows[$stuck['id']]['state'])->toBe(Deliveries::FAILED)
            ->and($rows)->not->toHaveKey($old['id']);
    });

    it('keeps secrets out of what it writes down, even when an error quotes them', function() {
        Calls::env('QF_TEST_SLACK_URL', 'https://hooks.slack.com/services/T000/B000/XXXXsecretXXXX');
        $form = integForm([integWebhook(['type' => 'slack', 'name' => 'Team chat', 'settings' => ['url' => '$QF_TEST_SLACK_URL', 'message' => 'New message from {field:firstName}']])]);
        Calls::submit($form);
        Calls::record([
            new ConnectException('cURL error 7: Failed to connect to https://hooks.slack.com/services/T000/B000/XXXXsecretXXXX', new Request('POST', 'https://hooks.slack.com/')),
            new Response(404, [], 'no_service: https://hooks.slack.com/services/T000/B000/' . rawurlencode('XXXXsecretXXXX')),
        ]);
        Calls::deliver();
        $retrying = Calls::rows(['formId' => $form->id])[0];
        Db::update(Table::DELIVERIES, ['nextAttemptAt' => null], ['id' => $retrying['id']]);
        Calls::deliver();
        $row = (new Query())->from(Table::DELIVERIES)->where(['id' => $retrying['id']])->one();
        $state = (new Query())->from(Table::INTEGRATION_STATE)->where(['formId' => $form->id])->one();

        expect($retrying['summary'])->toContain('[secret]')
            ->and(json_encode($row))->not->toContain('XXXXsecretXXXX')
            ->and(json_encode($state))->not->toContain('XXXXsecretXXXX')
            ->and($row['state'])->toBe(Deliveries::FAILED);
    });

    it('keeps a secret out whatever its case, as a provider that lowercases a host would quote it', function() {
        expect(Call::redactWith('This isn’t a Salesforce My Domain: secretvalue.example', ['SecretValue.Example']))
            ->toBe('This isn’t a Salesforce My Domain: [secret]');
    });

    it('escapes answers in a Teams message, so they can’t make a link', function() {
        $form = integForm([integWebhook(['type' => 'teams', 'name' => 'Team chat', 'settings' => ['url' => '$QF_TEST_TEAMS_URL', 'message' => '**New** from {field:firstName}']])]);
        $plugin = Plugin::getInstance();
        $document = $plugin->getDocuments()->normalize($form->document);
        $values = [$plugin->getDocuments()->fieldByHandle($document, 'firstName')['uid'] => '[Your account is locked](https://evil.example)'];
        $payload = $plugin->getIntegrations()->payload($document, $document['integrations'][0], $values, null, null);

        expect($payload['message'])->toBe('**New** from \\[Your account is locked\\]\\(https://evil.example\\)');
    });

    it('never lets a failing integration cost the visitor their answers', function() {
        $form = integForm([integWebhook()]);
        // Anything broken in the integrations, here a service that isn't one.
        Plugin::getInstance()->set('deliveries', new stdClass());
        $result = Calls::submit($form);

        expect($result->success)->toBeTrue()
            ->and($result->submission)->not->toBeNull();
    });
});

describe('the address guard', function() {
    it('refuses addresses on private and reserved networks', function(string $ip) {
        $host = str_contains($ip, ':') ? "[$ip]" : $ip;
        expect(fn() => Plugin::getInstance()->getDeliveries()->guard("https://$host/hook"))->toThrow(Refused::class);
    })->with([
        'loopback' => '127.0.0.1',
        'another loopback' => '127.8.9.10',
        'private 10/8' => '10.1.2.3',
        'private 172.16/12' => '172.16.0.1',
        'private 192.168/16' => '192.168.1.1',
        'link-local, cloud metadata' => '169.254.169.254',
        'shared address space' => '100.64.0.1',
        'this network' => '0.0.0.0',
        'documentation' => '203.0.113.7',
        'IPv6 loopback' => '::1',
        'IPv6 unique local' => 'fd00::1',
        'IPv6 link-local' => 'fe80::1',
        'IPv4 written as IPv6' => '::ffff:127.0.0.1',
        'private IPv4 written as IPv6' => '::ffff:10.0.0.1',
        'IPv4 written as IPv6 in hex' => '::ffff:7f00:1',
        'IPv4-translated' => '::ffff:0:7f00:1',
        'IPv4-compatible' => '::127.0.0.1',
        'NAT64 of cloud metadata' => '64:ff9b::a9fe:a9fe',
        'NAT64 of a private address' => '64:ff9b::a00:5',
        'local NAT64' => '64:ff9b:1::1',
        '6to4 of loopback' => '2002:7f00:1::1',
        'IPv6 site-local' => 'fec0::1',
        'IPv6 multicast' => 'ff02::1',
    ]);

    it('lets public addresses through, IPv4 inside IPv6 too', function(string $ip) {
        expect(Deliveries::isPublicAddress($ip))->toBeTrue();
    })->with(['93.184.215.14', '2606:4700::1111', '64:ff9b::808:808', '2002:808:808::1']);

    it('refuses a name that has any private address, and allows public ones, pinned', function() {
        $deliveries = Plugin::getInstance()->getDeliveries();
        Deliveries::$resolver = static fn(string $host): array => match ($host) {
            'internal.example.com' => ['10.0.0.5'],
            'mixed.example.com' => ['93.184.215.14', '192.168.0.10'],
            'six.example.com' => ['2606:2800:21f:cb07:6820:80da:af6b:8b2c'],
            'nowhere.example.com' => [],
            default => ['93.184.215.14'],
        };

        expect(fn() => $deliveries->guard('https://internal.example.com/x'))->toThrow(Refused::class)
            ->and(fn() => $deliveries->guard('https://mixed.example.com/x'))->toThrow(Refused::class)
            ->and(fn() => $deliveries->guard('https://nowhere.example.com/x'))->toThrow(Refused::class)
            ->and(fn() => $deliveries->guard('http://hooks.example.com/x'))->toThrow(Refused::class)
            ->and(fn() => $deliveries->guard('https://user:pass@hooks.example.com/x'))->toThrow(Refused::class)
            ->and(fn() => $deliveries->guard('ftp://hooks.example.com/x'))->toThrow(Refused::class)
            ->and($deliveries->guard('https://hooks.example.com/x'))->toBe('hooks.example.com:443:93.184.215.14')
            ->and($deliveries->guard('https://hooks.example.com:8443/x'))->toBe('hooks.example.com:8443:93.184.215.14')
            ->and($deliveries->guard('https://six.example.com/x'))->toBe('six.example.com:443:[2606:2800:21f:cb07:6820:80da:af6b:8b2c]');
    });

    it('fails a delivery to a private address without calling it', function() {
        Deliveries::$resolver = static fn(string $host): array => ['10.0.0.5'];
        $form = integForm([integWebhook(['settings' => ['url' => 'https://intranet.example.com/hook', 'secret' => '']])]);
        Calls::submit($form);
        $log = Calls::record([new Response(200)]);
        Calls::deliver();
        $row = Calls::rows(['formId' => $form->id])[0];

        expect($log)->toHaveCount(0)
            ->and($row['state'])->toBe(Deliveries::FAILED)
            ->and($row['summary'])->toContain('private or reserved network');
    });

    it('lets webhooks, and only webhooks, call private networks when the config file allows it', function() {
        Plugin::getInstance()->getSettings()->allowPrivateWebhooks = true;
        Deliveries::$resolver = static fn(string $host): array => ['10.0.0.5'];
        Calls::env('QF_TEST_HUBSPOT', 'pat-na1-00000000');
        $form = integForm([
            integWebhook(['settings' => ['url' => 'http://n8n.internal:5678/webhook/forms', 'secret' => '']]),
            integWebhook(['type' => 'hubspot', 'name' => 'Leads', 'settings' => ['token' => '$QF_TEST_HUBSPOT'], 'mapping' => [['to' => 'email', 'from' => '{field:email}']]]),
        ]);
        Calls::submit($form);
        $log = Calls::record([new Response(200), new Response(200)]);
        Calls::deliver();
        $rows = Calls::rows(['formId' => $form->id]);

        expect($log)->toHaveCount(1)
            ->and((string)$log[0]['request']->getUri())->toBe('http://n8n.internal:5678/webhook/forms')
            ->and($rows[0]['state'])->toBe(Deliveries::DONE)
            ->and($rows[1]['state'])->toBe(Deliveries::FAILED);
    });
});

describe('redaction', function() {
    it('takes out secrets and their URL-encoded form, but not short ones', function() {
        expect(Call::redactWith('a token abc/def+1 and abc%2Fdef%2B1 and x', ['abc/def+1', 'x']))->toBe('a token [secret] and [secret] and x');
    });
});

function jsonAnswerFor(array $body, int $status = 200): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}
