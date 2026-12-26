<?php

use craft\db\Table as CraftTable;
use craft\helpers\Db;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\tests\Support\Dom;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;
use wedevstudios\quickforms\tests\Support\Web;

const PAGE = 'https://test.example.test/qf/form?form=contact';

/**
 * What a browser sends with a form of the site itself.
 *
 * @return array<string, string>
 */
function sameOrigin(array $more = []): array
{
    return ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://test.example.test', ...$more];
}

/** Most tests post as a browser without JavaScript, which the default settings send to the spam folder. */
const NO_SCRIPT = ['settings' => ['acceptWithoutScript' => true]];

/**
 * Posts a form as a visitor's browser would.
 *
 * @param array<string, mixed> $answers
 * @param array<string, string> $headers
 * @param array<string, mixed> $options
 */
function post(string $url, array $answers, array $headers = [], array $options = []): Psr\Http\Message\ResponseInterface
{
    return Web::get($url, $headers, 'visitors', 'POST', ['form_params' => $answers] + $options);
}

/**
 * The contact form's answers, with the fields the page posts.
 *
 * @return array<string, mixed>
 */
function posted(string $formUid, array $changes = []): array
{
    return [
        ...(Compat::isCraft6() ? [] : ['action' => 'quick-forms/submit']),
        'qf' => ['form' => $formUid],
        'firstName' => 'Ada',
        'email' => 'ada@example.com',
        'message' => 'Hello',
        'agree' => '1',
        ...$changes,
    ];
}

/**
 * Where the page tells the front-end core to ask for a form's context.
 */
function contextUrl(): string
{
    $page = new Dom((string)Web::get(PAGE, [], 'visitors')->getBody());

    return $page->one('//form')->getAttribute('data-qf-context');
}

/**
 * The status Craft answers a post it doesn't believe with: the plugin's 400 on Craft 5, Craft's own 419 on Craft 6,
 * which checks posts to pages before the plugin sees them.
 */
function refusedStatus(): int
{
    return Compat::isCraft6() ? 419 : 400;
}

beforeEach(function() {
    $this->withoutTransaction();
    Forms::removeAll();
});

afterEach(function() {
    Db::delete(CraftTable::ELEMENTS, ['type' => Submission::class]);
    Forms::removeAll();
});

it('serves a page with a form that’s the same for every visitor and sets no cookie', function() {
    Forms::save(overrides: NO_SCRIPT);
    $first = Web::get(PAGE, ['User-Agent' => 'Visitor one', 'X-Forwarded-For' => '203.0.113.1', 'Accept-Language' => 'de'], 'visitors');
    $second = Web::get(PAGE, ['User-Agent' => 'Visitor two', 'X-Forwarded-For' => '198.51.100.7', 'Cookie' => 'other=1'], 'visitors');

    expect($first->getStatusCode())->toBe(200)
        ->and((string)$first->getBody())->toContain('data-qf-form=')
        ->and((string)$first->getBody())->toBe((string)$second->getBody())
        ->and($first->getHeader('Set-Cookie'))->toBe([])
        ->and($second->getHeader('Set-Cookie'))->toBe([]);
    // The front-end core and the plain theme's stylesheet come with it.
    expect((string)$first->getBody())->toMatch('~<script(?=[^>]* type="module")[^>]* src="[^"]+/quick-forms\.js[^"]*"~')
        ->and((string)$first->getBody())->toMatch('~<link(?=[^>]* rel="stylesheet")[^>]* href="[^"]+/quick-forms\.css[^"]*"~');
});

it('gives each visitor a start stamp for the form, and no token to browsers that show where posts come from', function() {
    $form = Forms::save(overrides: NO_SCRIPT);
    $response = Web::get(contextUrl(), ['Accept' => 'application/json', 'Sec-Fetch-Site' => 'same-origin'], 'visitors');
    $context = json_decode((string)$response->getBody(), true);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getHeaderLine('Cache-Control'))->toContain('no-store')
        ->and($context['form'])->toBe($form->uid)
        ->and(Plugin::getInstance()->getTokens()->verify($context['stamp'], $form->uid)['status'])->toBe('ok')
        ->and($context['wait'])->toBe(3)
        ->and(Visitor::solve($context['proof']))->toBeString()
        ->and($context)->not->toHaveKey('csrf')
        ->and($response->getHeader('Set-Cookie'))->toBe([]);

    $missing = Web::get(str_replace($form->uid, 'nope', contextUrl()), ['Accept' => 'application/json'], 'visitors');
    expect($missing->getStatusCode())->toBe(404);
});

it('sends a form without JavaScript and shows the message on the page it was on', function() {
    $form = Forms::save(overrides: ['settings' => ['acceptWithoutScript' => true, 'successMessage' => 'Thanks, {field:firstName}.']]);
    $response = post(PAGE, posted($form->uid, ['firstName' => '<b>Ada</b>']), sameOrigin());
    $dom = new Dom((string)$response->getBody());

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getHeaderLine('Cache-Control'))->toContain('no-store')
        ->and($response->getHeader('Set-Cookie'))->toBe([])
        ->and($dom->all('//form'))->toBe([])
        ->and(Dom::text($dom->one('//*[@data-qf-success]')))->toBe('Thanks, <b>Ada</b>.')
        ->and(Dom::text($dom->one('//h1')))->toBe('Contact')
        ->and(Submission::find()->formId($form->id)->count())->toEqual(1);
});

it('shows the errors of a post without JavaScript on the page, with the answers', function() {
    $form = Forms::save(overrides: NO_SCRIPT);
    $response = post(PAGE, posted($form->uid, ['email' => 'ada@', 'firstName' => '"Ada"', 'agree' => '']), sameOrigin());
    $dom = new Dom((string)$response->getBody());

    expect($response->getStatusCode())->toBe(200)
        ->and($dom->one('//*[@data-qf-summary]')->hasAttribute('hidden'))->toBeFalse()
        ->and(count($dom->all('//*[@data-qf-summary-list]//a')))->toBe(2)
        ->and($dom->id('qf-contact-email')->getAttribute('value'))->toBe('ada@')
        ->and($dom->id('qf-contact-firstName')->getAttribute('value'))->toBe('"Ada"')
        ->and($dom->id('qf-contact-agree')->getAttribute('aria-invalid'))->toBe('true')
        ->and(Submission::find()->formId($form->id)->count())->toEqual(0);
});

it('sends a form without JavaScript from an entry’s page', function() {
    $form = Forms::save(overrides: NO_SCRIPT);
    $response = post('https://test.example.test/contact', posted($form->uid, ['email' => 'nope']), sameOrigin());
    $dom = new Dom((string)$response->getBody());

    expect($response->getStatusCode())->toBe(200)
        ->and(Dom::text($dom->one('//h1')))->toBe('Contact us')
        ->and($dom->id('qf-contact-email')->getAttribute('aria-invalid'))->toBe('true');

    $response = post('https://test.example.test/contact', posted($form->uid), sameOrigin());
    expect((string)$response->getBody())->toContain('data-qf-success')
        ->and($response->getHeader('Set-Cookie'))->toBe([])
        ->and(Submission::find()->formId($form->id)->count())->toEqual(1);
});

it('sends visitors on to the form’s address without JavaScript', function() {
    $form = Forms::save(overrides: ['settings' => ['acceptWithoutScript' => true, 'afterSubmit' => 'url', 'redirectUrl' => '/thanks?from={field:firstName}']]);
    $response = post(PAGE, posted($form->uid), sameOrigin());

    expect($response->getStatusCode())->toBe(302)
        ->and($response->getHeaderLine('Location'))->toEndWith('/thanks?from=Ada');
});

it('sends a form by Ajax and answers in JSON', function() {
    $form = Forms::save(overrides: NO_SCRIPT);
    $json = ['Accept' => 'application/json'];
    $response = post(PAGE, posted($form->uid, ['email' => 'ada@']), sameOrigin($json));
    $body = json_decode((string)$response->getBody(), true);
    expect($response->getStatusCode())->toBe(422)
        ->and($body)->toBe([
            'success' => false,
            'message' => 'There’s a problem with your answers.',
            'errors' => ['email' => ['Enter an email address for “Email”, like name@example.com.']],
        ]);

    $response = post(PAGE, posted($form->uid, ['qf' => Visitor::qf($form)]), sameOrigin($json));
    expect($response->getStatusCode())->toBe(200)
        ->and($response->getHeader('Set-Cookie'))->toBe([])
        ->and($response->getHeaderLine('Cache-Control'))->toContain('no-store')
        ->and(json_decode((string)$response->getBody(), true))->toBe(['success' => true, 'message' => 'Thank you. We’ve received your answers.'])
        ->and(Submission::find()->formId($form->id)->count())->toEqual(1);
});

it('refuses posts that don’t come from the site’s own pages', function(array $headers) {
    $form = Forms::save(overrides: NO_SCRIPT);
    $response = post(PAGE, posted($form->uid), $headers + ['Accept' => 'application/json']);

    expect($response->getStatusCode())->toBe(refusedStatus())
        ->and(Submission::find()->formId($form->id)->count())->toEqual(0);
})->with([
    'another site' => [['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example']],
    'a sibling site' => [['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://uk.example.test']],
    'another origin, without fetch metadata' => [['Origin' => 'https://evil.example']],
    'nothing at all' => [[]],
    'fetch metadata wins over a matching origin' => [['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://test.example.test']],
]);

it('takes posts from browsers that only send their origin', function() {
    $form = Forms::save(overrides: NO_SCRIPT);
    $response = post(PAGE, posted($form->uid), ['Origin' => 'https://test.example.test', 'Accept' => 'application/json']);

    expect($response->getStatusCode())->toBe(200);
});

it('gives old browsers a token on Craft 5, which their posts carry instead', function() {
    $form = Forms::save(overrides: NO_SCRIPT);
    $response = Web::get(contextUrl(), ['Accept' => 'application/json'], 'visitors');
    $context = json_decode((string)$response->getBody(), true);
    if (Compat::isCraft6()) {
        expect($context)->not->toHaveKey('csrf');

        return;
    }
    expect($context['csrf']['name'])->toBe('CRAFT_CSRF_TOKEN');
    // The token's cookie is secure, and the test server speaks plain HTTP behind its HTTPS header: pass it on by hand.
    $cookie = ['Cookie' => explode(';', $response->getHeaderLine('Set-Cookie'))[0], 'Accept' => 'application/json'];
    $answers = posted($form->uid, [$context['csrf']['name'] => $context['csrf']['value']]);
    expect(post(PAGE, $answers, $cookie)->getStatusCode())->toBe(200);

    $answers[$context['csrf']['name']] = 'forged';
    expect(post(PAGE, $answers, $cookie)->getStatusCode())->toBe(400);
});

it('refuses a form that’s off or doesn’t exist', function() {
    $form = Forms::save(overrides: NO_SCRIPT);
    Plugin::getInstance()->getForms()->setStatus($form, 'disabled');

    expect(post(PAGE, posted($form->uid), sameOrigin(['Accept' => 'application/json']))->getStatusCode())->toBe(404)
        ->and(post(PAGE, posted('not-a-form'), sameOrigin(['Accept' => 'application/json']))->getStatusCode())->toBe(404);
});

it('keeps the IP address only when the site and the form both keep them', function() {
    $form = Forms::save(overrides: ['settings' => ['acceptWithoutScript' => true, 'storeIp' => true]]);
    $answers = ['form_params' => posted($form->uid)];
    $headers = sameOrigin(['Accept' => 'application/json']);
    Web::get(PAGE, $headers, 'production', 'POST', $answers);
    Craft::$app->getPlugins()->savePluginSettings(Plugin::getInstance(), ['storeIpAddresses' => true]);
    try {
        Web::get(PAGE, $headers, 'production', 'POST', $answers);
    } finally {
        Craft::$app->getPlugins()->savePluginSettings(Plugin::getInstance(), ['storeIpAddresses' => false]);
    }

    $metas = array_map(static fn(Submission $submission) => $submission->getMeta(), Submission::find()->formId($form->id)->orderBy('elements.id')->all());
    expect($metas)->toHaveCount(2)
        ->and($metas[0])->toBe(['page' => '/qf/form'])
        ->and($metas[1]['ip'])->toBeString()
        ->and($metas[1])->toHaveKey('ip');
});

it('sends a post without JavaScript to the spam folder by default, and shows the usual success', function() {
    $form = Forms::save();
    $response = post(PAGE, posted($form->uid), sameOrigin());
    $spam = Plugin::getInstance()->getSpam()->find($form->id);

    expect($response->getStatusCode())->toBe(200)
        ->and((string)$response->getBody())->toContain('data-qf-success')
        ->and(Submission::find()->formId($form->id)->count())->toEqual(0)
        ->and(array_column($spam[0]['reasons'], 'reason'))->toBe(['noScript'])
        ->and($spam[0]['meta'])->toBe(['page' => '/qf/form']);
});

it('takes a post from a browser that asked for the context, solved the proof and took its time', function() {
    $form = Forms::save(overrides: ['settings' => ['minSeconds' => 3]]);
    $context = json_decode((string)Web::get(contextUrl(), ['Accept' => 'application/json'], 'visitors')->getBody(), true);
    $qf = ['form' => $form->uid, 'stamp' => $context['stamp'], 'pow' => Visitor::solve($context['proof'])];
    $json = sameOrigin(['Accept' => 'application/json']);

    $tooSoon = json_decode((string)post(PAGE, posted($form->uid, ['qf' => $qf]), $json)->getBody(), true);
    sleep(3);
    $first = post(PAGE, posted($form->uid, ['qf' => $qf]), $json);
    $again = post(PAGE, posted($form->uid, ['qf' => $qf]), $json);

    expect($tooSoon['success'])->toBeTrue()
        ->and($first->getStatusCode())->toBe(200)
        ->and($again->getStatusCode())->toBe(200)
        ->and(Submission::find()->formId($form->id)->count())->toEqual(1)
        ->and(array_map(static fn(array $row) => array_column($row['reasons'], 'reason'), Plugin::getInstance()->getSpam()->find($form->id)))->toBe([['replay'], ['tooFast']]);
});

it('stops a visitor who sends a form too often, and tells them', function() {
    $form = Forms::save(overrides: ['settings' => ['acceptWithoutScript' => true, 'rateLimit' => 2]]);
    $json = sameOrigin(['Accept' => 'application/json']);
    $statuses = [];
    for ($i = 0; $i < 3; $i++) {
        $statuses[] = post(PAGE, posted($form->uid), $json)->getStatusCode();
    }
    $limited = post(PAGE, posted($form->uid), $json);

    expect($statuses)->toBe([200, 200, 422])
        ->and(json_decode((string)$limited->getBody(), true)['message'])->toBe('This form has been sent from your connection many times in the last hour. Try again later.')
        ->and(Submission::find()->formId($form->id)->count())->toEqual(2)
        ->and(Plugin::getInstance()->getSpam()->find($form->id))->toBe([]);
});
