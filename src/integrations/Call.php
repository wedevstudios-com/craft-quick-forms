<?php

namespace wedevstudios\quickforms\integrations;

use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;

/**
 * One delivery as a provider sees it: the integration's settings with their secrets resolved, the answers as
 * mapped, what earlier attempts got done, and the only way out to the network ({@see self::request()}).
 */
final class Call
{
    /** Seconds to connect, and for the whole request. A slow provider holds up a queue job, never a visitor. */
    public const CONNECT_TIMEOUT = 5;
    public const TIMEOUT = 15;

    /** @var string[] Access tokens this call got, kept out of anything written down like the secrets */
    private array $tokens = [];

    /**
     * @param array<string, mixed> $settings The integration's settings, environment variables resolved
     * @param array<string, string> $fields Mapped answers, by the provider's field key
     * @param array<string, mixed> $payload Everything the delivery carries: `fields`, `answers` (by handle, as
     *     values), `message`, `form` and `submission`
     * @param array<string, mixed> $progress What earlier attempts did, such as a contact's ID; providers update it
     * @param string[] $secrets Resolved secret values, kept out of anything written down
     */
    public function __construct(
        public readonly string $deliveryUid,
        public readonly string $integrationUid,
        public readonly array $settings,
        public readonly array $fields,
        public readonly array $payload,
        public array $progress,
        private readonly array $secrets,
        public readonly int $attempt = 1,
        private readonly bool $allowPrivate = false,
    ) {
    }

    /**
     * A setting as text.
     */
    public function setting(string $key): string
    {
        $value = $this->settings[$key] ?? '';

        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * A mapped answer, or ''.
     */
    public function field(string $key): string
    {
        return $this->fields[$key] ?? '';
    }

    /**
     * Mapped answers that aren't among the keys given: a provider's custom fields.
     *
     * @param string[] $known
     * @return array<string, string>
     */
    public function otherFields(array $known): array
    {
        return array_diff_key($this->fields, array_flip($known));
    }

    /**
     * Sends a request. Only HTTPS, never to a private or reserved address (checked on every address the name
     * has, and the connection pinned to the one checked), without following redirects, within the timeouts.
     *
     * @param array<string, mixed> $options Guzzle's options: `json`, `headers`, `form_params`, `body`, `query`
     * @throws Refused when the address isn't allowed
     * @throws GuzzleException when the network fails, which is tried again
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $pin = Plugin::getInstance()->getDeliveries()->guard($url, $this->allowPrivate);
        $config = [
            'timeout' => self::TIMEOUT,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'allow_redirects' => false,
            'http_errors' => false,
        ];
        if ($pin !== null && defined('CURLOPT_RESOLVE') && Compat::$httpHandler === null) {
            $config['curl'] = [CURLOPT_RESOLVE => [$pin]];
        }
        $options['headers'] = ($options['headers'] ?? []) + [
            'User-Agent' => 'QuickForms/' . Plugin::getInstance()->getVersion() . ' (Craft CMS)',
            'Accept' => 'application/json',
        ];

        return Compat::httpClient($config)->request($method, $url, $options);
    }

    /**
     * An access token from a provider's token endpoint, kept until shortly before it expires, so each delivery
     * doesn't ask for a new one.
     *
     * @param callable(): array{0: string, 1: int, 2?: array<string, mixed>} $fetch Returns the token, its lifetime
     *     in seconds, and anything else the token's answer said (such as an instance's address)
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function token(callable $fetch): array
    {
        $key = $this->tokenKey();
        $cached = Compat::cacheGet($key);
        // Kept encrypted, like any other credential at rest.
        $token = is_array($cached) && is_string($cached[0] ?? null) ? Compat::decrypt($cached[0]) : null;
        if ($token !== null && $token !== '') {
            $this->tokens[] = $token;

            return [$token, is_array($cached[1] ?? null) ? $cached[1] : []];
        }
        $fresh = $fetch();
        $extra = $fresh[2] ?? [];
        $this->tokens[] = $fresh[0];
        Compat::cacheSet($key, [Compat::encrypt($fresh[0]), $extra], max(60, $fresh[1] - 120));

        return [$fresh[0], $extra];
    }

    /**
     * Forgets a cached token, after a provider refused it.
     */
    public function forgetToken(): void
    {
        Compat::cacheSet($this->tokenKey(), null, 0);
    }

    private function tokenKey(): string
    {
        return 'integration-token|' . $this->integrationUid . '|' . hash('sha256', implode("\0", $this->secrets) . json_encode($this->settings));
    }

    /**
     * Text with every secret taken out, for the log.
     */
    public function redact(string $text): string
    {
        return self::redactWith($text, [...$this->secrets, ...$this->tokens]);
    }

    /**
     * @param string[] $secrets
     */
    public static function redactWith(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if (strlen($secret) >= 4) {
                // Whatever its case: a provider may have lowercased it, as a host name is.
                $text = str_ireplace([$secret, rawurlencode($secret)], '[secret]', $text);
            }
        }

        return $text;
    }
}
