<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Site;
use DateTime;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\events\SpamCheckEvent;
use wedevstudios\quickforms\helpers\Bounded;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\spam\ContentRules;
use wedevstudios\quickforms\spam\Providers;

/**
 * The spam checks, the rate limit and the spam folder.
 *
 * The built-in checks need no keys and are on by default: a honeypot, a signed time trap, a single-use start
 * stamp, an invisible proof of work, a rate limit by IP address, and content rules. They run before anything is
 * created, cheapest first. What they catch goes to the spam table (one insert, no element, email or job), up to a
 * cap, and the visitor sees what the form says to show. The optional captchas and content services run last, and
 * only when the cheap checks pass and the answers are valid.
 */
final class Spam extends Component
{
    /**
     * Lets other plugins add reasons to call a post spam, or take reasons away, after the built-in checks.
     *
     * @see SpamCheckEvent
     */
    public const EVENT_CHECK = 'check';

    /** The most rows a form's spam folder takes from one IP address in an hour. */
    public const ROWS_PER_IP = 20;

    /** The most rows a form's spam folder takes in an hour, so a flood from many addresses stays small. */
    public const ROWS_PER_FORM = 300;

    private const HOUR = 3600;

    private ?Providers $providers = null;

    public function providers(): Providers
    {
        return $this->providers ??= new Providers(Plugin::getInstance()->getSettings());
    }

    /**
     * What a post's start stamp says: `ok` with its time and nonce, `stale`, `invalid`, or `missing` when the post
     * has none (it was sent without JavaScript, or by a bot that doesn't run it).
     *
     * @param array<array-key, mixed> $qf
     * @return array{status: 'ok'|'stale'|'invalid'|'missing', time: int, nonce: string}
     */
    public function stamp(Form $form, array $qf): array
    {
        if (!isset($qf['stamp']) || $qf['stamp'] === '') {
            return ['status' => 'missing', 'time' => 0, 'nonce' => ''];
        }

        return Plugin::getInstance()->getTokens()->verify($qf['stamp'], $form->uid);
    }

    /**
     * The checks that need no answers: the stamp, the honeypot, the time trap, the proof of work and blocked IP
     * addresses. Each reason is `['reason' => name, 'detail' => text]`.
     *
     * @param array<string, mixed> $settings The form's settings
     * @param array<array-key, mixed> $qf The plugin's own posted values
     * @param array{status: string, time: int, nonce: string} $stamp From {@see stamp()}
     * @return list<array{reason: string, detail?: string}>
     */
    public function early(array $settings, array $qf, array $stamp, ?string $ip): array
    {
        $reasons = [];
        if ($settings['honeypot'] && isset($qf['url']) && $qf['url'] !== '') {
            $reasons[] = ['reason' => 'honeypot'];
        }
        if ($stamp['status'] === 'invalid') {
            $reasons[] = ['reason' => 'stamp'];
        } elseif ($stamp['status'] === 'missing') {
            if (!$settings['acceptWithoutScript']) {
                $reasons[] = ['reason' => 'noScript'];
            }
        } else {
            $seconds = time() - $stamp['time'];
            if ($seconds < $settings['minSeconds']) {
                $reasons[] = ['reason' => 'tooFast', 'detail' => (string)max(0, $seconds)];
            }
            if ($settings['proofOfWork'] && !Plugin::getInstance()->getTokens()->verifyProof($qf['pow'] ?? null, $stamp['nonce'])) {
                $reasons[] = ['reason' => 'proofOfWork'];
            }
        }
        $blockedIps = ContentRules::entries(Plugin::getInstance()->getSettings()->blockedIps);
        if ($ip !== null && $blockedIps !== [] && ContentRules::ipBlocked($ip, $blockedIps)) {
            $reasons[] = ['reason' => 'blockedIp'];
        }

        return $reasons;
    }

    /**
     * Whether an IP address has sent the form as many times this hour as the form allows. Posts with errors don't
     * count: {@see count()} counts the ones that were accepted or caught.
     *
     * @param array<string, mixed> $settings
     */
    public function rateLimited(Form $form, array $settings, ?string $ip): bool
    {
        return $ip !== null && $settings['rateLimit'] > 0 && Compat::hits($this->rateKey($form, $ip), self::HOUR) >= $settings['rateLimit'];
    }

    /**
     * Counts a post against the rate limit.
     */
    public function count(Form $form, ?string $ip): void
    {
        if ($ip !== null) {
            Compat::countHit($this->rateKey($form, $ip), self::HOUR);
        }
    }

    /**
     * Uses up a start stamp: true the first time, false for a post that sends a used one again.
     */
    public function claim(string $nonce): bool
    {
        return $nonce === '' || Compat::claimOnce("stamp|$nonce", Tokens::MAX_AGE + 120);
    }

    /**
     * The checks on valid answers: the content rules, then the form's captcha and content service, then other
     * plugins' checks ({@see EVENT_CHECK}). The services are asked only while nothing else has caught the post.
     *
     * @param array<string, mixed> $document In the site's language
     * @param array<string, mixed> $values Answers by field UID
     * @param array<string, mixed> $input The posted body
     * @param list<array{reason: string, detail?: string}> $reasons What the early checks found
     * @param bool $captchaRequired Whether only a yes from the captcha lets the post through, even when the captcha
     * can't be asked (it stands in for the start stamp)
     * @return list<array{reason: string, detail?: string}>
     */
    public function late(Form $form, array $document, array $values, array $input, Site $site, ?string $ip, array $reasons = [], bool $captchaRequired = false): array
    {
        $plugin = Plugin::getInstance();
        $settings = $document['settings'];
        $fields = $plugin->getDocuments()->fieldsOf($document);

        if ($reasons === [] && $settings['contentRules']) {
            $reasons = $this->contentRules($fields, $values);
        }

        $providers = $this->providers();
        if ($reasons === [] && $settings['captcha'] !== '' && $providers->hasCaptcha($settings['captcha'])) {
            $verdict = $providers->verifyCaptcha($settings['captcha'], $input, $ip);
            if ($verdict === false || ($verdict === null && $captchaRequired)) {
                $reasons[] = ['reason' => 'captcha', 'detail' => $settings['captcha']];
            }
        }
        if ($reasons === [] && $settings['spamService'] !== '' && $providers->hasService($settings['spamService'])) {
            $request = Craft::$app->getRequest();
            $verdict = $providers->isSpam($settings['spamService'], $this->post($fields, $values, $site, $ip, $request instanceof \craft\web\Request ? (string)$request->getUserAgent() : ''));
            if ($verdict === true) {
                $reasons[] = ['reason' => 'service', 'detail' => $settings['spamService']];
            }
        }

        if ($this->hasEventHandlers(self::EVENT_CHECK)) {
            $event = new SpamCheckEvent(['form' => $form, 'values' => $values, 'reasons' => $reasons]);
            $this->trigger(self::EVENT_CHECK, $event);
            $reasons = array_values(array_filter($event->reasons, static fn($reason) => is_array($reason) && is_string($reason['reason'] ?? null)));
        }

        return $reasons;
    }

    /**
     * Puts a caught post in the spam folder, unless the folder has taken as many as it takes from that address or
     * for that form this hour. Answers are kept only when the form keeps answers. Returns the row's ID, or null.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values Answers by field UID
     * @param list<array{reason: string, detail?: string}> $reasons
     */
    public function store(Form $form, array $document, array $values, array $reasons, Site $site, ?string $ip): ?int
    {
        $settings = $document['settings'];
        $tokens = Plugin::getInstance()->getTokens();
        if (Compat::countHit("spam-rows|{$form->uid}", self::HOUR) > self::ROWS_PER_FORM) {
            return null;
        }
        if ($ip !== null && Compat::countHit("spam-rows|{$form->uid}|" . $tokens->fingerprint($ip), self::HOUR) > self::ROWS_PER_IP) {
            return null;
        }

        $meta = [];
        $request = Craft::$app->getRequest();
        if ($request instanceof \craft\web\Request) {
            $meta['page'] = mb_substr('/' . ltrim((string)parse_url($request->getUrl(), PHP_URL_PATH), '/'), 0, 2000);
            if ($ip !== null && $settings['storeIp'] && Plugin::getInstance()->getSettings()->storeIpAddresses) {
                $meta['ip'] = $ip;
            }
        }
        $answers = [];
        if ($settings['storeData']) {
            foreach ($values as $uid => $value) {
                $answers[$uid] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
            }
            // A caught post's answers weren't checked: they're cut to a size a row can hold.
            $answers = Bounded::answers($answers);
        }
        $now = Db::prepareDateForDb(new DateTime());
        Craft::$app->getDb()->createCommand()->insert(Table::SPAM, [
            'formId' => $form->id,
            'formVersion' => $form->version,
            'fromSiteId' => $site->id,
            'language' => $site->language,
            'reasons' => Compat::json(array_map(static fn(array $reason) => array_map(static fn($part) => mb_substr((string)$part, 0, 255), $reason), array_slice($reasons, 0, 20))),
            'answers' => Compat::json(Plugin::getInstance()->getEncryption()->encryptOrDrop($answers, Plugin::getInstance()->getEncryption()->fieldsOf($document))),
            'meta' => Compat::json($meta),
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ])->execute();
        $id = (int)Craft::$app->getDb()->getLastInsertID(Table::SPAM);
        Plugin::getInstance()->getPrivacy()->index(['spamId' => $id], $form->id, $answers);

        return $id;
    }

    /**
     * Rows in the spam folder, newest first, with their reasons, answers and meta decoded.
     *
     * @return list<array<string, mixed>>
     */
    public function find(?int $formId = null, int $limit = 50, int $offset = 0): array
    {
        $rows = (new Query())
            ->from(Table::SPAM)
            ->where($formId !== null ? ['formId' => $formId] : [])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->offset($offset)
            ->all();

        return array_map(self::decode(...), $rows);
    }

    /**
     * How many posts the spam folder holds, of one form or all.
     */
    public function total(?int $formId = null): int
    {
        return (int)(new Query())->from(Table::SPAM)->where($formId !== null ? ['formId' => $formId] : [])->count();
    }

    /**
     * Why a post was caught, for people.
     */
    public static function reasonLabel(string $reason, ?string $detail = null): string
    {
        return match ($reason) {
            'honeypot' => Craft::t('quick-forms', 'Filled in the hidden field'),
            'stamp' => Craft::t('quick-forms', 'Its start stamp was forged'),
            'noScript' => Craft::t('quick-forms', 'Sent without running the page’s script'),
            'tooFast' => Craft::t('quick-forms', 'Sent too fast ({seconds} s)', ['seconds' => (string)$detail]),
            'proofOfWork' => Craft::t('quick-forms', 'Didn’t solve the proof of work'),
            'blockedIp' => Craft::t('quick-forms', 'A blocked IP address'),
            'replay' => Craft::t('quick-forms', 'Sent a second time'),
            'blockedWord' => Craft::t('quick-forms', 'A blocked word'),
            'blockedEmail' => Craft::t('quick-forms', 'A blocked email address'),
            'blockedDomain' => Craft::t('quick-forms', 'A blocked domain'),
            'links' => Craft::t('quick-forms', 'Too many links'),
            'gibberish' => Craft::t('quick-forms', 'Random letters'),
            'captcha' => Craft::t('quick-forms', 'Failed the captcha'),
            'service' => Craft::t('quick-forms', 'Called spam by {service}', ['service' => (string)$detail]),
            'marked' => Craft::t('quick-forms', 'Marked as spam by a person'),
            'ai' => $detail !== null && $detail !== ''
                ? Craft::t('quick-forms', 'Called spam by AI: {reason}', ['reason' => $detail])
                : Craft::t('quick-forms', 'Called spam by AI'),
            default => $detail !== null && $detail !== '' ? "$reason ($detail)" : $reason,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    public function one(int $id): ?array
    {
        $row = (new Query())->from(Table::SPAM)->where(['id' => $id])->one();

        return is_array($row) ? self::decode($row) : null;
    }

    /**
     * "Not spam": makes a submission from a row, as it was sent, and takes the row out of the folder, and sends the
     * form's notifications for it. The answers are not checked again; the person who marks it has read them.
     *
     * A post that owed a payment was never paid: its submission's payment is "Not started", and its notifications
     * and integrations wait, as they do for any payment until it's paid.
     */
    public function promote(int $id): Submission
    {
        $plugin = Plugin::getInstance();
        $row = $this->one($id) ?? throw new \InvalidArgumentException("No spam row $id.");
        $form = $plugin->getForms()->getById((int)$row['formId']) ?? throw new \InvalidArgumentException("The form of spam row $id is gone.");
        $site = $row['fromSiteId'] !== null ? Craft::$app->getSites()->getSiteById((int)$row['fromSiteId']) : null;
        // In the language of the site it was sent from, as the notifications would have been.
        $document = $plugin->getTranslations()->forDocument($form->id, $form->document, $site);

        $values = [];
        foreach ($plugin->getDocuments()->fieldsOf($document) as $field) {
            if (array_key_exists($field['uid'], $row['answers'])) {
                $values[$field['uid']] = $plugin->getFieldTypes()->of($field)->normalizeValue($row['answers'][$field['uid']]);
            }
        }

        $submission = new Submission();
        $submission->formId = $form->id;
        $submission->formVersion = (int)$row['formVersion'];
        $submission->fromSiteId = $site?->id;
        $submission->language = (string)$row['language'];
        $submission->statusUid = $plugin->getStatuses()->default()['uid'] ?? null;
        $submission->title = $plugin->getSubmit()->summary($document, $values);
        $submission->setAnswers($values);
        $submission->setMeta($row['meta'] + ['notSpam' => ['reasons' => $row['reasons'], 'by' => Craft::$app->getUser()->getId()]]);
        $submission->dateCreated = new DateTime($row['dateCreated'], new \DateTimeZone('UTC'));
        $normalized = $plugin->getDocuments()->normalize($document);
        $due = $plugin->getPayments()->due($normalized, $plugin->getLogic()->resolve($normalized, $values), $site ?? Craft::$app->getSites()->getPrimarySite());
        if ($due !== null) {
            $submission->paymentState = Payments::NEW;
        }

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            if (!Craft::$app->getElements()->saveElement($submission)) {
                throw new \RuntimeException('Couldn’t save a submission: ' . implode(' ', array_merge(...array_values(Compat::errors($submission)))));
            }
            Craft::$app->getDb()->createCommand()->delete(Table::SPAM, ['id' => $id])->execute();
            $plugin->getPrivacy()->recordConsents($submission, $document, $values);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        $plugin->getInbox()->startApproval($submission);
        if ($submission->paymentState !== null) {
            return $submission;
        }

        // Nothing was sent for it while it was spam: its notifications go now, as they would have then.
        $site ??= Craft::$app->getSites()->getPrimarySite();
        try {
            Compat::withLanguage($submission->language ?: $site->language, static function() use ($plugin, $form, $document, $values, $site, $submission): void {
                $resolved = $plugin->getLogic()->resolve($plugin->getDocuments()->normalize($document), $values)['values'];
                $plugin->getNotifications()->queue($form, $plugin->getDocuments()->normalize($document), $resolved, $site, $submission, null);
            });
        } catch (\Throwable $e) {
            Craft::$app->getErrorHandler()->logException($e);
        }
        try {
            Compat::withLanguage($submission->language ?: $site->language, static function() use ($plugin, $form, $document, $values, $site, $submission): void {
                $normalized = $plugin->getDocuments()->normalize($document);
                $plugin->getIntegrations()->queue($form, $normalized, $plugin->getLogic()->resolve($normalized, $values)['values'], $site, $submission);
            });
        } catch (\Throwable $e) {
            Craft::$app->getErrorHandler()->logException($e);
        }

        return $submission;
    }

    /**
     * Deletes rows from the spam folder.
     *
     * @param int[] $ids
     */
    /**
     * Moves a submission to the spam folder: its answers go there as a post someone marked as spam, and the
     * submission is deleted for good, with its files.
     *
     * @return int|null The spam row's ID
     */
    public function demote(Submission $submission, User $user): ?int
    {
        $form = $submission->getForm();
        if ($form === null || $submission->id === null) {
            return null;
        }
        $now = Db::prepareDateForDb(new DateTime());
        $answers = [];
        foreach ($submission->getAnswers() as $uid => $value) {
            $answers[$uid] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
        }
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            Craft::$app->getDb()->createCommand()->insert(Table::SPAM, [
                'formId' => $form->id,
                'formVersion' => $submission->formVersion ?? $form->version,
                'fromSiteId' => $submission->fromSiteId,
                'language' => $submission->language,
                'reasons' => Compat::json([['reason' => 'marked', 'detail' => mb_substr(Inbox::userName($user), 0, 255)]]),
                'answers' => Compat::json(Plugin::getInstance()->getEncryption()->encryptOrDrop($answers, $submission->encryptedFields())),
                'meta' => Compat::json(array_diff_key($submission->getMeta(), ['notSpam' => true])),
                'dateCreated' => Db::prepareDateForDb($submission->dateCreated ?? new DateTime()),
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ])->execute();
            $id = (int)Craft::$app->getDb()->getLastInsertID(Table::SPAM);
            if (!Craft::$app->getElements()->deleteElement($submission, true)) {
                throw new \RuntimeException("Couldn’t delete submission $submission->id.");
            }
            Plugin::getInstance()->getPrivacy()->index(['spamId' => $id], $form->id, $answers);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $id;
    }

    public function delete(array $ids): int
    {
        return $ids === [] ? 0 : Craft::$app->getDb()->createCommand()->delete(Table::SPAM, ['id' => array_map('intval', $ids)])->execute();
    }

    /**
     * Deletes what has been in the spam folder longer than the plugin keeps it. Craft's garbage collection runs it.
     */
    public function deleteExpired(): int
    {
        $days = max(1, Plugin::getInstance()->getSettings()->spamRetentionDays);

        return Craft::$app->getDb()->createCommand()->delete(Table::SPAM, ['<', 'dateCreated', Db::prepareDateForDb(new DateTime("-$days days"))])->execute();
    }

    /**
     * @param array<string, array<string, mixed>> $fields By UID
     * @param array<string, mixed> $values
     * @return list<array{reason: string, detail?: string}>
     */
    private function contentRules(array $fields, array $values): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $words = ContentRules::entries($settings->blockedWords);
        $emails = ContentRules::entries($settings->blockedEmails);
        $domains = ContentRules::entries($settings->blockedDomains);
        $reasons = [];
        $links = 0;

        foreach ($fields as $field) {
            $value = $values[$field['uid']] ?? null;
            $texts = array_values(array_filter(is_array($value) ? $value : [$value], is_string(...)));
            foreach ($texts as $text) {
                if ($text === '') {
                    continue;
                }
                $word = ContentRules::blockedWord($text, $words);
                if ($word !== null) {
                    $reasons['blockedWord'] = ['reason' => 'blockedWord', 'detail' => $word];
                }
                $hosts = ContentRules::linkHosts($text);
                if ($field['type'] === 'email') {
                    $address = mb_strtolower(trim($text));
                    if (in_array($address, $emails, true)) {
                        $reasons['blockedEmail'] = ['reason' => 'blockedEmail', 'detail' => $address];
                    }
                    $hosts[] = (string)substr(strrchr($address, '@') ?: '', 1);
                } elseif ($field['type'] === 'website') {
                    $host = parse_url(str_contains($text, '://') ? $text : "http://$text", PHP_URL_HOST);
                    $hosts[] = is_string($host) ? $host : '';
                } else {
                    $links += ContentRules::linkCount($text);
                }
                foreach ($hosts as $host) {
                    if ($host !== '' && ContentRules::inDomains($host, $domains)) {
                        $reasons['blockedDomain'] = ['reason' => 'blockedDomain', 'detail' => mb_strtolower($host)];
                    }
                }
                if ($settings->detectGibberish && $field['type'] === 'text' && ContentRules::gibberish($text)) {
                    $reasons['gibberish'] = ['reason' => 'gibberish', 'detail' => (string)$field['handle']];
                }
            }
        }
        if ($settings->maxLinks > 0 && $links > $settings->maxLinks) {
            $reasons['links'] = ['reason' => 'links', 'detail' => (string)$links];
        }

        return array_values($reasons);
    }

    /**
     * A post as the content services read it.
     *
     * @param array<string, array<string, mixed>> $fields By UID
     * @param array<string, mixed> $values
     * @return array{text: string, email: string, name: string, ip: string|null, userAgent: string, site: string}
     */
    private function post(array $fields, array $values, Site $site, ?string $ip, string $userAgent): array
    {
        $plugin = Plugin::getInstance();
        $text = [];
        $email = '';
        $name = '';
        foreach ($fields as $field) {
            $value = $values[$field['uid']] ?? null;
            // An answer kept encrypted is too sensitive to send to a service outside the site.
            if ($value === null || $value === '' || $value === [] || !empty($field['settings']['encrypt'])) {
                continue;
            }
            if ($field['type'] === 'email') {
                $email = $email !== '' ? $email : (string)$value;
            } elseif ($field['type'] === 'text' && $name === '' && in_array($field['settings']['autocomplete'] ?? '', ['name', 'given-name', 'family-name', 'nickname'], true)) {
                $name = (string)$value;
            } elseif (in_array($field['type'], ['text', 'textarea'], true)) {
                $text[] = $plugin->getFieldTypes()->of($field)->valueAsText($value);
            }
        }

        return [
            'text' => mb_substr(implode("\n\n", $text), 0, 20000),
            'email' => $email,
            'name' => $name,
            'ip' => $ip,
            'userAgent' => mb_substr($userAgent, 0, 500),
            'site' => (string)$site->getBaseUrl(),
        ];
    }

    private function rateKey(Form $form, string $ip): string
    {
        return "rate|{$form->uid}|" . Plugin::getInstance()->getTokens()->fingerprint($ip);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        foreach (['reasons', 'answers', 'meta'] as $column) {
            $value = is_string($row[$column]) ? json_decode($row[$column], true) : $row[$column];
            $row[$column] = is_array($value) ? $value : [];
        }
        $row['answers'] = Plugin::getInstance()->getEncryption()->decryptAnswers($row['answers']);
        $row['id'] = (int)$row['id'];
        $row['formId'] = (int)$row['formId'];

        return $row;
    }
}
