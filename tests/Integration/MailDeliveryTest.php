<?php

use craft\helpers\App;
use craft\mail\transportadapters\Smtp;
use craft\models\MailSettings;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Emails;
use wedevstudios\quickforms\tests\Support\CraftApp;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;

/*
 * Real delivery over SMTP into a Mailpit server, through each way a site can send: Craft 5's mailer, and on Craft 6
 * both the adapter's `craft-transport` mailer (a Craft 5 transport adapter in project config) and a Laravel mailer.
 * Skipped unless QF_MAILPIT names the server, as `host:smtpPort:apiPort`, e.g.
 * `docker run -d --name qf-test-mailpit -p 127.0.0.1:1126:1025 -p 127.0.0.1:8126:8025 axllent/mailpit`
 * and `QF_MAILPIT=127.0.0.1:1126:8126`.
 */

/** @return array{string, int, int}|null */
function mailpit(): ?array
{
    $value = getenv('QF_MAILPIT');
    if (!is_string($value) || preg_match('/^([\w.-]+):(\d+):(\d+)$/', $value, $m) !== 1) {
        return null;
    }

    return [$m[1], (int)$m[2], (int)$m[3]];
}

/** @return array<string, mixed> Mailpit's message with this subject, in full */
function mailpitMessage(string $subject): array
{
    [$host, , $api] = mailpit();
    for ($i = 0; $i < 50; $i++) {
        $list = json_decode((string)file_get_contents("http://$host:$api/api/v1/search?query=" . rawurlencode("subject:\"$subject\"")), true);
        if (($list['messages'] ?? []) !== []) {
            return json_decode((string)file_get_contents("http://$host:$api/api/v1/message/{$list['messages'][0]['ID']}"), true);
        }
        usleep(100_000);
    }
    throw new RuntimeException("Mailpit has no email “{$subject}”.");
}

/** Queues the contact form's notification with a PDF, sends it, and returns what Mailpit got. */
function deliverToMailpit(string $subject): array
{
    $document = Forms::contact('contact', ['notifications' => [[
        'name' => 'To the team',
        'to' => 'team@example.com',
        'replyTo' => '{field:email}',
        'fromName' => 'Quick Forms tests',
        'fromEmail' => 'forms@example.com',
        'subject' => $subject,
        'body' => "**Hello**,\n\n{allAnswers}",
        'attachPdf' => true,
    ]]]);
    $form = Plugin::getInstance()->getForms()->save($document, 'console');
    $result = Plugin::getInstance()->getSubmit()->submit($form, [
        'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.com', 'message' => 'Über façade.', 'agree' => '1',
        'qf' => Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
    expect($result->success)->toBeTrue();
    $id = (int)(new craft\db\Query())->select(['id'])->from(Table::EMAILS)->where(['formId' => $form->id])->scalar();
    Plugin::getInstance()->getEmails()->send($id);
    $row = Plugin::getInstance()->getEmails()->one($id);
    expect($row['error'])->toBeNull()
        ->and($row['state'])->toBe(Emails::SENT);

    return mailpitMessage($subject);
}

function expectDelivered(array $message, string $subject): void
{
    expect($message['Subject'])->toBe($subject)
        ->and(array_column($message['From'] === null ? [] : [$message['From']], 'Address'))->toBe(['forms@example.com'])
        ->and($message['From']['Name'])->toBe('Quick Forms tests')
        ->and(array_column($message['To'], 'Address'))->toBe(['team@example.com'])
        ->and(array_column($message['ReplyTo'], 'Address'))->toBe(['ada@example.com'])
        ->and($message['HTML'])->toContain('<strong>Hello</strong>')
        ->and($message['HTML'])->toContain('Über façade.')
        ->and($message['Text'])->toContain('First name: Ada')
        ->and(count($message['Attachments']))->toBe(1)
        ->and($message['Attachments'][0]['ContentType'])->toBe('application/pdf');
}

beforeEach(function() {
    if (mailpit() === null) {
        $this->markTestSkipped('QF_MAILPIT isn’t set.');
    }
});

it('delivers through Craft 5’s mailer', function() {
    if (CraftApp::isCraft6()) {
        $this->markTestSkipped('Craft 5 only.');
    }
    [$host, $port] = mailpit();
    $before = Craft::$app->getMailer();
    $settings = new MailSettings(['fromEmail' => 'site@example.com', 'fromName' => 'Site', 'transportType' => Smtp::class, 'transportSettings' => ['host' => $host, 'port' => (string)$port, 'useAuthentication' => false]]);
    Craft::$app->set('mailer', Craft::createObject(App::mailerConfig($settings)));
    try {
        $subject = 'Craft 5 SMTP ' . bin2hex(random_bytes(4));
        expectDelivered(deliverToMailpit($subject), $subject);
    } finally {
        Craft::$app->set('mailer', $before);
    }
});

it('delivers through Craft 6’s craft-transport mailer, made from a Craft 5 transport adapter', function() {
    if (!CraftApp::isCraft6()) {
        $this->markTestSkipped('Craft 6 only.');
    }
    [$host, $port] = mailpit();
    // What the adapter does for a site whose project config names a transport and that chose no Laravel mailer.
    $compatibility = new CraftCms\Yii2Adapter\Mail\LegacyTransportCompatibility();
    $transport = (new ReflectionMethod($compatibility, 'createTransport'))->invoke($compatibility, Smtp::class, ['host' => $host, 'port' => (string)$port, 'useAuthentication' => false]);
    app('mail.manager')->extend('craft-transport', static fn() => $transport);
    config(['mail.mailers.craft-transport' => ['transport' => 'craft-transport'], 'mail.default' => 'craft-transport']);
    app('mail.manager')->purge('craft-transport');

    $subject = 'Craft 6 craft-transport ' . bin2hex(random_bytes(4));
    expectDelivered(deliverToMailpit($subject), $subject);
});

it('delivers through a Laravel SMTP mailer on Craft 6', function() {
    if (!CraftApp::isCraft6()) {
        $this->markTestSkipped('Craft 6 only.');
    }
    [$host, $port] = mailpit();
    config(['mail.mailers.qf-smtp' => ['transport' => 'smtp', 'host' => $host, 'port' => $port, 'encryption' => null, 'username' => null, 'password' => null], 'mail.default' => 'qf-smtp']);
    app('mail.manager')->purge('qf-smtp');

    $subject = 'Craft 6 Laravel SMTP ' . bin2hex(random_bytes(4));
    expectDelivered(deliverToMailpit($subject), $subject);
});
