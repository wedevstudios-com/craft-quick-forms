<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use DateTime;
use RuntimeException;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;
use yii\db\Expression;
use ZipArchive;

/**
 * The privacy centre's work: a person's data found, exported and erased by their email address across every form,
 * and the retention period of each form kept.
 *
 * A person is found through `quickforms_people`: a keyed hash of every answer that is a whole email address (of any
 * field type, encrypted or not), written for submissions, drafts and caught spam. With it go their payments (by the
 * payer's address), the emails sent to them, their consent records, their files and the calls made with their
 * submissions. An erase deletes the submissions for good (their files, emails, notes, log and calls go with them),
 * the drafts and the spam; payments keep the amount and the provider's reference for the accounts, without the
 * payer; consent records keep the wording and the date, without who; and every export of the forms involved is
 * deleted, as an earlier file could still hold the person. The search itself isn't kept: the log says that a search,
 * an export or an erase happened, and how much it found, never the address.
 */
class Privacy extends Component
{
    public const KEEP = 'keep';
    public const DELETE = 'delete';

    /** Submissions deleted by one run of the scheduler, at most. */
    private const SWEEP_BATCH = 200;

    /** @var array<int, int[]> The submissions of users whose accounts are being deleted, by user. */
    private array $deletingUsers = [];

    /**
     * A keyed hash of an email address, the same for any case and spacing.
     */
    public function hash(string $email): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($email)), hash_hmac('sha256', 'quick-forms people', Compat::siteSecret(), true));
    }

    /**
     * The email addresses among answers, at any depth: every value that is a whole address.
     *
     * @return string[] Lower-case, without repeats
     */
    public function addressesIn(mixed $answers): array
    {
        $found = [];
        $walk = static function(mixed $value) use (&$walk, &$found): void {
            if (is_array($value)) {
                array_walk($value, $walk);
            } elseif (is_string($value) && strlen($value) <= 254 && str_contains($value, '@')
                && filter_var(trim($value), FILTER_VALIDATE_EMAIL) !== false) {
                $found[mb_strtolower(trim($value))] = true;
            }
        };
        $walk($answers);

        return array_keys($found);
    }

    /**
     * Writes the hashes of the addresses in a submission's, draft's or caught post's answers, in place of earlier ones.
     *
     * @param array{submissionId?: int, draftId?: int, spamId?: int} $owner
     * @param string[] $extra More addresses, such as the payer's
     */
    public function index(array $owner, ?int $formId, mixed $answers, array $extra = []): void
    {
        Db::delete(Table::PEOPLE, $owner);
        $addresses = array_unique(array_merge($this->addressesIn($answers), $this->addressesIn($extra)));
        if ($addresses === []) {
            return;
        }
        $now = Db::prepareDateForDb(new DateTime());
        $rows = array_map(fn(string $address): array => [$this->hash($address), $formId, $owner['submissionId'] ?? null, $owner['draftId'] ?? null, $owner['spamId'] ?? null, $now, $now, StringHelper::UUID()], $addresses);
        Db::batchInsert(Table::PEOPLE, ['hash', 'formId', 'submissionId', 'draftId', 'spamId', 'dateCreated', 'dateUpdated', 'uid'], $rows);
    }

    /**
     * Records the consent boxes a new submission ticked, with the wording the person saw.
     *
     * @param array<string, mixed> $document The form as the visitor saw it, in their language
     * @param array<string, mixed> $answers By field UID
     */
    public function recordConsents(Submission $submission, array $document, array $answers): void
    {
        $email = $this->addressesIn($answers)[0] ?? null;
        $now = Db::prepareDateForDb(new DateTime());
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $uid => $field) {
            if ($field['type'] !== 'consent' || ($answers[$uid] ?? false) !== true) {
                continue;
            }
            Db::insert(Table::CONSENTS, [
                'formId' => $submission->formId,
                'formVersion' => $submission->formVersion,
                'submissionId' => $submission->id,
                'fieldUid' => $uid,
                'text' => mb_substr((string)($field['settings']['text'] ?? ''), 0, 2000),
                'noticeVersion' => ($field['settings']['noticeVersion'] ?? '') !== '' ? mb_substr((string)$field['settings']['noticeVersion'], 0, 50) : null,
                'language' => $submission->language,
                'emailHash' => $email !== null ? $this->hash($email) : null,
                'dateGiven' => Db::prepareDateForDb($submission->dateCreated ?? new DateTime()),
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ]);
        }
    }

    /**
     * Everything kept about an email address.
     *
     * @return array{submissions: int[], forms: int[], files: int, emails: int[], drafts: int[], spam: int[], consents: int[], payments: int[], deliveries: int, exports: int}
     */
    public function find(string $email): array
    {
        $email = mb_strtolower(trim($email));
        $hash = $this->hash($email);
        $people = (new Query())->select(['submissionId', 'draftId', 'spamId'])->from(Table::PEOPLE)->where(['hash' => $hash])->all();
        $payments = (new Query())->select(['id', 'submissionId'])->from(Table::PAYMENTS)
            ->where(['or', ['submissionId' => array_filter(array_column($people, 'submissionId'))], new Expression('LOWER([[payerEmail]]) = :payer', [':payer' => $email])])
            ->all();
        $submissions = $this->ints(array_merge(array_column($people, 'submissionId'), array_column($payments, 'submissionId')));
        $forms = $submissions === [] ? [] : $this->ints((new Query())->select(['formId'])->distinct()->from(Table::SUBMISSIONS)->where(['id' => $submissions])->column());

        return [
            'submissions' => $submissions,
            'forms' => $forms,
            'files' => $submissions === [] ? 0 : (int)(new Query())->from(Table::UPLOADS)->where(['submissionId' => $submissions])->count(),
            'emails' => $this->emailsOf($email, $submissions),
            'drafts' => $this->ints(array_column($people, 'draftId')),
            'spam' => $this->ints(array_column($people, 'spamId')),
            'consents' => $this->ints((new Query())->select(['id'])->from(Table::CONSENTS)
                ->where(['or', ['emailHash' => $hash], ['submissionId' => $submissions === [] ? [0] : $submissions]])->column()),
            'payments' => $this->ints(array_column($payments, 'id')),
            'deliveries' => $submissions === [] ? 0 : (int)(new Query())->from(Table::DELIVERIES)->where(['submissionId' => $submissions])->count(),
            'exports' => $forms === [] ? 0 : (int)(new Query())->from(Table::EXPORTS)->where(['formId' => $forms])->count(),
        ];
    }

    /**
     * Writes everything kept about an email address to a ZIP file: `person.json` with the submissions (their answers,
     * read back if encrypted), drafts, caught posts, consent records, payments and emails, and `files/` with what was
     * uploaded. The caller sends it and deletes it.
     */
    public function export(string $email, ?User $by = null): string
    {
        $plugin = Plugin::getInstance();
        $found = $this->find($email);
        $data = ['email' => mb_strtolower(trim($email)), 'exported' => (new DateTime())->format(DATE_ATOM), 'submissions' => [], 'drafts' => [], 'spam' => [], 'consents' => [], 'payments' => [], 'emails' => []];
        $files = [];
        foreach ($this->submissions($found['submissions']) as $submission) {
            $form = $submission->getForm();
            $data['submissions'][] = [
                'id' => $submission->id,
                'uid' => $submission->uid,
                'form' => $form?->name,
                'sent' => $submission->dateCreated?->format(DATE_ATOM),
                'language' => $submission->language,
                'answers' => $this->labelled($submission),
                'meta' => $submission->getMeta(),
                'inTrash' => $submission->trashed,
            ];
            foreach ($plugin->getUploads()->ofSubmissions([(int)$submission->id]) as $row) {
                $files[] = (int)$row['id'];
            }
        }
        foreach ($found['drafts'] as $id) {
            $data['drafts'][] = ['id' => $id, 'answers' => $plugin->getEncryption()->decryptAnswers($plugin->getDrafts()->answersOf($id) ?? [])];
        }
        foreach ((new Query())->select(['id', 'formId', 'answers', 'dateCreated'])->from(Table::SPAM)->where(['id' => $found['spam'] ?: [0]])->all() as $row) {
            $answers = is_string($row['answers']) ? json_decode($row['answers'], true) : $row['answers'];
            $data['spam'][] = ['id' => (int)$row['id'], 'sent' => $row['dateCreated'], 'answers' => $plugin->getEncryption()->decryptAnswers(is_array($answers) ? $answers : [])];
        }
        $data['consents'] = (new Query())->select(['formId', 'fieldUid', 'text', 'noticeVersion', 'language', 'dateGiven'])->from(Table::CONSENTS)->where(['id' => $found['consents'] ?: [0]])->all();
        $data['payments'] = (new Query())->select(['gateway', 'amount', 'currency', 'description', 'state', 'providerPaymentId', 'payerName', 'payerEmail', 'datePaid', 'dateCreated'])->from(Table::PAYMENTS)->where(['id' => $found['payments'] ?: [0]])->all();
        foreach ((new Query())->select(['subject', 'recipients', 'fromEmail', 'textBody', 'dateSent', 'dateCreated'])->from(Table::EMAILS)->where(['id' => $found['emails'] ?: [0]])->all() as $row) {
            $row['textBody'] = $plugin->getEmails()->readBody($row['textBody']);
            $row['recipients'] = json_decode((string)$row['recipients'], true);
            $data['emails'][] = $row;
        }

        $dir = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . 'quick-forms';
        FileHelper::createDirectory($dir);
        $path = $dir . DIRECTORY_SEPARATOR . 'person-' . StringHelper::randomString(16) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export couldn’t be written.');
        }
        $zip->addFromString('person.json', (string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $names = [];
        foreach ($files as $id) {
            $row = (new Query())->select(['uid', 'name', 'submissionId', 'assetId'])->from(Table::UPLOADS)->where(['id' => $id])->one();
            $contents = $row !== null ? $plugin->getUploads()->contents($row['assetId'] !== null ? (int)$row['assetId'] : null) : null;
            if ($contents === null) {
                continue;
            }
            $name = 'files/' . (int)$row['submissionId'] . '/' . preg_replace('/[^\w.\- ]+/u', '_', (string)$row['name']);
            $name = isset($names[$name]) ? preg_replace('/(\.[^.]*)?$/', '-' . $row['uid'] . '$1', $name, 1) : $name;
            $names[$name] = true;
            $zip->addFromString((string)$name, $contents);
        }
        $zip->close();
        $this->log('privacyExport', $by, $found);

        return $path;
    }

    /**
     * Erases everything kept about an email address, and says how much went.
     *
     * @return array{submissions: int, files: int, emails: int, drafts: int, spam: int, consents: int, payments: int, deliveries: int, exports: int}
     */
    public function erase(string $email, ?User $by = null): array
    {
        $plugin = Plugin::getInstance();
        $found = $this->find($email);
        $done = ['submissions' => 0, 'files' => $found['files'], 'emails' => 0, 'drafts' => 0, 'spam' => 0,
            'consents' => count($found['consents']), 'payments' => count($found['payments']), 'deliveries' => $found['deliveries'], 'exports' => 0, ];

        // Consent records and payments first, while their submissions still say which they are.
        if ($found['consents'] !== []) {
            Db::update(Table::CONSENTS, ['emailHash' => null, 'submissionId' => null], ['id' => $found['consents']]);
        }
        if ($found['payments'] !== []) {
            Db::update(Table::PAYMENTS, ['payerName' => null, 'payerEmail' => null, 'pageUrl' => null, 'checkoutUrl' => null, 'description' => '', 'error' => null], ['id' => $found['payments']]);
        }
        $elements = Craft::$app->getElements();
        foreach ($this->submissions($found['submissions']) as $submission) {
            if ($elements->deleteElement($submission, true)) {
                $done['submissions']++;
            }
        }
        // With the submissions went their emails; these are the others, such as one sent to the address from a test.
        if ($found['emails'] !== []) {
            Db::delete(Table::EMAILS, ['id' => $found['emails']]);
        }
        $done['emails'] = count($found['emails']);
        foreach ($found['drafts'] as $id) {
            $answers = $plugin->getDrafts()->answersOf($id);
            $form = $answers !== null ? $plugin->getForms()->getById((int)(new Query())->select(['formId'])->from(Table::DRAFTS)->where(['id' => $id])->scalar()) : null;
            if ($form !== null && $answers !== null) {
                $plugin->getUploads()->deleteOfDraft($form->document, $answers);
            }
            $done['drafts'] += Db::delete(Table::DRAFTS, ['id' => $id]);
        }
        $done['spam'] = $found['spam'] !== [] ? Db::delete(Table::SPAM, ['id' => $found['spam']]) : 0;
        $done['exports'] = $plugin->getExports()->deleteOfForms($found['forms']);
        Db::delete(Table::PEOPLE, ['hash' => $this->hash($email)]);
        $this->log('privacyErase', $by, $found);

        return $done;
    }

    /**
     * Logs a search, export or erase, with what was found but never the address.
     *
     * @param array<string, mixed> $found From {@see find()}
     */
    public function log(string $action, ?User $by, array $found): void
    {
        Plugin::getInstance()->getInbox()->log($action, null, $by, Craft::$app->getRequest()->getIsConsoleRequest() ? 'console' : 'cp', [
            'submissions' => count($found['submissions']),
            'forms' => count($found['forms']),
            'drafts' => count($found['drafts']),
            'spam' => count($found['spam']),
        ]);
    }

    /**
     * Deletes what forms keep longer than their retention period says, a batch at a time.
     *
     * @return array{submissions: int, consents: int}
     */
    public function sweep(?DateTime $now = null): array
    {
        $now ??= new DateTime();
        $plugin = Plugin::getInstance();
        $deleted = 0;
        $elements = Craft::$app->getElements();
        foreach ($plugin->getForms()->all() as $form) {
            $cutoff = $this->cutoff($form->document['settings'], $now);
            if ($cutoff === null) {
                continue;
            }
            $submissions = Submission::find()->formId($form->id)->status(null)->trashed(null)->sentBetween(null, $cutoff)
                ->limit(self::SWEEP_BATCH - $deleted)->all();
            foreach ($submissions as $submission) {
                if ($elements->deleteElement($submission, true)) {
                    $deleted++;
                }
            }
            if ($deleted >= self::SWEEP_BATCH) {
                break;
            }
        }
        // A consent record whose submission is gone keeps no link to who gave it.
        $consents = Db::update(Table::CONSENTS, ['emailHash' => null], ['and', ['submissionId' => null], ['not', ['emailHash' => null]]]);
        Compat::cacheSet('quick-forms:privacy:swept', (new DateTime())->format(DATE_ATOM), 86400 * 365);

        return ['submissions' => $deleted, 'consents' => $consents];
    }

    /**
     * When the scheduler last kept forms' retention periods, or null if it hasn't yet.
     */
    public function lastSwept(): ?DateTime
    {
        $value = Compat::cacheGet('quick-forms:privacy:swept');

        return is_string($value) ? (new DateTime($value)) : null;
    }

    /**
     * Before when a form's submissions go, or null when they're kept.
     *
     * @param array<string, mixed> $settings A form's settings
     */
    public function cutoff(array $settings, ?DateTime $now = null): ?DateTime
    {
        $now ??= new DateTime();
        $until = (string)($settings['retentionUntil'] ?? '');
        if ($until !== '') {
            $date = DateTime::createFromFormat('!Y-m-d', $until);

            // After the last day, everything goes, including what was sent a moment ago.
            return $date !== false && $now >= $date->modify('+1 day') ? (clone $now)->modify('+1 minute') : null;
        }
        $days = (int)($settings['retentionDays'] ?? 0);

        return $days > 0 ? (clone $now)->modify("-$days days") : null;
    }

    /**
     * Notes which submissions belong to a user whose account is about to be deleted.
     */
    public function userDeleting(int $userId): void
    {
        $this->deletingUsers[$userId] = $this->ints((new Query())->select(['id'])->from(Table::SUBMISSIONS)->where(['userId' => $userId])->column());
    }

    /**
     * What happens to a user's submissions once their account is deleted, as the settings say.
     */
    public function userDeleted(int $userId): int
    {
        $ids = $this->deletingUsers[$userId] ?? $this->ints((new Query())->select(['id'])->from(Table::SUBMISSIONS)->where(['userId' => $userId])->column());
        unset($this->deletingUsers[$userId]);
        if ($ids === []) {
            return 0;
        }
        if (Plugin::getInstance()->getSettings()->deletedUserSubmissions !== self::DELETE) {
            return Db::update(Table::SUBMISSIONS, ['userId' => null], ['id' => $ids]);
        }
        $deleted = 0;
        foreach ($this->submissions($ids) as $submission) {
            if (Craft::$app->getElements()->deleteElement($submission, true)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * A submission's answers by handle, with each field's label, as the person saw the form.
     *
     * @return array<string, array{label: string, value: mixed}>
     */
    private function labelled(Submission $submission): array
    {
        $plugin = Plugin::getInstance();
        $form = $submission->getForm();
        $document = $form !== null ? ($plugin->getForms()->versionDocument($form, (int)$submission->formVersion) ?? $form->document) : ['pages' => []];
        $answers = $submission->getAnswers();
        $out = [];
        foreach ($plugin->getDocuments()->fieldsOf($document) as $uid => $field) {
            if (array_key_exists($uid, $answers)) {
                $out[(string)$field['handle']] = ['label' => (string)($field['label'] ?? $field['handle']), 'value' => $answers[$uid]];
                unset($answers[$uid]);
            }
        }
        foreach ($answers as $uid => $value) {
            $out[(string)$uid] = ['label' => (string)$uid, 'value' => $value];
        }

        return $out;
    }

    /**
     * Emails in the log sent to an address or for the submissions.
     *
     * @param int[] $submissions
     * @return int[]
     */
    private function emailsOf(string $email, array $submissions): array
    {
        $rows = (new Query())->select(['id', 'submissionId', 'recipients', 'replyTo'])->from(Table::EMAILS)
            ->where(['or',
                ['submissionId' => $submissions === [] ? [0] : $submissions],
                ['like', 'recipients', $email],
                new Expression('LOWER([[replyTo]]) = :replyTo', [':replyTo' => $email]),
            ])->all();
        $ids = [];
        foreach ($rows as $row) {
            $to = json_decode((string)$row['recipients'], true);
            $addresses = is_array($to) ? array_map(static fn($r) => mb_strtolower((string)($r['email'] ?? '')), $to) : [];
            if (in_array((int)$row['submissionId'], $submissions, true) || in_array($email, $addresses, true) || mb_strtolower((string)$row['replyTo']) === $email) {
                $ids[] = (int)$row['id'];
            }
        }

        return $ids;
    }

    /**
     * @param int[] $ids
     * @return Submission[]
     */
    private function submissions(array $ids): array
    {
        return $ids === [] ? [] : Submission::find()->id($ids)->status(null)->trashed(null)->all();
    }

    /**
     * @param array<mixed> $values
     * @return int[]
     */
    private function ints(array $values): array
    {
        return array_values(array_unique(array_map('intval', array_filter($values, static fn($value) => $value !== null && $value !== ''))));
    }
}
