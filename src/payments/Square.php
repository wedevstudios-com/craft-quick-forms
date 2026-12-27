<?php

namespace wedevstudios\quickforms\payments;

use Craft;
use craft\helpers\Json;

/**
 * Square payment links (the Checkout API). A link makes an order; once the buyer pays, the order has a tender with
 * the payment's ID, and the payment's status says whether the money arrived.
 *
 * Notifications are signed with the subscription's signature key over the notification URL followed by the body,
 * so the URL must be exactly the one registered in Square.
 */
class Square extends Gateway
{
    /** The API version every request is made with. */
    public const API_VERSION = '2026-11-18';

    /** Currencies of the countries where Square takes payments. */
    private const CURRENCIES = ['USD', 'CAD', 'GBP', 'EUR', 'AUD', 'JPY'];

    public static function handle(): string
    {
        return 'square';
    }

    public static function displayName(): string
    {
        return 'Square';
    }

    public static function apiVersion(): string
    {
        return self::API_VERSION;
    }

    public static function settingFields(): array
    {
        return [
            'accessToken' => [
                'label' => Craft::t('quick-forms', 'Access token'),
                'instructions' => Craft::t('quick-forms', 'From your application in the Square Developer Console, a sandbox token while testing.'),
                'secret' => true,
            ],
            'locationId' => [
                'label' => Craft::t('quick-forms', 'Location ID'),
                'instructions' => Craft::t('quick-forms', 'The location payments are taken for. Forms must ask for its currency.'),
            ],
            'signatureKey' => [
                'label' => Craft::t('quick-forms', 'Webhook signature key'),
                'instructions' => Craft::t('quick-forms', 'The signature key of the webhook subscription you add for the URL below, with the payment and refund events.'),
                'secret' => true,
            ],
            'notificationUrl' => [
                'label' => Craft::t('quick-forms', 'Notification URL as registered'),
                'instructions' => Craft::t('quick-forms', 'Only if the URL registered in Square differs from the one below, behind a proxy for example. Square signs the URL with each notification.'),
                'required' => false,
            ],
            'sandbox' => [
                'label' => Craft::t('quick-forms', 'Sandbox'),
                'instructions' => Craft::t('quick-forms', 'Use Square’s sandbox, with sandbox credentials.'),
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
        $data = $this->json('POST', '/v2/online-checkout/payment-links', [
            // Square takes at most 45 characters here.
            'idempotency_key' => substr(hash('sha256', $request->idempotencyKey), 0, 45),
            'description' => mb_substr($request->description, 0, 255),
            'order' => [
                'location_id' => $this->setting('locationId'),
                'reference_id' => mb_substr($request->reference, 0, 40),
                'line_items' => [[
                    'name' => mb_substr($request->description, 0, 255),
                    'quantity' => '1',
                    'base_price_money' => ['amount' => $request->amount, 'currency' => $request->currency],
                ]],
            ],
            'checkout_options' => ['redirect_url' => $request->returnUrl],
            'payment_note' => mb_substr($request->reference, 0, 500),
        ]);
        $orderId = self::str(self::get($data, 'payment_link.order_id'));
        $url = self::str(self::get($data, 'payment_link.url')) ?? self::str(self::get($data, 'payment_link.long_url'));
        if ($orderId === null || $url === null) {
            throw new GatewayException(Craft::t('quick-forms', '{provider} didn’t return a payment page.', ['provider' => self::displayName()]));
        }

        return new CheckoutSession($orderId, $url);
    }

    public function fetchPayment(PaymentRef $payment): ProviderPayment
    {
        $order = self::get($this->json('GET', '/v2/orders/' . rawurlencode($payment->providerId)), 'order');
        $order = is_array($order) ? $order : [];
        $paymentId = $payment->providerPaymentId;
        foreach ((array)($order['tenders'] ?? []) as $tender) {
            if (is_array($tender) && ($id = self::str($tender['payment_id'] ?? null)) !== null) {
                $paymentId = $id;
            }
        }
        if ($paymentId === null) {
            return new ProviderPayment(($order['state'] ?? null) === 'CANCELED' ? ProviderPayment::CANCELLED : ProviderPayment::PENDING);
        }
        $data = self::get($this->json('GET', '/v2/payments/' . rawurlencode($paymentId)), 'payment');
        $data = is_array($data) ? $data : [];
        $currency = strtoupper((string)(self::get($data, 'amount_money.currency') ?? $payment->currency));
        $status = match ($data['status'] ?? null) {
            'COMPLETED' => ProviderPayment::SUCCEEDED,
            'CANCELED' => ProviderPayment::CANCELLED,
            'FAILED' => ProviderPayment::FAILED,
            default => ProviderPayment::PENDING,
        };
        $amount = self::get($data, 'amount_money.amount');

        return new ProviderPayment(
            $status,
            is_numeric($amount) ? (int)$amount : null,
            $currency,
            self::str($data['id'] ?? null) ?? $paymentId,
            null,
            self::str($data['buyer_email_address'] ?? null),
            $status === ProviderPayment::FAILED ? Craft::t('quick-forms', 'The payment didn’t go through.') : null,
            (int)(self::get($data, 'refunded_money.amount') ?? 0),
        );
    }

    public function parseWebhook(WebhookRequest $request): WebhookNotice
    {
        $key = $this->setting('signatureKey');
        $signature = (string)$request->header('x-square-hmacsha256-signature');
        if ($key === '' || $signature === '') {
            throw new WebhookException('Missing signature or signature key.');
        }
        $url = $this->setting('notificationUrl') ?: $request->url;
        if (!hash_equals(base64_encode(hash_hmac('sha256', $url . $request->rawBody, $key, true)), trim($signature))) {
            throw new WebhookException('The signature doesn’t match.');
        }
        $event = json_decode($request->rawBody, true);
        if (!is_array($event) || !is_string($event['event_id'] ?? null)) {
            throw new WebhookException('The body isn’t a Square event.');
        }
        $type = (string)($event['type'] ?? '');

        return match (true) {
            in_array($type, ['payment.created', 'payment.updated'], true) => new WebhookNotice(
                $event['event_id'],
                WebhookNotice::PAYMENT,
                self::str(self::get($event, 'data.object.payment.order_id')),
                $type,
                self::str(self::get($event, 'data.object.payment.id')),
            ),
            in_array($type, ['refund.created', 'refund.updated'], true) => new WebhookNotice(
                $event['event_id'],
                WebhookNotice::PAYMENT,
                null,
                $type,
                self::str(self::get($event, 'data.object.refund.payment_id')),
            ),
            default => new WebhookNotice($event['event_id'], WebhookNotice::IGNORE, null, $type),
        };
    }

    protected function errorMessage(array $data): ?string
    {
        $detail = self::str(self::get($data, 'errors.0.detail'));
        $field = self::str(self::get($data, 'errors.0.field'));

        return $detail !== null && $field !== null ? "$detail ($field)" : ($detail ?? self::str(self::get($data, 'errors.0.code')));
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function json(string $method, string $path, ?array $body = null): array
    {
        $options = ['headers' => [
            'Authorization' => 'Bearer ' . $this->setting('accessToken'),
            'Square-Version' => self::API_VERSION,
        ]];
        if ($body !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body'] = Json::encode($body);
        }
        $base = $this->flag('sandbox') ? 'https://connect.squareupsandbox.com' : 'https://connect.squareup.com';

        return $this->send($method, $base . $path, $options);
    }
}
