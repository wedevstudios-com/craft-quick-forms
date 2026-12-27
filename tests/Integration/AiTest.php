<?php

use craft\db\Query;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickforms\ai\Generator;
use wedevstudios\quickforms\ai\HttpGenerator;
use wedevstudios\quickforms\ai\Outline;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\errors\AiException;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Ai;
use wedevstudios\quickforms\services\Encryption;
use wedevstudios\quickforms\tests\Support\Calls;
use wedevstudios\quickforms\tests\Support\FakeGenerator;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * AI: nothing goes to a provider until an admin turns it on, only the fields a form lists go, never encrypted ones,
 * nothing is saved without someone accepting it, and the limits hold.
 */

function aiService(): Ai
{
    return Plugin::getInstance()->getAi();
}

/** Turns AI on with a fake service, and signs in someone who may use it. */
function fakeAi(array $answers = [], array $reads = Generator::IMAGE_TYPES): FakeGenerator
{
    Plugin::getInstance()->getSettings()->aiEnabled = true;
    $fake = new FakeGenerator($answers, $reads);
    aiService()->generator = $fake;

    return $fake;
}

function aiUser(string ...$permissions): craft\elements\User
{
    $user = savedUserWith('qf-ai-' . bin2hex(random_bytes(3)), 'accessCp', 'accessPlugin-quick-forms', Permissions::USE_AI, ...$permissions);
    Craft::$app->getUser()->setIdentity($user);

    return $user;
}

/** Sends the contact form as a visitor would. */
function aiPost(Form $form, array $answers = []): wedevstudios\quickforms\models\SubmitResult
{
    return Plugin::getInstance()->getSubmit()->submit($form, $answers + [
        'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.com', 'topic' => 'support',
        'message' => 'My order hasn’t come.', 'agree' => '1',
        'qf' => Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
}

/** An encryption key of the test's own, for as long as the test runs. */
function aiEncryptionKey(?string $key): void
{
    if ($key === null) {
        unset($_SERVER['QF_TEST_ENCRYPTION_KEY'], $_ENV['QF_TEST_ENCRYPTION_KEY']);
        putenv('QF_TEST_ENCRYPTION_KEY');
    } else {
        $_SERVER['QF_TEST_ENCRYPTION_KEY'] = $_ENV['QF_TEST_ENCRYPTION_KEY'] = $key;
        putenv("QF_TEST_ENCRYPTION_KEY=$key");
        Plugin::getInstance()->getSettings()->encryptionKey = '$QF_TEST_ENCRYPTION_KEY';
    }
    Plugin::getInstance()->getEncryption()->reset();
}

/** An outline as AI would answer with it. */
function aiOutline(array $fields, string $name = 'Class booking', string $note = 'Done.'): array
{
    return ['name' => $name, 'pages' => [['label' => 'Booking', 'fields' => array_map(static fn(array $field): array => $field + [
        'required' => false, 'instructions' => '', 'options' => [], 'text' => '',
    ], $fields)]], 'note' => $note];
}

beforeEach(function() {
    Plugin::getInstance()->set('ai', Ai::class);
    Plugin::getInstance()->getSettings()->aiEnabled = false;
});

afterEach(function() {
    aiEncryptionKey(null);
});

it('asks no provider anything until an admin turns AI on, nor for people without the permission', function() {
    $log = Calls::record([]);
    $form = Forms::save('contact', ['settings' => ['submitLabel' => 'Send', 'aiFields' => 'message', 'aiSpam' => true]]);
    $user = aiUser(Permissions::CREATE_FORMS, Permissions::EDIT_FORMS, Permissions::VIEW_SUBMISSIONS);
    $fake = new FakeGenerator([['spam' => true, 'category' => 'none', 'reason' => '']]);
    aiService()->generator = $fake;

    $refusals = [];
    foreach ([
        fn() => aiService()->draft('A booking form', null, $user, 'Booking', 'booking'),
        fn() => aiService()->change($form->document, 'Add a phone field', $user),
        fn() => aiService()->translate(['a' => 'Send'], 'de', $user),
        fn() => aiService()->summarize($form, 'message', $user),
    ] as $call) {
        try {
            $call();
        } catch (AiException $e) {
            $refusals[] = $e->reason;
        }
    }
    expect($refusals)->toBe([AiException::OFF, AiException::OFF, AiException::OFF, AiException::OFF])
        ->and(aiPost($form)->submission)->not->toBeNull()
        ->and($fake->asked)->toBe([])
        ->and(aiService()->isFor($user))->toBeFalse();

    // On, the real service with no key asks nobody either; and without "Use AI", nobody may.
    Plugin::getInstance()->getSettings()->aiEnabled = true;
    aiService()->generator = null;
    expect(aiService()->problem())->not->toBeNull()
        ->and(aiPost($form)->submission)->not->toBeNull()
        ->and(count($log))->toBe(0);
    aiService()->generator = $fake;
    $other = savedUserWith('qf-ai-none', 'accessCp', 'accessPlugin-quick-forms', Permissions::CREATE_FORMS);
    expect(fn() => aiService()->draft('A booking form', null, $other, 'Booking', 'booking'))->toThrow(AiException::class)
        ->and($fake->asked)->toBe([]);
});

it('sends a provider only the fields on the form’s list, and never encrypted fields', function() {
    aiEncryptionKey(Encryption::newKey());
    $document = Forms::contact('contact', ['settings' => ['submitLabel' => 'Send', 'aiFields' => 'firstName, email, message, nope', 'aiSpam' => true]]);
    // The message, in the fourth row.
    $document['pages'][0]['rows'][3]['fields'][0]['settings']['encrypt'] = true;
    $document['settings']['aiFields'] = 'firstName, email, message';
    $form = Plugin::getInstance()->getForms()->save($document, 'console');
    $fake = fakeAi([['spam' => false, 'category' => 'none', 'reason' => '']]);

    expect(aiPost($form)->submission)->not->toBeNull()
        ->and($fake->asked)->toHaveCount(1);
    $material = $fake->asked[0]['material'];
    expect($material)->toContain('First name: Ada')
        ->and($material)->toContain('ada@example.com')
        ->and($material)->not->toContain('Lovelace')
        ->and($material)->not->toContain('order')
        ->and($material)->not->toContain('support')
        ->and(array_keys(aiService()->allowedFields($form->document)))->toBe(['firstName', 'email']);

    // Summaries too: an encrypted field or one off the list sends nothing.
    $user = aiUser(Permissions::VIEW_SUBMISSIONS);
    foreach (['message', 'lastName'] as $handle) {
        expect(fn() => aiService()->summarize($form, $handle, $user))->toThrow(AiException::class);
    }
    expect($fake->asked)->toHaveCount(1)
        // A form can't list a field that isn't there.
        ->and(Plugin::getInstance()->getDocuments()->check(['settings' => ['aiFields' => 'nope'] + $document['settings']] + $document))->toHaveKey('settings.aiFields');
});

it('puts a post AI calls spam in the spam folder, and sorts posts into categories it never takes from the browser', function() {
    $document = Forms::contact('contact', ['settings' => ['submitLabel' => 'Send', 'aiFields' => 'message', 'aiSpam' => true, 'aiRouteField' => 'team', 'aiRouteCategories' => 'Sales, Support']]);
    $document['pages'][0]['rows'][] = ['uid' => craft\helpers\StringHelper::UUID(), 'fields' => [Forms::field('hidden', 'team', 'Team')]];
    $form = Plugin::getInstance()->getForms()->save($document, 'console');
    $team = Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, 'team')['uid'];
    $fake = fakeAi([
        ['spam' => true, 'category' => 'none', 'reason' => 'Advertising'],
        ['spam' => false, 'category' => 'Support', 'reason' => ''],
        new AiException(AiException::BUSY),
        ['spam' => false, 'category' => 'Made up', 'reason' => ''],
    ]);

    $caught = aiPost($form);
    $row = (new Query())->from(Table::SPAM)->where(['formId' => $form->id])->one();
    expect($caught->submission)->toBeNull()
        ->and($row)->not->toBeFalse()
        ->and(json_decode($row['reasons'], true)[0])->toEqual(['reason' => 'ai', 'detail' => 'Advertising'])
        ->and($fake->asked[0]['schema']['properties']['category']['enum'])->toBe(['Sales', 'Support', Ai::NO_CATEGORY]);

    expect(aiPost($form, ['team' => 'Sales'])->submission->getAnswers()[$team] ?? null)->toBe('Support')
        // No answer from AI: the post goes through, without the category the browser sent.
        ->and(aiPost($form, ['team' => 'Sales'])->submission->getAnswers()[$team] ?? '')->toBe('')
        ->and(aiPost($form)->submission->getAnswers()[$team] ?? '')->toBe('')
        ->and(Plugin::getInstance()->getDocuments()->check(['settings' => ['aiRouteField' => 'message'] + $document['settings']] + $document))->toHaveKey('settings.aiRouteField');
});

it('drafts a form from a description and a picture, and saves nothing until it’s accepted', function() {
    $user = aiUser(Permissions::CREATE_FORMS);
    $fake = fakeAi([aiOutline([
        ['type' => 'text', 'handle' => 'your name!', 'label' => 'Your name', 'required' => true],
        ['type' => 'radios', 'handle' => 'class', 'label' => 'Class', 'options' => ['Bread', 'Pasta', 'Bread', ' ']],
        ['type' => 'email', 'handle' => 'email', 'label' => 'Email', 'required' => true],
        ['type' => 'other', 'handle' => 'payment', 'label' => 'Pay'],
        ['type' => 'consent', 'handle' => 'agree', 'label' => 'Privacy', 'text' => 'I agree.', 'required' => true],
    ])]);
    $forms = (new Query())->from(Table::FORMS)->count();

    $draft = aiService()->draft('A booking form for cooking classes', ['type' => 'image/png', 'data' => 'PNG'], $user, 'Booking', 'booking');
    $fields = array_values(Plugin::getInstance()->getDocuments()->fieldsOf($draft['document']));
    expect((new Query())->from(Table::FORMS)->count())->toBe($forms)
        ->and(Plugin::getInstance()->getDocuments()->check($draft['document']))->toBe([])
        ->and($draft['document']['handle'])->toBe('booking')
        // The name the person gave stays.
        ->and($draft['document']['name'])->toBe('Booking')
        ->and($draft['note'])->toBe('Done.')
        ->and(array_column($fields, 'handle'))->toBe(['yourName', 'class', 'email', 'agree'])
        ->and(array_column($fields[1]['settings']['options'], 'label'))->toBe(['Bread', 'Pasta'])
        ->and($fields[3]['settings']['text'])->toBe('I agree.')
        ->and($fake->asked[0]['files'])->toBe([['type' => 'image/png', 'data' => 'PNG']])
        ->and($fake->asked[0]['material'])->toContain('cooking classes');

    // A PDF the provider can't read goes nowhere.
    expect(fn() => aiService()->draft('', ['type' => Generator::PDF, 'data' => '%PDF'], $user, 'Booking', 'booking'))->toThrow(AiException::class)
        ->and($fake->asked)->toHaveCount(1);
});

it('saves an accepted draft as a new form, never over one that has its UID', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    try {
        $target = Forms::save('target');
        asUser([Permissions::VIEW_FORMS, Permissions::CREATE_FORMS, Permissions::USE_AI], function(string $name) use ($target) {
            $document = Plugin::getInstance()->getDocuments()->blank('Mine', 'mine');
            $document['uid'] = $target->uid;
            $response = Web::cp($name, 'actions/quick-forms/ai/create', form: ['document' => json_encode($document), 'retention' => '1'], headers: ['Accept' => 'application/json']);
            $kept = Plugin::getInstance()->getForms()->getByUid($target->uid, true);
            $mine = Plugin::getInstance()->getForms()->getByHandle('mine');

            expect($response->getStatusCode())->toBe(200)
                ->and($kept->version)->toBe($target->version)
                ->and($kept->document['settings']['retentionDays'])->toBe($target->document['settings']['retentionDays'])
                ->and($mine)->not->toBeNull()
                ->and($mine->uid)->not->toBe($target->uid);
        });
    } finally {
        Forms::removeAll();
    }
});

it('changes a form as asked, keeping the fields it keeps, and says what changes', function() {
    $form = Forms::save('contact');
    $user = aiUser(Permissions::EDIT_FORMS);
    $outline = Outline::of($form->document);
    $fields = $outline['pages'][0]['fields'];
    $fields = array_values(array_filter($fields, static fn(array $field): bool => $field['handle'] !== 'lastName'));
    array_splice($fields, 2, 0, [['type' => 'phone', 'handle' => 'phone', 'label' => 'Phone', 'required' => false, 'instructions' => '', 'options' => [], 'text' => '']]);
    foreach ($fields as &$field) {
        if ($field['handle'] === 'topic') {
            $field['options'] = ['Support', 'Billing'];
        }
    }
    unset($field);
    $fake = fakeAi([['name' => $outline['name'], 'pages' => [['label' => $outline['pages'][0]['label'], 'fields' => $fields]], 'note' => ''], aiOutline([])]);

    $result = aiService()->change($form->document, 'Add a phone number and remove the last name', $user);
    $before = Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, 'topic');
    $after = Plugin::getInstance()->getDocuments()->fieldByHandle($result['document'], 'topic');
    expect(Plugin::getInstance()->getDocuments()->fieldByHandle($result['document'], 'email')['uid'])
        ->toBe(Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, 'email')['uid'])
        ->and($after['uid'])->toBe($before['uid'])
        // Choices that stay keep their values, so answers given before still match.
        ->and($after['settings']['options'][0])->toBe(['label' => 'Support', 'value' => 'support', 'selected' => false])
        ->and(Plugin::getInstance()->getDocuments()->fieldByHandle($result['document'], 'lastName'))->toBeNull()
        ->and($result['changes'])->toContain('Adds “Phone”')
        ->and($result['changes'])->toContain('Changes “Topic”')
        ->and(implode(' ', $result['changes']))->toContain('Removes “Last name”')
        ->and($fake->asked[0]['material'])->toContain('"handle":"lastName"')
        // Nothing saved.
        ->and(Plugin::getInstance()->getForms()->getById($form->id)->version)->toBe($form->version);

    // An answer with no fields isn't a form.
    expect(fn() => aiService()->change($form->document, 'Remove everything', $user))->toThrow(AiException::class);
});

it('translates a form’s texts, but none that lost a placeholder', function() {
    $user = aiUser(Permissions::EDIT_FORMS);
    fakeAi([['texts' => [
        ['key' => 'a', 'text' => 'Hallo'],
        ['key' => 'b', 'text' => 'Senden'],
        ['key' => 'c', 'text' => 'Danke, {firstName}!'],
        ['key' => 'zzz', 'text' => 'Erfunden'],
    ]]]);

    expect(aiService()->translate(['a' => 'Hello {firstName}', 'b' => 'Send', 'c' => 'Thanks, {firstName}!', 'd' => ''], 'de', $user))
        ->toBe(['b' => 'Senden', 'c' => 'Danke, {firstName}!']);
});

it('sums up written answers only once enough people have answered', function() {
    Plugin::getInstance()->getSettings()->aiSummaryMinimum = 3;
    $form = Forms::save('contact', ['settings' => ['submitLabel' => 'Send', 'aiFields' => 'message']]);
    $user = aiUser(Permissions::VIEW_SUBMISSIONS);
    $fake = fakeAi([['summary' => 'People wait for orders.', 'points' => ['Late orders (3)', '']]]);
    aiPost($form, ['message' => 'Where is my order?']);
    aiPost($form, ['message' => 'Order late again.']);

    expect(fn() => aiService()->summarize($form, 'message', $user))->toThrow(AiException::class);
    aiPost($form, ['message' => 'Still no parcel.']);
    $summary = aiService()->summarize($form, 'message', $user);
    expect($summary)->toBe(['summary' => 'People wait for orders.', 'points' => ['Late orders (3)'], 'count' => 3])
        ->and($fake->asked[0]['material'])->toContain('Still no parcel.')
        ->and($fake->asked[0]['material'])->not->toContain('ada@example.com');
});

it('keeps to each user’s daily limit and each site’s monthly limit, and doesn’t count what got no answer', function() {
    Plugin::getInstance()->getSettings()->aiUserLimit = 2;
    $user = aiUser(Permissions::EDIT_FORMS);
    $answer = ['texts' => [['key' => 'a', 'text' => 'Senden']]];
    fakeAi([new AiException(AiException::BUSY), $answer, $answer, $answer]);
    $reasons = [];
    for ($i = 0; $i < 4; $i++) {
        try {
            aiService()->translate(['a' => 'Send'], 'de', $user);
            $reasons[] = 'ok';
        } catch (AiException $e) {
            $reasons[] = $e->reason;
        }
    }
    expect($reasons)->toBe([AiException::BUSY, 'ok', 'ok', AiException::USER_LIMIT])
        ->and(aiService()->usage((int)Craft::$app->getSites()->getPrimarySite()->id, (int)$user->id)['user'])->toBe(2);

    Plugin::getInstance()->getSettings()->aiSiteLimit = 2;
    $other = aiUser(Permissions::EDIT_FORMS);
    expect(fn() => aiService()->translate(['a' => 'Send'], 'de', $other))->toThrow(AiException::class, 'site-limit');
});

it('asks each service as its API expects, with the key from the environment, and only public addresses', function() {
    $_SERVER['QF_TEST_AI_KEY'] = 'test-key';
    putenv('QF_TEST_AI_KEY=test-key');
    $settings = Plugin::getInstance()->getSettings();
    $settings->aiKey = '$QF_TEST_AI_KEY';
    $settings->aiModel = 'model-1';
    $schema = ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok'], 'additionalProperties' => false];
    $png = ['type' => 'image/png', 'data' => 'PNG'];
    $pdf = ['type' => Generator::PDF, 'data' => '%PDF'];
    $json = static fn(array $body, int $status = 200): Response => new Response($status, ['Content-Type' => 'application/json'], json_encode($body));

    $settings->aiProvider = HttpGenerator::OPENAI;
    $log = Calls::record([$json(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"ok":true}']]]], 'usage' => ['input_tokens' => 5, 'output_tokens' => 2]])]);
    $answer = (new HttpGenerator($settings))->ask(Generator::BUILD, 'Do it.', 'Material', $schema, [$png, $pdf]);
    $request = $log[0]['request'];
    $body = json_decode((string)$request->getBody(), true);
    expect($answer->data)->toBe(['ok' => true])
        ->and($answer->inputTokens)->toBe(5)
        ->and((string)$request->getUri())->toBe('https://api.openai.com/v1/responses')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-key')
        ->and($body['store'])->toBeFalse()
        ->and($body['text']['format']['strict'])->toBeTrue()
        ->and(array_column($body['input'][0]['content'], 'type'))->toBe(['input_image', 'input_file', 'input_text'])
        ->and($body['input'][0]['content'][0]['image_url'])->toBe('data:image/png;base64,' . base64_encode('PNG'));

    $settings->aiProvider = HttpGenerator::GEMINI;
    $log = Calls::record([$json(['status' => 'completed', 'steps' => [['type' => 'model_output', 'content' => [['text' => '{"ok":false}']]]]])]);
    expect((new HttpGenerator($settings))->ask(Generator::BUILD, 'Do it.', 'Material', $schema, [$pdf])->data)->toBe(['ok' => false]);
    $body = json_decode((string)$log[0]['request']->getBody(), true);
    expect($log[0]['request']->getHeaderLine('x-goog-api-key'))->toBe('test-key')
        ->and($body['input'][0])->toBe(['type' => 'document', 'data' => base64_encode('%PDF'), 'mime_type' => Generator::PDF])
        ->and($body['input'][1])->toBe(['type' => 'text', 'text' => 'Material']);

    $settings->aiProvider = HttpGenerator::MISTRAL;
    $log = Calls::record([$json(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"ok":true}']]]]), $json(['error' => ['type' => 'auth']], 401), $json([], 429)]);
    $generator = new HttpGenerator($settings);
    expect($generator->ask(Generator::SCREEN, 'Do it.', 'Material', $schema, [$png])->data)->toBe(['ok' => true])
        ->and(json_decode((string)$log[0]['request']->getBody(), true)['messages'][1]['content'][1]['type'])->toBe('image_url')
        ->and($generator->reads(Generator::BUILD, Generator::PDF))->toBeFalse()
        ->and(fn() => $generator->ask(Generator::BUILD, 'Do it.', 'Material', $schema, [$pdf]))->toThrow(AiException::class, 'file');
    foreach (['key', 'busy'] as $reason) {
        expect(fn() => $generator->ask(Generator::SCREEN, 'Do it.', 'Material', $schema))->toThrow(AiException::class, $reason);
    }

    // Another service must be on the public internet.
    $settings->aiProvider = HttpGenerator::COMPATIBLE;
    $settings->aiUrl = 'https://127.0.0.1/v1';
    $log = Calls::record([]);
    expect(fn() => (new HttpGenerator($settings))->ask(Generator::SCREEN, 'Do it.', 'Material', $schema))->toThrow(AiException::class)
        ->and(count($log))->toBe(0);

    unset($_SERVER['QF_TEST_AI_KEY']);
    putenv('QF_TEST_AI_KEY');
    expect((new HttpGenerator($settings))->problem(Generator::BUILD))->toBe(AiException::SETUP);
});

it('has screens that compile, for the draft and for asking for one', function() {
    // Their forms carry CSRF tokens, which a console request can't render; compiling finds unknown names.
    $view = wedevstudios\quickforms\helpers\Compat::view();
    $mode = $view->getTemplateMode();
    $view->setTemplateMode(craft\web\View::TEMPLATE_MODE_CP);
    foreach (['_forms/ai-new', '_forms/ai-draft', '_forms/settings', '_forms/results', '_forms/translations', '_settings/index'] as $template) {
        expect($view->getTwig()->load("quick-forms/$template"))->toBeInstanceOf(Twig\TemplateWrapper::class);
    }
    $view->setTemplateMode($mode);
});
