<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use DateTime;
use DateTimeZone;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;

/**
 * Form health: what needs someone's attention, as incidents.
 *
 * An incident opens once for its key, is emailed once to the people who get alerts, and resolves by itself when
 * what caused it has gone; the same problem coming back later is a new incident. The checks:
 *
 * - `emails`: an email failed for good, and none has gone out since (24 hours at most);
 * - `deliveries:<form>:<integration>`: an integration's last call failed, or it stopped (24 hours at most);
 * - `quiet:<form>`: a live form has far fewer submissions than usual;
 * - `scheduler`: the scheduler hasn't run for an hour, or never has;
 * - `sender:<domain>`: the domain emails come from has neither SPF nor DMARC.
 *
 * The scheduler runs the checks every five minutes (the quiet and sender ones hourly), and a failed email runs its
 * own at once. The scheduler's own check also runs on the control panel's overview and in the widget, since a
 * scheduler that doesn't run can't report itself.
 */
class Health extends Component
{
    public const KIND_EMAILS = 'emails';
    public const KIND_DELIVERIES = 'deliveries';
    public const KIND_QUIET = 'quiet';
    public const KIND_SCHEDULER = 'scheduler';
    public const KIND_SENDER = 'sender';

    /** Seconds without a scheduler run after which it counts as not running. */
    public const SCHEDULER_LATE = 3600;

    /** Seconds a failure counts for. */
    public const FAILURE_WINDOW = 86400;

    /** Days of the usual rate, ending a week ago. */
    public const QUIET_BASELINE_DAYS = 28;

    /** Submissions a form must usually get in the days looked at before it can count as quiet. */
    public const QUIET_EXPECTED = 7;

    /** Days looked at, at most. Forms with fewer than {@see QUIET_EXPECTED} submissions in that many days aren't judged. */
    public const QUIET_MAX_DAYS = 7;

    /** A form is quiet with at most this share of its usual submissions, and well again from {@see QUIET_WELL}. */
    public const QUIET_SHARE = 0.2;
    public const QUIET_WELL = 0.5;

    /** Seconds between the checks that ask the database more, or the DNS. */
    private const SLOW_CHECKS_EVERY = 3600;

    private const STATE_SCHEDULER = 'schedulerRanAt';
    private const STATE_SLOW_CHECKS = 'slowChecksAt';
    public const STATE_CHECKED_VERSION = 'checkedVersion';

    /**
     * A value the plugin keeps for itself.
     */
    public function state(string $name): ?string
    {
        $value = (new Query())->select(['value'])->from(Table::STATE)->where(['name' => $name])->scalar();

        return $value === false || $value === null ? null : (string)$value;
    }

    public function setState(string $name, ?string $value): void
    {
        if (Db::update(Table::STATE, ['value' => $value], ['name' => $name]) === 0) {
            try {
                Db::insert(Table::STATE, ['name' => $name, 'value' => $value, 'uid' => StringHelper::UUID()]);
            } catch (\Throwable) {
                // Another process inserted it first.
                Db::update(Table::STATE, ['value' => $value], ['name' => $name]);
            }
        }
    }

    /**
     * The scheduler ran now: noted, and its incident resolved.
     */
    public function schedulerRan(): void
    {
        $this->setState(self::STATE_SCHEDULER, (string)time());
        $this->resolve('scheduler');
    }

    /**
     * When the scheduler last ran, as a Unix time, or null if it never has.
     */
    public function schedulerRanAt(): ?int
    {
        $value = $this->state(self::STATE_SCHEDULER);

        return $value !== null ? (int)$value : null;
    }

    /**
     * Runs the checks: opens incidents for problems that are new, updates the open ones, resolves those that have
     * gone, and emails the people who get alerts about the new ones, all in one email.
     *
     * @param bool $slow Whether to run the quiet-form and sender checks too, whatever the time
     * @return list<int> The incidents opened now
     */
    public function check(bool $slow = false, ?DateTime $now = null): array
    {
        $now ??= new DateTime();
        $opened = [];
        $opened[] = $this->sync('emails', self::KIND_EMAILS, null, $this->emailProblem($now));
        $deliveries = $this->deliveryProblems($now);
        foreach ($deliveries as $key => [$formId, $details]) {
            $opened[] = $this->sync($key, self::KIND_DELIVERIES, $formId, $details);
        }
        $this->resolveOthers(self::KIND_DELIVERIES, array_keys($deliveries));
        $opened[] = $this->sync('scheduler', self::KIND_SCHEDULER, null, $this->schedulerProblem($now));

        $last = $this->state(self::STATE_SLOW_CHECKS);
        if ($slow || $last === null || $now->getTimestamp() - (int)$last >= self::SLOW_CHECKS_EVERY) {
            $this->setState(self::STATE_SLOW_CHECKS, (string)$now->getTimestamp());
            $quiet = $this->quietForms($now);
            foreach ($quiet as $formId => $details) {
                $opened[] = $this->sync("quiet:$formId", self::KIND_QUIET, $formId, $details);
            }
            // A form open as quiet stays so until it's well again, not merely no longer below the share.
            foreach ($this->openRows(self::KIND_QUIET) as $row) {
                if (!isset($quiet[(int)$row['formId']]) && $this->isWell((int)$row['formId'], $now)) {
                    $this->resolve($row['key']);
                }
            }
            $sender = $this->senderProblem();
            $senderKey = $sender !== null ? 'sender:' . $sender['domain'] : null;
            if ($senderKey !== null) {
                $opened[] = $this->sync($senderKey, self::KIND_SENDER, null, $sender);
            }
            $this->resolveOthers(self::KIND_SENDER, $senderKey !== null ? [$senderKey] : []);
        }

        $opened = array_values(array_filter($opened));
        if ($opened !== []) {
            $this->notify($opened);
        }

        return $opened;
    }

    /**
     * Only the scheduler's check, for screens: it can't be run by the scheduler.
     *
     * @return list<int> The incidents opened now
     */
    public function checkScheduler(?DateTime $now = null): array
    {
        $opened = array_values(array_filter([$this->sync('scheduler', self::KIND_SCHEDULER, null, $this->schedulerProblem($now ?? new DateTime()))]));
        if ($opened !== []) {
            $this->notify($opened);
        }

        return $opened;
    }

    /**
     * An email failed for good: its incident, emailed if it's new.
     */
    public function emailFailed(): ?int
    {
        $id = $this->sync('emails', self::KIND_EMAILS, null, $this->emailProblem(new DateTime()));
        if ($id !== null) {
            $this->notify([$id]);
        }

        return $id;
    }

    /**
     * The open incidents, newest first, described for people. Those about submissions' emails and calls only show
     * to people who may see submissions, unless `$all` (for the console, where nobody is signed in).
     *
     * @return list<array{id: int, key: string, kind: string, formId: ?int, title: string, text: string, actionLabel: ?string, actionUrl: ?string, dateOpened: DateTime}>
     */
    public function open(bool $all = false): array
    {
        $rows = (new Query())->from(Table::ALERTS)->where(['dateResolved' => null])->orderBy(['dateOpened' => SORT_DESC, 'id' => SORT_DESC])->all();
        $seesSubmissions = $all || Permissions::can(Permissions::VIEW_SUBMISSIONS);
        $described = [];
        foreach ($rows as $row) {
            if (!$seesSubmissions && in_array($row['kind'], [self::KIND_EMAILS, self::KIND_DELIVERIES], true)) {
                continue;
            }
            $described[] = $this->describe($row);
        }

        return $described;
    }

    /**
     * Incidents of the last days, open and resolved, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $days = 30): array
    {
        $rows = (new Query())->from(Table::ALERTS)
            ->where(['>=', 'dateOpened', Db::prepareDateForDb(new DateTime("-$days days"))])
            ->orderBy(['dateOpened' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(200)
            ->all();

        return array_map(fn(array $row): array => $this->describe($row) + [
            'dateResolved' => $row['dateResolved'] !== null ? (DateTimeHelper::toDateTime($row['dateResolved']) ?: null) : null,
            'notified' => $row['dateNotified'] !== null,
        ], $rows);
    }

    /**
     * The forms that are quiet now, by ID, with what makes them so: `usual` submissions a day, `days` looked at,
     * `recent` submissions in them and `last`, the day of the last one, if any in the baseline.
     *
     * Counted from the funnel, by day in the site's time zone, so forms that store no answers count too. The days
     * looked at end yesterday; the usual rate is of the four weeks before the last week. Forms too new or too
     * rarely sent to judge aren't quiet.
     *
     * @return array<int, array{usual: float, days: int, recent: int, last: ?string}>
     */
    public function quietForms(?DateTime $now = null): array
    {
        $quiet = [];
        foreach ($this->rates($now ?? new DateTime()) as $formId => $rate) {
            if ($rate['expected'] >= self::QUIET_EXPECTED && $rate['recent'] <= floor($rate['expected'] * self::QUIET_SHARE)) {
                $quiet[$formId] = ['usual' => round($rate['usual'], 1), 'days' => $rate['days'], 'recent' => $rate['recent'], 'last' => $rate['last']];
            }
        }

        return $quiet;
    }

    /**
     * Describes an incident for people, in the current language, from what it recorded.
     *
     * @param array<string, mixed> $row
     * @return array{id: int, key: string, kind: string, formId: ?int, title: string, text: string, actionLabel: ?string, actionUrl: ?string, dateOpened: DateTime}
     */
    public function describe(array $row): array
    {
        $details = is_array($row['details']) ? $row['details'] : (Json::decodeIfJson((string)$row['details']) ?: []);
        $formId = $row['formId'] !== null ? (int)$row['formId'] : null;
        $form = $formId !== null ? Plugin::getInstance()->getForms()->getById($formId) : null;
        $formName = $form->name ?? Craft::t('quick-forms', 'A deleted form');
        $opened = DateTimeHelper::toDateTime($row['dateOpened']) ?: new DateTime();
        $formatter = Craft::$app->getFormatter();
        $settings = Permissions::can(Permissions::MANAGE_SETTINGS);
        [$title, $text, $label, $url] = match ((string)$row['kind']) {
            self::KIND_EMAILS => [
                Craft::t('quick-forms', '{count, plural, =1{An email} other{# emails}} couldn’t be sent', ['count' => (int)($details['count'] ?? 1)]),
                Craft::t('quick-forms', '“{error}”, since {date}. None has gone out since.', ['error' => (string)($details['error'] ?? ''), 'date' => $formatter->asDatetime($opened, 'short')]),
                Craft::t('quick-forms', 'Open the failed emails'),
                Permissions::can(Permissions::VIEW_SUBMISSIONS) ? UrlHelper::cpUrl('quick-forms/emails', ['state' => Emails::FAILED]) : null,
            ],
            self::KIND_DELIVERIES => [
                Craft::t('quick-forms', '{integration} of “{form}” isn’t working', ['integration' => (string)($details['integration'] ?? ''), 'form' => $formName]),
                ($details['stopped'] ?? false)
                    ? Craft::t('quick-forms', 'It stopped, because the receiver said it’s gone: “{error}”.', ['error' => (string)($details['error'] ?? '')])
                    : Craft::t('quick-forms', 'Its last call failed: “{error}”. Failed calls are tried again.', ['error' => (string)($details['error'] ?? '')]),
                Craft::t('quick-forms', 'Open the calls'),
                Permissions::can(Permissions::VIEW_SUBMISSIONS) ? UrlHelper::cpUrl('quick-forms/integrations') : null,
            ],
            self::KIND_QUIET => [
                Craft::t('quick-forms', '“{form}” has gone quiet', ['form' => $formName]),
                Craft::t('quick-forms', '{recent, plural, =0{No submissions} =1{One submission} other{# submissions}} in {days, plural, =1{a day} other{# days}}; it usually gets about {usual} a day. Is the page still linked, and does the form work?', [
                    'recent' => (int)($details['recent'] ?? 0),
                    'days' => (int)($details['days'] ?? 1),
                    'usual' => $formatter->asDecimal((float)($details['usual'] ?? 0), 1),
                ]),
                Craft::t('quick-forms', 'Open the form'),
                $form !== null && Permissions::can(Permissions::VIEW_FORMS) ? UrlHelper::cpUrl("quick-forms/forms/$form->id") : null,
            ],
            self::KIND_SCHEDULER => [
                ($details['ranAt'] ?? null) === null
                    ? Craft::t('quick-forms', 'The scheduler hasn’t run yet')
                    : Craft::t('quick-forms', 'The scheduler hasn’t run since {date}', ['date' => $formatter->asDatetime((int)$details['ranAt'], 'short')]),
                Craft::t('quick-forms', 'Lost emails, deleting old submissions, payments and scheduled exports wait until it runs.'),
                Craft::t('quick-forms', 'How to set it up'),
                $settings ? UrlHelper::cpUrl('quick-forms/health') . '#scheduler' : null,
            ],
            self::KIND_SENDER => [
                Craft::t('quick-forms', '{domain} has neither SPF nor DMARC', ['domain' => (string)($details['domain'] ?? '')]),
                Craft::t('quick-forms', 'Some providers may put your notifications in spam, or refuse them.'),
                Craft::t('quick-forms', 'Check the domain'),
                $settings ? UrlHelper::cpUrl('quick-forms/health') . '#sender' : null,
            ],
            default => [(string)$row['kind'], '', null, null],
        };

        return [
            'id' => (int)$row['id'],
            'key' => (string)$row['key'],
            'kind' => (string)$row['kind'],
            'formId' => $formId,
            'title' => $title,
            'text' => $text,
            'actionLabel' => $url !== null ? $label : null,
            'actionUrl' => $url,
            'dateOpened' => $opened,
        ];
    }

    /**
     * What the screen after an upgrade checks: that the plugin can do what its forms ask of it. Each check has a
     * `name`, whether it's `ok` (null when there's nothing to check), what it found, and where to fix it.
     *
     * @return list<array{name: string, ok: ?bool, text: string, url: ?string}>
     */
    public function checks(): array
    {
        $plugin = Plugin::getInstance();
        $checks = [];
        $add = static function(string $name, ?bool $ok, string $text, ?string $url = null) use (&$checks): void {
            $checks[] = ['name' => $name, 'ok' => $ok, 'text' => $text, 'url' => $ok === false ? $url : null];
        };
        $settingsUrl = UrlHelper::cpUrl('quick-forms/settings');

        $db = Craft::$app->getDb();
        $missing = array_filter(Table::all(), static fn(string $table): bool => $db->getTableSchema($table, true) === null);
        $add(Craft::t('quick-forms', 'Database tables'), $missing === [], $missing === []
            ? Craft::t('quick-forms', 'Every table is there.')
            : Craft::t('quick-forms', 'Missing: {tables}. Run `php craft up`.', ['tables' => implode(', ', array_map(static fn(string $table): string => $db->getSchema()->getRawTableName($table), $missing))]));

        $ranAt = $this->schedulerRanAt();
        $add(Craft::t('quick-forms', 'The scheduler'), $ranAt !== null && time() - $ranAt <= self::SCHEDULER_LATE, $ranAt === null
            ? Craft::t('quick-forms', 'It hasn’t run yet.')
            : Craft::t('quick-forms', 'It last ran {date}.', ['date' => Craft::$app->getFormatter()->asRelativeTime($ranAt)]), UrlHelper::cpUrl('quick-forms/health') . '#scheduler');

        $from = Compat::mailFrom(Craft::$app->getSites()->getPrimarySite()->id);
        $sender = $from['email'] !== '' ? $plugin->getSenderCheck()->check($from['email']) : null;
        $add(Craft::t('quick-forms', 'The sender’s domain'), $sender === null ? false : $sender['verdict'] !== SenderCheck::POOR, $sender === null
            ? Craft::t('quick-forms', 'The site has no address to send email from. Set one in Settings → Email.')
            : $sender['summary'], UrlHelper::cpUrl('settings/email'));

        $forms = $plugin->getForms()->all();
        $documents = $plugin->getDocuments();
        $needs = ['uploads' => [], 'encryption' => [], 'captcha' => [], 'payments' => [], 'integrations' => [], 'render' => []];
        $providers = $plugin->getSpam()->providers();
        foreach ($forms as $form) {
            $document = $form->document;
            $types = array_column($documents->fieldsOf($document), 'type');
            if (array_intersect($types, [\wedevstudios\quickforms\fields\FileUpload::type(), \wedevstudios\quickforms\fields\Signature::type()]) !== [] && $plugin->getSettings()->uploadVolume === '') {
                $needs['uploads'][] = $form->name;
            }
            if ($plugin->getEncryption()->fieldsOf($document) !== [] && !$plugin->getEncryption()->isReady()) {
                $needs['encryption'][] = $form->name;
            }
            $captcha = (string)($document['settings']['captcha'] ?? '');
            $service = (string)($document['settings']['spamService'] ?? '');
            if (($captcha !== '' && !$providers->hasCaptcha($captcha)) || ($service !== '' && !$providers->hasService($service))) {
                $needs['captcha'][] = $form->name;
            }
            $payment = $plugin->getPayments()->fieldOf($document);
            if ($payment !== null && !$plugin->getPayments()->isEnabled((string)($payment['settings']['gateway'] ?? ''))) {
                $needs['payments'][] = $form->name;
            }
            foreach ($document['integrations'] ?? [] as $integration) {
                $provider = $plugin->getIntegrations()->provider((string)($integration['type'] ?? ''));
                if ($provider === null || $plugin->getIntegrations()->resolveSettings($provider, is_array($integration['settings'] ?? null) ? $integration['settings'] : [])[2] !== []) {
                    $needs['integrations'][] = $form->name;
                    break;
                }
            }
            if ($form->isEnabled()) {
                try {
                    $plugin->getRenderer()->html($form, ['includeJs' => false, 'includeCss' => false]);
                } catch (\Throwable $e) {
                    Craft::warning("The form {$form->handle} couldn’t be shown: {$e->getMessage()}", __METHOD__);
                    $needs['render'][] = $form->name;
                }
            }
        }
        $list = static fn(array $names): string => implode(', ', array_map(static fn(string $name): string => "“{$name}”", array_unique($names)));
        $add(Craft::t('quick-forms', 'Uploads'), $needs['uploads'] === [], $needs['uploads'] === []
            ? Craft::t('quick-forms', 'Every form with files has somewhere to keep them.')
            : Craft::t('quick-forms', 'Choose a volume for uploads. These forms take files: {forms}', ['forms' => $list($needs['uploads'])]), $settingsUrl);
        $add(Craft::t('quick-forms', 'Encryption'), $needs['encryption'] === [], $needs['encryption'] === []
            ? Craft::t('quick-forms', 'Every form with encrypted fields has its key.')
            : Craft::t('quick-forms', 'The encryption key isn’t set, so these forms refuse posts: {forms}', ['forms' => $list($needs['encryption'])]), $settingsUrl);
        $add(Craft::t('quick-forms', 'Captchas and spam services'), $needs['captcha'] === [], $needs['captcha'] === []
            ? Craft::t('quick-forms', 'Every captcha and service a form uses has its keys.')
            : Craft::t('quick-forms', 'Keys are missing for the captcha or spam service of {forms}. Until they’re set, those forms use the other checks only.', ['forms' => $list($needs['captcha'])]), $settingsUrl);
        $add(Craft::t('quick-forms', 'Payments'), $needs['payments'] === [], $needs['payments'] === []
            ? Craft::t('quick-forms', 'Every form that takes payments has its provider set up.')
            : Craft::t('quick-forms', 'These forms take payments with a provider that isn’t set up: {forms}', ['forms' => $list($needs['payments'])]), UrlHelper::cpUrl('quick-forms/settings/payments'));
        $add(Craft::t('quick-forms', 'Integrations'), $needs['integrations'] === [], $needs['integrations'] === []
            ? Craft::t('quick-forms', 'Every integration has the settings and environment variables it needs.')
            : Craft::t('quick-forms', 'An integration of these forms is missing a setting or an environment variable: {forms}', ['forms' => $list($needs['integrations'])]), UrlHelper::cpUrl('quick-forms/integrations'));
        $add(Craft::t('quick-forms', 'Live forms'), $needs['render'] === [], $needs['render'] === []
            ? Craft::t('quick-forms', '{count, plural, =0{No form is live.} =1{The live form shows without errors.} other{All # live forms show without errors.}}', ['count' => count(array_filter($forms, static fn($form): bool => $form->isEnabled()))])
            : Craft::t('quick-forms', 'These forms couldn’t be shown; the log says why: {forms}', ['forms' => $list($needs['render'])]), UrlHelper::cpUrl('quick-forms/forms'));

        $layouts = array_filter($plugin->getEmailLayouts()->all(), static fn(array $layout): bool => $layout['template'] !== '' && !Compat::siteTemplateExists($layout['template']));
        $add(Craft::t('quick-forms', 'Email layouts'), $layouts === [], $layouts === []
            ? Craft::t('quick-forms', 'Every email layout’s template is there.')
            : Craft::t('quick-forms', 'These layouts’ templates are missing, so their emails fail: {layouts}', ['layouts' => $list(array_column($layouts, 'name'))]), UrlHelper::cpUrl('quick-forms/settings/layouts'));

        return $checks;
    }

    /**
     * Whether this version's checks are still to be seen: after an install or an upgrade, until someone with the
     * settings permission opens them.
     */
    public function checksPending(): bool
    {
        return $this->state(self::STATE_CHECKED_VERSION) !== Plugin::getInstance()->getVersion();
    }

    public function checksSeen(): void
    {
        $this->setState(self::STATE_CHECKED_VERSION, Plugin::getInstance()->getVersion());
    }

    /**
     * Opens the incident for a key, or updates the open one, or resolves it when there's no problem.
     *
     * @param array<string, mixed>|null $details What's wrong, or null when nothing is
     * @return int|null The incident's ID when it opened now
     */
    private function sync(string $key, string $kind, ?int $formId, ?array $details): ?int
    {
        $open = (new Query())->select(['id'])->from(Table::ALERTS)->where(['key' => $key, 'dateResolved' => null])->scalar();
        if ($details === null) {
            if ($open !== false) {
                $this->resolve($key);
            }

            return null;
        }
        if ($open !== false) {
            Db::update(Table::ALERTS, ['details' => Compat::json($details)], ['id' => (int)$open]);

            return null;
        }
        Db::insert(Table::ALERTS, [
            'key' => $key,
            'kind' => $kind,
            'formId' => $formId,
            'details' => Compat::json($details),
            'dateOpened' => Db::prepareDateForDb(new DateTime()),
            'uid' => StringHelper::UUID(),
        ]);

        return (int)Craft::$app->getDb()->getLastInsertID(Table::ALERTS);
    }

    private function resolve(string $key): void
    {
        Db::update(Table::ALERTS, ['dateResolved' => Db::prepareDateForDb(new DateTime())], ['key' => $key, 'dateResolved' => null]);
    }

    /**
     * Resolves the open incidents of a kind but these.
     *
     * @param string[] $keep
     */
    private function resolveOthers(string $kind, array $keep): void
    {
        foreach ($this->openRows($kind) as $row) {
            if (!in_array($row['key'], $keep, true)) {
                $this->resolve($row['key']);
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openRows(string $kind): array
    {
        return array_values((new Query())->from(Table::ALERTS)->where(['kind' => $kind, 'dateResolved' => null])->all());
    }

    /**
     * Emails the people who get alerts about incidents that opened, in one email.
     *
     * @param int[] $ids
     */
    private function notify(array $ids): void
    {
        $alerts = Plugin::getInstance()->getAlerts();
        $to = $alerts->recipients();
        if ($to === []) {
            return;
        }
        $rows = (new Query())->from(Table::ALERTS)->where(['id' => $ids, 'dateNotified' => null])->orderBy(['id' => SORT_ASC])->all();
        if ($rows === []) {
            return;
        }
        $site = Craft::$app->getSites()->getPrimarySite();
        $language = Craft::$app->language;
        Craft::$app->language = $site->language;
        try {
            $lines = [Craft::t('quick-forms', 'Quick Forms found something that needs attention on {site}:', ['site' => $site->getName()])];
            foreach ($rows as $row) {
                $item = $this->describe($row);
                $lines[] = '- ' . $item['title'] . '. ' . $item['text'];
            }
            $lines[] = Craft::t('quick-forms', 'You’ll hear about each of these once. The overview shows what’s still open: {url}', ['url' => UrlHelper::cpUrl('quick-forms/overview')]);
            $subject = Craft::t('quick-forms', '{count, plural, =1{Something needs} other{# things need}} attention on {site}', ['count' => count($rows), 'site' => $site->getName()]);
            $alerts->message(Emails::KIND_ALERT, $to, $subject, $lines);
        } finally {
            Craft::$app->language = $language;
        }
        Db::update(Table::ALERTS, ['dateNotified' => Db::prepareDateForDb(new DateTime())], ['id' => array_column($rows, 'id')]);
    }

    /**
     * @return array{count: int, error: string}|null
     */
    private function emailProblem(DateTime $now): ?array
    {
        $kinds = ['not in', 'kind', [Emails::KIND_TEST, Emails::KIND_ALERT]];
        $since = Db::prepareDateForDb((clone $now)->modify('-' . self::FAILURE_WINDOW . ' seconds'));
        $lastFailed = (new Query())->from(Table::EMAILS)->where(['state' => Emails::FAILED])->andWhere($kinds)->andWhere(['>=', 'dateUpdated', $since])
            ->orderBy(['dateUpdated' => SORT_DESC, 'id' => SORT_DESC])->one();
        if ($lastFailed === null) {
            return null;
        }
        $lastSent = (new Query())->from(Table::EMAILS)->where(['state' => Emails::SENT])->andWhere($kinds)->max('[[dateUpdated]]');
        if ($lastSent !== null && $lastSent >= $lastFailed['dateUpdated']) {
            return null;
        }
        $from = $lastSent !== null && $lastSent > $since ? $lastSent : $since;
        $count = (int)(new Query())->from(Table::EMAILS)->where(['state' => Emails::FAILED])->andWhere($kinds)->andWhere(['>', 'dateUpdated', $from])->count();

        return ['count' => max(1, $count), 'error' => mb_substr((string)$lastFailed['error'], 0, 255)];
    }

    /**
     * Integrations whose last call failed, or that stopped, by incident key.
     *
     * @return array<string, array{0: int, 1: array{integration: string, error: string, stopped: bool}}>
     */
    private function deliveryProblems(DateTime $now): array
    {
        $since = Db::prepareDateForDb((clone $now)->modify('-' . self::FAILURE_WINDOW . ' seconds'));
        $rows = (new Query())->from(Table::INTEGRATION_STATE)
            ->where(['or', ['not', ['stoppedAt' => null]], ['and', ['>=', 'lastErrorAt', $since], ['or', ['lastOkAt' => null], '[[lastErrorAt]] > [[lastOkAt]]']]])
            ->all();
        $problems = [];
        $plugin = Plugin::getInstance();
        foreach ($rows as $row) {
            $form = $plugin->getForms()->getById((int)$row['formId']);
            if ($form === null) {
                continue;
            }
            $name = '';
            foreach ($form->document['integrations'] ?? [] as $integration) {
                if (strtolower((string)($integration['uid'] ?? '')) === strtolower((string)$row['integrationUid'])) {
                    $name = trim((string)($integration['name'] ?? '')) ?: ($plugin->getIntegrations()->provider((string)($integration['type'] ?? ''))?->name() ?? '');
                }
            }
            if ($name === '') {
                // An integration the form no longer has.
                continue;
            }
            $problems["deliveries:{$row['formId']}:" . strtolower((string)$row['integrationUid'])] = [(int)$row['formId'], [
                'integration' => $name,
                'error' => (string)$row['lastError'],
                'stopped' => $row['stoppedAt'] !== null,
            ]];
        }

        return $problems;
    }

    /**
     * @return array{ranAt: ?int}|null
     */
    private function schedulerProblem(DateTime $now): ?array
    {
        $ranAt = $this->schedulerRanAt();
        if ($ranAt !== null) {
            return $now->getTimestamp() - $ranAt > self::SCHEDULER_LATE ? ['ranAt' => $ranAt] : null;
        }
        // A site just set up gets an hour to start it.
        $installed = DateTimeHelper::toDateTime(Craft::$app->getPlugins()->getStoredPluginInfo(Plugin::HANDLE)['installDate'] ?? null);

        return $installed !== false && $now->getTimestamp() - $installed->getTimestamp() > self::SCHEDULER_LATE ? ['ranAt' => null] : null;
    }

    /**
     * @return array{domain: string, summary: string}|null
     */
    private function senderProblem(): ?array
    {
        $from = Compat::mailFrom(Craft::$app->getSites()->getPrimarySite()->id);
        $check = $from['email'] !== '' ? Plugin::getInstance()->getSenderCheck()->check($from['email']) : null;
        if ($check === null || ($check['spf'] ?? null) !== null || ($check['dmarc'] ?? null) !== null) {
            return null;
        }

        return ['domain' => $check['domain'], 'summary' => $check['summary']];
    }

    /**
     * Each live form's usual and recent submissions, by form ID.
     *
     * @return array<int, array{usual: float, days: int, expected: float, recent: int, last: ?string}>
     */
    private function rates(DateTime $now): array
    {
        $zone = new DateTimeZone(Craft::$app->getTimeZone());
        $today = (clone $now)->setTimezone($zone)->setTime(0, 0);
        $day = static fn(int $ago): string => (clone $today)->modify("-$ago days")->format('Y-m-d');
        $baselineFrom = $day(self::QUIET_MAX_DAYS + self::QUIET_BASELINE_DAYS);
        $baselineTo = $day(self::QUIET_MAX_DAYS + 1);
        $forms = (new Query())->select(['id'])->from(Table::FORMS)->where(['status' => 'enabled', 'dateDeleted' => null])->column();
        if ($forms === []) {
            return [];
        }
        $rows = (new Query())->select(['formId', 'day', 'hits'])->from(Table::FUNNEL)
            ->where(['formId' => $forms, 'step' => 'submit'])
            ->andWhere(['>=', 'day', $baselineFrom])
            ->andWhere(['<', 'day', $today->format('Y-m-d')])
            ->all();
        $byForm = [];
        foreach ($rows as $row) {
            $byForm[(int)$row['formId']][substr((string)$row['day'], 0, 10)] = (int)$row['hits'];
        }
        $rates = [];
        foreach ($byForm as $formId => $days) {
            $baseline = array_sum(array_filter($days, static fn(string $date): bool => $date >= $baselineFrom && $date <= $baselineTo, ARRAY_FILTER_USE_KEY));
            $usual = $baseline / self::QUIET_BASELINE_DAYS;
            if ($usual <= 0) {
                continue;
            }
            $window = (int)min(self::QUIET_MAX_DAYS, max(1, (int)ceil(self::QUIET_EXPECTED / $usual)));
            $recent = array_sum(array_filter($days, static fn(string $date): bool => $date >= $day($window), ARRAY_FILTER_USE_KEY));
            $sent = array_keys(array_filter($days));
            $rates[$formId] = [
                'usual' => $usual,
                'days' => $window,
                'expected' => $usual * $window,
                'recent' => $recent,
                'last' => $sent !== [] ? max($sent) : null,
            ];
        }

        return $rates;
    }

    /**
     * Whether a quiet form is well again: half its usual submissions or more, or no longer live, or no longer judged.
     */
    private function isWell(int $formId, DateTime $now): bool
    {
        $rate = $this->rates($now)[$formId] ?? null;

        return $rate === null || $rate['expected'] < self::QUIET_EXPECTED || $rate['recent'] >= $rate['expected'] * self::QUIET_WELL;
    }
}
