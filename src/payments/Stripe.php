<?php

namespace wedevstudios\quickforms\payments;

use Craft;

/**
 * Stripe Checkout: a Checkout Session per payment, for one payment or a subscription.
 *
 * A session is paid when its `payment_status` is `paid`; `complete` alone can still be a bank debit on its way.
 * Notifications are signed with the endpoint's secret over `timestamp.body`.
 */
class Stripe extends Gateway
{
    /** The API version every request is made with. Create the webhook endpoint with the same version. */
    public const API_VERSION = '2026-11-18.endive';

    private const BASE_URL = 'https://api.stripe.com';

    /** How old a notification's signature may be, in seconds. */
    private const TOLERANCE = 300;

    public static function handle(): string
    {
        return 'stripe';
    }

    public static function displayName(): string
    {
        return 'Stripe';
    }

    public static function apiVersion(): string
    {
        return self::API_VERSION;
    }

    public static function supportsSubscriptions(): bool
    {
        return true;
    }

    public static function settingFields(): array
    {
        return [
            'secretKey' => [
                'label' => Craft::t('quick-forms', 'Secret key'),
                'instructions' => Craft::t('quick-forms', 'A secret or restricted key, sk_test_… while testing. A restricted key needs write access to Checkout Sessions, and read access to Subscriptions for forms that take them.'),
                'secret' => true,
            ],
            'webhookSecret' => [
                'label' => Craft::t('quick-forms', 'Webhook signing secret'),
                'instructions' => Craft::t('quick-forms', 'The whsec_… secret of the endpoint you add in Stripe for the webhook URL below, with the checkout.session, charge.refunded and customer.subscription events.'),
                'secret' => true,
            ],
        ];
    }

    public function createCheckout(CheckoutRequest $request): CheckoutSession
    {
        $name = mb_substr($request->description, 0, 250);
        $price = [
            'currency' => strtolower($request->currency),
            'unit_amount' => self::stripeAmount($request->amount, $request->currency),
            'product_data' => ['name' => $name],
        ];
        $metadata = ['qf_payment' => $request->reference];
        $params = [
            'client_reference_id' => $request->reference,
            'metadata' => $metadata,
            'success_url' => $request->returnUrl,
            'cancel_url' => $request->cancelUrl,
            'locale' => 'auto',
        ];
        if ($request->interval !== null) {
            $price['recurring'] = ['interval' => $request->interval];
            $params['mode'] = 'subscription';
            $params['subscription_data'] = ['metadata' => $metadata, 'description' => $name];
        } else {
            $params['mode'] = 'payment';
            $params['payment_intent_data'] = ['metadata' => $metadata, 'description' => $name];
        }
        $params['line_items'] = [['price_data' => $price, 'quantity' => 1]];
        if ($request->customerEmail !== null) {
            $params['customer_email'] = $request->customerEmail;
        }
        $session = $this->stripe('POST', '/v1/checkout/sessions', $params, $request->idempotencyKey);
        $id = self::str($session['id'] ?? null);
        $url = self::str($session['url'] ?? null);
        if ($id === null || $url === null) {
            throw new GatewayException(Craft::t('quick-forms', '{provider} didn’t return a payment page.', ['provider' => self::displayName()]));
        }

        return new CheckoutSession($id, $url, self::str($session['payment_intent'] ?? null));
    }

    public function fetchPayment(PaymentRef $payment): ProviderPayment
    {
        $session = $this->stripe('GET', '/v1/checkout/sessions/' . rawurlencode($payment->providerId), [
            'expand' => ['payment_intent', 'payment_intent.latest_charge', 'subscription'],
        ]);
        $intent = is_array($session['payment_intent'] ?? null) ? $session['payment_intent'] : null;
        $intentId = $intent !== null ? self::str($intent['id'] ?? null) : self::str($session['payment_intent'] ?? null);
        $subscription = $session['subscription'] ?? null;
        $currency = strtoupper((string)($session['currency'] ?? $payment->currency));
        $amount = isset($session['amount_total']) && is_numeric($session['amount_total']) ? self::fromStripeAmount((int)$session['amount_total'], $currency) : null;
        $charge = $intent !== null && is_array($intent['latest_charge'] ?? null) ? $intent['latest_charge'] : null;
        $refunded = $charge !== null ? self::fromStripeAmount((int)($charge['amount_refunded'] ?? 0), $currency) : 0;
        $status = match (true) {
            ($session['payment_status'] ?? null) === 'paid' => ProviderPayment::SUCCEEDED,
            ($session['status'] ?? null) === 'expired' => ProviderPayment::CANCELLED,
            // A delayed method, such as a bank debit, that didn't go through.
            ($session['status'] ?? null) === 'complete' && in_array($intent['status'] ?? null, ['canceled', 'requires_payment_method'], true) => ProviderPayment::FAILED,
            default => ProviderPayment::PENDING,
        };

        return new ProviderPayment(
            $status,
            $amount,
            $currency,
            $intentId,
            self::str(self::get($session, 'customer_details.name')),
            self::str(self::get($session, 'customer_details.email')),
            $status === ProviderPayment::FAILED
                ? ($intent !== null ? self::str(self::get($intent, 'last_payment_error.message')) : null) ?? Craft::t('quick-forms', 'The payment didn’t go through.')
                : null,
            $refunded,
            is_array($subscription) ? self::str($subscription['id'] ?? null) : self::str($subscription),
            is_array($subscription) ? self::str($subscription['status'] ?? null) : null,
        );
    }

    public function fetchSubscriptionStatus(string $subscriptionId): ?string
    {
        return self::str($this->stripe('GET', '/v1/subscriptions/' . rawurlencode($subscriptionId), [])['status'] ?? null);
    }

    public function parseWebhook(WebhookRequest $request): WebhookNotice
    {
        $secret = $this->setting('webhookSecret');
        $header = (string)$request->header('Stripe-Signature');
        if ($secret === '' || $header === '') {
            throw new WebhookException('Missing signature or signing secret.');
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int)$value;
            } elseif ($key === 'v1') {
                // Only v1 entries are signatures.
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || $signatures === []) {
            throw new WebhookException('Malformed signature header.');
        }
        if (abs(time() - $timestamp) > self::TOLERANCE) {
            throw new WebhookException('The signature is too old.');
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $request->rawBody, $secret);
        $valid = false;
        foreach ($signatures as $signature) {
            // There are several while a secret is being rolled; any one may match.
            $valid = hash_equals($expected, $signature) || $valid;
        }
        if (!$valid) {
            throw new WebhookException('The signature doesn’t match.');
        }
        $event = json_decode($request->rawBody, true);
        if (!is_array($event) || !is_string($event['id'] ?? null) || !is_string($event['type'] ?? null)) {
            throw new WebhookException('The body isn’t a Stripe event.');
        }
        $type = $event['type'];
        $objectId = self::str(self::get($event, 'data.object.id'));

        return match (true) {
            str_starts_with($type, 'checkout.session.') => new WebhookNotice($event['id'], WebhookNotice::PAYMENT, $objectId, $type),
            // Refunds made in Stripe's dashboard: the payment is asked for again, with what was refunded.
            in_array($type, ['charge.refunded', 'refund.created', 'refund.updated'], true) => new WebhookNotice(
                $event['id'],
                WebhookNotice::PAYMENT,
                null,
                $type,
                self::str(self::get($event, 'data.object.payment_intent')),
            ),
            str_starts_with($type, 'customer.subscription.') => new WebhookNotice($event['id'], WebhookNotice::SUBSCRIPTION, $objectId, $type),
            default => new WebhookNotice($event['id'], WebhookNotice::IGNORE, $objectId, $type),
        };
    }

    protected function errorMessage(array $data): ?string
    {
        return self::str(self::get($data, 'error.message'));
    }

    /**
     * @param array<string, mixed> $params Sent as a form for POST, as the query for GET
     * @return array<string, mixed>
     */
    private function stripe(string $method, string $path, array $params, ?string $idempotencyKey = null): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->setting('secretKey'),
            'Stripe-Version' => self::API_VERSION,
        ];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        // Stripe reads nested parameters in PHP's bracket notation.
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC1738);
        if ($method === 'GET') {
            return $this->send($method, self::BASE_URL . $path . ($query !== '' ? "?$query" : ''), ['headers' => $headers]);
        }
        $headers['Content-Type'] = 'application/x-www-form-urlencoded';

        return $this->send($method, self::BASE_URL . $path, ['headers' => $headers, 'body' => $query]);
    }

    /**
     * Stripe treats ISK and UGX as two-decimal currencies in its API, though they have no minor unit.
     */
    private static function stripeAmount(int $minor, string $currency): int
    {
        return in_array(strtoupper($currency), ['ISK', 'UGX'], true) ? $minor * 100 : $minor;
    }

    private static function fromStripeAmount(int $amount, string $currency): int
    {
        return in_array(strtoupper($currency), ['ISK', 'UGX'], true) ? intdiv($amount, 100) : $amount;
    }
}
