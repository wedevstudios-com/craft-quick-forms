<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use GuzzleHttp\Exception\TransferException;
use Throwable;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\integrations\Answered;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Refused;
use wedevstudios\quickforms\Plugin;
use yii\db\Expression;

/**
 * Calls to integrations, one row each: written when the form is sent, then sent by a queue job that claims its row,
 * so a lost or repeated job sends nothing twice. A provider that fails or answers 408, 425, 429 or 5xx is tried
 * again with longer and longer waits, for about three days; a 410 stops the integration; any other answer fails at
 * once, as sending it again wouldn't change it.
 */
final class Deliveries extends Component
{
    public const QUEUED = 'queued';
    public const SENDING = 'sending';
    public const RETRYING = 'retrying';
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const STOPPED = 'stopped';
    public const SKIPPED = 'skipped';

    /** Seconds to wait before each try after the first: about three days in all. */
    public const BACKOFF = [60, 300, 900, 3600, 10800, 21600, 43200, 86400, 86400];

    public const MAX_ATTEMPTS = 10;

    /** A queued row this old has lost its job. */
    private const LOST_AFTER = 900;

    /** A row sending this long stopped part way. */
    private const STUCK_AFTER = 900;

    /** Rows are kept this long once they're final. */
    public const KEEP_DAYS = 30;

    /**
     * Looks up a host's addresses instead of DNS. Only for tests.
     *
     * @var (callable(string): string[])|null
     */
    public static $resolver = null;

    /**
     * Writes a delivery's row.
     *
     * @param array<string, mixed> $row The columns; `payload` and `progress` as arrays
     */
    public function create(array $row): int
    {
        $payload = $row['payload'] ?? null;
        $encoded = $payload !== null ? json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        Db::insert(Table::DELIVERIES, [
            'formId' => $row['formId'] ?? null,
            'submissionId' => $row['submissionId'] ?? null,
            'integrationUid' => $row['integrationUid'],
            'provider' => $row['provider'],
            'target' => mb_substr((string)($row['target'] ?? ''), 0, 255),
            'state' => $row['state'] ?? self::QUEUED,
            // A form with encrypted fields may send their answers: the call's payload is kept encrypted too.
            'payload' => $encoded !== null && Plugin::getInstance()->getEncryption()->coversForm(isset($row['formId']) ? (int)$row['formId'] : null)
                ? Plugin::getInstance()->getEncryption()->encryptValue($encoded)
                : $encoded,
            'payloadHash' => $encoded !== null ? hash('sha256', $encoded) : null,
            'progress' => null,
            'summary' => isset($row['summary']) ? mb_substr((string)$row['summary'], 0, 255) : null,
            'error' => $row['error'] ?? null,
            'forget' => (bool)($row['forget'] ?? false),
            'resendOf' => $row['resendOf'] ?? null,
            'userId' => $row['userId'] ?? null,
            'uid' => StringHelper::UUID(),
        ]);
        $id = (int)Craft::$app->getDb()->getLastInsertID(Table::DELIVERIES);
        if (($row['state'] ?? self::QUEUED) !== self::QUEUED && ($row['forget'] ?? false)) {
            $this->forget($id);
        }

        return $id;
    }

    /**
     * Queues a row's job.
     */
    public function queue(int $id, int $delay = 0): void
    {
        Compat::queue('deliver', ['id' => $id], Craft::t('quick-forms', 'Sending form answers to an integration'), $delay);
    }

    /**
     * Sends a queued or retrying row whose time has come, once: a row another job has, or that has gone, is left
     * alone.
     */
    public function send(int $id): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        $claimed = Db::update(Table::DELIVERIES, [
            'state' => self::SENDING,
            'attempts' => new Expression('[[attempts]] + 1'),
        ], ['and',
            ['id' => $id, 'state' => [self::QUEUED, self::RETRYING]],
            ['or', ['nextAttemptAt' => null], ['<=', 'nextAttemptAt', $now]],
        ]);
        if ($claimed !== 1) {
            return;
        }
        $row = $this->one($id);
        if ($row === null) {
            return;
        }

        $plugin = Plugin::getInstance();
        $integrations = $plugin->getIntegrations();
        $form = $row['formId'] !== null ? $plugin->getForms()->getById((int)$row['formId']) : null;
        $integration = $form !== null ? $integrations->find($form->document, $row['integrationUid']) : null;
        $provider = $integrations->provider($row['provider']);
        if ($integration === null || $provider === null || $integration['type'] !== $row['provider']) {
            $this->finish($row, self::FAILED, Craft::t('quick-forms', 'The integration was removed from the form.'));

            return;
        }
        if (!$integration['enabled']) {
            $this->finish($row, self::SKIPPED, Craft::t('quick-forms', 'The integration was turned off.'));

            return;
        }
        if ($integrations->isStopped((int)$row['formId'], $row['integrationUid'])) {
            $this->finish($row, self::STOPPED, Craft::t('quick-forms', 'The integration is stopped: the receiver said it’s gone. Turn it on again on the integration status screen.'));

            return;
        }
        [$settings, $secrets, $missing] = $integrations->resolveSettings($provider, $integration['settings']);
        if ($missing !== []) {
            $error = Craft::t('quick-forms', 'Set these environment variables: {names}', ['names' => implode(', ', $missing)]);
            $this->finish($row, self::FAILED, $error);
            // The integration can't work until they're set: its status says so.
            $integrations->noteResult((int)$row['formId'], $row['integrationUid'], false, $error);

            return;
        }
        if ($row['payload'] === null) {
            $this->finish($row, self::FAILED, Craft::t('quick-forms', 'There’s nothing to send: the answers weren’t kept.'));

            return;
        }

        $call = new Call(
            deliveryUid: $row['uid'],
            integrationUid: $row['integrationUid'],
            settings: $settings,
            fields: array_map('strval', is_array($row['payload']['fields'] ?? null) ? $row['payload']['fields'] : []),
            payload: $row['payload'],
            progress: $row['progress'],
            secrets: $secrets,
            attempt: (int)$row['attempts'],
            allowPrivate: $provider->group() === $provider::AUTOMATION && $plugin->getSettings()->allowPrivateWebhooks,
        );
        try {
            $outcome = $provider->send($call);
        } catch (Answered $e) {
            $outcome = $e->outcome;
        } catch (Refused $e) {
            $outcome = Outcome::fail($e->getMessage());
        } catch (TransferException $e) {
            $outcome = new Outcome(Outcome::RETRY, Craft::t('quick-forms', 'No answer: {message}', ['message' => $e->getMessage()]));
        } catch (Throwable $e) {
            // Logged without its trace or arguments, and redacted: an exception's message can quote a secret.
            Craft::error(sprintf('%s: %s in %s:%d', get_class($e), $call->redact($e->getMessage()), $e->getFile(), $e->getLine()), 'quick-forms');
            $outcome = Outcome::fail($e->getMessage() !== '' ? $e->getMessage() : get_class($e));
        }

        $summary = mb_substr($call->redact($outcome->summary), 0, 255);
        $progress = $call->progress !== [] ? json_encode($call->progress, JSON_THROW_ON_ERROR) : null;
        $columns = ['responseCode' => $outcome->code, 'summary' => $summary, 'progress' => $progress];
        if ($outcome->result === Outcome::OK) {
            $this->finish($row, self::DONE, null, $columns + ['dateDone' => Db::prepareDateForDb(new DateTime())]);
            $integrations->noteResult((int)$row['formId'], $row['integrationUid'], true, null);

            return;
        }
        $integrations->noteResult((int)$row['formId'], $row['integrationUid'], false, $summary, $outcome->result === Outcome::STOP);
        if ($outcome->result === Outcome::RETRY && (int)$row['attempts'] < self::MAX_ATTEMPTS) {
            $wait = self::BACKOFF[min((int)$row['attempts'] - 1, count(self::BACKOFF) - 1)];
            Db::update(Table::DELIVERIES, $columns + [
                'state' => self::RETRYING,
                'error' => $summary,
                'nextAttemptAt' => Db::prepareDateForDb(new DateTime("+$wait seconds")),
            ], ['id' => $id, 'state' => self::SENDING]);
            $this->queue($id, $wait);

            return;
        }
        $this->finish($row, $outcome->result === Outcome::STOP ? self::STOPPED : self::FAILED, $summary, $columns);
    }

    /**
     * A copy of a final row as a new delivery, queued: the same answers to the integration as it is now.
     */
    public function resend(int $id, ?int $userId): ?int
    {
        $row = $this->one($id);
        if ($row === null || $row['payload'] === null || in_array($row['state'], [self::QUEUED, self::SENDING, self::RETRYING], true)) {
            return null;
        }
        $copy = $this->create([
            'formId' => $row['formId'],
            'submissionId' => $row['submissionId'],
            'integrationUid' => $row['integrationUid'],
            'provider' => $row['provider'],
            'target' => $row['target'],
            'payload' => $row['payload'],
            'forget' => $row['forget'],
            'resendOf' => $row['id'],
            'userId' => $userId,
        ]);
        $this->queue($copy);

        return $copy;
    }

    /**
     * Tries a retrying row now instead of waiting.
     */
    public function tryNow(int $id): bool
    {
        $updated = Db::update(Table::DELIVERIES, ['nextAttemptAt' => null], ['id' => $id, 'state' => self::RETRYING]);
        if ($updated === 1) {
            $this->queue($id);
        }

        return $updated === 1;
    }

    /**
     * What the scheduler does with deliveries: queues again the rows whose job was lost (queued, or retrying past
     * their time), fails the ones stuck while sending, and deletes final rows after {@see self::KEEP_DAYS}.
     *
     * @return array{requeued: int, stuck: int, deleted: int}
     */
    public function sweep(): array
    {
        $old = Db::prepareDateForDb(new DateTime('-' . self::LOST_AFTER . ' seconds'));
        $lost = (new Query())->select(['id'])->from(Table::DELIVERIES)
            ->where(['or',
                ['and', ['state' => self::QUEUED], ['<', 'dateUpdated', $old]],
                ['and', ['state' => self::RETRYING], ['<', 'nextAttemptAt', $old]],
            ])
            ->limit(500)->column();
        foreach ($lost as $id) {
            // Touching the row keeps the next sweep from queueing it again while this job waits.
            Db::update(Table::DELIVERIES, ['dateUpdated' => Db::prepareDateForDb(new DateTime())], ['id' => (int)$id]);
            $this->queue((int)$id);
        }

        $stuck = (new Query())->select(['id'])->from(Table::DELIVERIES)
            ->where(['state' => self::SENDING])
            ->andWhere(['<', 'dateUpdated', Db::prepareDateForDb(new DateTime('-' . self::STUCK_AFTER . ' seconds'))])
            ->limit(500)->column();
        foreach ($stuck as $id) {
            $row = $this->one((int)$id);
            if ($row !== null && $row['state'] === self::SENDING) {
                $this->finish($row, self::FAILED, Craft::t('quick-forms', 'Sending stopped part way, so it may or may not have arrived. Resend it if it didn’t.'));
            }
        }

        $deleted = Db::delete(Table::DELIVERIES, ['and',
            ['state' => [self::DONE, self::FAILED, self::STOPPED, self::SKIPPED]],
            ['<', 'dateUpdated', Db::prepareDateForDb(new DateTime('-' . self::KEEP_DAYS . ' days'))],
        ]);

        return ['requeued' => count($lost), 'stuck' => count($stuck), 'deleted' => $deleted];
    }

    /**
     * Deliveries for the log, newest first.
     *
     * @param array{formId?: ?int, submissionId?: ?int, integrationUid?: ?string, state?: ?string, formIds?: int[]} $filters
     * @return list<array<string, mixed>>
     */
    public function find(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $query = $this->filtered($filters)->orderBy(['id' => SORT_DESC])->limit($limit)->offset($offset);

        return array_values(array_map($this->row(...), $query->all()));
    }

    /**
     * How many deliveries match, for paging the log.
     *
     * @param array{formId?: ?int, submissionId?: ?int, integrationUid?: ?string, state?: ?string, formIds?: int[]} $filters
     */
    public function count(array $filters = []): int
    {
        return (int)$this->filtered($filters)->count();
    }

    /**
     * @param array{formId?: ?int, submissionId?: ?int, integrationUid?: ?string, state?: ?string, formIds?: int[]} $filters
     * @return Query<array-key, array<string, mixed>>
     */
    private function filtered(array $filters): Query
    {
        $query = (new Query())->from(Table::DELIVERIES);
        foreach (['formId', 'submissionId', 'integrationUid', 'state'] as $key) {
            if (($filters[$key] ?? null) !== null) {
                $query->andWhere([$key => $filters[$key]]);
            }
        }
        if (isset($filters['formIds'])) {
            $query->andWhere(['formId' => $filters['formIds']]);
        }

        return $query;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function one(int $id): ?array
    {
        $row = (new Query())->from(Table::DELIVERIES)->where(['id' => $id])->one();

        return $row !== null && $row !== false ? $this->row($row) : null;
    }

    /**
     * Checks an address an integration is about to call: HTTPS (or HTTP to a private network when allowed), and
     * every address its name has on the public internet, unless private networks are allowed.
     *
     * @return string|null A `host:port:address` entry that pins the connection to the address checked
     * @throws Refused
     */
    public function guard(string $url, bool $allowPrivate = false): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
        if ($host === '' || !in_array($scheme, $allowPrivate ? ['https', 'http'] : ['https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            throw new Refused(Craft::t('quick-forms', 'Only https:// addresses can be called.'));
        }
        if ($allowPrivate) {
            return null;
        }
        $port = (int)($parts['port'] ?? ($scheme === 'http' ? 80 : 443));
        $ips = $this->addresses($host);
        if ($ips === []) {
            throw new Refused(Craft::t('quick-forms', 'The host “{host}” couldn’t be found.', ['host' => $host]));
        }
        foreach ($ips as $ip) {
            if (!self::isPublicAddress($ip)) {
                throw new Refused(Craft::t('quick-forms', 'The address “{host}” is on a private or reserved network, which integrations can’t call.', ['host' => $host]));
            }
        }

        return $host . ':' . $port . ':' . (str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0]);
    }

    /**
     * Whether an IP address is on the public internet: not private, reserved, loopback, link-local, shared or
     * for documentation, in IPv4 and IPv6, nor an IPv4 address of those written as IPv6.
     */
    public static function isPublicAddress(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bytes = (string)inet_pton($ip);
            $hex = bin2hex($bytes);
            // An IPv4 address inside an IPv6 one is checked as itself: mapped (::ffff:0:0/96), translated
            // (::ffff:0:0:0/96), compatible (::/96), NAT64 (64:ff9b::/96) and 6to4 (2002::/16).
            $embedded = match (true) {
                str_starts_with($hex, '00000000000000000000ffff'),
                str_starts_with($hex, '0000000000000000ffff0000'),
                str_starts_with($hex, '0064ff9b0000000000000000') => substr($bytes, 12, 4),
                str_starts_with($hex, '000000000000000000000000') && $hex !== str_repeat('0', 31) . '1' && $hex !== str_repeat('0', 32) => substr($bytes, 12, 4),
                str_starts_with($hex, '2002') => substr($bytes, 2, 4),
                default => null,
            };
            if ($embedded !== null) {
                return self::isPublicAddress((string)inet_ntop($embedded));
            }
            // Local NAT64 (64:ff9b:1::/48), site-local (fec0::/10) and multicast (ff00::/8), which PHP's flags let through.
            if (str_starts_with($hex, '0064ff9b0001') || (ord($bytes[0]) === 0xfe && (ord($bytes[1]) & 0xc0) === 0xc0) || ord($bytes[0]) === 0xff) {
                return false;
            }
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        // Shared address space (carrier-grade NAT), which PHP's flags let through.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);

            return !($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255'));
        }

        return true;
    }

    /**
     * @return string[]
     */
    private function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            $ips[] = $record['ipv6'] ?? null;
        }

        return array_values(array_unique(array_filter($ips)));
    }

    /**
     * Ends a row in a final state.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $columns
     */
    private function finish(array $row, string $state, ?string $error, array $columns = []): void
    {
        Db::update(Table::DELIVERIES, $columns + [
            'state' => $state,
            'error' => $error !== null ? mb_substr($error, 0, 2000) : null,
            'nextAttemptAt' => null,
        ], ['id' => $row['id']]);
        if ($row['forget']) {
            $this->forget((int)$row['id']);
        }
    }

    /**
     * Clears what a row carried, for forms that keep no answers.
     */
    private function forget(int $id): void
    {
        Db::update(Table::DELIVERIES, ['payload' => null, 'progress' => null], ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function row(array $row): array
    {
        $raw = $row['payload'] !== null ? Plugin::getInstance()->getEncryption()->decryptValue($row['payload']) : null;
        $payload = is_string($raw) ? json_decode($raw, true) : null;
        $progress = $row['progress'] !== null ? json_decode((string)$row['progress'], true) : null;

        return [
            'id' => (int)$row['id'],
            'formId' => $row['formId'] !== null ? (int)$row['formId'] : null,
            'submissionId' => $row['submissionId'] !== null ? (int)$row['submissionId'] : null,
            'integrationUid' => (string)$row['integrationUid'],
            'provider' => (string)$row['provider'],
            'target' => (string)$row['target'],
            'state' => (string)$row['state'],
            'payload' => is_array($payload) ? $payload : null,
            'progress' => is_array($progress) ? $progress : [],
            'attempts' => (int)$row['attempts'],
            'nextAttemptAt' => $row['nextAttemptAt'],
            'responseCode' => $row['responseCode'] !== null ? (int)$row['responseCode'] : null,
            'summary' => $row['summary'],
            'error' => $row['error'],
            'forget' => (bool)$row['forget'],
            'resendOf' => $row['resendOf'] !== null ? (int)$row['resendOf'] : null,
            'userId' => $row['userId'] !== null ? (int)$row['userId'] : null,
            'dateDone' => $row['dateDone'],
            'dateCreated' => $row['dateCreated'],
            'dateUpdated' => $row['dateUpdated'],
            'uid' => (string)$row['uid'],
        ];
    }
}
