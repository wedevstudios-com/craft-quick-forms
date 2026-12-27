<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use Throwable;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;
use yii\db\Expression;

/**
 * The emails the plugin sends, one row each.
 *
 * A row is written first, with the email as it will go out, and then queued by its ID. Sending claims the row
 * by moving it from `queued` to `sending` in one statement, so a job that runs twice sends once; the scheduler
 * queues again any row whose job was lost. A row left in `sending` (the process ended while the mail server had
 * it) is marked failed, never sent again by itself, since it may have gone: someone can resend it from the log.
 */
class Emails extends Component
{
    public const QUEUED = 'queued';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    public const KIND_NOTIFICATION = 'notification';

    public const KIND_TEST = 'test';

    public const KIND_ALERT = 'alert';

    public const KIND_DIGEST = 'digest';

    /** A reply from the team to the person who sent a submission. */
    public const KIND_REPLY = 'reply';

    /** A request to approve a submission. */
    public const KIND_APPROVAL = 'approval';

    /** A scheduled export is ready. */
    public const KIND_EXPORT = 'export';

    public const ATTACH_PDF = 'pdf';

    public const ATTACH_FILES = 'files';

    /** Tries before an email counts as failed. */
    public const MAX_ATTEMPTS = 3;

    /** Seconds a queued row waits before the scheduler takes its job for lost. */
    public const LOST_AFTER = 900;

    /** Seconds a row can be `sending` before it counts as stuck. */
    public const STUCK_AFTER = 900;

    /** Days the log keeps emails that belong to no submission: tests, alerts, digests, forms that keep nothing. */
    public const KEEP_DAYS = 30;

    /** Tests of a notification that one person may send themselves in an hour. */
    public const TESTS_PER_HOUR = 10;

    /**
     * Writes an email's row.
     *
     * @param array<string, mixed> $email The columns; `recipients` and `attachments` as arrays
     */
    public function create(array $email): int
    {
        $row = [
            'formId' => $email['formId'] ?? null,
            'submissionId' => $email['submissionId'] ?? null,
            'notificationUid' => $email['notificationUid'] ?? null,
            'kind' => $email['kind'],
            'state' => $email['state'] ?? self::QUEUED,
            'siteId' => $email['siteId'] ?? null,
            'language' => $email['language'] ?? null,
            'fromName' => mb_substr(Notifications::oneLine((string)($email['fromName'] ?? '')), 0, 255),
            'fromEmail' => mb_substr((string)($email['fromEmail'] ?? ''), 0, 255),
            'recipients' => json_encode(array_values($email['recipients'] ?? []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'replyTo' => $email['replyTo'] ?? null,
            'subject' => mb_substr(Notifications::oneLine((string)($email['subject'] ?? '')), 0, 255),
            'htmlBody' => $email['htmlBody'] ?? null,
            'textBody' => $email['textBody'] ?? null,
            'attachments' => ($email['attachments'] ?? []) !== [] ? json_encode(array_values($email['attachments']), JSON_THROW_ON_ERROR) : null,
            'forget' => (bool)($email['forget'] ?? false),
            'error' => $email['error'] ?? null,
            'resendOf' => $email['resendOf'] ?? null,
            'userId' => $email['userId'] ?? null,
            'uid' => StringHelper::UUID(),
        ];
        if (Plugin::getInstance()->getEncryption()->coversForm($row['formId'] !== null ? (int)$row['formId'] : null)) {
            // A form with encrypted fields may have put their answers in its emails: what they said, and to whom.
            $encryption = Plugin::getInstance()->getEncryption();
            foreach (['subject', 'htmlBody', 'textBody', 'replyTo', 'recipients'] as $column) {
                if ($row[$column] !== null && $row[$column] !== '') {
                    $row[$column] = $encryption->encryptValue((string)$row[$column]);
                }
            }
        }
        Db::insert(Table::EMAILS, $row);
        $id = (int)Craft::$app->getDb()->getLastInsertID(Table::EMAILS);
        if (in_array($row['state'], [self::FAILED, self::SKIPPED], true) && $row['forget']) {
            $this->forget($id);
        }

        return $id;
    }

    /**
     * Queues a row's job.
     */
    public function queue(int $id, int $delay = 0): void
    {
        Compat::queue('sendEmail', ['id' => $id], Craft::t('quick-forms', 'Sending a form email'), $delay);
    }

    /**
     * Sends a queued row, once: a row another job has, or that has gone, is left alone.
     */
    public function send(int $id): void
    {
        $claimed = Db::update(Table::EMAILS, [
            'state' => self::SENDING,
            'attempts' => new Expression('[[attempts]] + 1'),
        ], ['id' => $id, 'state' => self::QUEUED]);
        if ($claimed !== 1) {
            return;
        }
        $row = $this->one($id);
        if ($row === null) {
            return;
        }

        $notes = [];
        try {
            $attachments = $this->attachments($row, $notes);
            Compat::sendEmail([
                'siteId' => $row['siteId'],
                'language' => $row['language'],
                'from' => [$row['fromEmail'] => $row['fromName']],
                'to' => array_column($row['recipients'], 'email'),
                'replyTo' => $row['replyTo'],
                'subject' => $row['subject'],
                'html' => (string)$row['htmlBody'],
                'text' => (string)$row['textBody'],
                'attachments' => $attachments,
            ]);
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage() !== '' ? $e->getMessage() : get_class($e), 0, 2000);
            if ($row['attempts'] < self::MAX_ATTEMPTS) {
                Db::update(Table::EMAILS, ['state' => self::QUEUED, 'error' => $error], ['id' => $id, 'state' => self::SENDING]);
                $this->queue($id, 300 * $row['attempts']);

                return;
            }
            Db::update(Table::EMAILS, ['state' => self::FAILED, 'error' => $error], ['id' => $id, 'state' => self::SENDING]);
            $this->afterFinal($id, false);

            return;
        }
        Db::update(Table::EMAILS, [
            'state' => self::SENT,
            'dateSent' => Db::prepareDateForDb(new DateTime()),
            'error' => $notes !== [] ? implode("\n", $notes) : null,
        ], ['id' => $id]);
        $this->afterFinal($id, true);
    }

    /**
     * Counts a test that a user sends themselves, and says whether it's within the hour's limit.
     */
    public function allowTest(int $userId): bool
    {
        return Compat::countHit("test-email|$userId", 3600) <= self::TESTS_PER_HOUR;
    }

    /**
     * A copy of a row as a new email, queued: to the same people, as it was.
     */
    public function resend(int $id, ?int $userId): ?int
    {
        $row = $this->one($id);
        if ($row === null || $row['forget'] || $row['htmlBody'] === null || $row['recipients'] === [] || $row['state'] === self::QUEUED || $row['state'] === self::SENDING) {
            return null;
        }
        $copy = $this->create([
            'formId' => $row['formId'],
            'submissionId' => $row['submissionId'],
            'notificationUid' => $row['notificationUid'],
            'kind' => $row['kind'],
            'siteId' => $row['siteId'],
            'language' => $row['language'],
            'fromName' => $row['fromName'],
            'fromEmail' => $row['fromEmail'],
            'recipients' => $row['recipients'],
            'replyTo' => $row['replyTo'],
            'subject' => $row['subject'],
            'htmlBody' => $row['htmlBody'],
            'textBody' => $row['textBody'],
            'attachments' => $row['attachments'],
            'resendOf' => $row['id'],
            'userId' => $userId,
        ]);
        $this->queue($copy);

        return $copy;
    }

    /**
     * What the scheduler does with emails: queues again the rows whose job was lost, fails the ones stuck while
     * sending, and deletes old ones that belong to no submission.
     *
     * @return array{requeued: int, stuck: int, deleted: int}
     */
    public function sweep(): array
    {
        $lost = (new Query())->select(['id'])->from(Table::EMAILS)
            ->where(['state' => self::QUEUED])
            ->andWhere(['<', 'dateUpdated', Db::prepareDateForDb(new DateTime('-' . self::LOST_AFTER . ' seconds'))])
            ->limit(500)->column();
        foreach ($lost as $id) {
            // Touching the row first keeps the next sweep from queueing it again while this job waits.
            Db::update(Table::EMAILS, ['state' => self::QUEUED], ['id' => (int)$id, 'state' => self::QUEUED]);
            $this->queue((int)$id);
        }

        $stuck = (new Query())->select(['id'])->from(Table::EMAILS)
            ->where(['state' => self::SENDING])
            ->andWhere(['<', 'dateUpdated', Db::prepareDateForDb(new DateTime('-' . self::STUCK_AFTER . ' seconds'))])
            ->limit(500)->column();
        foreach ($stuck as $id) {
            $updated = Db::update(Table::EMAILS, [
                'state' => self::FAILED,
                'error' => Craft::t('quick-forms', 'Sending stopped part way, so it may or may not have gone. Resend it if it didn’t arrive.'),
            ], ['id' => (int)$id, 'state' => self::SENDING]);
            if ($updated === 1) {
                $this->afterFinal((int)$id, false);
            }
        }

        $deleted = Db::delete(Table::EMAILS, ['and',
            ['submissionId' => null],
            ['not in', 'state', [self::QUEUED, self::SENDING]],
            ['<', 'dateCreated', Db::prepareDateForDb(new DateTime('-' . self::KEEP_DAYS . ' days'))],
        ]);

        return ['requeued' => count($lost), 'stuck' => count($stuck), 'deleted' => $deleted];
    }

    /**
     * Emails for the log, newest first.
     *
     * @param array{formId?: ?int, submissionId?: ?int, state?: ?string} $filters
     * @return list<array<string, mixed>>
     */
    public function find(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $query = (new Query())->from(Table::EMAILS)->orderBy(['id' => SORT_DESC])->limit($limit)->offset($offset);
        foreach (['formId', 'submissionId', 'state'] as $key) {
            if (($filters[$key] ?? null) !== null) {
                $query->andWhere([$key => $filters[$key]]);
            }
        }

        return array_map(self::decode(...), $query->all());
    }

    /**
     * @param array{formId?: ?int, submissionId?: ?int, state?: ?string} $filters
     */
    public function count(array $filters = []): int
    {
        $query = (new Query())->from(Table::EMAILS);
        foreach (['formId', 'submissionId', 'state'] as $key) {
            if (($filters[$key] ?? null) !== null) {
                $query->andWhere([$key => $filters[$key]]);
            }
        }

        return (int)$query->count();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function one(int $id): ?array
    {
        $row = (new Query())->from(Table::EMAILS)->where(['id' => $id])->one();

        return $row === null || $row === false ? null : self::decode($row);
    }

    /**
     * The files an email takes, read when it's sent, up to the size limit in all. What's left out is noted.
     *
     * @param array<string, mixed> $row
     * @param string[] $notes
     * @return list<array{name: string, mimeType: string, content: string}>
     */
    private function attachments(array $row, array &$notes): array
    {
        if ($row['attachments'] === [] || $row['submissionId'] === null) {
            return [];
        }
        $plugin = Plugin::getInstance();
        $submission = Submission::find()->id($row['submissionId'])->status(null)->one();
        if (!$submission instanceof Submission) {
            return [];
        }
        $limit = (int)round($plugin->getSettings()->attachmentLimit * 1024 * 1024);
        $files = [];
        $total = 0;
        $add = static function(string $name, string $mimeType, string $content) use (&$files, &$total, &$notes, $limit): void {
            $size = strlen($content);
            if ($total + $size > $limit) {
                $notes[] = Craft::t('quick-forms', 'Left out {name}: the attachments would have been over {max}.', ['name' => $name, 'max' => Craft::$app->getFormatter()->asShortSize($limit)]);

                return;
            }
            $total += $size;
            $files[] = ['name' => $name, 'mimeType' => $mimeType, 'content' => $content];
        };
        if (in_array(self::ATTACH_PDF, $row['attachments'], true)) {
            $add($plugin->getPdfs()->fileName($submission), 'application/pdf', $plugin->getPdfs()->render($submission));
        }
        if (in_array(self::ATTACH_FILES, $row['attachments'], true)) {
            $uploads = (new Query())->select(['name', 'mimeType', 'assetId'])->from(Table::UPLOADS)
                ->where(['submissionId' => $submission->id, 'state' => Uploads::ATTACHED, 'kind' => Uploads::KIND_FILE])
                ->orderBy(['id' => SORT_ASC])->all();
            foreach ($uploads as $upload) {
                $content = $plugin->getUploads()->contents($upload['assetId'] !== null ? (int)$upload['assetId'] : null);
                if ($content !== null) {
                    $add((string)$upload['name'], (string)$upload['mimeType'], $content);
                }
            }
        }

        return $files;
    }

    /**
     * After an email is sent or has failed for good: a form that keeps nothing loses its copy, and a failure
     * goes to the people who get alerts.
     */
    private function afterFinal(int $id, bool $sent): void
    {
        $row = $this->one($id);
        if ($row === null) {
            return;
        }
        if ($row['forget']) {
            $this->forget($id);
        }
        if (!$sent && in_array($row['kind'], [self::KIND_NOTIFICATION], true)) {
            Plugin::getInstance()->getAlerts()->failed($row);
        }
    }

    /**
     * A logged email's subject, body or recipients as written, whether it's kept encrypted or not.
     */
    public function readBody(mixed $value): ?string
    {
        $value = Plugin::getInstance()->getEncryption()->decryptValue($value);

        return is_string($value) ? $value : null;
    }

    /**
     * Drops what an email said and the visitors' addresses, keeping that it was sent and to the team.
     */
    private function forget(int $id): void
    {
        $row = $this->one($id);
        if ($row === null) {
            return;
        }
        Db::update(Table::EMAILS, [
            'subject' => '',
            'htmlBody' => null,
            'textBody' => null,
            'replyTo' => null,
            'recipients' => json_encode(array_values(array_filter($row['recipients'], static fn(array $r): bool => !($r['visitor'] ?? false))), JSON_THROW_ON_ERROR),
        ], ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $encryption = Plugin::getInstance()->getEncryption();
        foreach (['subject', 'htmlBody', 'textBody', 'replyTo', 'recipients'] as $column) {
            if ($encryption->isToken($row[$column] ?? null)) {
                $row[$column] = $encryption->decryptValue($row[$column]);
            }
        }
        $row['subject'] = (string)($row['subject'] ?? '');
        foreach (['id', 'formId', 'submissionId', 'siteId', 'attempts', 'resendOf', 'userId'] as $key) {
            $row[$key] = isset($row[$key]) ? (int)$row[$key] : null;
        }
        $row['attempts'] ??= 0;
        $row['forget'] = (bool)$row['forget'];
        $row['recipients'] = json_decode((string)$row['recipients'], true) ?: [];
        $row['attachments'] = isset($row['attachments']) ? (json_decode((string)$row['attachments'], true) ?: []) : [];

        return $row;
    }
}
