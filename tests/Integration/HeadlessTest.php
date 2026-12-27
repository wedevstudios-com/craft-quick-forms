<?php

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Headless;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\SeedProject;
use wedevstudios\quickforms\tests\Support\Visitor;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * Forms for sites that draw them themselves: one description of a form for JSON and GraphQL, a start token, and a
 * submit that's refused without a token or a captcha and otherwise passes the same checks as a post from a page.
 * GraphQL's queries and mutations are only in a schema that grants them, form by form (open item 8).
 */

/** The contact form, with a scored quiz question and a rule, for the description. */
function headlessForm(string $handle = 'contact', array $settings = []): Form
{
    $document = Forms::contact($handle, ['settings' => ['submitLabel' => 'Send message', 'successMessage' => 'Thanks, {field:firstName}.', ...$settings]]);
    $document['pages'][0]['rows'][] = ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('radios', 'quiz', 'Capital of Nepal', ['options' => [
        ['label' => 'Kathmandu', 'value' => 'kathmandu', 'score' => 1],
        ['label' => 'Pokhara', 'value' => 'pokhara', 'score' => 0],
    ]])]];
    $form = Plugin::getInstance()->getForms()->save($document, 'console');
    $documents = Plugin::getInstance()->getDocuments();
    $document = $form->document;
    $document['rules'] = [[
        'uid' => StringHelper::UUID(),
        'target' => 'field',
        'of' => $documents->fieldByHandle($document, 'people')['uid'],
        'action' => 'show',
        'when' => ['match' => 'all', 'conditions' => [['field' => $documents->fieldByHandle($document, 'topic')['uid'], 'operator' => 'is', 'value' => 'sales']]],
        'url' => null,
        'status' => null,
    ]];

    return Plugin::getInstance()->getForms()->save($document, 'console');
}

/** A start token as a visitor who started ten seconds ago has it, with the solved proof. */
function headlessToken(Form $form): array
{
    $qf = Visitor::qf($form);

    return ['token' => $qf['stamp'], 'proof' => $qf['pow']];
}

/** @return array<string, mixed> */
function headlessAnswers(array $changes = []): array
{
    return ['firstName' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hello there.', 'agree' => '1', ...$changes];
}

/** A GraphQL schema with these scopes. */
function gqlSchema(array $scope): GqlSchema
{
    $schema = new GqlSchema();
    $schema->name = 'Test ' . StringHelper::randomString(6);
    $schema->uid = StringHelper::UUID();
    $schema->scope = $scope;

    return $schema;
}

/** @return array<string, mixed> What GraphQL answered */
function gql(GqlSchema $schema, string $query, array $variables = []): array
{
    $gql = Craft::$app->getGql();
    $gql->flushCaches();

    return $gql->executeQuery($schema, $query, $variables);
}

const QUICK_FORM_QUERY = <<<'GQL'
query ($handle: String!, $site: String) {
  quickForm(handle: $handle, site: $site) {
    handle name language settings rules
    protection { wait proofOfWork captcha { provider } }
    pages { label rows { fields { handle type label required valueKind options { value label } settings } } }
  }
}
GQL;

const QUICK_FORMS_SUBMIT = <<<'GQL'
mutation ($form: String!, $answers: String!, $token: String, $proof: String) {
  quickFormsSubmit(form: $form, answers: $answers, token: $token, proof: $proof) {
    success message redirect errors { field message }
  }
}
GQL;

it('describes a form for front ends, without what only the server should know', function() {
    $form = headlessForm();
    $schema = Plugin::getInstance()->getHeadless()->schema($form, Craft::$app->getSites()->getPrimarySite());
    $fields = array_merge(...array_map(static fn(array $row): array => $row['fields'], $schema['pages'][0]['rows']));
    $byHandle = array_column($fields, null, 'handle');

    expect($schema)->toMatchArray(['handle' => 'contact', 'name' => 'Contact us', 'language' => 'en-US'])
        ->and(array_keys($schema['settings']))->each->toBeIn(Headless::PUBLIC_SETTINGS)
        ->and($schema['settings']['submitLabel'])->toBe('Send message')
        // Where answers go, and what's said after sending, stay on the server.
        ->and($schema)->not->toHaveKeys(['notifications', 'integrations'])
        ->and($schema['settings'])->not->toHaveKeys(['successMessage', 'redirectUrl', 'storeData', 'rateLimit'])
        ->and($schema['protection'])->toBe(['wait' => 3, 'proofOfWork' => true, 'captcha' => null])
        ->and($byHandle['firstName'])->toMatchArray(['type' => 'text', 'label' => 'First name', 'required' => true, 'valueKind' => 'text'])
        ->and($byHandle['firstName']['settings']['autocomplete'])->toBe('given-name')
        ->and($byHandle['topic']['options'])->toBe([['value' => 'sales', 'label' => 'Sales', 'selected' => false], ['value' => 'support', 'label' => 'Support', 'selected' => false]])
        // A quiz's scores would give its answers away.
        ->and($byHandle['quiz']['options'][0])->not->toHaveKey('score')
        ->and($byHandle['quiz']['settings'])->not->toHaveKey('options')
        ->and($schema['rules'][0]['action'])->toBe('show');
});

it('describes a form in the language of a second-language site', function() {
    $form = headlessForm();
    $firstName = Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, 'firstName');
    Plugin::getInstance()->getTranslations()->set($form->id, null, 'de', ["{$firstName['uid']}.label" => 'Vorname', "$form->uid.settings.submitLabel" => 'Senden']);
    $de = Craft::$app->getSites()->getSiteByHandle(SeedProject::SITE_DE);
    $schema = Plugin::getInstance()->getHeadless()->schema($form, $de);

    expect($schema['language'])->toBe('de-DE')
        ->and($schema['settings']['submitLabel'])->toBe('Senden')
        ->and($schema['pages'][0]['rows'][0]['fields'][0]['label'])->toBe('Vorname');
});

it('refuses a submit without a start token or a captcha, and takes one with a token once', function() {
    $form = headlessForm();
    $headless = Plugin::getInstance()->getHeadless();
    $site = Craft::$app->getSites()->getPrimarySite();

    expect($headless->submit($form, headlessAnswers(), [], $site))->toBe([400, ['success' => false, 'message' => Headless::refusal()]])
        // A captcha answer counts only for a form with a captcha.
        ->and($headless->submit($form, headlessAnswers(), ['captcha' => 'anything'], $site)[0])->toBe(400)
        ->and((int)Submission::find()->formId($form->id)->count())->toBe(0);

    [$status, $body] = $headless->submit($form, headlessAnswers(['email' => 'not an address']), headlessToken($form), $site);
    expect($status)->toBe(422)
        ->and(Headless::errorList($body))->toBe([['field' => 'email', 'message' => 'Enter an email address for “Email”, like name@example.com.']]);

    $token = headlessToken($form);
    [$status, $body] = $headless->submit($form, headlessAnswers(['qf' => ['stamp' => 'x']]), $token, $site);
    expect($status)->toBe(200)
        ->and($body)->toBe(['success' => true, 'message' => 'Thanks, Ada.'])
        ->and((int)Submission::find()->formId($form->id)->count())->toBe(1);

    // The same token again is a replay: caught, and nothing stored.
    $headless->submit($form, headlessAnswers(), $token, $site);
    expect((int)Submission::find()->formId($form->id)->count())->toBe(1)
        ->and((new craft\db\Query())->from(Table::SPAM)->where(['formId' => $form->id])->count())->toEqual(1);
});

it('keeps a headless submission without the signed-in user, as another site could send it with their cookies', function() {
    $form = headlessForm();
    $user = User::find()->admin()->one() ?? new User(['id' => 1]);
    Craft::$app->getUser()->setIdentity($user);
    try {
        [$status] = Plugin::getInstance()->getHeadless()->submit($form, headlessAnswers(), headlessToken($form), Craft::$app->getSites()->getPrimarySite());
    } finally {
        Craft::$app->getUser()->setIdentity(null);
    }

    expect($status)->toBe(200)
        ->and(Submission::find()->formId($form->id)->one()->userId)->toBeNull();
});

it('takes a captcha’s answer in place of a start token, only when the captcha says yes', function() {
    $variable = 'QF_TEST_HEADLESS_TURNSTILE';
    $_SERVER[$variable] = $_ENV[$variable] = 'secret';
    putenv("$variable=secret");
    $settings = Plugin::getInstance()->getSettings();
    $settings->turnstileSiteKey = 'site';
    $settings->turnstileSecretKey = '$' . $variable;
    $form = headlessForm(settings: ['captcha' => 'turnstile']);
    $answer = static fn(bool $success): Response => new Response(200, ['Content-Type' => 'application/json'], (string)json_encode(['success' => $success]));
    Compat::$httpHandler = HandlerStack::create(new MockHandler([
        $answer(true),
        $answer(false),
        new ConnectException('Unreachable', new Request('POST', 'https://challenges.cloudflare.com/turnstile/v0/siteverify')),
    ]));
    $headless = Plugin::getInstance()->getHeadless();
    $site = Craft::$app->getSites()->getPrimarySite();

    expect($headless->submit($form, headlessAnswers(), ['captcha' => 'good'], $site))->toBe([200, ['success' => true, 'message' => 'Thanks, Ada.']])
        ->and((int)Submission::find()->formId($form->id)->count())->toBe(1);

    // A wrong answer, and a captcha that can't be asked, are both caught: without a token, nothing else checks.
    $headless->submit($form, headlessAnswers(), ['captcha' => 'bad'], $site);
    $headless->submit($form, headlessAnswers(), ['captcha' => 'unasked'], $site);
    expect((int)Submission::find()->formId($form->id)->count())->toBe(1)
        ->and((new craft\db\Query())->from(Table::SPAM)->where(['formId' => $form->id])->count())->toEqual(2);

    putenv($variable);
    unset($_SERVER[$variable], $_ENV[$variable]);
});

it('gives a start token that the submit takes, with the proof of work to solve', function() {
    $form = headlessForm(settings: ['minSeconds' => 0]);
    $start = Plugin::getInstance()->getHeadless()->start($form);

    expect($start['form'])->toBe($form->uid)
        ->and($start['wait'])->toBe(0)
        ->and(Plugin::getInstance()->getTokens()->verify($start['token'], $form->uid)['status'])->toBe('ok')
        ->and($start['proof'])->toHaveKeys(['algorithm', 'challenge', 'salt', 'signature']);
});

it('answers on the JSON endpoints, from any origin, with the same checks', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    $form = headlessForm('headlessJson');
    $url = 'https://test.example.test/_quick-forms/headless';
    $post = static fn(string $action, array $json): Psr\Http\Message\ResponseInterface => Web::get("$url/$action", ['Origin' => 'https://elsewhere.example', 'Sec-Fetch-Site' => 'cross-site'], 'production', 'POST', ['json' => $json]);
    try {
        $schema = Web::get("$url/schema?form=headlessJson");
        $described = json_decode((string)$schema->getBody(), true);
        expect($schema->getStatusCode())->toBe(200)
            ->and($schema->getHeaderLine('Cache-Control'))->toContain('no-store')
            ->and($described['handle'])->toBe('headlessJson')
            ->and(Web::get("$url/schema?form=nope")->getStatusCode())->toBe(404);

        $start = $post('start', ['form' => 'headlessJson']);
        expect($start->getStatusCode())->toBe(200)
            ->and(json_decode((string)$start->getBody(), true))->toHaveKeys(['token', 'wait', 'proof']);

        $refused = $post('submit', ['form' => 'headlessJson', 'answers' => headlessAnswers()]);
        expect($refused->getStatusCode())->toBe(400)
            ->and(json_decode((string)$refused->getBody(), true)['message'])->toBe(Headless::refusal());

        $errors = $post('submit', ['form' => 'headlessJson', 'answers' => headlessAnswers(['email' => '']), ...headlessToken($form)]);
        expect($errors->getStatusCode())->toBe(422)
            ->and(json_decode((string)$errors->getBody(), true)['errors'])->toHaveKey('email');

        $sent = $post('submit', ['form' => 'headlessJson', 'answers' => headlessAnswers(), ...headlessToken($form)]);
        expect($sent->getStatusCode())->toBe(200)
            ->and(json_decode((string)$sent->getBody(), true))->toBe(['success' => true, 'message' => 'Thanks, Ada.'])
            ->and((int)Submission::find()->formId($form->id)->count())->toBe(1);

        // An upload needs the start token too.
        expect($post('upload', ['form' => 'headlessJson', 'field' => 'cv'])->getStatusCode())->toBe(400);
    } finally {
        Forms::removeAll();
    }
});

it('has no form queries or mutations in a GraphQL schema that grants none (open item 8)', function() {
    $form = headlessForm();
    $other = headlessForm('other');
    $read = "quickForms.$form->uid:read";
    $submit = "quickForms.$form->uid:submit";
    $mutation = 'mutation { quickFormsStart(form: "contact") { token } }';

    // Without debug mode, Craft answers a field the schema doesn't have with nothing rather than an error.
    expect(gql(gqlSchema([]), QUICK_FORM_QUERY, ['handle' => 'contact'])['data'] ?? [])->not->toHaveKey('quickForm');

    $readOnly = gqlSchema([$read]);
    $described = gql($readOnly, QUICK_FORM_QUERY, ['handle' => 'contact']);
    expect($described['data']['quickForm']['handle'] ?? null)->toBe('contact')
        // Another form isn't in the schema.
        ->and(gql($readOnly, QUICK_FORM_QUERY, ['handle' => 'other'])['data']['quickForm'])->toBeNull()
        ->and(gql($readOnly, '{ quickForms { handle } }')['data']['quickForms'])->toBe([['handle' => 'contact']])
        // Describing a form doesn't let anyone send it.
        ->and(gql($readOnly, $mutation)['data']['quickFormsStart'] ?? null)->toBeNull();

    $both = gqlSchema([$read, $submit]);
    expect(gql($both, $mutation)['data']['quickFormsStart']['token'] ?? null)->toBeString()
        ->and(gql($both, 'mutation { quickFormsStart(form: "other") { token } }')['errors'][0]['message'] ?? '')->toBe('This form isn’t available.')
        ->and(Craft::$app->getGql()->getAllSchemaComponents()['mutations']['Quick Forms'] ?? [])->toHaveKey("quickForms.$other->uid:submit");
});

it('describes and sends a form through GraphQL alone, and refuses a submit without a token', function() {
    $form = headlessForm(settings: ['minSeconds' => 0, 'proofOfWork' => false]);
    $schema = gqlSchema(["quickForms.$form->uid:read", "quickForms.$form->uid:submit"]);

    $described = gql($schema, QUICK_FORM_QUERY, ['handle' => 'contact'])['data']['quickForm'];
    $fields = array_merge(...array_map(static fn(array $row): array => $row['fields'], $described['pages'][0]['rows']));
    expect($described['protection'])->toBe(['wait' => 0, 'proofOfWork' => false, 'captcha' => null])
        ->and(json_decode($described['settings'], true)['submitLabel'])->toBe('Send message')
        ->and(json_decode($described['rules'], true)[0]['action'])->toBe('show')
        ->and(array_column($fields, 'handle'))->toBe(['firstName', 'lastName', 'email', 'topic', 'message', 'people', 'interests', 'agree', 'quiz']);

    // The answers come from the description: every required field gets one.
    $answers = [];
    foreach ($fields as $field) {
        if ($field['required']) {
            $answers[$field['handle']] = match ($field['type']) {
                'email' => 'ada@example.com',
                'consent' => '1',
                default => 'Ada',
            };
        }
    }
    $refused = gql($schema, QUICK_FORMS_SUBMIT, ['form' => 'contact', 'answers' => json_encode($answers)]);
    expect($refused['errors'][0]['message'] ?? '')->toBe(Headless::refusal())
        ->and((int)Submission::find()->formId($form->id)->count())->toBe(0);

    $start = gql($schema, 'mutation { quickFormsStart(form: "contact") { token wait proof } }')['data']['quickFormsStart'];
    expect($start['proof'])->toBeNull();
    $sent = gql($schema, QUICK_FORMS_SUBMIT, ['form' => 'contact', 'answers' => json_encode($answers), 'token' => $start['token']]);
    expect($sent['data']['quickFormsSubmit'] ?? null)->toBe(['success' => true, 'message' => 'Thanks, Ada.', 'redirect' => null, 'errors' => []])
        ->and((int)Submission::find()->formId($form->id)->count())->toBe(1);

    $errors = gql($schema, QUICK_FORMS_SUBMIT, ['form' => 'contact', 'answers' => json_encode(['firstName' => 'Ada']), 'token' => gql($schema, 'mutation { quickFormsStart(form: "contact") { token } }')['data']['quickFormsStart']['token']]);
    expect($errors['data']['quickFormsSubmit']['success'])->toBeFalse()
        ->and(array_column($errors['data']['quickFormsSubmit']['errors'], 'field'))->toContain('email', 'message', 'agree');

    expect(gql($schema, QUICK_FORMS_SUBMIT, ['form' => 'contact', 'answers' => '["a"]', 'token' => 'x'])['errors'][0]['message'] ?? '')
        ->toBe('The answers must be a JSON object, by field handle.');
});
