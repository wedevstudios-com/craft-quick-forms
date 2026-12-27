<?php

namespace wedevstudios\quickforms\payments;

use Craft;
use craft\helpers\Json;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Money;

/**
 * PayPal Checkout (Orders v2): the payer approves an order on PayPal's page, then it's captured here. Capturing
 * happens only when PayPal itself says the order is approved, from the return visit, a notification or the
 * scheduler, and is safe to repeat. Notifications are verified by asking PayPal.
 */
class PayPal extends Gateway
{
    /** Currencies PayPal takes payments in. */
    private const CURRENCIES = ['AUD', 'BRL', 'CAD', 'CNY', 'CZK', 'DKK', 'EUR', 'HKD', 'HUF', 'ILS', 'JPY', 'MYR', 'MXN', 'TWD', 'NZD', 'NOK', 'PHP', 'PLN', 'GBP', 'SGD', 'SEK', 'CHF', 'THB', 'USD'];

    /** Currencies PayPal only takes in whole units. */
    private const WHOLE_UNITS = ['HUF', 'JPY', 'TWD'];

    public static function handle(): string
    {
        return 'paypal';
    }

    public static function displayName(): string
    {
        return 'PayPal';
    }

    public static function apiVersion(): string
    {
        return 'Orders v2';
    }

    public static function settingFields(): array
    {
        return [
            'clientId' => [
                'label' => Craft::t('quick-forms', 'Client ID'),
                'instructions' => Craft::t('quick-forms', 'From your REST API app in the PayPal Developer Dashboard.'),
                'secret' => true,
            ],
            'clientSecret' => [
                'label' => Craft::t('quick-forms', 'Secret'),
                'secret' => true,
            ],
            'webhookId' => [
                'label' => Craft::t('quick-forms', 'Webhook ID'),
                'instructions' => Craft::t('quick-forms', 'The ID PayPal shows for the webhook you add for the URL below, with the order and capture events. It’s needed to verify notifications.'),
                'secret' => true,
            ],
            'sandbox' => [
                'label' => Craft::t('quick-forms', 'Sandbox'),
                'instructions' => Craft::t('quick-forms', 'Use PayPal’s sandbox, with a sandbox app’s credentials.'),
                'type' => 'lightswitch',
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
        $order = $this->json('POST', '/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'custom_id' => $request->reference,
                'description' => mb_substr($request->description, 0, 127),
                'amount' => [
                    'currency_code' => $request->currency,
                    'value' => $this->value($request->amount, $request->currency),
                ],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => array_filter([
                'return_url' => $request->returnUrl,
                'cancel_url' => $request->cancelUrl,
                'user_action' => 'PAY_NOW',
                'shipping_preference' => 'NO_SHIPPING',
                'locale' => self::locale($request->locale),
            ])]],
        ], ['PayPal-Request-Id' => $request->idempotencyKey]);
        $id = self::str($order['id'] ?? null);
        $url = null;
        foreach ((array)($order['links'] ?? []) as $link) {
            if (is_array($link) && in_array($link['rel'] ?? null, ['payer-action', 'approve'], true)) {
                $url = self::str($link['href'] ?? null);
                break;
            }
        }
        if ($id === null || $url === null) {
            throw new GatewayException(Craft::t('quick-forms', '{provider} didn’t return a payment page.', ['provider' => self::displayName()]));
        }

        return new CheckoutSession($id, $url);
    }

    public function fetchPayment(PaymentRef $payment): ProviderPayment
    {
        $orderId = rawurlencode($payment->providerId);
        $order = $this->json('GET', "/v2/checkout/orders/$orderId");
        if (($order['status'] ?? null) === 'APPROVED') {
            // Approved by the payer: take the money now. The request ID makes a repeat harmless.
            $order = $this->json('POST', "/v2/checkout/orders/$orderId/capture", (object)[], [
                'PayPal-Request-Id' => 'capture-' . $payment->providerId,
                'Prefer' => 'return=representation',
            ]);
        }
        $capture = self::get($order, 'purchase_units.0.payments.captures.0');
        $capture = is_array($capture) ? $capture : null;
        $currency = strtoupper((string)(self::get($capture ?? [], 'amount.currency_code') ?? $payment->currency));
        $amount = $capture !== null && is_scalar(self::get($capture, 'amount.value')) ? self::minor((string)self::get($capture, 'amount.value'), $currency) : null;
        $refunded = 0;
        foreach ((array)(self::get($order, 'purchase_units.0.payments.refunds') ?? []) as $refund) {
            if (is_array($refund) && ($refund['status'] ?? null) === 'COMPLETED' && is_scalar(self::get($refund, 'amount.value'))) {
                $refunded += self::minor((string)self::get($refund, 'amount.value'), $currency) ?? 0;
            }
        }
        $name = trim(implode(' ', array_filter([self::str(self::get($order, 'payer.name.given_name')), self::str(self::get($order, 'payer.name.surname'))])));
        // A completed order can still hold a declined capture: the capture decides.
        $status = match (true) {
            $capture !== null => match ($capture['status'] ?? null) {
                'COMPLETED', 'PARTIALLY_REFUNDED', 'REFUNDED' => ProviderPayment::SUCCEEDED,
                'DECLINED', 'FAILED' => ProviderPayment::FAILED,
                default => ProviderPayment::PENDING,
            },
            ($order['status'] ?? null) === 'VOIDED' => ProviderPayment::CANCELLED,
            default => ProviderPayment::PENDING,
        };

        return new ProviderPayment(
            $status,
            $amount,
            $currency,
            $capture !== null ? self::str($capture['id'] ?? null) : null,
            $name !== '' ? $name : null,
            self::str(self::get($order, 'payer.email_address')),
            $status === ProviderPayment::FAILED ? Craft::t('quick-forms', 'PayPal declined the payment.') : null,
            $refunded,
        );
    }

    public function parseWebhook(WebhookRequest $request): WebhookNotice
    {
        $webhookId = $this->setting('webhookId');
        $headers = [];
        foreach (['auth_algo' => 'PayPal-Auth-Algo', 'cert_url' => 'PayPal-Cert-Url', 'transmission_id' => 'PayPal-Transmission-Id', 'transmission_sig' => 'PayPal-Transmission-Sig', 'transmission_time' => 'PayPal-Transmission-Time'] as $field => $header) {
            $value = $request->header($header);
            if ($value === null || $value === '') {
                throw new WebhookException("Missing $header header.");
            }
            $headers[$field] = $value;
        }
        if ($webhookId === '') {
            throw new WebhookException('No webhook ID is set.');
        }
        $event = json_decode($request->rawBody, true);
        if (!is_array($event) || !is_string($event['id'] ?? null) || !is_string($event['event_type'] ?? null)) {
            throw new WebhookException('The body isn’t a PayPal event.');
        }
        // PayPal checks the signature against the event exactly as it was sent, so the raw body goes in as it is.
        $body = substr(Json::encode($headers + ['webhook_id' => $webhookId]), 0, -1) . ',"webhook_event":' . $request->rawBody . '}';
        // If PayPal can't be asked, the GatewayException isn't a verdict: the notification comes again later.
        $result = $this->send('POST', $this->baseUrl() . '/v1/notifications/verify-webhook-signature', [
            'headers' => $this->authHeaders() + ['Content-Type' => 'application/json'],
            'body' => $body,
        ]);
        if (($result['verification_status'] ?? null) !== 'SUCCESS') {
            throw new WebhookException('PayPal didn’t confirm the signature.');
        }
        $type = $event['event_type'];
        $resourceId = self::str(self::get($event, 'resource.id'));

        return match (true) {
            in_array($type, ['CHECKOUT.ORDER.APPROVED', 'CHECKOUT.ORDER.COMPLETED', 'CHECKOUT.ORDER.VOIDED'], true) => new WebhookNotice($event['id'], WebhookNotice::PAYMENT, $resourceId, $type),
            str_starts_with($type, 'PAYMENT.CAPTURE.') => new WebhookNotice(
                $event['id'],
                WebhookNotice::PAYMENT,
                self::str(self::get($event, 'resource.supplementary_data.related_ids.order_id')),
                $type,
                // A refund's resource is the refund; its capture is among the related IDs.
                self::str(self::get($event, 'resource.supplementary_data.related_ids.capture_id')) ?? $resourceId,
            ),
            default => new WebhookNotice($event['id'], WebhookNotice::IGNORE, $resourceId, $type),
        };
    }

    protected function errorMessage(array $data): ?string
    {
        $message = self::str($data['message'] ?? null) ?? self::str($data['error_description'] ?? null);
        $detail = self::str(self::get($data, 'details.0.description')) ?? self::str(self::get($data, 'details.0.issue'));

        return $message !== null && $detail !== null ? "$message ($detail)" : ($message ?? $detail);
    }

    /**
     * @param array<string, mixed>|object|null $body
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function json(string $method, string $path, array|object|null $body = null, array $headers = []): array
    {
        $options = ['headers' => $this->authHeaders() + $headers];
        if ($body !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body'] = Json::encode($body);
        }

        return $this->send($method, $this->baseUrl() . $path, $options);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(): array
    {
        return ['Authorization' => 'Bearer ' . $this->accessToken()];
    }

    /**
     * An OAuth access token, kept encrypted in Craft's cache until shortly before it expires.
     */
    private function accessToken(): string
    {
        $key = 'paypal-token:' . hash('sha256', $this->baseUrl() . $this->setting('clientId') . $this->setting('clientSecret'));
        $cached = Compat::cacheGet($key);
        $token = is_string($cached) ? Compat::decrypt($cached) : null;
        if ($token !== null && $token !== '') {
            return $token;
        }
        $data = $this->send('POST', $this->baseUrl() . '/v1/oauth2/token', [
            'auth' => [$this->setting('clientId'), $this->setting('clientSecret')],
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => 'grant_type=client_credentials',
        ]);
        $token = self::str($data['access_token'] ?? null);
        if ($token === null) {
            throw new GatewayException(Craft::t('quick-forms', '{provider} didn’t accept the credentials.', ['provider' => self::displayName()]));
        }
        Compat::cacheSet($key, Compat::encrypt($token), max(60, (int)($data['expires_in'] ?? 300) - 120));

        return $token;
    }

    private function baseUrl(): string
    {
        return $this->flag('sandbox') ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
    }

    /**
     * An amount as PayPal wants it: a decimal string, in whole units for HUF, JPY and TWD.
     */
    private function value(int $minor, string $currency): string
    {
        $digits = Money::digits($currency);
        if (in_array($currency, self::WHOLE_UNITS, true) && $digits > 0) {
            $factor = 10 ** $digits;
            if ($minor % $factor !== 0) {
                throw new GatewayException(Craft::t('quick-forms', 'PayPal only takes whole amounts in {currency}.', ['currency' => $currency]));
            }

            return (string)intdiv($minor, $factor);
        }

        return self::decimal($minor, $currency);
    }

    /**
     * A locale PayPal accepts (language and region), or null.
     */
    private static function locale(?string $locale): ?string
    {
        if ($locale === null || preg_match('/^([a-z]{2})[-_]([A-Z]{2})$/', $locale, $m) !== 1) {
            return null;
        }

        return "$m[1]-$m[2]";
    }
}
