<?php

use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Asset;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Emails;
use wedevstudios\quickforms\services\Encryption;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\UploadFiles;
use wedevstudios\quickforms\tests\Support\Visitor;

/*
 * The privacy centre: a person's data found, exported and erased by email address across every form, table, file,
 * draft, log and search index; retention periods kept by the scheduler; deleted users; consent records; and fields
 * encrypted in the database, with key rotation.
 */

/**
 * The address the test's person uses: one of its own, as tests that commit their rows leave others behind.
 */
function pvAda(): string
{
    return 'ada' . $GLOBALS['pvToken'] . '@example.com';
}

/** Sets an environment variable for this process, as Craft reads them. */
function pvEnv(string $name, ?string $value): void
{
    if ($value === null) {
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
    } else {
        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv("$name=$value");
    }
    Plugin::getInstance()->getEncryption()->reset();
}

/** Uses keys of the test's own. */
function pvKeys(?string $current, ?string $previous = null): void
{
    $settings = Plugin::getInstance()->getSettings();
    $settings->encryptionKey = '$QF_TEST_ENCRYPTION_KEY';
    $settings->previousEncryptionKeys = '$QF_TEST_ENCRYPTION_KEY_PREVIOUS';
    pvEnv('QF_TEST_ENCRYPTION_KEY', $current);
    pvEnv('QF_TEST_ENCRYPTION_KEY_PREVIOUS', $previous);
}

/**
 * The contact form, with a team notification that holds every answer and, if asked, the email and message encrypted.
 */
function pvForm(bool $encrypted = false, array $settings = []): Form
{
    $document = Forms::contact('privacy' . StringHelper::randomString(6), [
        'settings' => ['submitLabel' => 'Send message', ...$settings],
        'notifications' => [[
            'uid' => StringHelper::UUID(),
            'name' => 'To the team',
            'to' => 'team@example.com',
            'replyTo' => '{field:email}',
            'subject' => 'Message from {field:email}',
            'body' => "Someone wrote:\n\n{allAnswers}",
        ]],
    ]);
    if ($encrypted) {
        foreach ($document['pages'][0]['rows'] as $r => $row) {
            foreach ($row['fields'] as $f => $field) {
                if (in_array($field['handle'], ['email', 'message'], true)) {
                    $document['pages'][0]['rows'][$r]['fields'][$f]['settings']['encrypt'] = true;
                }
            }
        }
    }

    return Plugin::getInstance()->getForms()->save($document, 'console');
}

function pvSend(Form $form, ?string $email = null, array $changes = []): Submission
{
    $email ??= pvAda();
    $result = Plugin::getInstance()->getSubmit()->submit($form, [
        'firstName' => 'Ada',
        'lastName' => 'Lovelace',
        'email' => $email,
        'topic' => 'support',
        'message' => 'My secret message.',
        'agree' => '1',
        ...$changes,
        'qf' => Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
    expect($result->success)->toBeTrue(json_encode([$result->errors, $result->formError]));

    return Submission::find()->id($result->submission->id)->status(null)->one();
}

function pvField(Form $form, string $handle): array
{
    return Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, $handle);
}

/**
 * Every row of the plugin's tables, and of Craft's tables that hold a submission's title and search keywords, as
 * lower-case text, by table: what an erase must leave without the person.
 *
 * @return array<string, string>
 */
function pvEverything(): array
{
    $tables = [];
    foreach (Table::all() as $table) {
        $tables[$table] = mb_strtolower((string)json_encode((new Query())->from($table)->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $tables['elements_sites'] = mb_strtolower((string)json_encode((new Query())->select(['title'])->from(CraftTable::ELEMENTS_SITES)->all(), JSON_UNESCAPED_UNICODE));
    if (Craft::$app->getDb()->getTableSchema(CraftTable::SEARCHINDEX) !== null) {
        $tables['searchindex'] = mb_strtolower((string)json_encode((new Query())->select(['keywords'])->from(CraftTable::SEARCHINDEX)->all(), JSON_UNESCAPED_UNICODE));
    }

    return $tables;
}

beforeEach(function() {
    $GLOBALS['pvToken'] = bin2hex(random_bytes(4));
    useUploadsVolume();
    Plugin::getInstance()->getEncryption()->reset();
});

afterEach(function() {
    pvEnv('QF_TEST_ENCRYPTION_KEY', null);
    pvEnv('QF_TEST_ENCRYPTION_KEY_PREVIOUS', null);
});

describe('finding, exporting and erasing a person', function() {
    it('finds a person across forms, drafts, spam, emails, payments and consent records, case aside', function() {
        $privacy = Plugin::getInstance()->getPrivacy();
        $one = pvForm();
        $two = pvForm();
        $a = pvSend($one);
        $b = pvSend($two, ucfirst(pvAda()) . ' ');
        pvSend($one, 'grace@example.com');
        Plugin::getInstance()->getDrafts()->saveForLater($one, Craft::$app->getSites()->getPrimarySite(), [pvField($one, 'email')['uid'] => pvAda()], null);
        Plugin::getInstance()->getSpam()->store($one, $one->document, [pvField($one, 'email')['uid'] => pvAda()], [['reason' => 'honeypot']], Craft::$app->getSites()->getPrimarySite(), null);
        Plugin::getInstance()->getEmails()->create(['kind' => 'test', 'fromEmail' => 'site@example.com', 'recipients' => [['email' => pvAda(), 'visitor' => true]], 'subject' => 'Hello', 'textBody' => 'Hi']);

        $found = $privacy->find('  ' . strtoupper(pvAda()) . ' ');
        expect($found['submissions'])->toEqualCanonicalizing([(int)$a->id, (int)$b->id])
            ->and($found['forms'])->toEqualCanonicalizing([$one->id, $two->id])
            ->and($found['drafts'])->toHaveCount(1)
            ->and($found['spam'])->toHaveCount(1)
            // Each submission's team notification, and the email sent to the address directly.
            ->and($found['emails'])->toHaveCount(3)
            ->and($found['consents'])->toHaveCount(2)
            ->and($privacy->find('nobody@example.com')['submissions'])->toBe([]);
    });

    it('erases a person from every table, file, log, draft and search index, and leaves everyone else', function() {
        $privacy = Plugin::getInstance()->getPrivacy();
        $form = pvForm();
        $ada = pvSend($form);
        $grace = pvSend($form, 'grace@example.com');

        // A claim with a file, sent with the same address.
        $document = claimDocument();
        $document['handle'] = 'claim' . StringHelper::randomString(6);
        $document['pages'][0]['rows'][] = ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('email', 'email', 'Email', [], true)]];
        $claim = Plugin::getInstance()->getForms()->save($document, 'console');
        $sent = sendClaim($claim, ['fullName' => 'Ada Lovelace', 'email' => pvAda(), 'receipts' => [UploadFiles::incoming('Receipt.pdf', UploadFiles::pdf(), 'application/pdf')]]);
        expect($sent->success)->toBeTrue(json_encode($sent->errors));
        $assetIds = array_map('intval', array_filter(array_column(uploadRows($claim), 'assetId')));
        expect($assetIds)->toHaveCount(1);

        // A resume link with a file of its own, caught spam, a payment and a reply note.
        $site = Craft::$app->getSites()->getPrimarySite();
        $uploads = Plugin::getInstance()->getUploads();
        $receipts = claimField($claim, 'receipts');
        $pending = $uploads->store($claim, $receipts, $uploads->inspect($receipts, UploadFiles::incoming('Draft.pdf', UploadFiles::pdf(), 'application/pdf')));
        Plugin::getInstance()->getDrafts()->saveForLater($claim, $site, [pvField($claim, 'email')['uid'] => pvAda(), $receipts['uid'] => [$pending['token']]], null);
        Plugin::getInstance()->getSpam()->store($form, $form->document, [pvField($form, 'email')['uid'] => pvAda()], [['reason' => 'honeypot']], $site, null);
        $now = Db::prepareDateForDb(new DateTime());
        Db::insert(Table::PAYMENTS, ['formId' => $form->id, 'submissionId' => $ada->id, 'fieldUid' => StringHelper::UUID(), 'gateway' => 'stripe', 'amount' => 1250, 'currency' => 'EUR',
            'description' => 'Gift from Ada', 'state' => 'paid', 'providerPaymentId' => 'pi_123', 'payerName' => 'Ada Lovelace', 'payerEmail' => strtoupper(pvAda()),
            'pageUrl' => 'https://example.com/give?email=' . pvAda(), 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(), ]);
        $paymentId = (int)Craft::$app->getDb()->getLastInsertID(Table::PAYMENTS);
        Plugin::getInstance()->getInbox()->addNote($ada, Craft::$app->getUsers()->getUserById(1) ?? userWith(), 'Called Ada at ' . pvAda());
        $exportId = Plugin::getInstance()->getExports()->start($form, 'csv', [], null);
        $exports = Plugin::getInstance()->getExports();
        $file = $exports->path((new Query())->from(Table::EXPORTS)->where(['id' => $exportId])->one());
        file_put_contents($file, pvAda());

        $hash = $privacy->hash(pvAda());
        $before = pvEverything();
        expect(implode(' ', $before))->toContain(pvAda())->toContain($hash);
        // Craft's search index holds the submission's title, which is the address.
        if (isset($before['searchindex'])) {
            expect($before['searchindex'])->toContain('ada' . $GLOBALS['pvToken'] . ' example com');
        }

        $done = $privacy->erase(pvAda());
        expect($done['submissions'])->toBe(2)
            ->and($done['drafts'])->toBe(1)
            ->and($done['spam'])->toBe(1)
            ->and($done['exports'])->toBeGreaterThanOrEqual(1);

        foreach (pvEverything() as $table => $text) {
            expect($text)->not->toContain(pvAda(), $table)
                ->not->toContain($hash, $table)
                ->not->toContain('ada' . $GLOBALS['pvToken'], $table);
        }
        // The files went with the submission and the draft.
        foreach ($assetIds as $assetId) {
            expect(Asset::find()->id($assetId)->status(null)->trashed(null)->one())->toBeNull();
        }
        expect((new Query())->from(Table::UPLOADS)->where(['uid' => explode('.', $pending['token'])[0]])->exists())->toBeFalse()
            ->and(is_file($file))->toBeFalse()
            ->and(Submission::find()->id($ada->id)->status(null)->trashed(null)->exists())->toBeFalse();

        // The payment keeps what the accounts need; the consent record keeps the wording and the date.
        $payment = (new Query())->from(Table::PAYMENTS)->where(['id' => $paymentId])->one();
        expect($payment)->toMatchArray(['payerName' => null, 'payerEmail' => null, 'pageUrl' => null, 'description' => '', 'providerPaymentId' => 'pi_123'])
            ->and((int)$payment['amount'])->toBe(1250);
        $consents = (new Query())->from(Table::CONSENTS)->where(['formId' => $form->id])->all();
        expect($consents)->toHaveCount(2);
        $kept = array_values(array_filter($consents, static fn(array $row) => $row['submissionId'] === null));
        expect($kept)->toHaveCount(1)
            ->and($kept[0]['emailHash'])->toBeNull()
            ->and($kept[0]['text'])->not->toBe('');

        // Grace is still there, and still found.
        expect(Submission::find()->id($grace->id)->status(null)->exists())->toBeTrue()
            ->and($privacy->find('grace@example.com')['submissions'])->toBe([(int)$grace->id]);

        // The log says an erase happened, not who.
        $log = (new Query())->from(Table::ACTIVITY)->where(['action' => 'privacyErase'])->one();
        expect($log)->not->toBeNull()
            ->and(mb_strtolower((string)json_encode($log)))->not->toContain($GLOBALS['pvToken']);
    });

    it('exports what is kept about a person as a ZIP with their answers and files', function() {
        $privacy = Plugin::getInstance()->getPrivacy();
        $form = pvForm();
        pvSend($form);
        pvSend($form, 'grace@example.com');
        $document = claimDocument();
        $document['handle'] = 'claim' . StringHelper::randomString(6);
        $document['pages'][0]['rows'][] = ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('email', 'email', 'Email', [], true)]];
        $claim = Plugin::getInstance()->getForms()->save($document, 'console');
        expect(sendClaim($claim, ['fullName' => 'Ada Lovelace', 'email' => pvAda(), 'receipts' => [UploadFiles::incoming('Receipt.pdf', UploadFiles::pdf('Ada’s receipt'), 'application/pdf')]])->success)->toBeTrue();

        $path = $privacy->export(pvAda());
        $zip = new ZipArchive();
        expect($zip->open($path))->toBeTrue();
        $person = json_decode((string)$zip->getFromName('person.json'), true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        unlink($path);

        expect($person['email'])->toBe(pvAda())
            ->and($person['submissions'])->toHaveCount(2)
            ->and(json_encode($person))->toContain('My secret message.')->not->toContain('grace@example.com')
            ->and($person['consents'])->toHaveCount(1)
            ->and(array_filter($names, static fn(string $name) => str_ends_with($name, 'Receipt.pdf')))->toHaveCount(1)
            ->and($person['submissions'][0]['answers']['email']['value'] ?? $person['submissions'][1]['answers']['email']['value'])->toBe(pvAda());
    });

    it('records what a person agreed to, with the wording and the notice’s version', function() {
        $document = Forms::contact('consent' . StringHelper::randomString(6), ['settings' => ['submitLabel' => 'Send message']]);
        foreach ($document['pages'][0]['rows'] as $r => $row) {
            if ($row['fields'][0]['handle'] === 'agree') {
                $document['pages'][0]['rows'][$r]['fields'][0]['settings'] = ['text' => 'I agree to the privacy notice.', 'noticeVersion' => 'v3'];
            }
        }
        $form = Plugin::getInstance()->getForms()->save($document, 'console');
        $submission = pvSend($form);
        $record = (new Query())->from(Table::CONSENTS)->where(['submissionId' => $submission->id])->one();
        expect($record)->toMatchArray(['text' => 'I agree to the privacy notice.', 'noticeVersion' => 'v3', 'emailHash' => Plugin::getInstance()->getPrivacy()->hash(pvAda())])
            ->and((int)$record['formVersion'])->toBe($form->version);
    });
});

describe('retention', function() {
    it('deletes submissions older than the form keeps them, and all of them after a form’s last day', function() {
        $privacy = Plugin::getInstance()->getPrivacy();
        $form = pvForm(false, ['retentionDays' => 30]);
        $old = pvSend($form);
        $recent = pvSend($form, 'grace@example.com');
        $then = Db::prepareDateForDb(new DateTime('-40 days'));
        Db::update(CraftTable::ELEMENTS, ['dateCreated' => $then], ['id' => $old->id]);
        Db::update(Table::SUBMISSIONS, ['dateCreated' => $then], ['id' => $old->id]);

        expect($privacy->sweep()['submissions'])->toBe(1)
            ->and(Submission::find()->id($old->id)->status(null)->trashed(null)->exists())->toBeFalse()
            ->and(Submission::find()->id($recent->id)->status(null)->exists())->toBeTrue()
            ->and($privacy->lastSwept())->not->toBeNull();

        // A form with a last day keeps everything until the day after it.
        $event = pvForm(false, ['retentionUntil' => (new DateTime('-1 day'))->format('Y-m-d')]);
        $signUp = pvSend($event);
        $later = pvForm(false, ['retentionUntil' => (new DateTime('+1 day'))->format('Y-m-d')]);
        $kept = pvSend($later);
        $privacy->sweep();
        expect(Submission::find()->id($signUp->id)->status(null)->trashed(null)->exists())->toBeFalse()
            ->and(Submission::find()->id($kept->id)->status(null)->exists())->toBeTrue();

        // Unfinished answers last no longer than the submissions would.
        $drafts = Plugin::getInstance()->getDrafts();
        $site = Craft::$app->getSites()->getPrimarySite();
        $key = str_repeat('a', 43);
        $drafts->savePartial($later, $site, $key, [], null);
        $expires = (new Query())->select(['dateExpires'])->from(Table::DRAFTS)->where(['formId' => $later->id])->scalar();
        $lastDay = (new DateTime('+2 days', new DateTimeZone('UTC')))->format('Y-m-d');
        expect(substr((string)$expires, 0, 10) <= $lastDay)->toBeTrue();
    });

    it('keeps a deleted user’s submissions without the link, or deletes them, as the settings say', function() {
        $form = pvForm();
        $settings = Plugin::getInstance()->getSettings();
        foreach (['keep' => true, 'delete' => false] as $choice => $stays) {
            $settings->deletedUserSubmissions = $choice;
            $user = savedUserWith('visitor' . StringHelper::randomString(6));
            $submission = pvSend($form);
            Db::update(Table::SUBMISSIONS, ['userId' => $user->id], ['id' => $submission->id]);
            Craft::$app->getElements()->deleteElement($user, true);
            $row = (new Query())->from(Table::SUBMISSIONS)->where(['id' => $submission->id])->one();
            expect($row !== null)->toBe($stays);
            if ($stays) {
                expect($row['userId'])->toBeNull();
            }
        }
    });

    it('offers starter forms for data requests and complaints that are ready to use', function() {
        $starters = Plugin::getInstance()->getStarters();
        foreach (['dataRequest', 'complaint'] as $key) {
            $document = $starters->document($key, 'Starter', 'starter' . StringHelper::randomString(6));
            expect($document)->not->toBeNull()
                ->and(Plugin::getInstance()->getDocuments()->check($document))->toBe([])
                ->and($starters->all())->toHaveKey($key);
        }
    });
});

describe('encrypted fields', function() {
    it('keeps encrypted answers unreadable in every table, and reads them back for people who may see them', function() {
        pvKeys(Encryption::newKey());
        $form = pvForm(true);
        $submission = pvSend($form);
        Plugin::getInstance()->getSpam()->store($form, $form->document, [pvField($form, 'message')['uid'] => 'My secret message.', pvField($form, 'email')['uid'] => pvAda()], [['reason' => 'honeypot']], Craft::$app->getSites()->getPrimarySite(), null);
        Plugin::getInstance()->getDeliveries()->create(['formId' => $form->id, 'submissionId' => $submission->id, 'integrationUid' => StringHelper::UUID(), 'provider' => 'webhook', 'state' => 'done', 'payload' => ['answers' => ['message' => 'My secret message.']]]);
        Plugin::getInstance()->getInbox()->reply($submission, Craft::$app->getUsers()->getUserById(1) ?? userWith(), 'Re: your message', 'Thanks!');

        $raw = (string)(new Query())->select(['answers'])->from(Table::SUBMISSIONS)->where(['id' => $submission->id])->scalar();
        expect($raw)->toContain(Encryption::PREFIX);
        foreach (pvEverything() as $table => $text) {
            expect($text)->not->toContain('my secret message', $table)->not->toContain(pvAda(), $table);
        }

        // Read back: answers, the title (from the first name, as the email is encrypted), emails, calls and spam.
        $read = Submission::find()->id($submission->id)->status(null)->one();
        expect($read->getAnswers()[pvField($form, 'email')['uid']])->toBe(pvAda())
            ->and($read->getAnswers()[pvField($form, 'message')['uid']])->toBe('My secret message.')
            ->and($read->title)->toBe('Ada');
        $emails = Plugin::getInstance()->getEmails()->find(['submissionId' => $submission->id], 10);
        $team = array_values(array_filter($emails, static fn(array $e) => $e['kind'] === Emails::KIND_NOTIFICATION))[0];
        expect($team['subject'])->toBe('Message from ' . pvAda())
            ->and($team['textBody'])->toContain('My secret message.')
            ->and($team['replyTo'])->toBe(pvAda());
        expect(Plugin::getInstance()->getDeliveries()->find(['submissionId' => $submission->id], 5)[0]['payload']['answers']['message'])->toBe('My secret message.')
            ->and(Plugin::getInstance()->getSpam()->find($form->id, 5)[0]['answers'][pvField($form, 'message')['uid']])->toBe('My secret message.');
        // A person can still be found and erased by an encrypted address.
        expect(Plugin::getInstance()->getPrivacy()->find(pvAda())['submissions'])->toBe([(int)$submission->id]);
    });

    it('refuses forms and posts that would keep encrypted answers without a key', function() {
        pvKeys(null);
        $document = Forms::contact('nokey' . StringHelper::randomString(6));
        $document['pages'][0]['rows'][2]['fields'][0]['settings']['encrypt'] = true;
        $errors = Plugin::getInstance()->getDocuments()->check($document);
        expect($errors)->toHaveKey('pages.0.rows.2.fields.0.settings.encrypt');

        pvKeys('too short');
        expect(Plugin::getInstance()->getEncryption()->problem())->toContain('too short');

        // A form saved while the key was set, sent after it's gone.
        pvKeys(Encryption::newKey());
        $form = pvForm(true);
        pvKeys(null);
        $result = Plugin::getInstance()->getSubmit()->submit($form, ['firstName' => 'Ada', 'email' => pvAda(), 'message' => 'Hi', 'agree' => '1', 'qf' => Visitor::qf($form)], Craft::$app->getSites()->getPrimarySite());
        expect($result->success)->toBeFalse()
            ->and($result->formError)->toBe('This form can’t be sent at the moment. Try again later.')
            ->and(Submission::find()->formId($form->id)->status(null)->count())->toEqual(0);
    });

    it('writes everything again with a new key, and reads nothing without the key that wrote it', function() {
        $old = Encryption::newKey();
        $new = Encryption::newKey();
        pvKeys($old);
        $encryption = Plugin::getInstance()->getEncryption();
        $oldId = $encryption->keyId();
        $form = pvForm(true);
        $submission = pvSend($form);

        // A new key, with the old one kept as previous: old values still read, and rotate writes them again.
        pvKeys($new, $old);
        expect(Submission::find()->id($submission->id)->status(null)->one()->getAnswers()[pvField($form, 'message')['uid']])->toBe('My secret message.');
        $done = $encryption->rotate();
        expect($done['rows'])->toBeGreaterThanOrEqual(2)
            ->and($done['unreadable'])->toBe(0);
        $raw = (string)(new Query())->select(['answers'])->from(Table::SUBMISSIONS)->where(['id' => $submission->id])->scalar();
        expect($raw)->not->toContain(Encryption::PREFIX . $oldId)->toContain(Encryption::PREFIX . $encryption->keyId());

        // Only the new key now: everything still reads.
        pvKeys($new);
        expect(Submission::find()->id($submission->id)->status(null)->one()->getAnswers()[pvField($form, 'message')['uid']])->toBe('My secret message.');
        $team = Plugin::getInstance()->getEmails()->find(['submissionId' => $submission->id], 5)[0];
        expect($team['textBody'])->toContain('My secret message.');

        // Another key altogether: encrypted answers read as nothing, and a changed token too.
        pvKeys(Encryption::newKey());
        expect(Submission::find()->id($submission->id)->status(null)->one()->getAnswers()[pvField($form, 'message')['uid']])->toBeNull()
            ->and($encryption->decryptValue(Encryption::PREFIX . 'abcdef12:AAAA'))->toBeNull();
    });
});
