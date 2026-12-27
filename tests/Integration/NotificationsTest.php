<?php

use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Emails;
use wedevstudios\quickforms\services\SenderCheck;
use wedevstudios\quickforms\tests\Support\CapturedMail;
use wedevstudios\quickforms\tests\Support\CraftApp;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\UploadFiles;
use wedevstudios\quickforms\tests\Support\Visitor;

/*
 * Notifications and their delivery: what a form's notifications may say and who they may go to, how an email is put
 * together from the answers, and how its row is sent once, again after a lost job, and never twice.
 */

/** @return array<string, mixed> */
function notification(array $changes = []): array
{
    return [
        'uid' => StringHelper::UUID(),
        'name' => 'To the team',
        'to' => 'team@example.com',
        'replyTo' => '{field:email}',
        'subject' => 'New message from {field:firstName}',
        'body' => "Someone wrote to {form.name}:\n\n{allAnswers}",
        ...$changes,
    ];
}

/** @param list<array<string, mixed>> $notifications */
function notifiedDocument(array $notifications, array $settings = []): array
{
    return Forms::contact('contact', ['notifications' => $notifications, 'settings' => ['submitLabel' => 'Send message', ...$settings]]);
}

/** @param list<array<string, mixed>> $notifications */
function notifiedForm(array $notifications, array $settings = []): Form
{
    return Plugin::getInstance()->getForms()->save(notifiedDocument($notifications, $settings), 'console');
}

function sendContact(Form $form, array $changes = []): SubmitResult
{
    return Plugin::getInstance()->getSubmit()->submit($form, [
        'firstName' => 'Ada',
        'lastName' => 'Lovelace',
        'email' => 'ada@example.com',
        'topic' => 'support',
        'message' => 'Hello there.',
        'agree' => '1',
        ...$changes,
        'qf' => Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
}

/** What the queue's jobs run: every queued email, once. Returns how many there were. */
function deliverQueued(): int
{
    $ids = (new Query())->select(['id'])->from(Table::EMAILS)->where(['state' => Emails::QUEUED])->orderBy(['id' => SORT_ASC])->column();
    foreach ($ids as $id) {
        Plugin::getInstance()->getEmails()->send((int)$id);
    }

    return count($ids);
}

/** @return list<array<string, mixed>> Oldest first */
function emailRows(array $filters = []): array
{
    return array_reverse(Plugin::getInstance()->getEmails()->find($filters, 100));
}

function queuedJobs(): int
{
    return (int)(new Query())->from(CraftApp::isCraft6() ? '{{%jobs}}' : CraftTable::QUEUE)->count();
}

function documentErrors(array $notification, array $settings = []): array
{
    return Plugin::getInstance()->getDocuments()->check(notifiedDocument([$notification], $settings));
}

describe('what a notification may say', function() {
    it('takes a notification that’s in order', function() {
        expect(documentErrors(notification()))->toBe([])
            ->and(documentErrors(notification(['to' => '$TEAM_EMAIL, {field:email}', 'fromEmail' => '$FORMS_FROM', 'fromName' => 'Our team'])))->toBe([]);
    });

    it('refuses what a notification can’t have', function(array $changes, string $path, string $message, array $settings = []) {
        $errors = documentErrors(notification($changes), $settings);
        expect($errors)->toHaveKey("notifications.0.$path")
            ->and($errors["notifications.0.$path"])->toContain($message);
    })->with([
        'no one to send to' => [['to' => ''], 'to', 'Give at least one address'],
        'not an address' => [['to' => 'team@example.com, nobody'], 'to', '“nobody” isn’t an email address.'],
        'a field that isn’t there' => [['to' => '{field:missing}'], 'to', 'There’s no field “missing”.'],
        'a field that isn’t an email field' => [['to' => '{field:firstName}'], 'to', 'Only an email field’s answer can be an address'],
        'too many addresses' => [['to' => implode(', ', array_map(fn($i) => "p$i@example.com", range(1, 21)))], 'to', '20 addresses at most'],
        'two reply-to addresses' => [['replyTo' => 'a@example.com, b@example.com'], 'replyTo', 'Give one address.'],
        'an answer in From' => [['fromEmail' => '{field:email}'], 'fromEmail', 'The From address is always yours.'],
        'a placeholder in the From name' => [['fromName' => '{field:firstName}'], 'fromName', 'can’t have placeholders'],
        'a line break in a header' => [['subject' => "Hi\r\nBcc: x@example.com"], 'subject', 'This must be one line.'],
        'no subject' => [['subject' => ' '], 'subject', 'Give the email a subject.'],
        'an unknown placeholder in the subject' => [['subject' => 'Hi {field:nobody}'], 'subject', 'nobody'],
        'an unknown placeholder in the message' => [['body' => 'Hi {secret}'], 'body', 'secret'],
        'a layout that isn’t there' => [['layout' => 'missing'], 'layout', 'There’s no email layout “missing”.'],
        'attachments from a form that keeps nothing' => [['attachPdf' => true], 'attachPdf', 'can’t attach them', ['storeData' => false]],
        'recipients chosen by a text field' => [['routes' => ['field' => 'x', 'map' => [['value' => 'a', 'to' => 'a@example.com']]]], 'routes.field', 'Choose a dropdown or radio buttons field.'],
        'a setting that doesn’t exist' => [['bcc' => 'x@example.com'], 'bcc', 'This setting doesn’t exist.'],
        'conditions that aren’t' => [['when' => ['match' => 'all', 'conditions' => [['field' => 'nope', 'operator' => 'is', 'value' => 'x']]]], 'when.conditions.0.field', ''],
    ]);

    it('takes recipients chosen by an answer, as addresses only', function() {
        $document = notifiedDocument([]);
        $topic = Plugin::getInstance()->getDocuments()->fieldByHandle(Plugin::getInstance()->getDocuments()->normalize($document), 'topic');
        $routes = fn(string $to) => ['routes' => ['field' => $topic['uid'], 'map' => [['value' => 'sales', 'to' => $to]]]];
        $check = fn(array $changes) => Plugin::getInstance()->getDocuments()->check(['notifications' => [notification($changes)]] + $document);

        expect($check($routes('sales@example.com')))->toBe([])
            ->and($check($routes('{field:email}')))->toHaveKey('notifications.0.routes.map.0.to');
    });

    it('lets only people who may change advanced settings change who gets emails', function() {
        $documents = Plugin::getInstance()->getDocuments();
        $old = $documents->normalize(notifiedDocument([notification()]));
        $uid = $old['notifications'][0]['uid'];
        $with = fn(array $changes) => ['notifications' => [array_merge($old['notifications'][0], $changes)]] + $old;

        expect($documents->advancedChanges($old, $with(['subject' => 'Another subject', 'body' => 'Another message', 'enabled' => false])))->toBe([])
            ->and($documents->advancedChanges($old, $with(['to' => 'me@example.com'])))->toBe(["notifications.$uid"])
            ->and($documents->advancedChanges($old, $with(['fromEmail' => 'me@example.com'])))->toBe(["notifications.$uid"])
            ->and($documents->advancedChanges($old, $with(['attachPdf' => true])))->toBe(["notifications.$uid"])
            ->and($documents->advancedChanges($old, ['notifications' => []] + $old))->toBe(["notifications.$uid"]);
    });
});

describe('delivery', function() {
    it('writes a row per notification, queues it, and sends it through the site’s mailer', function() {
        $form = notifiedForm([notification(), notification(['name' => 'Off', 'enabled' => false])]);
        $jobs = queuedJobs();
        $result = sendContact($form);

        $rows = emailRows(['formId' => $form->id]);
        expect($result->success)->toBeTrue()
            ->and($rows)->toHaveCount(1)
            ->and($rows[0]['state'])->toBe(Emails::QUEUED)
            ->and($rows[0]['submissionId'])->toBe((int)$result->submission->id)
            ->and(queuedJobs())->toBe($jobs + 1)
            ->and(CapturedMail::$sent)->toBe([]);

        deliverQueued();
        $email = CapturedMail::only();
        $from = Compat::mailFrom(null);
        expect(CapturedMail::addresses($email->getFrom()))->toBe([$from['email']])
            ->and(CapturedMail::addresses($email->getTo()))->toBe(['team@example.com'])
            ->and(CapturedMail::addresses($email->getReplyTo()))->toBe(['ada@example.com'])
            ->and($email->getSubject())->toBe('New message from Ada')
            ->and($email->getTextBody())->toContain("Someone wrote to Contact us:\n\nFirst name: Ada\nLast name: Lovelace\nEmail: ada@example.com")
            ->and($email->getHtmlBody())->toContain('<th style="text-align:left;vertical-align:top;padding:6px 12px 6px 0;">First name</th>')
            ->and(Plugin::getInstance()->getEmails()->one($rows[0]['id']))->toMatchArray(['state' => Emails::SENT, 'attempts' => 1, 'error' => null]);
    });

    it('sends an email once, however often its job runs', function() {
        $form = notifiedForm([notification()]);
        sendContact($form);
        $id = emailRows()[0]['id'];

        Plugin::getInstance()->getEmails()->send($id);
        Plugin::getInstance()->getEmails()->send($id);
        expect(CapturedMail::$sent)->toHaveCount(1);

        // A second job that comes while the first is sending finds the row taken.
        sendContact($form);
        $second = emailRows()[1]['id'];
        Db::update(Table::EMAILS, ['state' => Emails::SENDING], ['id' => $second]);
        Plugin::getInstance()->getEmails()->send($second);
        expect(CapturedMail::$sent)->toHaveCount(1);
    });

    it('queues again an email whose job was lost, and marks one stuck while sending as failed without sending it', function() {
        Plugin::getInstance()->getSettings()->alertRecipients = 'ops@example.com';
        $form = notifiedForm([notification()]);
        sendContact($form);
        sendContact($form);
        [$lost, $stuck] = array_column(emailRows(), 'id');
        $hourAgo = Db::prepareDateForDb(new DateTime('-1 hour'));
        Craft::$app->getDb()->createCommand()->update(Table::EMAILS, ['dateUpdated' => $hourAgo], ['id' => $lost])->execute();
        Craft::$app->getDb()->createCommand()->update(Table::EMAILS, ['state' => Emails::SENDING, 'dateUpdated' => $hourAgo], ['id' => $stuck])->execute();
        $jobs = queuedJobs();

        $swept = Plugin::getInstance()->getEmails()->sweep();
        expect($swept['requeued'])->toBe(1)
            ->and($swept['stuck'])->toBe(1)
            ->and(Plugin::getInstance()->getEmails()->one($stuck)['state'])->toBe(Emails::FAILED)
            ->and(Plugin::getInstance()->getEmails()->one($stuck)['error'])->toContain('may or may not have gone')
            // The lost row's job, and the alert about the stuck one.
            ->and(queuedJobs())->toBe($jobs + 2);

        // A sweep straight after doesn't queue the row again: its job is new.
        expect(Plugin::getInstance()->getEmails()->sweep()['requeued'])->toBe(0);

        deliverQueued();
        $to = array_map(fn($email) => CapturedMail::addresses($email->getTo()), CapturedMail::$sent);
        expect($to)->toBe([['team@example.com'], ['ops@example.com']])
            ->and(Plugin::getInstance()->getEmails()->one($lost)['state'])->toBe(Emails::SENT)
            ->and(Plugin::getInstance()->getEmails()->one($stuck)['state'])->toBe(Emails::FAILED);
    });

    it('tries a refused email three times, then tells the people who get alerts, once until mail goes out again', function() {
        Plugin::getInstance()->getSettings()->alertRecipients = 'ops@example.com, $QF_NOT_SET';
        $form = notifiedForm([notification()]);
        sendContact($form);
        sendContact($form);
        [$first, $second] = array_column(emailRows(), 'id');
        CapturedMail::$refuseWith = 'Connection refused by the mail server.';
        $emails = Plugin::getInstance()->getEmails();

        $emails->send($first);
        expect($emails->one($first))->toMatchArray(['state' => Emails::QUEUED, 'attempts' => 1, 'error' => 'Connection refused by the mail server.']);
        $emails->send($first);
        $emails->send($first);
        expect($emails->one($first))->toMatchArray(['state' => Emails::FAILED, 'attempts' => 3]);
        foreach (range(1, 3) as $try) {
            $emails->send($second);
        }

        $alerts = emailRows(['state' => Emails::QUEUED]);
        expect(array_column($alerts, 'kind'))->toBe([Emails::KIND_ALERT])
            ->and(array_column($alerts[0]['recipients'], 'email'))->toBe(['ops@example.com']);

        CapturedMail::$refuseWith = null;
        deliverQueued();
        expect(CapturedMail::only()->getTextBody())->toContain('Connection refused by the mail server.');
    });

    it('lets one person send themselves ten tests an hour', function() {
        $emails = Plugin::getInstance()->getEmails();
        foreach (range(1, Emails::TESTS_PER_HOUR) as $test) {
            expect($emails->allowTest(41))->toBeTrue();
        }
        expect($emails->allowTest(41))->toBeFalse()
            ->and($emails->allowTest(42))->toBeTrue();
    });

    it('sends a copy again from the log, as it was', function() {
        $form = notifiedForm([notification()]);
        sendContact($form);
        deliverQueued();
        $id = emailRows()[0]['id'];

        $copy = Plugin::getInstance()->getEmails()->resend($id, null);
        deliverQueued();
        expect(CapturedMail::$sent)->toHaveCount(2)
            ->and(CapturedMail::$sent[1]->getHtmlBody())->toBe(CapturedMail::$sent[0]->getHtmlBody())
            ->and(Plugin::getInstance()->getEmails()->one($copy)['resendOf'])->toBe($id);
    });
});

describe('answers in emails', function() {
    it('neutralises header injection through any answer', function() {
        $form = notifiedForm([notification(['subject' => 'About: {field:message}', 'to' => 'team@example.com, {field:email}'])]);
        sendContact($form, ['message' => "Hello\r\nBcc: evil@example.com\r\n\r\n<b>body</b>"]);
        deliverQueued();
        $email = CapturedMail::only();
        $headers = $email->getHeaders()->toString();

        expect($email->getSubject())->toBe('About: Hello Bcc: evil@example.com <b>body</b>')
            ->and($email->getBcc())->toBe([])
            ->and($headers)->not->toMatch('/^Bcc:/mi')
            ->and(CapturedMail::addresses($email->getTo()))->toBe(['team@example.com', 'ada@example.com']);

        // An address answer with a line break in it is no address at all.
        $plugin = Plugin::getInstance();
        $document = $plugin->getDocuments()->normalize($form->document);
        $values = [$plugin->getDocuments()->fieldByHandle($document, 'email')['uid'] => "ada@example.com\r\nBcc: evil@example.com"];
        $rendered = $plugin->getNotifications()->render($document, $document['notifications'][0], $values, null, null);
        expect(array_column($rendered['recipients'], 'email'))->toBe(['team@example.com'])
            ->and($rendered['replyTo'])->toBeNull();
    });

    it('never puts a visitor’s value in From', function() {
        $form = notifiedForm([notification(['fromEmail' => 'forms@example.com', 'fromName' => 'Forms of $QF_NOT_SET'])]);
        sendContact($form, ['firstName' => 'Mallory', 'email' => 'mallory@example.com']);
        deliverQueued();
        $from = CapturedMail::only()->getFrom()[0];

        expect($from->getAddress())->toBe('forms@example.com')
            ->and($from->getName())->not->toContain('Mallory')
            ->and(CapturedMail::addresses(CapturedMail::only()->getReplyTo()))->toBe(['mallory@example.com']);
    });

    it('escapes answers, and never reads them as formatting or placeholders', function() {
        $form = notifiedForm([notification([
            'body' => "**Hello** _team_, from {field:firstName}.\n\n- [The site](https://example.com/?who={field:firstName})\n- [Bad](javascript:alert(1))\n\n{allAnswers}",
        ])]);
        sendContact($form, ['firstName' => '<img src=x onerror=alert(1)> **x** {form.name} [y](javascript:alert(1))']);
        deliverQueued();
        $html = CapturedMail::only()->getHtmlBody();
        $text = CapturedMail::only()->getTextBody();

        expect($html)->toContain('<strong>Hello</strong> <em>team</em>, from &lt;img src=x onerror=alert(1)&gt; **x** {form.name} [y](javascript:alert(1)).')
            ->and($html)->toContain('<li><a href="https://example.com/?who=%3Cimg%20src%3Dx%20onerror%3Dalert%281%29%3E%20%2A%2Ax%2A%2A%20%7Bform.name%7D%20%5By%5D%28javascript%3Aalert%281%29%29">The site</a></li>')
            ->and($html)->toContain('<li>Bad</li>')
            ->and($html)->not->toContain('<img')
            ->and($html)->not->toContain('href="javascript')
            ->and($text)->toContain('Hello team, from <img src=x onerror=alert(1)> **x** {form.name} [y](javascript:alert(1)).');
    });

    it('caps emails to a visitor’s address, and from one connection', function() {
        $plugin = Plugin::getInstance();
        $plugin->getSettings()->confirmationsPerAddress = 2;
        $plugin->getSettings()->confirmationsPerIp = 3;
        $form = notifiedForm([notification(['to' => '{field:email}, team@example.com'])]);
        $document = $plugin->getDocuments()->normalize($form->document);
        $site = Craft::$app->getSites()->getPrimarySite();
        $emailUid = $plugin->getDocuments()->fieldByHandle($document, 'email')['uid'];
        $queue = function(string $address, string $ip) use ($plugin, $form, $document, $site, $emailUid): array {
            $id = $plugin->getNotifications()->queue($form, $document, [$emailUid => $address], $site, null, $ip)[0];

            return $plugin->getEmails()->one($id);
        };

        expect(array_column($queue('ada@example.com', '203.0.113.1')['recipients'], 'email'))->toBe(['ada@example.com', 'team@example.com'])
            ->and(array_column($queue('ADA@example.com', '203.0.113.2')['recipients'], 'email'))->toBe(['ADA@example.com', 'team@example.com']);
        $third = $queue('ada@example.com', '203.0.113.3');
        expect(array_column($third['recipients'], 'email'))->toBe(['team@example.com'])
            ->and($third['state'])->toBe(Emails::QUEUED)
            ->and($third['error'])->toBe('Not sent to ada@example.com: that address has had 2 emails like it in the last hour.');

        // One connection, other addresses.
        $queue('b@example.com', '203.0.113.9');
        $queue('c@example.com', '203.0.113.9');
        $queue('d@example.com', '203.0.113.9');
        $fourth = $queue('e@example.com', '203.0.113.9');
        expect(array_column($fourth['recipients'], 'email'))->toBe(['team@example.com'])
            ->and($fourth['error'])->toContain('this connection has had 3 emails like it');

        // A confirmation only to the visitor, over its cap, isn't sent at all.
        $only = $plugin->getForms()->save(['handle' => 'confirm'] + notifiedDocument([notification(['to' => '{field:email}'])]), 'console');
        $onlyDocument = $plugin->getDocuments()->normalize($only->document);
        $row = $plugin->getEmails()->one($plugin->getNotifications()->queue($only, $onlyDocument, [$emailUid => 'ada@example.com'], $site, null, '203.0.113.4')[0]);
        expect($row['state'])->toBe(Emails::SKIPPED);
    });

    it('sends nothing for spam, and sends when a post is marked not spam', function() {
        Plugin::getInstance()->getSettings()->blockedEmails = 'spam@example.com';
        $form = notifiedForm([notification()]);
        $result = sendContact($form, ['email' => 'spam@example.com']);

        expect($result->spamReasons)->not->toBe([])
            ->and(emailRows())->toBe([]);

        $spam = Plugin::getInstance()->getSpam()->find($form->id);
        $submission = Plugin::getInstance()->getSpam()->promote((int)$spam[0]['id']);
        deliverQueued();
        expect(emailRows()[0]['submissionId'])->toBe((int)$submission->id)
            ->and(CapturedMail::addresses(CapturedMail::only()->getReplyTo()))->toBe(['spam@example.com']);
    });

    it('sends a notification only when its conditions hold, to the people an answer chooses', function() {
        $document = Plugin::getInstance()->getDocuments()->normalize(notifiedDocument([]));
        $topic = Plugin::getInstance()->getDocuments()->fieldByHandle($document, 'topic')['uid'];
        $people = Plugin::getInstance()->getDocuments()->fieldByHandle($document, 'people')['uid'];
        $notifications = [
            notification([
                'name' => 'Routed',
                'to' => '',
                'routes' => ['field' => $topic, 'map' => [['value' => 'sales', 'to' => 'sales@example.com'], ['value' => 'support', 'to' => 'help@example.com, desk@example.com']]],
            ]),
            notification(['name' => 'Groups', 'to' => 'events@example.com', 'when' => ['match' => 'all', 'conditions' => [['field' => $people, 'operator' => 'gte', 'value' => '5']]]]),
        ];
        expect(Plugin::getInstance()->getDocuments()->check(['notifications' => $notifications] + $document))->toBe([]);
        $form = Plugin::getInstance()->getForms()->save(['notifications' => $notifications] + $document, 'console');

        sendContact($form, ['topic' => 'sales', 'people' => '2']);
        sendContact($form, ['topic' => 'support', 'people' => '8']);

        deliverQueued();
        $to = array_map(fn($email) => CapturedMail::addresses($email->getTo()), CapturedMail::$sent);

        expect($to)->toBe([['sales@example.com'], ['help@example.com', 'desk@example.com'], ['events@example.com']]);
    });

    it('keeps no copy of an email from a form that keeps no answers', function() {
        $form = notifiedForm([notification(['to' => 'team@example.com, {field:email}'])], ['storeData' => false]);
        sendContact($form);
        deliverQueued();
        $row = emailRows()[0];

        expect(CapturedMail::only()->getSubject())->toBe('New message from Ada')
            ->and($row['submissionId'])->toBeNull()
            ->and($row['subject'])->toBe('')
            ->and($row['htmlBody'])->toBeNull()
            ->and($row['textBody'])->toBeNull()
            ->and($row['replyTo'])->toBeNull()
            ->and(array_column($row['recipients'], 'email'))->toBe(['team@example.com'])
            ->and(Plugin::getInstance()->getEmails()->resend($row['id'], null))->toBeNull();
    });

    it('attaches a PDF of the answers and the uploaded files, up to the limit', function() {
        useUploadsVolume();
        $document = claimDocument();
        $document['notifications'] = [notification(['replyTo' => '', 'subject' => 'A claim', 'attachPdf' => true, 'attachFiles' => true])];
        $form = Plugin::getInstance()->getForms()->save($document, 'console');
        $result = sendClaim($form, ['fullName' => 'Ada', 'receipts' => [UploadFiles::incoming('Receipt May.pdf', UploadFiles::pdf(), 'application/pdf')]]);
        expect($result->success)->toBeTrue();

        deliverQueued();
        $names = array_map(fn($part) => $part->getFilename(), CapturedMail::only()->getAttachments());
        expect($names)->toBe([Plugin::getInstance()->getPdfs()->fileName(Submission::find()->id($result->submission->id)->one()), 'Receipt May.pdf']);

        // Past the limit, a file is left out and the log says so.
        CapturedMail::start();
        Plugin::getInstance()->getSettings()->attachmentLimit = 0.0001;
        $copy = Plugin::getInstance()->getEmails()->resend(emailRows()[0]['id'], null);
        deliverQueued();
        expect(CapturedMail::only()->getAttachments())->toHaveCount(0)
            ->and(Plugin::getInstance()->getEmails()->one($copy)['error'])->toContain('Left out Receipt May.pdf');
    });
});

describe('layouts', function() {
    it('wraps the message in a site layout, rendered in the sandbox', function() {
        $dir = Craft::getAlias('@templates') . '/_qf-test-emails';
        FileHelper::createDirectory($dir);
        file_put_contents("$dir/brand.twig", '<div class="brand"><h1>{{ subject }}</h1>{{ body }}<p>{{ siteName }}</p></div>');
        file_put_contents("$dir/unsafe.twig", "{% include '_qf-test-emails/brand' %}");
        try {
            $layouts = Plugin::getInstance()->getEmailLayouts();
            $layouts->save(['name' => 'Brand', 'handle' => 'brand', 'template' => '_qf-test-emails/brand.twig']);
            $layouts->save(['name' => 'Unsafe', 'handle' => 'unsafe', 'template' => '_qf-test-emails/unsafe.twig']);
            $form = notifiedForm([notification(['layout' => 'brand']), notification(['layout' => 'unsafe'])]);
            sendContact($form);
            deliverQueued();
            [$brand, $unsafe] = emailRows();

            expect(CapturedMail::only()->getHtmlBody())->toStartWith('<div class="brand"><h1>New message from Ada</h1><p>Someone wrote to Contact us:</p>')
                ->and($unsafe['state'])->toBe(Emails::FAILED)
                ->and($unsafe['error'])->toContain('The email couldn’t be put together');
        } finally {
            FileHelper::removeDirectory($dir);
        }
    });
});

describe('the sender check', function() {
    beforeEach(function() {
        SenderCheck::$resolver = null;
    });
    afterEach(function() {
        SenderCheck::$resolver = null;
    });

    it('gives a plain verdict from SPF, DKIM and DMARC', function(array $records, string $verdict, string $summary) {
        SenderCheck::$resolver = fn(string $host): array => $records[$host] ?? [];
        $result = Plugin::getInstance()->getSenderCheck()->check('forms@example.org');

        expect($result['verdict'])->toBe($verdict)
            ->and($result['summary'])->toBe($summary);
    })->with([
        'all three' => [[
            'example.org' => ['v=spf1 include:_spf.example.net -all', 'google-site-verification=x'],
            '_dmarc.example.org' => ['v=DMARC1; p=reject; rua=mailto:d@example.org'],
            'selector1._domainkey.example.org' => ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3'],
        ], SenderCheck::GOOD, 'Mail from example.org should arrive: it has SPF, DKIM and DMARC.'],
        'no DKIM found' => [[
            'example.org' => ['v=spf1 -all'],
            '_dmarc.example.org' => ['v=DMARC1; p=quarantine'],
        ], SenderCheck::FAIR, 'Mail from example.org will mostly arrive, but some may go to spam.'],
        'a policy of none' => [[
            'example.org' => ['v=spf1 -all'],
            '_dmarc.example.org' => ['v=DMARC1; p=none'],
            'default._domainkey.example.org' => ['p=MIGfMA0'],
        ], SenderCheck::FAIR, 'Mail from example.org will mostly arrive, but some may go to spam.'],
        'no DMARC' => [['example.org' => ['v=spf1 -all']], SenderCheck::POOR, 'Mail from example.org may go to spam or be refused.'],
        'two SPF records' => [[
            'example.org' => ['v=spf1 -all', 'v=spf1 ~all'],
            '_dmarc.example.org' => ['v=DMARC1; p=reject'],
        ], SenderCheck::POOR, 'Mail from example.org may go to spam or be refused.'],
        'any server may send' => [[
            'example.org' => ['v=spf1 +all'],
            '_dmarc.example.org' => ['v=DMARC1; p=reject'],
        ], SenderCheck::POOR, 'Mail from example.org may go to spam or be refused.'],
    ]);

    it('looks for the selectors in the settings', function() {
        Plugin::getInstance()->getSettings()->dkimSelectors = 'acme2024';
        SenderCheck::$resolver = fn(string $host): array => $host === 'acme2024._domainkey.example.org' ? ['v=DKIM1; p=MIGf'] : [];

        expect(Plugin::getInstance()->getSenderCheck()->check('forms@example.org')['dkim'])->toBe(['acme2024'])
            ->and(Plugin::getInstance()->getSenderCheck()->check('not an address'))->toBeNull();
    });
});

describe('the daily digest', function() {
    it('goes once a day, from the morning, with what each form had', function() {
        $settings = Plugin::getInstance()->getSettings();
        $settings->alertRecipients = 'ops@example.com';
        $settings->sendDigest = true;
        $form = notifiedForm([]);
        $result = sendContact($form);
        $zone = new DateTimeZone(Craft::$app->getTimeZone());
        Craft::$app->getDb()->createCommand()->update(Table::SUBMISSIONS, ['dateCreated' => Db::prepareDateForDb(new DateTime('yesterday 12:00', $zone))], ['id' => $result->submission->id])->execute();
        $alerts = Plugin::getInstance()->getAlerts();

        expect($alerts->digest(new DateTime('today 06:00', $zone)))->toBeNull();
        $id = $alerts->digest(new DateTime('today 08:00', $zone));
        expect($id)->not->toBeNull()
            ->and($alerts->digest(new DateTime('today 09:00', $zone)))->toBeNull();

        deliverQueued();
        expect(CapturedMail::addresses(CapturedMail::only()->getTo()))->toBe(['ops@example.com'])
            ->and(CapturedMail::only()->getTextBody())->toContain('- Contact us: one submission, no spam');
    });

    it('stays off until it’s turned on', function() {
        Plugin::getInstance()->getSettings()->alertRecipients = 'ops@example.com';

        expect(Plugin::getInstance()->getAlerts()->digest(new DateTime('today 10:00')))->toBeNull();
    });
});
