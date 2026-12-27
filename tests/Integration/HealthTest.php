<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\console\controllers\HealthController;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Emails;
use wedevstudios\quickforms\services\Health;
use wedevstudios\quickforms\services\Overview;
use wedevstudios\quickforms\services\SenderCheck;
use wedevstudios\quickforms\tests\Support\CapturedMail;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\widgets\NeedsAttention;
use yii\console\ExitCode;

/*
 * Form health: each alert opens once, is emailed once, resolves when the problem goes, and opens again when it
 * comes back; the overview's figures; the checks after an upgrade; the dashboard widget and the console commands.
 */

beforeEach(function() {
    // Requests without a transaction in other tests may have left incidents and state behind.
    Db::delete(Table::ALERTS);
    Db::delete(Table::STATE);
    Plugin::getInstance()->getSettings()->alertRecipients = 'ops@example.com';
    // A sender domain with SPF, so it isn't a problem unless a test says so.
    SenderCheck::$resolver = static fn(string $host): array => ['v=spf1 -all'];
    healthService()->schedulerRan();
});

afterEach(function() {
    SenderCheck::$resolver = null;
});

/** Signs in a saved user with these permissions: Craft 6 looks the signed-in user up. */
function signedInWith(string ...$permissions): void
{
    Craft::$app->getUser()->setIdentity(savedUserWith('qf-health-' . bin2hex(random_bytes(3)), ...$permissions));
}

function healthService(): Health
{
    return Plugin::getInstance()->getHealth();
}

/** @return list<array<string, mixed>> Oldest first */
function incidents(?string $kind = null): array
{
    return (new Query())->from(Table::ALERTS)->where($kind !== null ? ['kind' => $kind] : [])->orderBy(['id' => SORT_ASC])->all();
}

/** The alert emails written so far. */
function alertEmails(): int
{
    return (int)(new Query())->from(Table::EMAILS)->where(['kind' => Emails::KIND_ALERT])->count();
}

/** Adds a row to the email log as if it was sent or failed some seconds ago. */
function loggedEmail(string $state, int $secondsAgo, string $error = ''): int
{
    $date = Db::prepareDateForDb(new DateTime("-$secondsAgo seconds"));
    Db::insert(Table::EMAILS, [
        'formId' => null,
        'kind' => Emails::KIND_NOTIFICATION,
        'state' => $state,
        'subject' => 'A notification',
        'fromEmail' => 'forms@example.com',
        'recipients' => '[]',
        'error' => $error !== '' ? $error : null,
        'dateCreated' => $date,
        'dateUpdated' => $date,
        'uid' => StringHelper::UUID(),
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID();
}

/** Sets a form's daily submissions in the funnel, by days ago. */
function funnelDays(int $formId, array $hitsByDaysAgo, string $step = 'submit'): void
{
    $zone = new DateTimeZone(Craft::$app->getTimeZone());
    foreach ($hitsByDaysAgo as $ago => $hits) {
        $day = (new DateTime('now', $zone))->setTime(0, 0)->modify("-$ago days")->format('Y-m-d');
        Db::delete(Table::FUNNEL, ['formId' => $formId, 'day' => $day, 'step' => $step]);
        Db::insert(Table::FUNNEL, ['formId' => $formId, 'day' => $day, 'step' => $step, 'hits' => $hits]);
    }
}

describe('alerts', function() {
    it('opens a failed email once, emails it once, resolves it once mail goes out, and opens it again', function() {
        loggedEmail(Emails::FAILED, 60, 'Mailbox full');
        expect(healthService()->emailFailed())->not->toBeNull();
        loggedEmail(Emails::FAILED, 30, 'Mailbox full');
        expect(healthService()->emailFailed())->toBeNull()
            ->and(healthService()->check())->toBe([])
            ->and(incidents(Health::KIND_EMAILS))->toHaveCount(1)
            ->and(alertEmails())->toBe(1)
            ->and(healthService()->open()[0]['title'] ?? null)->toBeNull();

        // People who may see submissions see it, with the count since mail last went out.
        signedInWith(Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS);
        expect(healthService()->open()[0]['title'])->toBe('2 emails couldn’t be sent');

        loggedEmail(Emails::SENT, 10);
        healthService()->check();
        expect(incidents(Health::KIND_EMAILS)[0]['dateResolved'])->not->toBeNull()
            ->and(healthService()->open())->toBe([]);

        loggedEmail(Emails::FAILED, 0, 'Mailbox full');
        expect(healthService()->check())->toHaveCount(1)
            ->and(incidents(Health::KIND_EMAILS))->toHaveCount(2)
            ->and(alertEmails())->toBe(2);
    });

    it('opens an integration whose last call failed, and resolves it after a good call', function() {
        $hook = ['uid' => StringHelper::UUID(), 'name' => 'To our CRM', 'enabled' => true, 'type' => 'webhook', 'settings' => ['url' => 'https://hooks.example.com/forms', 'secret' => ''], 'mapping' => [], 'when' => null];
        $form = Plugin::getInstance()->getForms()->save(Forms::contact('contact', ['integrations' => [$hook]]), 'console');
        Db::insert(Table::INTEGRATION_STATE, [
            'formId' => $form->id,
            'integrationUid' => $hook['uid'],
            'lastOkAt' => Db::prepareDateForDb(new DateTime('-2 hours')),
            'lastErrorAt' => Db::prepareDateForDb(new DateTime('-1 hour')),
            'lastError' => 'The server answered 500.',
        ]);

        expect(healthService()->check())->toHaveCount(1)
            ->and(healthService()->check())->toBe([])
            ->and(alertEmails())->toBe(1);
        signedInWith(Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS);
        expect(healthService()->open()[0])->toMatchArray(['kind' => Health::KIND_DELIVERIES, 'formId' => $form->id])
            ->and(healthService()->open()[0]['title'])->toContain('To our CRM');

        Db::update(Table::INTEGRATION_STATE, ['lastOkAt' => Db::prepareDateForDb(new DateTime())], ['formId' => $form->id]);
        healthService()->check();
        expect(healthService()->open())->toBe([])
            ->and(incidents(Health::KIND_DELIVERIES)[0]['dateResolved'])->not->toBeNull();

        // A stopped integration is a problem however long ago it failed.
        Db::update(Table::INTEGRATION_STATE, ['stoppedAt' => Db::prepareDateForDb(new DateTime('-3 days'))], ['formId' => $form->id]);
        expect(healthService()->check())->toHaveCount(1)
            ->and(alertEmails())->toBe(2);
    });

    it('opens when the scheduler stops running, and resolves when it runs', function() {
        $now = new DateTime();
        expect(healthService()->check(now: $now))->toBe([]);

        $later = (clone $now)->modify('+2 hours');
        expect(healthService()->check(now: $later))->toHaveCount(1)
            ->and(healthService()->check(now: (clone $later)->modify('+1 minute')))->toBe([])
            ->and(alertEmails())->toBe(1);
        expect(healthService()->open()[0]['kind'])->toBe(Health::KIND_SCHEDULER);

        healthService()->schedulerRan();
        healthService()->check();
        expect(healthService()->open())->toBe([]);
    });

    it('opens a form that has gone quiet, keeps it open until it’s well, and leaves rare forms alone', function() {
        $form = Forms::save('contact');
        $rare = Forms::save('rare');
        // Four a day for the four weeks before last week; nothing since.
        funnelDays($form->id, array_fill_keys(range(8, 35), 4));
        funnelDays($rare->id, [10 => 1, 20 => 1]);

        expect(array_keys(healthService()->quietForms()))->toBe([$form->id]);
        $opened = healthService()->check(true);
        expect($opened)->toHaveCount(1)
            ->and(incidents(Health::KIND_QUIET)[0]['formId'])->toBe($form->id)
            ->and(healthService()->check(true))->toBe([])
            ->and(alertEmails())->toBe(1);

        // One submission yesterday: no longer below a fifth of the usual, but not well yet either.
        funnelDays($form->id, [1 => 1]);
        healthService()->check(true);
        expect(incidents(Health::KIND_QUIET)[0]['dateResolved'])->toBeNull();

        // Half the usual or more: well again.
        funnelDays($form->id, [1 => 4, 2 => 4]);
        healthService()->check(true);
        expect(incidents(Health::KIND_QUIET)[0]['dateResolved'])->not->toBeNull();
    });

    it('opens a sender domain without SPF or DMARC, and resolves it once it has one', function() {
        SenderCheck::$resolver = static fn(string $host): array => [];
        expect(healthService()->check(true))->toHaveCount(1)
            ->and(healthService()->open()[0]['kind'])->toBe(Health::KIND_SENDER)
            ->and(healthService()->check(true))->toBe([]);

        SenderCheck::$resolver = static fn(string $host): array => str_starts_with($host, '_dmarc.') ? ['v=DMARC1; p=reject'] : [];
        Craft::$app->getCache()->flush();
        healthService()->check(true);
        expect(healthService()->open())->toBe([]);
    });

    it('runs the slow checks once an hour unless asked', function() {
        SenderCheck::$resolver = static fn(string $host): array => [];
        $now = new DateTime();
        healthService()->setState('schedulerRanAt', (string)$now->getTimestamp());
        healthService()->check(now: $now);
        Db::delete(Table::ALERTS);
        expect(healthService()->check(now: (clone $now)->modify('+10 minutes')))->toBe([])
            ->and(array_column(incidents(), 'kind'))->toBe([])
            ->and(healthService()->check(now: (clone $now)->modify('+60 minutes')))->toHaveCount(1)
            ->and(array_column(incidents(), 'kind'))->toBe([Health::KIND_SENDER]);
    });

    it('emails the people who get alerts once for what opened together, in one message', function() {
        loggedEmail(Emails::FAILED, 60, 'Mailbox full');
        SenderCheck::$resolver = static fn(string $host): array => [];
        expect(healthService()->check(true))->toHaveCount(2)
            ->and(alertEmails())->toBe(1);

        deliverHealthEmails();
        $mail = CapturedMail::only();
        expect(CapturedMail::addresses($mail->getTo()))->toBe(['ops@example.com'])
            ->and($mail->getSubject())->toContain('2 things need attention')
            ->and($mail->getTextBody())->toContain('Mailbox full')
            ->and($mail->getTextBody())->toContain('quick-forms/overview');
    });
});

function deliverHealthEmails(): void
{
    foreach ((new Query())->select(['id'])->from(Table::EMAILS)->where(['state' => Emails::QUEUED])->column() as $id) {
        Plugin::getInstance()->getEmails()->send((int)$id);
    }
}

describe('the overview', function() {
    it('counts the last seven days against the seven before, from the plugin’s own rows', function() {
        $form = Forms::save('contact');
        funnelDays($form->id, [0 => 3, 2 => 5, 9 => 4]);
        funnelDays($form->id, [0 => 10, 2 => 6], 'start');
        Db::insert(Table::SPAM, ['formId' => $form->id, 'formVersion' => 1, 'language' => 'en-US', 'reasons' => '[]', 'answers' => '{}', 'meta' => '{}', 'dateCreated' => Db::prepareDateForDb(new DateTime())]);
        loggedEmail(Emails::SENT, 60);
        loggedEmail(Emails::FAILED, 30, 'Mailbox full');

        $figures = Plugin::getInstance()->getOverview()->figures();
        expect($figures['days'])->toHaveCount(Overview::DAYS)
            ->and($figures['sent'])->toBe(8)
            ->and($figures['sentBefore'])->toBe(4)
            ->and($figures['change'])->toBe(1.0)
            ->and($figures['spam'])->toBe(1)
            ->and($figures['started'])->toBe(8)
            ->and($figures['finishRate'])->toBe(0.5)
            ->and($figures['emails'])->toMatchArray(['sent' => 1, 'failed' => 1])
            ->and(end($figures['days'])['sent'])->toBe(3);
        $row = array_values(array_filter($figures['forms'], static fn(array $row): bool => $row['id'] === $form->id))[0];
        expect($row)->toMatchArray(['sent' => 8, 'finishRate' => 0.5, 'spam' => 1]);
    });
});

describe('the checks after an upgrade', function() {
    it('says what a form needs that isn’t set up', function() {
        $form = Forms::save('contact', ['settings' => ['captcha' => 'turnstile']]);
        $checks = array_column(healthService()->checks(), null, 'name');

        expect($checks['Database tables']['ok'])->toBeTrue()
            ->and($checks['The scheduler']['ok'])->toBeTrue()
            ->and($checks['Captchas and spam services']['ok'])->toBeFalse()
            ->and($checks['Captchas and spam services']['text'])->toContain('“' . $form->name . '”')
            ->and($checks['Live forms']['ok'])->toBeTrue()
            ->and($checks['Email layouts']['ok'])->toBeTrue();
    });

    it('stays to be seen until someone opens it, for each version', function() {
        expect(healthService()->checksPending())->toBeTrue();
        healthService()->checksSeen();
        expect(healthService()->checksPending())->toBeFalse();
        healthService()->setState(Health::STATE_CHECKED_VERSION, '0.0.1');
        expect(healthService()->checksPending())->toBeTrue();
    });
});

describe('the dashboard widget', function() {
    it('can be added by people who may see forms, and says when nothing needs attention', function() {
        signedInWith('accessPlugin-quick-forms');
        expect(NeedsAttention::isSelectable())->toBeFalse();
        signedInWith('accessPlugin-quick-forms', Permissions::VIEW_FORMS);
        expect(NeedsAttention::isSelectable())->toBeTrue()
            ->and((new NeedsAttention())->getBodyHtml())->toContain('Nothing needs attention.');

        healthService()->setState('schedulerRanAt', (string)strtotime('-3 hours'));
        expect((new NeedsAttention())->getBodyHtml())->toContain('scheduler');
    });
});

describe('the console commands', function() {
    it('tries a form with sample answers, storing nothing, and fails for a missing form or an open problem', function() {
        $form = Forms::save('contact');
        $controller = new class('health', Plugin::getInstance()) extends HealthController {
            public string $output = '';

            public function stdout($string): int|bool
            {
                $this->output .= $string;

                return true;
            }

            public function stderr($string): int|bool
            {
                return $this->stdout($string);
            }
        };
        $submissions = (int)(new Query())->from(Table::SUBMISSIONS)->count();

        $ok = $controller->actionTestSubmit('contact');
        $missing = $controller->actionTestSubmit('noSuchForm');
        healthService()->setState('schedulerRanAt', (string)strtotime('-3 hours'));
        healthService()->check();
        $problem = $controller->actionTestSubmit('contact');
        $output = $controller->output;

        expect($ok)->toBe(ExitCode::OK)
            ->and($missing)->toBe(ExitCode::DATAERR)
            ->and($problem)->toBe(ExitCode::UNSPECIFIED_ERROR)
            ->and($output)->toContain('Sample answers pass its rules')
            ->and((int)(new Query())->from(Table::SUBMISSIONS)->count())->toBe($submissions)
            ->and($form->id)->toBeInt();
    });
});
