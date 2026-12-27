<?php

namespace wedevstudios\quickforms\payments;

use Craft;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Money;

/**
 * A payment provider whose own page takes the payment. A payment's state is only ever what the provider's API
 * says when asked ({@see self::fetchPayment()}): never what the browser's return from that page suggests, and never
 * what a notification says, which only tells which payment to ask about.
 *
 * Settings come from the plugin's settings, where secrets are environment variable references. Requests go to
 * hosts fixed in each gateway, through Craft's HTTP client.
 */
abstract class Gateway
{
    /**
     * @param array<string, mixed> $settings As saved: values may be environment variable references
     */
    public function __construct(protected array $settings = [])
    {
    }

    /** Short and stable: `stripe`, `paypal`, `mollie` or `square`. */
    abstract public static function handle(): string;

    abstract public static function displayName(): string;

    /** The API version every request is made with, for the status screens. */
    abstract public static function apiVersion(): string;

    /**
     * The settings the gateway needs, by name. Secrets are environment variable references; `type` is `text`
     * (the default) or `lightswitch`; `required` is true unless it says otherwise.
     *
     * @return array<string, array{label: string, instructions?: string, secret?: bool, type?: string, required?: bool}>
     */
    abstract public static function settingFields(): array;

    /**
     * Starts a payment on the provider's page.
     *
     * @throws GatewayException
     */
    abstract public function createCheckout(CheckoutRequest $request): CheckoutSession;

    /**
     * The payment as the provider has it now.
     *
     * @throws GatewayException
     */
    abstract public function fetchPayment(PaymentRef $payment): ProviderPayment;

    /**
     * Checks a notification's signature against its raw body and reads what it's about.
     *
     * @throws WebhookException when it isn't genuine
     * @throws GatewayException when the provider couldn't be asked to verify it
     */
    abstract public function parseWebhook(WebhookRequest $request): WebhookNotice;

    /**
     * The provider's own explanation of an error, from its answer.
     *
     * @param array<string, mixed> $data
     */
    abstract protected function errorMessage(array $data): ?string;

    /** Whether the gateway takes payments that repeat (subscriptions). */
    public static function supportsSubscriptions(): bool
    {
        return false;
    }

    /**
     * A subscription's status as the provider has it now, such as `active` or `canceled`.
     *
     * @throws GatewayException
     */
    public function fetchSubscriptionStatus(string $subscriptionId): ?string
    {
        return null;
    }

    public function supportsCurrency(string $currency): bool
    {
        return true;
    }

    /**
     * Whether every required setting is there, with its environment variables set.
     */
    public function isConfigured(): bool
    {
        foreach (static::settingFields() as $name => $field) {
            if (($field['required'] ?? true) && ($field['type'] ?? 'text') === 'text' && $this->setting($name) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * A setting's value, with environment variables resolved.
     */
    public function setting(string $name): string
    {
        $value = $this->settings[$name] ?? '';
        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        return Compat::env((string)$value);
    }

    public function flag(string $name): bool
    {
        $value = $this->settings[$name] ?? false;

        return is_bool($value) ? $value : in_array(strtolower($this->setting($name)), ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * Sends a request and decodes its JSON answer.
     *
     * @param array<string, mixed> $options Guzzle's
     * @return array<string, mixed>
     * @throws GatewayException when the provider can't be reached or answers with an error
     */
    protected function send(string $method, string $url, array $options = []): array
    {
        try {
            $response = Compat::httpClient(['timeout' => 30, 'connect_timeout' => 10])->request($method, $url, $options + [
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (GuzzleException $e) {
            Craft::warning(static::displayName() . " request failed: $method " . self::withoutQuery($url) . ': ' . $e->getMessage(), __METHOD__);

            throw new GatewayException(Craft::t('quick-forms', '{provider} couldn’t be reached. Try again in a moment.', ['provider' => static::displayName()]), 0, $e);
        }
        $data = self::decode($response);
        if ($response->getStatusCode() >= 400) {
            $message = $this->errorMessage($data) ?? ('HTTP ' . $response->getStatusCode());
            Craft::warning(static::displayName() . " refused $method " . self::withoutQuery($url) . ": $message", __METHOD__);
            $exception = new GatewayException(Craft::t('quick-forms', '{provider} refused the request: {message}', [
                'provider' => static::displayName(),
                'message' => mb_substr($message, 0, 500),
            ]));
            $exception->statusCode = $response->getStatusCode();

            throw $exception;
        }

        return $data;
    }

    /**
     * Minor units as a decimal string with the currency's digits, such as "19.99" or "1500".
     */
    protected static function decimal(int $minor, string $currency): string
    {
        return Money::decimal($minor, Money::digits($currency));
    }

    /**
     * A provider's decimal string in minor units; null for one that isn't a decimal.
     */
    protected static function minor(string|int|float $value, string $currency): ?int
    {
        return Money::fromNumber(is_float($value) ? $value : (string)$value, Money::digits($currency));
    }

    /**
     * A value from nested arrays by a dotted path.
     *
     * @param array<array-key, mixed> $data
     */
    protected static function get(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    protected static function str(mixed $value): ?string
    {
        return is_scalar($value) && (string)$value !== '' ? (string)$value : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(ResponseInterface $response): array
    {
        $data = json_decode((string)$response->getBody(), true);

        return is_array($data) ? $data : [];
    }

    /** A URL for the log, without its query, which may hold a payer's details. */
    private static function withoutQuery(string $url): string
    {
        return explode('?', $url, 2)[0];
    }
}
