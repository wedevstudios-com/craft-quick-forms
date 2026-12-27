<?php

namespace wedevstudios\quickforms\payments;

use Craft;
use craft\helpers\Json;

/**
 * Mollie's Payments API v2 with its hosted checkout.
 *
 * Mollie's classic notifications carry only a payment's ID and no signature, by design: the payment is always
 * asked for again, so a forged call can't change anything. With a signing secret, Mollie's signed event
 * notifications are taken too, and checked against it.
 */
class Mollie extends Gateway
{
    private const BASE_URL = 'https://api.mollie.com/v2';

    private const CURRENCIES = ['AED', 'AUD', 'BGN', 'BRL', 'CAD', 'CHF', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'ILS', 'ISK', 'JPY', 'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'RON', 'RUB', 'SEK', 'SGD', 'THB', 'TWD', 'USD', 'ZAR'];

    private const LOCALES = ['en_US', 'en_GB', 'nl_NL', 'nl_BE', 'de_DE', 'de_AT', 'de_CH', 'fr_FR', 'fr_BE', 'es_ES', 'ca_ES', 'pt_PT', 'it_IT', 'nb_NO', 'sv_SE', 'fi_FI', 'da_DK', 'is_IS', 'hu_HU', 'pl_PL', 'lv_LV', 'lt_LT'];

    public static function handle(): string
    {
        return 'mollie';
    }

    public static function displayName(): string
    {
        return 'Mollie';
    }

    public static function apiVersion(): string
    {
        return 'v2';
    }

    public static function settingFields(): array
    {
        return [
            'apiKey' => [
                'label' => Craft::t('quick-forms', 'API key'),
                'instructions' => Craft::t('quick-forms', 'The website profile’s API key, test_… while testing.'),
                'secret' => true,
            ],
            'webhookSecret' => [
                'label' => Craft::t('quick-forms', 'Event webhook signing secret'),
                'instructions' => Craft::t('quick-forms', 'Optional, only for Mollie’s signed event webhooks. Each payment tells Mollie where to send its updates.'),
                'secret' => true,
                'required' => false,
            ],
        ];
    }

    public function supportsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), self::CURRENCIES, true);
    }

    public function createCheckout(CheckoutRequest $request): CheckoutSession
    {
        $body = [
            'amount' => ['currency' => $request->currency, 'value' => self::decimal($request->amount, $request->currency)],
            'description' => mb_substr($request->description, 0, 255),
            'redirectUrl' => $request->returnUrl,
            'cancelUrl' => $request->cancelUrl,
            'metadata' => ['qf_payment' => $request->reference],
        ];
        // Mollie refuses webhook URLs it can't reach, such as a local development site's.
        if (self::isPublicUrl($request->webhookUrl)) {
            $body['webhookUrl'] = $request->webhookUrl;
        }
        if (($locale = self::locale($request->locale)) !== null) {
            $body['locale'] = $locale;
        }
        $payment = $this->json('POST', '/payments', $body, $request->idempotencyKey);
        $id = self::str($payment['id'] ?? null);
        $url = self::str(self::get($payment, '_links.checkout.href'));
        if ($id === null || $url === null) {
            throw new GatewayException(Craft::t('quick-forms', '{provider} didn’t return a payment page.', ['provider' => self::displayName()]));
        }

        return new CheckoutSession($id, $url, $id);
    }

    public function fetchPayment(PaymentRef $payment): ProviderPayment
    {
        $data = $this->json('GET', '/payments/' . rawurlencode($payment->providerId));
        $currency = strtoupper((string)(self::get($data, 'amount.currency') ?? $payment->currency));
        $amount = is_scalar($value = self::get($data, 'amount.value')) ? self::minor((string)$value, $currency) : null;
        $refunded = is_scalar($value = self::get($data, 'amountRefunded.value')) ? (self::minor((string)$value, $currency) ?? 0) : 0;
        $status = match ($data['status'] ?? null) {
            'paid' => ProviderPayment::SUCCEEDED,
            'canceled', 'expired' => ProviderPayment::CANCELLED,
            'failed' => ProviderPayment::FAILED,
            default => ProviderPayment::PENDING,
        };

        return new ProviderPayment(
            $status,
            $amount,
            $currency,
            self::str($data['id'] ?? null),
            self::str(self::get($data, 'details.consumerName')) ?? self::str(self::get($data, 'details.cardHolder')),
            null,
            $status === ProviderPayment::FAILED
                ? (self::str(self::get($data, 'details.failureMessage')) ?? Craft::t('quick-forms', 'The payment didn’t go through.'))
                : null,
            $refunded,
        );
    }

    public function parseWebhook(WebhookRequest $request): WebhookNotice
    {
        $signature = $request->header('X-Mollie-Signature');
        if ($signature !== null) {
            return $this->parseSignedEvent($request, $signature);
        }
        // A classic notification, `id=tr_…`. It proves nothing, so the payment is asked for. It isn't
        // de-duplicated: the same ID announces each change, refunds included.
        parse_str($request->rawBody, $form);
        $id = is_string($form['id'] ?? null) ? $form['id'] : '';
        if (preg_match('/^tr_[A-Za-z0-9]+$/', $id) !== 1) {
            throw new WebhookException('No payment ID in the notification.');
        }

        return new WebhookNotice('', WebhookNotice::PAYMENT, $id, 'classic');
    }

    protected function errorMessage(array $data): ?string
    {
        $detail = self::str($data['detail'] ?? null);
        $field = self::str($data['field'] ?? null);

        return $detail !== null && $field !== null ? "$detail ($field)" : ($detail ?? self::str($data['title'] ?? null));
    }

    private function parseSignedEvent(WebhookRequest $request, string $signature): WebhookNotice
    {
        $secret = $this->setting('webhookSecret');
        if ($secret === '') {
            throw new WebhookException('A signed notification arrived, but no signing secret is set.');
        }
        if (!hash_equals('sha256=' . hash_hmac('sha256', $request->rawBody, $secret), trim($signature))) {
            throw new WebhookException('The signature doesn’t match.');
        }
        $event = json_decode($request->rawBody, true);
        if (!is_array($event) || !is_string($event['id'] ?? null)) {
            throw new WebhookException('The body isn’t a Mollie event.');
        }
        $type = (string)($event['type'] ?? '');
        $entityId = self::str($event['entityId'] ?? null);

        return str_starts_with($type, 'payment.')
            ? new WebhookNotice($event['id'], WebhookNotice::PAYMENT, $entityId, $type)
            : new WebhookNotice($event['id'], WebhookNotice::IGNORE, $entityId, $type);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function json(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $headers = ['Authorization' => 'Bearer ' . $this->setting('apiKey')];
        $options = [];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $options['body'] = Json::encode($body);
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $this->send($method, self::BASE_URL . $path, $options + ['headers' => $headers]);
    }

    private static function locale(?string $locale): ?string
    {
        if ($locale === null) {
            return null;
        }
        $locale = str_replace('-', '_', $locale);

        return in_array($locale, self::LOCALES, true) ? $locale : null;
    }

    /**
     * Whether a URL can be reached from the internet: a host that isn't local or private.
     */
    public static function isPublicUrl(string $url): bool
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === '' || $host === 'localhost' || preg_match('/\.(localhost|test|local|internal|lan|example)$/', $host) === 1) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return true;
    }
}
