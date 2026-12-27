<?php

use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\mail\Mailer;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\events\SpamCheckEvent;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\Settings;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Encryption;
use wedevstudios\quickforms\services\Forms as FormsService;
use wedevstudios\quickforms\services\Spam;
use wedevstudios\quickforms\services\Tokens;
use wedevstudios\quickforms\spam\ContentRules;
use wedevstudios\quickforms\spam\Providers;
use wedevstudios\quickforms\tests\Support\CraftApp;
use wedevstudios\quickforms\tests\Support\Dom;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;
use yii\base\Event;

/**
 * Answers that pass the contact form's checks and its content rules.
 *
 * @return array<string, mixed>
 */
function humanAnswers(array $changes = []): array
{
    return [
        'firstName' => 'Ada',
        'lastName' => 'Lovelace',
        'email' => 'ada@example.com',
        'topic' => 'support',
        'message' => 'Could you call me back about my order? See https://example.com/orders/1.',
        'people' => '3',
        'interests' => ['support'],
        'agree' => '1',
        ...$changes,
    ];
}

/**
 * Posts to a form in this process, on the primary site. Without `qf`, the post is a person's, from a browser.
 *
 * @param array<string, mixed> $input
 */
function sendAs(Form $form, array $input): SubmitResult
{
    return Plugin::getInstance()->getSubmit()->submit($form, $input + ['qf' => Visitor::qf($form)], Craft::$app->getSites()->getPrimarySite());
}

/**
 * @return string[]
 */
function caughtFor(SubmitResult $result): array
{
    return array_column($result->spamReasons, 'reason');
}

/**
 * Gives the plugin's HTTP client recorded answers, and returns the list the requests it makes go in.
 *
 * @param array<int, Response|Throwable> $answers
 * @return ArrayObject<int, array{request: Psr\Http\Message\RequestInterface}>
 */
function recordRequests(array $answers = []): ArrayObject
{
    $log = new ArrayObject();
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($log));
    Compat::$httpHandler = $stack;

    return $log;
}

function jsonAnswer(array $body, int $status = 200): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}

/**
 * Plugin settings for the optional services, with secrets in environment variables as the plugin requires.
 */
function withKeys(array $settings): Settings
{
    $model = Plugin::getInstance()->getSettings();
    foreach ($settings as $name => $value) {
        if (str_starts_with($value, '$')) {
            $variable = substr($value, 1);
            $_SERVER[$variable] = $_ENV[$variable] = "secret-for-$variable";
            putenv("$variable=secret-for-$variable");
        }
        $model->$name = $value;
    }

    return $model;
}

describe('the planted bots', function() {
    it('catches a bot that posts the page’s form without running scripts, and shows it the usual success', function() {
        $form = Forms::save(overrides: ['settings' => ['successMessage' => 'Thanks, {field:firstName}.']]);
        $result = sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]]));
        $spam = Plugin::getInstance()->getSpam()->find($form->id);
        $uid = array_column(Plugin::getInstance()->getDocuments()->fieldsOf($form->document), 'uid', 'handle');

        expect($result->success)->toBeTrue()
            ->and($result->message)->toBe('Thanks, Ada.')
            ->and(caughtFor($result))->toBe(['noScript'])
            ->and(Submission::find()->formId($form->id)->count())->toEqual(0)
            ->and($spam)->toHaveCount(1)
            ->and($spam[0]['reasons'])->toBe([['reason' => 'noScript']])
            ->and($spam[0]['answers'][$uid['email']])->toBe('ada@example.com')
            ->and($spam[0]['formVersion'])->toEqual($form->version);
    });

    it('takes posts without scripts from a form that accepts them, with the other checks', function() {
        $form = Forms::save(overrides: ['settings' => ['acceptWithoutScript' => true]]);

        expect(sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]]))->submission)->toBeInstanceOf(Submission::class)
            ->and(caughtFor(sendAs($form, humanAnswers(['qf' => ['form' => $form->uid, 'url' => 'https://spam.example']]))))->toBe(['honeypot']);
    });

    it('catches each bot by its check, and lets a person through', function(Closure $bot, array $expected) {
        $form = Forms::save();
        $result = $bot($form);

        expect(caughtFor($result))->toBe($expected)
            ->and(Submission::find()->formId($form->id)->count())->toEqual($expected === [] ? 1 : 0);
    })->with([
        'a person' => [fn(Form $form) => sendAs($form, humanAnswers()), []],
        'fills in the honeypot' => [fn(Form $form) => sendAs($form, humanAnswers(['qf' => ['url' => 'https://spam.example'] + Visitor::qf($form)])), ['honeypot']],
        'posts the moment it gets a stamp' => [fn(Form $form) => sendAs($form, humanAnswers(['qf' => Visitor::qf($form, 0)])), ['tooFast']],
        'skips the proof of work' => [fn(Form $form) => sendAs($form, humanAnswers(['qf' => array_diff_key(Visitor::qf($form), ['pow' => 1])])), ['proofOfWork']],
        'makes up a proof of work' => [function(Form $form) {
            $qf = Visitor::qf($form);
            $proof = json_decode(base64_decode($qf['pow']), true);
            $proof['number'] = ($proof['number'] + 1) % Tokens::PROOF_MAX;

            return sendAs($form, humanAnswers(['qf' => ['pow' => base64_encode(json_encode($proof))] + $qf]));
        }, ['proofOfWork']],
        'signs its own proof of work' => [function(Form $form) {
            $qf = Visitor::qf($form);
            $salt = 'qf.' . explode('.', $qf['stamp'])[1] . '?expires=' . (time() + 60);
            $proof = ['algorithm' => 'SHA-256', 'challenge' => hash('sha256', $salt . '1'), 'number' => 1, 'salt' => $salt, 'signature' => str_repeat('0', 64)];

            return sendAs($form, humanAnswers(['qf' => ['pow' => base64_encode(json_encode($proof))] + $qf]));
        }, ['proofOfWork']],
        'uses one stamp’s proof with another' => [fn(Form $form) => sendAs($form, humanAnswers(['qf' => ['pow' => Visitor::qf($form)['pow']] + Visitor::qf($form)])), ['proofOfWork']],
        'sends an expired proof' => [function(Form $form) {
            $qf = Visitor::qf($form);

            return sendAs($form, humanAnswers(['qf' => ['pow' => Visitor::proof(explode('.', $qf['stamp'])[1], time() - 1)] + $qf]));
        }, ['proofOfWork']],
        'makes up a stamp' => [fn(Form $form) => sendAs($form, humanAnswers(['qf' => ['stamp' => time() - 60 . '.AAAAAAAAAAAAAAAAAAAAAA.' . str_repeat('A', 43)] + Visitor::qf($form)])), ['stamp']],
        'uses another form’s stamp' => [fn(Form $form) => sendAs($form, humanAnswers(['qf' => Visitor::qf(Forms::save('other'))])), ['stamp']],
        'writes a blocked word' => [function(Form $form) {
            Plugin::getInstance()->getSettings()->blockedWords = "casino\ncheap pills";

            return sendAs($form, humanAnswers(['message' => 'Best CASINO bonus']));
        }, ['blockedWord']],
        'sends from a blocked address' => [function(Form $form) {
            Plugin::getInstance()->getSettings()->blockedEmails = 'ada@example.com';

            return sendAs($form, humanAnswers());
        }, ['blockedEmail']],
        'sends from a blocked domain' => [function(Form $form) {
            Plugin::getInstance()->getSettings()->blockedDomains = "spam.example\n";

            return sendAs($form, humanAnswers(['email' => 'bot@mail.spam.example']));
        }, ['blockedDomain']],
        'links to a blocked domain' => [function(Form $form) {
            Plugin::getInstance()->getSettings()->blockedDomains = 'spam.example';

            return sendAs($form, humanAnswers(['message' => 'Visit www.spam.example/deal']));
        }, ['blockedDomain']],
        'sends too many links' => [fn(Form $form) => sendAs($form, humanAnswers(['message' => 'https://a.example https://b.example http://c.example www.d.example'])), ['links']],
        'types random letters for a name' => [fn(Form $form) => sendAs($form, humanAnswers(['firstName' => 'XkJdLqPzRtVb'])), ['gibberish']],
    ]);

    it('catches a post sent again, and lets a person fix their errors first', function() {
        $form = Forms::save();
        $qf = Visitor::qf($form);

        expect(sendAs($form, humanAnswers(['email' => 'ada@', 'qf' => $qf]))->errors)->not->toBe([])
            ->and(sendAs($form, humanAnswers(['qf' => $qf]))->submission)->toBeInstanceOf(Submission::class)
            ->and(caughtFor(sendAs($form, humanAnswers(['qf' => $qf]))))->toBe(['replay'])
            ->and(Submission::find()->formId($form->id)->count())->toEqual(1);
    });

    it('catches what a check from another plugin catches, and lets it through what it lets through', function() {
        $form = Forms::save();
        Event::on(Spam::class, Spam::EVENT_CHECK, $handler = static function(SpamCheckEvent $event): void {
            $event->reasons[] = ['reason' => 'myCheck', 'detail' => (string)count($event->values)];
        });
        try {
            expect(caughtFor(sendAs($form, humanAnswers())))->toBe(['myCheck']);
        } finally {
            Event::off(Spam::class, Spam::EVENT_CHECK, $handler);
        }
    });

    it('turns each check off with the form’s settings', function() {
        Plugin::getInstance()->getSettings()->blockedWords = 'casino';
        $form = Forms::save(overrides: ['settings' => ['honeypot' => false, 'minSeconds' => 0, 'proofOfWork' => false, 'contentRules' => false]]);
        $qf = ['url' => 'x', 'pow' => ''] + Visitor::qf($form, 0);

        expect(sendAs($form, humanAnswers(['message' => 'casino', 'qf' => $qf]))->submission)->toBeInstanceOf(Submission::class);
    });

    it('shows a caught visitor the form’s message, if the form says so', function() {
        $form = Forms::save(overrides: ['settings' => ['spamResponse' => 'message', 'spamMessage' => 'Call us instead.']]);
        $result = sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]]));
        $json = Plugin::getInstance()->getSubmit()->json($form, $result);

        expect($result->success)->toBeFalse()
            ->and($result->formError)->toBe('Call us instead.')
            ->and($result->errors)->toBe([])
            ->and($json['message'])->toBe('Call us instead.');
    });

    it('sends a caught visitor where a person would go, so a bot can’t tell', function() {
        $form = Forms::save(overrides: ['settings' => ['afterSubmit' => 'url', 'redirectUrl' => '/thanks?name={field:firstName}']]);

        expect(sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]]))->redirect)->toBe('/thanks?name=Ada');
    });
});

describe('the content rules', function() {
    it('reads lists one entry a line, in any case', function() {
        expect(ContentRules::entries("Casino\n\r\n cheap  pills ,CASINO,"))->toBe(['casino', 'cheap  pills']);
    });

    it('matches whole words only', function() {
        expect(ContentRules::blockedWord('Our casino night', ['casino']))->toBe('casino')
            ->and(ContentRules::blockedWord('Casinos and occasional', ['casino']))->toBeNull()
            ->and(ContentRules::blockedWord('Préférez le café', ['café']))->toBe('café')
            ->and(ContentRules::blockedWord('cheap pills!', ['cheap pills']))->toBe('cheap pills');
    });

    it('finds IP addresses in lists and ranges', function(string $ip, array $list, bool $blocked) {
        expect(ContentRules::ipBlocked($ip, $list))->toBe($blocked);
    })->with([
        ['203.0.113.7', ['203.0.113.7'], true],
        ['203.0.113.7', ['203.0.113.0/24'], true],
        ['203.0.114.7', ['203.0.113.0/24'], false],
        ['203.0.113.129', ['203.0.113.128/25'], true],
        ['203.0.113.127', ['203.0.113.128/25'], false],
        ['2001:db8::1', ['2001:db8::/32'], true],
        ['2001:db9::1', ['2001:db8::/32'], false],
        ['203.0.113.7', ['2001:db8::/32', 'nonsense', '203.0.113.0/99'], false],
        ['not an ip', ['0.0.0.0/0'], false],
    ]);

    it('tells random letters from names', function(string $text, bool $gibberish) {
        expect(ContentRules::gibberish($text))->toBe($gibberish);
    })->with([
        ['XkJdLqPzRt', true],
        ['kJhGfDsAqW', true],
        ['Bcdfghjklmnp', true],
        ['Ada Lovelace', false],
        ['McDonaldson', false],
        ['DeShawn Longfellow', false],
        ['MacDonaldMcKenzie', false],
        ['Krzysztofowicz', false],
        ['Ölçeklendirme', false],
        ['渡辺さくら', false],
        ['ORDER-ABCDEFGHIJ', false],
    ]);
});

describe('the rate limit and the spam folder', function() {
    it('limits how often one address sends a form in an hour', function() {
        $form = Forms::save(overrides: ['settings' => ['rateLimit' => 2]]);
        $spam = Plugin::getInstance()->getSpam();
        $settings = $form->document['settings'];

        $spam->count($form, '203.0.113.7');
        expect($spam->rateLimited($form, $settings, '203.0.113.7'))->toBeFalse();
        $spam->count($form, '203.0.113.7');
        expect($spam->rateLimited($form, $settings, '203.0.113.7'))->toBeTrue()
            ->and($spam->rateLimited($form, $settings, '203.0.113.8'))->toBeFalse()
            ->and($spam->rateLimited(Forms::save('other'), $settings, '203.0.113.7'))->toBeFalse()
            ->and($spam->rateLimited($form, ['rateLimit' => 0] + $settings, '203.0.113.7'))->toBeFalse();
    });

    it('catches blocked IP addresses', function() {
        Plugin::getInstance()->getSettings()->blockedIps = '203.0.113.0/24';
        $form = Forms::save();
        $settings = $form->document['settings'];
        $qf = Visitor::qf($form);
        $stamp = Plugin::getInstance()->getSpam()->stamp($form, $qf);

        expect(Plugin::getInstance()->getSpam()->early($settings, $qf, $stamp, '203.0.113.9'))->toBe([['reason' => 'blockedIp']])
            ->and(Plugin::getInstance()->getSpam()->early($settings, $qf, $stamp, '198.51.100.1'))->toBe([]);
    });

    it('keeps no answers of a form that keeps nothing', function() {
        $form = Forms::save(overrides: ['settings' => ['storeData' => false]]);
        sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]]));

        expect(Plugin::getInstance()->getSpam()->find($form->id)[0]['answers'])->toBe([]);
    });

    it('makes a submission of a post that isn’t spam, as it was sent', function() {
        $form = Forms::save();
        sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]]));
        $row = Plugin::getInstance()->getSpam()->find($form->id)[0];
        $submission = Plugin::getInstance()->getSpam()->promote($row['id']);
        $uid = array_column(Plugin::getInstance()->getDocuments()->fieldsOf($form->document), 'uid', 'handle');

        expect(Submission::find()->id($submission->id)->one()->getAnswers()[$uid['email']])->toBe('ada@example.com')
            ->and($submission->title)->toBe('ada@example.com')
            ->and($submission->getMeta()['notSpam']['reasons'])->toBe([['reason' => 'noScript']])
            ->and(Plugin::getInstance()->getSpam()->find($form->id))->toBe([]);
    });

    it('forgets spam after the retention period', function() {
        $form = Forms::save();
        sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]]));
        sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]]));
        $rows = Plugin::getInstance()->getSpam()->find($form->id);
        Db::update(Table::SPAM, ['dateCreated' => Db::prepareDateForDb(new DateTime('-31 days'))], ['id' => $rows[1]['id']]);

        expect(Plugin::getInstance()->getSpam()->deleteExpired())->toBe(1)
            ->and(array_column(Plugin::getInstance()->getSpam()->find($form->id), 'id'))->toBe([$rows[0]['id']]);
    });

    it('creates no elements, emails or queue jobs for a burst of 1,000 spam posts', function() {
        $form = Forms::save();
        $count = static fn(string $table): int => (int)(new Query())->from($table)->count();
        // Craft 6 queues jobs in Laravel's table.
        $queue = CraftApp::isCraft6() ? '{{%jobs}}' : CraftTable::QUEUE;
        $before = ['elements' => $count(CraftTable::ELEMENTS), 'queue' => $count($queue)];
        $emails = 0;
        Event::on(Mailer::class, Mailer::EVENT_BEFORE_SEND, $handler = static function() use (&$emails): void {
            $emails++;
        });
        $bots = [
            fn() => sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]])),
            fn() => sendAs($form, humanAnswers(['qf' => ['url' => 'https://spam.example'] + Visitor::qf($form)])),
            fn() => sendAs($form, humanAnswers(['qf' => Visitor::qf($form, 0)])),
            fn() => sendAs($form, humanAnswers(['qf' => ['stamp' => 'forged'] + Visitor::qf($form)])),
        ];
        try {
            $started = microtime(true);
            for ($i = 0; $i < 1000; $i++) {
                expect($bots[$i % 4]()->isSpam())->toBeTrue();
            }
            $seconds = microtime(true) - $started;
        } finally {
            Event::off(Mailer::class, Mailer::EVENT_BEFORE_SEND, $handler);
        }

        expect($count(CraftTable::ELEMENTS))->toBe($before['elements'])
            ->and($count($queue))->toBe($before['queue'])
            ->and($emails)->toBe(0)
            ->and(Submission::find()->formId($form->id)->count())->toEqual(0)
            ->and((int)(new Query())->from(Table::SPAM)->where(['formId' => $form->id])->count())->toBe(Spam::ROWS_PER_FORM)
            ->and($seconds)->toBeLessThan(60.0);
    });
});

describe('the optional services', function() {
    it('asks nothing of any server while no service has keys', function() {
        $log = recordRequests();
        $form = Forms::save(overrides: ['settings' => ['captcha' => 'turnstile', 'spamService' => 'akismet']]);
        $html = (string)Plugin::getInstance()->getRenderer()->render($form->handle);
        $results = [sendAs($form, humanAnswers()), sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]]))];

        expect(count($log))->toBe(0)
            ->and($html)->not->toContain('data-qf-captcha')
            ->and(preg_match_all('~https?://(?!test\.example\.test)[^"\'\s]+~', $html))->toBe(0)
            ->and($results[0]->submission)->toBeInstanceOf(Submission::class)
            ->and($results[1]->isSpam())->toBeTrue();
    });

    it('shows a captcha only once it has keys, and waits for consent if the site asks', function() {
        withKeys(['turnstileSiteKey' => '0x4AAA-site', 'turnstileSecretKey' => '$QF_TEST_TURNSTILE']);
        $form = Forms::save(overrides: ['settings' => ['captcha' => 'turnstile']]);
        $box = (new Dom((string)Plugin::getInstance()->getRenderer()->render($form->handle)))->one('//*[@data-qf-captcha]');
        expect($box->getAttribute('data-qf-captcha'))->toBe('turnstile')
            ->and($box->getAttribute('data-qf-sitekey'))->toBe('0x4AAA-site')
            ->and($box->hasAttribute('data-qf-consent'))->toBeFalse();

        Plugin::getInstance()->getSettings()->captchaAfterConsent = true;
        $box = (new Dom((string)Plugin::getInstance()->getRenderer()->render($form->handle)))->one('//*[@data-qf-captcha]');
        expect($box->hasAttribute('data-qf-consent'))->toBeTrue()
            ->and($box->getAttribute('data-qf-consent-message'))->toStartWith('This form can be sent once you allow its spam check');
    });

    it('checks a captcha’s answer with its service, and doesn’t ask while the cheap checks catch the post', function() {
        withKeys(['turnstileSiteKey' => 'site', 'turnstileSecretKey' => '$QF_TEST_TURNSTILE']);
        $form = Forms::save(overrides: ['settings' => ['captcha' => 'turnstile']]);
        $log = recordRequests([jsonAnswer(['success' => true]), jsonAnswer(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        expect(caughtFor(sendAs($form, humanAnswers(['cf-turnstile-response' => 'good']))))->toBe([])
            ->and(caughtFor(sendAs($form, humanAnswers(['cf-turnstile-response' => 'bad']))))->toBe(['captcha'])
            ->and(caughtFor(sendAs($form, humanAnswers())))->toBe(['captcha'])
            ->and(caughtFor(sendAs($form, humanAnswers(['qf' => ['form' => $form->uid], 'cf-turnstile-response' => 'x']))))->toBe(['noScript'])
            ->and(count($log))->toBe(2);
        parse_str((string)$log[0]['request']->getBody(), $sent);
        expect((string)$log[0]['request']->getUri())->toBe('https://challenges.cloudflare.com/turnstile/v0/siteverify')
            ->and($sent)->toBe(['secret' => 'secret-for-QF_TEST_TURNSTILE', 'response' => 'good']);
    });

    it('lets a post through on the other checks when a service can’t be asked', function() {
        withKeys(['turnstileSiteKey' => 'site', 'turnstileSecretKey' => '$QF_TEST_TURNSTILE', 'akismetApiKey' => '$QF_TEST_AKISMET']);
        $form = Forms::save(overrides: ['settings' => ['captcha' => 'turnstile', 'spamService' => 'akismet']]);
        recordRequests([
            new ConnectException('Down', new Request('POST', 'https://challenges.cloudflare.com')),
            new Response(500),
            jsonAnswer(['success' => false, 'error-codes' => ['internal-error']]),
            new Response(200, [], 'invalid'),
        ]);

        expect(sendAs($form, humanAnswers(['cf-turnstile-response' => 'x']))->submission)->toBeInstanceOf(Submission::class)
            ->and(sendAs($form, humanAnswers(['cf-turnstile-response' => 'x']))->submission)->toBeInstanceOf(Submission::class);
    });

    it('reads each captcha’s answer', function(string $provider, array $keys, array $input, Response $answer, ?bool $expected, string $host) {
        $settings = withKeys($keys);
        $settings->recaptchaMinScore = 0.5;
        $log = recordRequests([$answer]);

        expect((new Providers($settings))->verifyCaptcha($provider, $input, '203.0.113.7'))->toBe($expected)
            ->and($log[0]['request']->getUri()->getHost())->toBe($host);
    })->with([
        'reCAPTCHA, a person' => ['recaptcha', ['recaptchaSiteKey' => 's', 'recaptchaSecretKey' => '$QF_TEST_RECAPTCHA'], ['g-recaptcha-response' => 'x'], jsonAnswer(['success' => true, 'score' => 0.7]), true, 'www.google.com'],
        'reCAPTCHA, a bot' => ['recaptcha', ['recaptchaSiteKey' => 's', 'recaptchaSecretKey' => '$QF_TEST_RECAPTCHA'], ['g-recaptcha-response' => 'x'], jsonAnswer(['success' => true, 'score' => 0.1]), false, 'www.google.com'],
        'reCAPTCHA over its quota, scoring everyone 0.9' => ['recaptcha', ['recaptchaSiteKey' => 's', 'recaptchaSecretKey' => '$QF_TEST_RECAPTCHA'], ['g-recaptcha-response' => 'x'], jsonAnswer(['success' => true, 'score' => 0.9]), null, 'www.google.com'],
        'reCAPTCHA over its quota, with an error' => ['recaptcha', ['recaptchaSiteKey' => 's', 'recaptchaSecretKey' => '$QF_TEST_RECAPTCHA'], ['g-recaptcha-response' => 'x'], jsonAnswer(['success' => false, 'error-codes' => ['invalid-input-secret']]), null, 'www.google.com'],
        'reCAPTCHA, a used answer' => ['recaptcha', ['recaptchaSiteKey' => 's', 'recaptchaSecretKey' => '$QF_TEST_RECAPTCHA'], ['g-recaptcha-response' => 'x'], jsonAnswer(['success' => false, 'error-codes' => ['timeout-or-duplicate']]), false, 'www.google.com'],
        'hCaptcha, a person' => ['hcaptcha', ['hcaptchaSiteKey' => 's', 'hcaptchaSecretKey' => '$QF_TEST_HCAPTCHA'], ['h-captcha-response' => 'x'], jsonAnswer(['success' => true]), true, 'api.hcaptcha.com'],
        'hCaptcha, a bot' => ['hcaptcha', ['hcaptchaSiteKey' => 's', 'hcaptchaSecretKey' => '$QF_TEST_HCAPTCHA'], ['h-captcha-response' => 'x'], jsonAnswer(['success' => false, 'error-codes' => ['invalid-input-response']]), false, 'api.hcaptcha.com'],
        'Friendly Captcha, a person' => ['friendlycaptcha', ['friendlyCaptchaSiteKey' => 's', 'friendlyCaptchaApiKey' => '$QF_TEST_FRC'], ['frc-captcha-response' => 'x'], jsonAnswer(['success' => true]), true, 'global.frcapi.com'],
        'Friendly Captcha, a bot' => ['friendlycaptcha', ['friendlyCaptchaSiteKey' => 's', 'friendlyCaptchaApiKey' => '$QF_TEST_FRC'], ['frc-captcha-response' => 'x'], jsonAnswer(['success' => false, 'error' => ['error_code' => 'response_invalid']], 200), false, 'global.frcapi.com'],
        'Friendly Captcha, a wrong key' => ['friendlycaptcha', ['friendlyCaptchaSiteKey' => 's', 'friendlyCaptchaApiKey' => '$QF_TEST_FRC'], ['frc-captcha-response' => 'x'], jsonAnswer(['success' => false, 'error' => ['error_code' => 'auth_invalid']], 401), null, 'global.frcapi.com'],
    ]);

    it('reads each content service’s verdict', function(string $service, array $keys, Response $answer, ?bool $expected, string $url) {
        $settings = withKeys($keys);
        $log = recordRequests([$answer]);
        $post = ['text' => 'Hello', 'email' => 'ada@example.com', 'name' => 'Ada', 'ip' => '203.0.113.7', 'userAgent' => 'Test', 'site' => 'https://test.example.test/'];

        expect((new Providers($settings))->isSpam($service, $post))->toBe($expected)
            ->and((string)$log[0]['request']->getUri())->toBe($url)
            ->and((string)$log[0]['request']->getBody())->toContain('Hello');
    })->with([
        'Akismet, spam' => ['akismet', ['akismetApiKey' => '$QF_TEST_AKISMET'], new Response(200, [], 'true'), true, 'https://rest.akismet.com/1.1/comment-check'],
        'Akismet, not spam' => ['akismet', ['akismetApiKey' => '$QF_TEST_AKISMET'], new Response(200, [], 'false'), false, 'https://rest.akismet.com/1.1/comment-check'],
        'Akismet, a wrong key' => ['akismet', ['akismetApiKey' => '$QF_TEST_AKISMET'], new Response(200, [], 'invalid'), null, 'https://rest.akismet.com/1.1/comment-check'],
        'CleanTalk, spam' => ['cleantalk', ['cleantalkApiKey' => '$QF_TEST_CLEANTALK'], jsonAnswer(['allow' => 0, 'comment' => 'Spam']), true, 'https://moderate.cleantalk.org/api2.0'],
        'CleanTalk, not spam' => ['cleantalk', ['cleantalkApiKey' => '$QF_TEST_CLEANTALK'], jsonAnswer(['allow' => 1]), false, 'https://moderate.cleantalk.org/api2.0'],
        'CleanTalk, an error' => ['cleantalk', ['cleantalkApiKey' => '$QF_TEST_CLEANTALK'], jsonAnswer(['errno' => 1, 'errstr' => 'Bad key']), null, 'https://moderate.cleantalk.org/api2.0'],
        'OOPSpam, spam' => ['oopspam', ['oopspamApiKey' => '$QF_TEST_OOPSPAM'], jsonAnswer(['Score' => 5]), true, 'https://api.oopspam.com/v1/spamdetection'],
        'OOPSpam, not spam' => ['oopspam', ['oopspamApiKey' => '$QF_TEST_OOPSPAM'], jsonAnswer(['Score' => 1]), false, 'https://api.oopspam.com/v1/spamdetection'],
    ]);

    it('asks a content service only about valid answers that pass the built-in checks', function() {
        withKeys(['akismetApiKey' => '$QF_TEST_AKISMET']);
        $form = Forms::save(overrides: ['settings' => ['spamService' => 'akismet']]);
        $log = recordRequests([new Response(200, [], 'true')]);

        expect(sendAs($form, humanAnswers(['email' => 'ada@']))->errors)->not->toBe([])
            ->and(caughtFor(sendAs($form, humanAnswers(['qf' => ['form' => $form->uid]]))))->toBe(['noScript'])
            ->and(caughtFor(sendAs($form, humanAnswers())))->toBe(['service'])
            ->and(count($log))->toBe(1);
    });

    it('never sends a content service the answers kept encrypted', function() {
        withKeys(['akismetApiKey' => '$QF_TEST_AKISMET']);
        $settings = Plugin::getInstance()->getSettings();
        $settings->encryptionKey = '$QF_TEST_SPAM_ENCRYPTION_KEY';
        $_SERVER['QF_TEST_SPAM_ENCRYPTION_KEY'] = $_ENV['QF_TEST_SPAM_ENCRYPTION_KEY'] = Encryption::newKey();
        putenv('QF_TEST_SPAM_ENCRYPTION_KEY=' . $_ENV['QF_TEST_SPAM_ENCRYPTION_KEY']);
        Plugin::getInstance()->getEncryption()->reset();
        try {
            $document = Forms::withField(3, ['settings' => ['rows' => 6, 'encrypt' => true]]);
            $document['settings']['spamService'] = 'akismet';
            $form = Plugin::getInstance()->getForms()->save($document, FormsService::SOURCE_CONSOLE);
            $log = recordRequests([new Response(200, [], 'false')]);

            expect(caughtFor(sendAs($form, humanAnswers(['message' => 'A private matter about my health']))))->toBe([])
                ->and(count($log))->toBe(1)
                ->and(urldecode((string)$log[0]['request']->getBody()))->not->toContain('private matter')
                ->and(urldecode((string)$log[0]['request']->getBody()))->toContain('ada@example.com');
        } finally {
            unset($_SERVER['QF_TEST_SPAM_ENCRYPTION_KEY'], $_ENV['QF_TEST_SPAM_ENCRYPTION_KEY']);
            putenv('QF_TEST_SPAM_ENCRYPTION_KEY');
            Plugin::getInstance()->getEncryption()->reset();
        }
    });

    it('takes secret keys only as environment variables', function() {
        $settings = new Settings(['turnstileSiteKey' => 'public-site-key', 'turnstileSecretKey' => 'written-out', 'akismetApiKey' => '$AKISMET_KEY']);

        expect($settings->validate())->toBeFalse()
            ->and(array_keys($settings->getErrors()))->toBe(['turnstileSecretKey'])
            ->and($settings->getFirstError('turnstileSecretKey'))->toContain('$TURNSTILE_SECRET_KEY');
    });

    it('takes an unset environment variable as no key', function() {
        $settings = new Settings(['turnstileSiteKey' => 'site', 'turnstileSecretKey' => '$QF_TEST_NOT_SET']);

        expect((new Providers($settings))->hasCaptcha('turnstile'))->toBeFalse();
    });
});

describe('the honeypot', function() {
    it('is hidden from people, screen readers and the tab key, and only there when the form has it', function() {
        $form = Forms::save();
        $dom = new Dom((string)Plugin::getInstance()->getRenderer()->render($form->handle));
        $input = $dom->one('//input[@name="qf[url]"]');
        $wrapper = $input->parentNode;

        expect($input->getAttribute('tabindex'))->toBe('-1')
            ->and($input->getAttribute('autocomplete'))->toBe('off')
            ->and($wrapper->getAttribute('aria-hidden'))->toBe('true')
            ->and($wrapper->getAttribute('class'))->toBe('qf-visually-hidden')
            ->and(Dom::text($dom->one('//label[@for="' . $input->getAttribute('id') . '"]')))->toBe('Leave this field empty');

        $off = Forms::save('off', ['settings' => ['honeypot' => false]]);
        expect((string)Plugin::getInstance()->getRenderer()->render($off->handle))->not->toContain('qf[url]');
    });
});
