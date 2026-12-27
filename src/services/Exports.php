<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use DateTime;
use DateTimeZone;
use Throwable;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\db\SubmissionQuery;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\exports\CsvWriter;
use wedevstudios\quickforms\exports\JsonWriter;
use wedevstudios\quickforms\exports\Writer;
use wedevstudios\quickforms\exports\XlsxWriter;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Money;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * Exports of a form's submissions as CSV, Excel or JSON, written in the background a batch at a time.
 *
 * An export's row is written before its job is queued, and records how far it got: the last submission written
 * and the part file's size after it. Each step cuts the part file back to that size and carries on, so an export
 * that stopped part way (a worker that died, a deploy) picks up where it was, and the sweep queues one whose job
 * was lost. Files live in `storage/quick-forms/exports` and go after a day, or a week for scheduled ones.
 *
 * Profiles keep an export's settings, and can run daily, weekly or monthly; the people they name get an email
 * with a link to the file in the control panel.
 */
final class Exports extends Component
{
    public const CSV = 'csv';
    public const XLSX = 'xlsx';
    public const JSON = 'json';

    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';

    public const SCHEDULES = ['', 'daily', 'weekly', 'monthly'];

    /** Submissions written by each step. */
    public const BATCH = 1000;

    /** People a profile can email. */
    public const MAX_RECIPIENTS = 20;

    /** Seconds an export may go without progress before the sweep queues it again. */
    private const STALE_AFTER = 600;

    private const KEEP_HOURS = 24;
    private const KEEP_SCHEDULED_DAYS = 7;

    /**
     * The formats this site can write: Excel needs PHP's zip extension.
     *
     * @return list<string>
     */
    public function formats(): array
    {
        return XlsxWriter::available() ? [self::CSV, self::XLSX, self::JSON] : [self::CSV, self::JSON];
    }

    public function writer(string $format): Writer
    {
        return match ($format) {
            self::XLSX => new XlsxWriter(),
            self::JSON => new JsonWriter(),
            default => new CsvWriter(),
        };
    }

    /**
     * Which submissions, from what was posted: statuses (UIDs), the days they were sent between, and IDs.
     *
     * @param array<string, mixed> $posted
     * @return array{statuses: list<string>, from: string, to: string, ids: list<int>, sinceLastRun?: bool}
     */
    public function criteria(array $posted): array
    {
        $known = array_keys(Plugin::getInstance()->getStatuses()->all());
        $date = static fn(mixed $value): string => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && ($parsed = DateTime::createFromFormat('!Y-m-d', $value)) !== false && $parsed->format('Y-m-d') === $value ? $value : '';
        $ids = is_array($posted['ids'] ?? null) ? $posted['ids'] : (is_string($posted['ids'] ?? null) ? explode(',', $posted['ids']) : []);

        return [
            'statuses' => array_values(array_intersect(is_array($posted['statuses'] ?? null) ? array_map('strval', $posted['statuses']) : [], $known)),
            'from' => $date($posted['from'] ?? null),
            'to' => $date($posted['to'] ?? null),
            'ids' => array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0))), 0, 10000),
        ] + (isset($posted['sinceLastRun']) ? ['sinceLastRun' => (bool)$posted['sinceLastRun']] : []);
    }

    /**
     * The submissions an export writes, oldest first.
     *
     * @param array<string, mixed> $criteria
     * @return SubmissionQuery<Submission>
     */
    public function query(int $formId, array $criteria, ?DateTime $since = null): SubmissionQuery
    {
        $query = Submission::find()->formId($formId)->status(null);
        $statuses = Plugin::getInstance()->getStatuses();
        $handles = [];
        foreach ($criteria['statuses'] ?? [] as $uid) {
            if (($status = $statuses->get($uid)) !== null) {
                $handles[] = $status['handle'];
            }
        }
        if ($handles !== []) {
            $query->status($handles);
        }
        $zone = new DateTimeZone(Craft::$app->getTimeZone());
        $from = ($criteria['from'] ?? '') !== '' ? new DateTime($criteria['from'], $zone) : null;
        if ($since !== null && ($from === null || $since > $from)) {
            $from = $since;
        }
        $before = ($criteria['to'] ?? '') !== '' ? (new DateTime($criteria['to'], $zone))->modify('+1 day') : null;
        $query->sentBetween($from, $before);
        if (($criteria['ids'] ?? []) !== []) {
            $query->id($criteria['ids']);
        }

        return Compat::orderElements($query, ['quickforms_submissions.id' => SORT_ASC]);
    }

    /**
     * Starts an export: writes its row and queues its first step.
     *
     * @param array<string, mixed> $criteria As {@see criteria()} gives them
     * @return int The export's ID
     */
    public function start(Form $form, string $format, array $criteria, ?int $userId, ?int $profileId = null, ?DateTime $since = null): int
    {
        if (!in_array($format, $this->formats(), true)) {
            throw new InvalidFormException(['format' => Craft::t('quick-forms', 'Choose CSV, Excel or JSON.')]);
        }
        if ($since !== null) {
            $criteria['since'] = $since->format(DATE_ATOM);
        }
        $uid = StringHelper::UUID();
        $name = sprintf('%s-%s.%s', $form->handle, (new DateTime('now', new DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d-His'), $this->writer($format)->extension());
        Db::insert(Table::EXPORTS, [
            'userId' => $userId,
            'profileId' => $profileId,
            'formId' => $form->id,
            'format' => $format,
            'state' => self::QUEUED,
            'criteria' => Compat::json($criteria),
            'total' => (int)$this->query((int)$form->id, $criteria, $since)->count(),
            'fileName' => $name,
            'uid' => $uid,
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(Table::EXPORTS);
        $this->queue($id);

        return $id;
    }

    /**
     * One export's row, with its criteria decoded.
     *
     * @return array<string, mixed>|null
     */
    public function one(int $id): ?array
    {
        $row = (new Query())->from(Table::EXPORTS)->where(['id' => $id])->one();

        return $row !== null ? self::decode($row) : null;
    }

    /**
     * Recent exports, newest first: a person's own, or everyone's.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(?int $userId, int $limit = 50): array
    {
        $query = (new Query())->from(Table::EXPORTS)->orderBy(['id' => SORT_DESC])->limit($limit);
        if ($userId !== null) {
            $query->where(['userId' => $userId]);
        }

        return array_map([self::class, 'decode'], $query->all());
    }

    /**
     * Writes the export's next batch. Returns whether there's more to write; the next step is queued then.
     */
    public function step(int $id): bool
    {
        $export = $this->one($id);
        if ($export === null || !in_array($export['state'], [self::QUEUED, self::RUNNING], true)) {
            return false;
        }
        // Touching the row tells the sweep this export is moving.
        Db::update(Table::EXPORTS, ['state' => self::RUNNING], ['id' => $id]);
        $form = Plugin::getInstance()->getForms()->getById((int)$export['formId'], true);
        if ($form === null) {
            $this->fail($id, Craft::t('quick-forms', 'The form no longer exists.'));

            return false;
        }
        try {
            $writer = $this->writer($export['format']);
            $columns = $this->columns($form);
            $part = $this->path($export) . '.part';
            $handle = fopen($part, 'c+');
            if ($handle === false) {
                throw new \RuntimeException("Can’t write $part.");
            }
            // What a step that stopped part way wrote goes; the last batch that finished stays.
            ftruncate($handle, (int)$export['bytes']);
            fseek($handle, 0, SEEK_END);
            if ((int)$export['bytes'] === 0) {
                fwrite($handle, $writer->start($columns));
            }
            $since = isset($export['criteria']['since']) ? new DateTime($export['criteria']['since']) : null;
            $batch = $this->query((int)$form->id, $export['criteria'], $since)->afterId((int)$export['lastId'])->limit(self::BATCH)->all();
            $first = (int)$export['done'] === 0;
            $lastId = (int)$export['lastId'];
            foreach ($batch as $submission) {
                /** @var Submission $submission */
                fwrite($handle, $writer->row($columns, $this->cells($form, $columns, $submission), $first));
                $first = false;
                $lastId = (int)$submission->id;
            }
            fflush($handle);
            $bytes = ftell($handle);
            fclose($handle);
            $done = (int)$export['done'] + count($batch);
            if (count($batch) < self::BATCH) {
                $final = $this->path($export);
                $writer->finish($part, $final, $columns);
                Db::update(Table::EXPORTS, [
                    'state' => self::DONE,
                    'done' => $done,
                    'total' => $done,
                    'lastId' => $lastId,
                    'bytes' => (int)filesize($final),
                    'dateCompleted' => Db::prepareDateForDb(new DateTime()),
                ], ['id' => $id]);
                if ($export['profileId'] !== null) {
                    $this->tellRecipients($export, $form);
                }

                return false;
            }
            Db::update(Table::EXPORTS, ['done' => $done, 'lastId' => $lastId, 'bytes' => (int)$bytes], ['id' => $id]);
            $this->queue($id);

            return true;
        } catch (Throwable $e) {
            Craft::$app->getErrorHandler()->logException($e);
            $this->fail($id, Craft::t('quick-forms', 'The export stopped: {error}', ['error' => $e->getMessage()]));

            return false;
        }
    }

    /**
     * The columns of a form's export: the submission's own, then each field with an answer.
     *
     * @return list<array{key: string, label: string, field?: array<string, mixed>}>
     */
    public function columns(Form $form): array
    {
        $plugin = Plugin::getInstance();
        $columns = [
            ['key' => 'id', 'label' => Craft::t('quick-forms', 'ID')],
            ['key' => 'dateCreated', 'label' => Craft::t('quick-forms', 'Date sent')],
            ['key' => 'status', 'label' => Craft::t('quick-forms', 'Status')],
            ['key' => 'assignee', 'label' => Craft::t('quick-forms', 'Assigned to')],
        ];
        if ($plugin->getInbox()->steps($form) !== []) {
            $columns[] = ['key' => 'approval', 'label' => Craft::t('quick-forms', 'Approval')];
        }
        if ($plugin->getPayments()->fieldOf($form->document) !== null) {
            $columns[] = ['key' => 'payment', 'label' => Craft::t('quick-forms', 'Payment')];
            $columns[] = ['key' => 'paymentAmount', 'label' => Craft::t('quick-forms', 'Payment amount')];
            $columns[] = ['key' => 'paymentReference', 'label' => Craft::t('quick-forms', 'Payment reference')];
        }
        foreach ($plugin->getDocuments()->fieldsOf($form->document) as $field) {
            $type = $plugin->getFieldTypes()->of($field);
            if ($type::hasValue()) {
                $columns[] = ['key' => (string)$field['handle'], 'label' => Craft::t('site', (string)($field['label'] ?? '') ?: (string)$field['handle']), 'field' => $field];
            }
        }

        return $columns;
    }

    /**
     * A submission's cells for the columns.
     *
     * @param list<array{key: string, label: string, field?: array<string, mixed>}> $columns
     * @return list<array{text: string, number: float|null, value: mixed}>
     */
    public function cells(Form $form, array $columns, Submission $submission): array
    {
        $plugin = Plugin::getInstance();
        $answers = $submission->getAnswers();
        $cells = [];
        $payment = null;
        foreach ($columns as $column) {
            if (isset($column['field'])) {
                $field = $column['field'];
                $type = $plugin->getFieldTypes()->of($field);
                $value = $answers[$field['uid']] ?? null;
                $text = $type->valueAsText($value);
                $number = in_array($type::valueKind(), ['number', 'calc'], true) && is_numeric($value) ? (float)$value : null;
                $json = match ($field['type']) {
                    // File names, never where the files are.
                    'file' => is_array($value) ? array_values(array_filter(array_map(static fn($file): ?string => is_array($file) ? (string)($file['name'] ?? '') : null, $value))) : null,
                    'signature' => $text !== '' ? $text : null,
                    default => $value,
                };
                $cells[] = ['text' => $text, 'number' => $number, 'value' => $json];
                continue;
            }
            $cells[] = match ($column['key']) {
                'id' => ['text' => (string)$submission->id, 'number' => (float)$submission->id, 'value' => (int)$submission->id],
                'dateCreated' => self::dateCell($submission->dateCreated),
                'status' => self::textCell((string)(Plugin::getInstance()->getStatuses()->of($submission->statusUid)['name'] ?? '')),
                'assignee' => self::textCell($submission->assigneeId !== null ? (string)($plugin->getInbox()->userNames([$submission->assigneeId])[$submission->assigneeId] ?? '') : ''),
                'approval' => self::textCell((string)$submission->approvalState),
                'payment' => self::textCell($submission->paymentState !== null ? (Payments::stateLabels()[$submission->paymentState] ?? $submission->paymentState) : ''),
                'paymentAmount' => self::paymentAmountCell($payment ??= $plugin->getPayments()->forSubmission((int)$submission->id) ?? []),
                'paymentReference' => self::textCell((string)(($payment ??= $plugin->getPayments()->forSubmission((int)$submission->id) ?? [])['providerPaymentId'] ?? $payment['providerId'] ?? '')),
                default => self::textCell(''),
            };
        }

        return $cells;
    }

    /**
     * Deletes the exports of forms with their files, finished or not: after an erase, a file made earlier could still
     * hold what was erased.
     *
     * @param int[] $formIds
     */
    public function deleteOfForms(array $formIds): int
    {
        return $formIds === [] ? 0 : $this->forget((new Query())->from(Table::EXPORTS)->where(['formId' => $formIds])->all());
    }

    /**
     * Deletes exports' rows and files.
     *
     * @param array<array<string, mixed>> $exports
     */
    private function forget(array $exports): int
    {
        foreach ($exports as $export) {
            $path = $this->path($export);
            foreach ([$path, "$path.part", "$path.part.sheet"] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }

        return $exports !== [] ? Db::delete(Table::EXPORTS, ['id' => array_column($exports, 'id')]) : 0;
    }

    /**
     * Where an export's finished file is.
     *
     * @param array<string, mixed> $export
     */
    public function path(array $export): string
    {
        $dir = Craft::$app->getPath()->getStoragePath() . DIRECTORY_SEPARATOR . 'quick-forms' . DIRECTORY_SEPARATOR . 'exports';
        FileHelper::createDirectory($dir);

        return $dir . DIRECTORY_SEPARATOR . $export['uid'] . '.' . $this->writer((string)$export['format'])->extension();
    }

    /**
     * Whether a user may download an export: they may export submissions and see them, and it's theirs, or they're
     * an admin, or one of the people its profile emails.
     *
     * @param array<string, mixed> $export
     */
    public function canDownload(array $export, User $user): bool
    {
        if (!Permissions::can(Permissions::EXPORT_SUBMISSIONS, $user) || !Permissions::can(Permissions::VIEW_SUBMISSIONS, $user)) {
            return false;
        }
        if ($user->admin || ($export['userId'] !== null && (int)$export['userId'] === (int)$user->id)) {
            return true;
        }
        if ($export['profileId'] !== null) {
            $profile = $this->profile((int)$export['profileId']);

            return $profile !== null && in_array((int)$user->id, $profile['recipients'], true);
        }

        return false;
    }

    /**
     * Queues exports whose job was lost, and deletes old ones with their files.
     *
     * @return array{exportsRequeued: int, exportsDeleted: int}
     */
    public function sweep(): array
    {
        $stale = (new Query())->select(['id'])->from(Table::EXPORTS)
            ->where(['state' => [self::QUEUED, self::RUNNING]])
            ->andWhere(['<', 'dateUpdated', Db::prepareDateForDb(new DateTime('-' . self::STALE_AFTER . ' seconds'))])
            ->limit(100)->column();
        foreach ($stale as $id) {
            Db::update(Table::EXPORTS, ['state' => self::QUEUED], ['id' => (int)$id]);
            $this->queue((int)$id);
        }

        $old = (new Query())->from(Table::EXPORTS)
            ->where(['or',
                ['and', ['profileId' => null], ['<', 'dateCreated', Db::prepareDateForDb(new DateTime('-' . self::KEEP_HOURS . ' hours'))]],
                ['<', 'dateCreated', Db::prepareDateForDb(new DateTime('-' . self::KEEP_SCHEDULED_DAYS . ' days'))],
            ])
            ->limit(500)->all();
        $deleted = $this->forget($old);

        return ['exportsRequeued' => count($stale), 'exportsDeleted' => $deleted];
    }

    // Profiles
    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    public function profile(int $id): ?array
    {
        $row = (new Query())->from(Table::EXPORT_PROFILES)->where(['id' => $id])->one();

        return $row !== null ? self::decodeProfile($row) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function profiles(?int $formId = null, ?int $userId = null): array
    {
        $query = (new Query())->from(Table::EXPORT_PROFILES)->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC]);
        if ($formId !== null) {
            $query->andWhere(['formId' => $formId]);
        }
        if ($userId !== null) {
            $query->andWhere(['userId' => $userId]);
        }

        return array_map([self::class, 'decodeProfile'], $query->all());
    }

    /**
     * Saves a profile: a name, a form, a format, which submissions, a schedule and the people it emails (user IDs).
     *
     * @param array<string, mixed> $profile
     * @throws InvalidFormException
     */
    public function saveProfile(array $profile, ?int $userId): int
    {
        $errors = [];
        $name = trim((string)($profile['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 255) {
            $errors['name'] = Craft::t('quick-forms', 'Give the export a name of 255 characters at most.');
        }
        $form = Plugin::getInstance()->getForms()->getById((int)($profile['formId'] ?? 0));
        if ($form === null) {
            $errors['formId'] = Craft::t('quick-forms', 'Choose a form.');
        }
        $format = (string)($profile['format'] ?? '');
        if (!in_array($format, $this->formats(), true)) {
            $errors['format'] = Craft::t('quick-forms', 'Choose CSV, Excel or JSON.');
        }
        $schedule = (string)($profile['schedule'] ?? '');
        if (!in_array($schedule, self::SCHEDULES, true)) {
            $errors['schedule'] = Craft::t('quick-forms', 'Choose how often it runs.');
        }
        $recipients = array_values(array_unique(array_filter(array_map('intval', is_array($profile['recipients'] ?? null) ? $profile['recipients'] : []), static fn(int $id): bool => $id > 0)));
        if (count($recipients) > self::MAX_RECIPIENTS) {
            $errors['recipients'] = Craft::t('quick-forms', 'Choose {max} people at most.', ['max' => self::MAX_RECIPIENTS]);
        }
        if ($schedule !== '' && $recipients === []) {
            $errors['recipients'] = Craft::t('quick-forms', 'Choose who gets the scheduled export.');
        }
        if ($errors !== []) {
            throw new InvalidFormException($errors);
        }
        $row = [
            'name' => $name,
            'userId' => $userId,
            'formId' => $form->id,
            'format' => $format,
            'settings' => Compat::json($this->criteria(is_array($profile['criteria'] ?? null) ? $profile['criteria'] : [])),
            'schedule' => $schedule,
            'recipients' => json_encode($recipients),
            'nextRunAt' => $schedule !== '' ? Db::prepareDateForDb(self::nextRun($schedule, new DateTime())) : null,
        ];
        $id = isset($profile['id']) ? (int)$profile['id'] : 0;
        if ($id > 0) {
            unset($row['userId']);
            Db::update(Table::EXPORT_PROFILES, $row, ['id' => $id]);

            return $id;
        }
        Db::insert(Table::EXPORT_PROFILES, $row + ['uid' => StringHelper::UUID()]);

        return (int)Craft::$app->getDb()->getLastInsertID(Table::EXPORT_PROFILES);
    }

    /**
     * Whether a user may change, run or delete a profile: it's theirs, or they're an admin. Its recipients may
     * download what it exports, so nobody else can add themselves to them.
     *
     * @param array<string, mixed> $profile
     */
    public function canChangeProfile(array $profile, User $user): bool
    {
        return $user->admin || ($profile['userId'] !== null && (int)$profile['userId'] === (int)$user->id);
    }

    public function deleteProfile(int $id): void
    {
        Db::delete(Table::EXPORT_PROFILES, ['id' => $id]);
    }

    /**
     * Starts an export from a profile.
     */
    public function runProfile(int $id, ?int $userId): ?int
    {
        $profile = $this->profile($id);
        $form = $profile !== null ? Plugin::getInstance()->getForms()->getById((int)$profile['formId']) : null;
        if ($profile === null || $form === null) {
            return null;
        }
        $since = ($profile['settings']['sinceLastRun'] ?? false) && $profile['lastRunAt'] !== null ? new DateTime((string)$profile['lastRunAt'], new DateTimeZone('UTC')) : null;
        $exportId = $this->start($form, $profile['format'], $profile['settings'], $userId ?? $profile['userId'], $id, $since);
        Db::update(Table::EXPORT_PROFILES, [
            'lastRunAt' => Db::prepareDateForDb(new DateTime()),
            'nextRunAt' => $profile['schedule'] !== '' ? Db::prepareDateForDb(self::nextRun($profile['schedule'], new DateTime())) : null,
        ], ['id' => $id]);

        return $exportId;
    }

    /**
     * Runs the profiles that are due.
     */
    public function runScheduled(): int
    {
        $due = (new Query())->select(['id'])->from(Table::EXPORT_PROFILES)
            ->where(['not', ['schedule' => '']])
            ->andWhere(['<=', 'nextRunAt', Db::prepareDateForDb(new DateTime())])
            ->limit(20)->column();
        foreach ($due as $id) {
            try {
                $this->runProfile((int)$id, null);
            } catch (Throwable $e) {
                Craft::$app->getErrorHandler()->logException($e);
            }
        }

        return count($due);
    }

    public static function nextRun(string $schedule, DateTime $from): DateTime
    {
        $next = clone $from;

        return match ($schedule) {
            'daily' => $next->modify('+1 day'),
            'weekly' => $next->modify('+1 week'),
            default => $next->modify('+1 month'),
        };
    }

    // Helpers
    // -------------------------------------------------------------------------

    private function queue(int $id): void
    {
        Compat::queue('exportStep', ['id' => $id], Craft::t('quick-forms', 'Exporting form submissions'));
    }

    private function fail(int $id, string $error): void
    {
        Db::update(Table::EXPORTS, ['state' => self::FAILED, 'error' => mb_substr($error, 0, 2000)], ['id' => $id]);
    }

    /**
     * Emails the people a profile names a link to its finished export: those who may still download it.
     *
     * @param array<string, mixed> $export
     */
    private function tellRecipients(array $export, Form $form): void
    {
        $profile = $this->profile((int)$export['profileId']);
        if ($profile === null || $profile['recipients'] === []) {
            return;
        }
        $to = [];
        /** @var User $user */
        foreach (User::find()->id($profile['recipients'])->status(User::STATUS_ACTIVE)->all() as $user) {
            if (is_string($user->email) && $user->email !== '' && $this->canDownload($export, $user)) {
                $to[] = $user->email;
            }
        }
        if ($to === []) {
            return;
        }
        $formName = Craft::t('site', $form->name);
        Plugin::getInstance()->getAlerts()->message(Emails::KIND_EXPORT, $to, Craft::t('quick-forms', 'Your export of “{form}” is ready', ['form' => $formName]), [
            Craft::t('quick-forms', '“{name}” has {count, plural, =1{one submission} other{# submissions}}.', ['name' => $profile['name'], 'count' => (int)$export['total']]),
            Craft::t('quick-forms', 'Download it here, signed in, within {days} days: {url}', ['days' => self::KEEP_SCHEDULED_DAYS, 'url' => UrlHelper::cpUrl("quick-forms/exports/{$export['id']}/download")]),
        ], (int)$form->id);
    }

    /**
     * @return array{text: string, number: float|null, value: mixed}
     */
    /**
     * A payment's amount: a number for spreadsheets, with its currency in the text and in JSON.
     *
     * @param array<string, mixed> $payment
     * @return array{text: string, number: float|null, value: mixed}
     */
    private static function paymentAmountCell(array $payment): array
    {
        if ($payment === [] || !Money::isCurrency((string)$payment['currency'])) {
            return self::textCell('');
        }
        $decimal = Money::decimal((int)$payment['amount'], Money::digits((string)$payment['currency']));

        return ['text' => "$decimal {$payment['currency']}", 'number' => (float)$decimal, 'value' => ['amount' => $decimal, 'currency' => (string)$payment['currency']]];
    }

    /**
     * @return array{text: string, number: float|null, value: mixed}
     */
    private static function textCell(string $text): array
    {
        return ['text' => $text, 'number' => null, 'value' => $text !== '' ? $text : null];
    }

    /**
     * @return array{text: string, number: float|null, value: mixed}
     */
    private static function dateCell(?\DateTimeInterface $date): array
    {
        if ($date === null) {
            return self::textCell('');
        }
        $local = (new DateTime('@' . $date->getTimestamp()))->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()));

        return ['text' => $local->format('Y-m-d H:i:s'), 'number' => null, 'value' => $local->format(DATE_ATOM)];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $criteria = is_string($row['criteria']) ? json_decode($row['criteria'], true) : $row['criteria'];
        foreach (['id', 'total', 'done', 'lastId', 'bytes', 'formId'] as $key) {
            $row[$key] = (int)$row[$key];
        }
        $row['userId'] = $row['userId'] !== null ? (int)$row['userId'] : null;
        $row['profileId'] = $row['profileId'] !== null ? (int)$row['profileId'] : null;
        $row['criteria'] = is_array($criteria) ? $criteria : [];

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decodeProfile(array $row): array
    {
        $settings = is_string($row['settings']) ? json_decode($row['settings'], true) : $row['settings'];
        $recipients = json_decode((string)$row['recipients'], true);
        $row['id'] = (int)$row['id'];
        $row['formId'] = (int)$row['formId'];
        $row['userId'] = $row['userId'] !== null ? (int)$row['userId'] : null;
        $row['settings'] = is_array($settings) ? $settings : [];
        $row['recipients'] = is_array($recipients) ? array_map('intval', $recipients) : [];

        return $row;
    }
}
