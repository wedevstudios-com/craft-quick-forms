<?php

use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\integrations\providers\GoogleSheets;
use wedevstudios\quickforms\integrations\providers\Notion;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Deliveries;
use wedevstudios\quickforms\tests\Support\Calls;
use wedevstudios\quickforms\tests\Support\CapturedMail;
use wedevstudios\quickforms\tests\Support\CraftApp;
use wedevstudios\quickforms\tests\Support\Forms;

/*
 * Each integration against recorded answers: the requests it must send for the contact form's answers, and what it
 * makes of the answers its service documents, written in tests/fixtures/integrations. No account is connected and
 * nothing leaves the machine. Then the integrations that create entries and users, against Craft itself.
 */

beforeEach(function() {
    Deliveries::$resolver = static fn(string $host): array => ['93.184.215.14'];
});

/** @return array<string, array{0: string, 1: int}> Each fixture's cases, by name */
function provCases(): array
{
    $cases = [];
    foreach (glob(dirname(__DIR__) . '/fixtures/integrations/*.json') ?: [] as $file) {
        $fixture = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $index => $case) {
            $cases[basename($file, '.json') . ': ' . $case['name']] = [basename($file), $index];
        }
    }

    return $cases;
}

/**
 * A service account's key, made for the test run: Google's own format, with a key nobody else has.
 */
function provServiceAccount(): string
{
    static $json = null;
    if ($json === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $json = json_encode([
            'type' => 'service_account',
            'project_id' => 'quick-forms-test',
            'private_key_id' => '0123456789abcdef0123456789abcdef01234567',
            'private_key' => $pem,
            'client_email' => 'forms@quick-forms-test.iam.gserviceaccount.com',
            'client_id' => '100000000000000000000',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    return $json;
}

function provResponse(array $answer): Response
{
    $headers = $answer['headers'] ?? [];
    if (array_key_exists('body', $answer)) {
        return new Response($answer['status'], $headers + ['Content-Type' => 'application/json'], json_encode($answer['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    return new Response($answer['status'], $headers, $answer['text'] ?? '');
}

/** The expected value with each `*` replaced by what was sent there. */
function provFill(mixed $expected, mixed $actual): mixed
{
    if ($expected === '*') {
        return $actual;
    }
    if (is_array($expected) && is_array($actual)) {
        foreach ($expected as $key => $value) {
            if (array_key_exists($key, $actual)) {
                $expected[$key] = provFill($value, $actual[$key]);
            }
        }
    }

    return $expected;
}

/** Objects' keys in order, so two values compare exactly, types included, whatever order the keys were written in. */
function provSorted(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    $value = array_map(provSorted(...), $value);
    if (!array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

function provExpectRequest(array $expected, RequestInterface $request, string $where): void
{
    expect($request->getMethod())->toBe($expected['method'], "$where: method")
        ->and((string)$request->getUri())->toBe($expected['url'], "$where: address");
    foreach ($expected['headers'] ?? [] as $name => $value) {
        expect($request->getHeaderLine($name))->toBe($value === '*' && $request->hasHeader($name) ? $request->getHeaderLine($name) : $value, "$where: header $name");
    }
    $body = (string)$request->getBody();
    if (array_key_exists('json', $expected)) {
        $sent = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        expect(provSorted($sent))->toBe(provSorted(provFill($expected['json'], $sent)), "$where: JSON body");
    }
    if (array_key_exists('form', $expected)) {
        parse_str($body, $sent);
        expect($request->getHeaderLine('Content-Type'))->toBe('application/x-www-form-urlencoded', "$where: form type")
            ->and(provSorted($sent))->toBe(provSorted(provFill($expected['form'], $sent)), "$where: form body");
    }
}

it('passes against its recorded answers', function(string $file, int $index) {
    $fixture = json_decode((string)file_get_contents(dirname(__DIR__) . "/fixtures/integrations/$file"), true, 512, JSON_THROW_ON_ERROR);
    $case = $fixture['cases'][$index];
    $secrets = [];
    foreach ($fixture['env'] ?? [] as $name => $value) {
        $value = $value === '@service-account' ? provServiceAccount() : $value;
        Calls::env($name, $value);
        $secrets[] = $value;
    }
    $document = Forms::contact();
    $document['integrations'] = [[
        'uid' => StringHelper::UUID(),
        'name' => 'Under test',
        'enabled' => true,
        'type' => $fixture['provider'],
        'settings' => [...$fixture['settings'], ...($case['settings'] ?? [])],
        'mapping' => $case['mapping'] ?? $fixture['mapping'] ?? [],
        'when' => null,
    ]];
    expect(Plugin::getInstance()->getDocuments()->check($document))->toBe([]);
    $form = Plugin::getInstance()->getForms()->save($document, 'console');
    expect(Calls::submit($form)->success)->toBeTrue();

    foreach ($case['attempts'] as $n => $attempt) {
        $log = Calls::record(array_map(provResponse(...), array_column($attempt['exchanges'], 'response')));
        Db::update(Table::DELIVERIES, ['nextAttemptAt' => null], ['formId' => $form->id]);
        Calls::deliver();
        $row = Calls::rows(['formId' => $form->id])[0];

        expect(count($log))->toBe(count($attempt['exchanges']), "attempt $n: requests sent (state {$row['state']}, {$row['summary']})");
        foreach ($attempt['exchanges'] as $e => $exchange) {
            provExpectRequest($exchange['request'], $log[$e]['request'], "attempt $n, request $e");
        }
        expect($row['state'])->toBe($attempt['state'], "attempt $n: state ({$row['summary']})");
        if (isset($attempt['summary'])) {
            expect($row['summary'])->toBe($attempt['summary']);
        }
        if (isset($attempt['progress'])) {
            expect($row['progress'])->toBe($attempt['progress']);
        }
    }

    // Nothing written down holds a secret.
    $written = json_encode((new Query())->from(Table::DELIVERIES)->where(['formId' => $form->id])->all())
        . json_encode((new Query())->from(Table::INTEGRATION_STATE)->where(['formId' => $form->id])->all())
        . json_encode(Plugin::getInstance()->getForms()->getById($form->id)->document)
        . Plugin::getInstance()->getFormFiles()->export($form);
    foreach ($secrets as $secret) {
        expect(str_contains($written, $secret))->toBeFalse('A secret was written down.')
            ->and(str_contains($written, rawurlencode($secret)))->toBeFalse('A secret was written down.');
    }
})->with(provCases());

it('has recorded answers for every integration that calls a service', function() {
    $recorded = array_map(static fn(string $file): string => basename($file, '.json'), glob(dirname(__DIR__) . '/fixtures/integrations/*.json') ?: []);
    $calling = array_keys(array_filter(
        Plugin::getInstance()->getIntegrations()->providers(),
        static fn($provider): bool => !in_array($provider->handle(), ['webhook', 'entry', 'user'], true),
    ));
    sort($recorded);
    sort($calling);

    expect($recorded)->toBe($calling);
});

it('signs the service account’s request for a token as Google asks', function() {
    $key = GoogleSheets::serviceAccount(base64_encode(provServiceAccount()));
    $jwt = GoogleSheets::assertion($key['client_email'], $key['private_key'], 1767088800);
    [$header, $claims, $signature] = explode('.', $jwt);
    $decode = static fn(string $part): string => base64_decode(strtr($part, '-_', '+/'), true);
    $public = openssl_pkey_get_details(openssl_pkey_get_private($key['private_key']))['key'];

    expect(json_decode($decode($header), true))->toBe(['alg' => 'RS256', 'typ' => 'JWT'])
        ->and(json_decode($decode($claims), true))->toBe([
            'iss' => 'forms@quick-forms-test.iam.gserviceaccount.com',
            'scope' => 'https://www.googleapis.com/auth/spreadsheets',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => 1767088800,
            'exp' => 1767092400,
        ])
        ->and(openssl_verify("$header.$claims", $decode($signature), $public, OPENSSL_ALGO_SHA256))->toBe(1)
        ->and(GoogleSheets::serviceAccount('not a key'))->toBeNull();
});

it('writes each kind of Notion property as Notion takes it', function() {
    expect(Notion::property('number', '12.5'))->toBe(['number' => 12.5])
        ->and(Notion::property('number', 'twelve'))->toBeNull()
        ->and(Notion::property('checkbox', 'no'))->toBe(['checkbox' => false])
        ->and(Notion::property('checkbox', 'Yes'))->toBe(['checkbox' => true])
        ->and(Notion::property('multi_select', 'sales, support'))->toBe(['multi_select' => [['name' => 'sales'], ['name' => 'support']]])
        ->and(Notion::property('date', '2026-12-26'))->toBe(['date' => ['start' => '2026-12-26']])
        ->and(Notion::property('email', ''))->toBeNull()
        ->and(Notion::property('relation', 'x'))->toBeNull()
        ->and(Notion::property('rich_text', str_repeat('a', 2001))['rich_text'])->toHaveCount(2);
});

describe('creating entries and users', function() {
    it('creates a disabled entry from the answers, once', function() {
        $section = Craft::$app->getEntries()->getSectionByHandle('qfNews');
        $type = $section->getEntryTypes()[0];
        $document = Forms::contact();
        $document['integrations'] = [[
            'uid' => StringHelper::UUID(), 'name' => 'News tips', 'enabled' => true, 'type' => 'entry',
            'settings' => ['section' => $section->uid, 'entryType' => $type->uid, 'enabled' => false],
            'mapping' => [['to' => 'title', 'from' => 'Tip from {field:firstName}'], ['to' => 'qfSummary', 'from' => '{field:message}']],
            'when' => null,
        ]];
        expect(Plugin::getInstance()->getDocuments()->check($document))->toBe([]);
        $form = Plugin::getInstance()->getForms()->save($document, 'console');
        Calls::submit($form);
        Calls::record([]);
        Calls::deliver();
        $row = Calls::rows(['formId' => $form->id])[0];
        $entry = Entry::find()->id($row['progress']['entryId'] ?? 0)->status(null)->one();

        expect($row['state'])->toBe(Deliveries::DONE)
            ->and($row['summary'])->toBe('Entry “Tip from Ada” created')
            ->and($entry)->not->toBeNull()
            ->and($entry->enabled)->toBeFalse()
            ->and((int)$entry->sectionId)->toBe((int)$section->id)
            ->and($entry->getFieldValue('qfSummary'))->toBe('Hello there.');

        // Sent again, it doesn't make a second entry.
        Db::update(Table::DELIVERIES, ['state' => Deliveries::RETRYING, 'nextAttemptAt' => null], ['id' => $row['id']]);
        Calls::deliver();
        expect((int)Entry::find()->sectionId($section->id)->title('Tip from Ada')->status(null)->count())->toBe(1);
    });

    it('refuses a section or entry type that doesn’t exist, and a field the entry type doesn’t have', function() {
        $section = Craft::$app->getEntries()->getSectionByHandle('qfNews');
        $other = Craft::$app->getEntries()->getSectionByHandle('qfEvents');
        $with = static function(array $settings, array $mapping = []) use ($section): array {
            $document = Forms::contact();
            $document['integrations'] = [[
                'uid' => StringHelper::UUID(), 'name' => 'News tips', 'enabled' => true, 'type' => 'entry',
                'settings' => $settings + ['section' => $section->uid, 'entryType' => $section->getEntryTypes()[0]->uid, 'enabled' => false],
                'mapping' => [['to' => 'title', 'from' => 'Tip'], ...$mapping], 'when' => null,
            ]];

            return $document;
        };
        $documents = Plugin::getInstance()->getDocuments();

        expect($documents->check($with(['section' => StringHelper::UUID()])))->toHaveKey('integrations.0.settings.section')
            ->and($documents->check($with(['entryType' => $other->getEntryTypes()[0]->uid])))->toHaveKey('integrations.0.settings.entryType');

        $form = Plugin::getInstance()->getForms()->save($with([], [['to' => 'qfNope', 'from' => 'x']]), 'console');
        Calls::submit($form);
        Calls::deliver();
        expect(Calls::rows(['formId' => $form->id])[0]['summary'])->toBe('The entry type has no field “qfNope”.');
    });

    it('registers a pending user in the groups chosen and sends Craft’s activation email, and leaves an existing one alone', function() {
        $group = Craft::$app->getUserGroups()->getGroupByHandle('qfReviewers');
        $document = Forms::contact();
        $document['integrations'] = [[
            'uid' => StringHelper::UUID(), 'name' => 'Members', 'enabled' => true, 'type' => 'user',
            'settings' => ['groups' => $group->uid, 'activate' => true],
            'mapping' => [['to' => 'email', 'from' => '{field:email}'], ['to' => 'firstName', 'from' => '{field:firstName}'], ['to' => 'lastName', 'from' => '{field:lastName}']],
            'when' => null,
        ]];
        $form = Plugin::getInstance()->getForms()->save($document, 'console');
        Calls::submit($form, ['email' => 'grace@example.com', 'firstName' => 'Grace']);
        Calls::submit($form, ['email' => 'grace@example.com', 'firstName' => 'Grace']);
        // Craft 6 queues its activation email as a notification.
        $notifications = CraftApp::isCraft6() ? \Illuminate\Support\Facades\Notification::getFacadeRoot() : null;
        $fake = CraftApp::isCraft6() ? \Illuminate\Support\Facades\Notification::fake() : null;
        try {
            Calls::deliver();
        } finally {
            if ($notifications !== null) {
                \Illuminate\Support\Facades\Notification::swap($notifications);
            }
        }
        [$first, $second] = Calls::rows(['formId' => $form->id]);
        $user = User::find()->email('grace@example.com')->status(null)->one();
        if ($fake !== null) {
            $fake->assertSentTimes(\CraftCms\Cms\User\Notifications\ActivationNotification::class, 1);
        } else {
            expect(CapturedMail::addresses(CapturedMail::only()->getTo()))->toBe(['grace@example.com']);
        }

        expect($first['summary'])->toBe('User registered; activation email sent')
            ->and($second['summary'])->toBe('This address already has an account; nothing was changed.')
            ->and($user)->not->toBeNull()
            ->and($user->pending)->toBeTrue()
            ->and($user->admin)->toBeFalse()
            ->and($user->firstName)->toBe('Grace')
            ->and(array_map(static fn($g): string => $g->handle, $user->getGroups()))->toBe(['qfReviewers']);
    });
});
