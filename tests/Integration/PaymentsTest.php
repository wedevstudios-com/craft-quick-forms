<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use Psr\Http\Message\RequestInterface;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\events\PaymentEvent;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\payments\GatewayException;
use wedevstudios\quickforms\payments\Stripe;
use wedevstudios\quickforms\payments\WebhookRequest;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Deliveries;
use wedevstudios\quickforms\services\Payments;
use wedevstudios\quickforms\tests\Support\FakeProvider;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;

/*
 * Payments: the amount the server works out, the provider's page, and what counts as paid. Each provider's API is
 * played back from recorded responses, with the provider's state changed by the test; the sandbox keys of a real
 * account would replace them for end-to-end runs.
 */

/**
 * A provider's recorded API, its settings, and how it notifies.
 *
 * @return array{config: array<string, mixed>, createPath: string, idempotencyKey: callable(array<string, mixed>, string): bool, routes: callable(FakeProvider): void, notify: callable(FakeProvider, array<string, mixed>, string, bool): WebhookRequest, refundNotice: callable(FakeProvider, array<string, mixed>, string): WebhookRequest}
 */
function pfScenario(string $handle): array
{
    $json = static fn(RequestInterface $r): array => json_decode((string)$r->getBody(), true) ?: [];
    $next = static function(FakeProvider $fake, string $prefix): string {
        $fake->state['n'] = ($fake->state['n'] ?? 0) + 1;

        return $prefix . $fake->state['n'];
    };
    $url = static fn(string $h): string => Plugin::getInstance()->getPayments()->webhookUrl($h);
    $stripeSigned = static function(string $body, bool $genuine) use ($url): WebhookRequest {
        $t = time();

        return new WebhookRequest($body, ['stripe-signature' => "t=$t,v1=" . hash_hmac('sha256', "$t.$body", $genuine ? 'whsec_test_secret' : 'whsec_guessed')], $url('stripe'));
    };
    $paypalSigned = static fn(string $body, bool $genuine): WebhookRequest => new WebhookRequest($body, [
        'paypal-auth-algo' => 'SHA256withRSA',
        'paypal-cert-url' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-360caa42-fca2a594-a5cafa77',
        'paypal-transmission-id' => StringHelper::UUID(),
        'paypal-transmission-sig' => $genuine ? 'genuine-signature' : 'forged-signature',
        'paypal-transmission-time' => gmdate('Y-m-d\TH:i:s\Z'),
    ], $url('paypal'));
    $squareSigned = static fn(string $body, bool $genuine): WebhookRequest => new WebhookRequest($body, [
        'x-square-hmacsha256-signature' => base64_encode(hash_hmac('sha256', $url('square') . $body, $genuine ? 'sq-signature-key' : 'guessed-key', true)),
    ], $url('square'));

    return match ($handle) {
        'stripe' => [
            'config' => ['enabled' => true, 'secretKey' => 'sk_test_51Qi', 'webhookSecret' => 'whsec_test_secret'],
            'createPath' => '/v1/checkout/sessions',
            'idempotencyKey' => static fn(array $request, string $key): bool => ($request['headers']['idempotency-key'] ?? null) === $key,
            'routes' => function(FakeProvider $fake) use ($next) {
                $fake->on('POST', '/v1/checkout/sessions', function(RequestInterface $r) use ($fake, $next) {
                    parse_str((string)$r->getBody(), $p);
                    $id = $next($fake, 'cs_test_a1');
                    $fake->state['objects'][$id] = ['status' => 'open', 'amount' => (int)$p['line_items'][0]['price_data']['unit_amount'], 'currency' => 'EUR', 'intent' => "pi_$id", 'refunded' => 0, 'params' => $p];

                    return ['id' => $id, 'object' => 'checkout.session', 'url' => "https://checkout.stripe.com/c/pay/$id", 'payment_intent' => null, 'status' => 'open', 'payment_status' => 'unpaid'];
                });
                $fake->on('GET', '/v1/checkout/sessions/(?<id>[^/]+)', function(RequestInterface $r, array $m) use ($fake) {
                    $s = $fake->state['objects'][$m['id']];
                    $session = ['id' => $m['id'], 'object' => 'checkout.session', 'currency' => strtolower($s['currency']), 'amount_total' => $s['amount']];

                    return $session + match ($s['status']) {
                        'paid' => ['status' => 'complete', 'payment_status' => 'paid', 'customer_details' => ['name' => 'Ada Lovelace', 'email' => 'ada@example.com'],
                            'payment_intent' => ['id' => $s['intent'], 'status' => 'succeeded', 'latest_charge' => ['id' => 'ch_1', 'amount_refunded' => $s['refunded']]], ],
                        'failed' => ['status' => 'complete', 'payment_status' => 'unpaid',
                            'payment_intent' => ['id' => $s['intent'], 'status' => 'requires_payment_method', 'last_payment_error' => ['message' => 'Your card was declined.']], ],
                        'expired' => ['status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null],
                        default => ['status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null],
                    };
                });
            },
            'notify' => static fn(FakeProvider $fake, array $payment, string $eventId, bool $genuine) => $stripeSigned(json_encode(['id' => $eventId, 'object' => 'event', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => $payment['providerId'], 'object' => 'checkout.session']]]), $genuine),
            'refundNotice' => static fn(FakeProvider $fake, array $payment, string $eventId) => $stripeSigned(json_encode(['id' => $eventId, 'object' => 'event', 'type' => 'charge.refunded', 'data' => ['object' => ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => $payment['providerPaymentId']]]]), true),
        ],
        'paypal' => [
            'config' => ['enabled' => true, 'clientId' => 'AXy-sandbox-client', 'clientSecret' => 'EKx-sandbox-secret', 'webhookId' => '1JE4291016473214C', 'sandbox' => true],
            'createPath' => '/v2/checkout/orders',
            'idempotencyKey' => static fn(array $request, string $key): bool => ($request['headers']['paypal-request-id'] ?? null) === $key,
            'routes' => function(FakeProvider $fake) use ($json, $next) {
                $order = function(string $id) use ($fake): array {
                    $s = $fake->state['objects'][$id];
                    if (!$s['captured']) {
                        return ['id' => $id, 'status' => in_array($s['status'], ['paid', 'failed'], true) ? 'APPROVED' : 'PAYER_ACTION_REQUIRED'];
                    }

                    return [
                        'id' => $id,
                        'status' => 'COMPLETED',
                        'payer' => ['name' => ['given_name' => 'Ada', 'surname' => 'Lovelace'], 'email_address' => 'ada@example.com'],
                        'purchase_units' => [['payments' => [
                            'captures' => [[
                                'id' => $s['capture'],
                                'status' => $s['status'] === 'paid' ? 'COMPLETED' : 'DECLINED',
                                'amount' => ['currency_code' => $s['currency'], 'value' => number_format($s['amount'] / 100, 2, '.', '')],
                            ]],
                            'refunds' => $s['refunded'] > 0 ? [['id' => '1JU08902781691', 'status' => 'COMPLETED', 'amount' => ['currency_code' => $s['currency'], 'value' => number_format($s['refunded'] / 100, 2, '.', '')]]] : [],
                        ]]],
                    ];
                };
                $fake->on('POST', '/v1/oauth2/token', static fn() => ['access_token' => 'A21AAK-sandbox-token', 'token_type' => 'Bearer', 'expires_in' => 32400]);
                $fake->on('POST', '/v2/checkout/orders', function(RequestInterface $r) use ($fake, $json, $next) {
                    $body = $json($r);
                    $id = $next($fake, '5O190127TN36471');
                    $fake->state['objects'][$id] = ['status' => 'open', 'amount' => (int)round((float)$body['purchase_units'][0]['amount']['value'] * 100), 'currency' => $body['purchase_units'][0]['amount']['currency_code'], 'captured' => false, 'capture' => '3C679366HH9089' . $fake->state['n'], 'refunded' => 0];

                    return ['id' => $id, 'status' => 'PAYER_ACTION_REQUIRED', 'links' => [
                        ['href' => "https://api-m.sandbox.paypal.com/v2/checkout/orders/$id", 'rel' => 'self', 'method' => 'GET'],
                        ['href' => "https://www.sandbox.paypal.com/checkoutnow?token=$id", 'rel' => 'payer-action', 'method' => 'GET'],
                    ]];
                });
                $fake->on('GET', '/v2/checkout/orders/(?<id>[^/]+)', static fn(RequestInterface $r, array $m) => $order($m['id']));
                $fake->on('POST', '/v2/checkout/orders/(?<id>[^/]+)/capture', function(RequestInterface $r, array $m) use ($fake, $order) {
                    $fake->state['objects'][$m['id']]['captured'] = true;

                    return [201, $order($m['id'])];
                });
                $fake->on('POST', '/v1/notifications/verify-webhook-signature', function(RequestInterface $r) use ($json) {
                    $body = $json($r);

                    return ['verification_status' => ($body['transmission_sig'] ?? '') === 'genuine-signature' && is_array($body['webhook_event'] ?? null) ? 'SUCCESS' : 'FAILURE'];
                });
            },
            'notify' => static fn(FakeProvider $fake, array $payment, string $eventId, bool $genuine) => $paypalSigned(json_encode(['id' => $eventId, 'event_version' => '1.0', 'resource_type' => 'checkout-order', 'event_type' => 'CHECKOUT.ORDER.APPROVED', 'resource' => ['id' => $payment['providerId'], 'status' => 'APPROVED']]), $genuine),
            'refundNotice' => static fn(FakeProvider $fake, array $payment, string $eventId) => $paypalSigned(json_encode(['id' => $eventId, 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => ['id' => '1JU08902781691', 'status' => 'COMPLETED', 'supplementary_data' => ['related_ids' => ['capture_id' => $payment['providerPaymentId']]]]]), true),
        ],
        'mollie' => [
            'config' => ['enabled' => true, 'apiKey' => 'test-mollie-api-key', 'webhookSecret' => 'mollie-signing-secret'],
            'createPath' => '/v2/payments',
            'idempotencyKey' => static fn(array $request, string $key): bool => ($request['headers']['idempotency-key'] ?? null) === $key,
            'routes' => function(FakeProvider $fake) use ($json, $next) {
                $fake->on('POST', '/v2/payments', function(RequestInterface $r) use ($fake, $json, $next) {
                    $body = $json($r);
                    $id = $next($fake, 'tr_WDqYK6vll');
                    $fake->state['objects'][$id] = ['status' => 'open', 'amount' => (int)round((float)$body['amount']['value'] * 100), 'currency' => $body['amount']['currency'], 'refunded' => 0];

                    return [201, ['resource' => 'payment', 'id' => $id, 'status' => 'open', 'amount' => $body['amount'], '_links' => ['checkout' => ['href' => "https://www.mollie.com/checkout/select-method/$id", 'type' => 'text/html']]]];
                });
                $fake->on('GET', '/v2/payments/(?<id>tr_[^/]+)', function(RequestInterface $r, array $m) use ($fake) {
                    $s = $fake->state['objects'][$m['id']];

                    return [
                        'resource' => 'payment',
                        'id' => $m['id'],
                        'status' => $s['status'],
                        'amount' => ['currency' => $s['currency'], 'value' => number_format($s['amount'] / 100, 2, '.', '')],
                        'amountRefunded' => ['currency' => $s['currency'], 'value' => number_format($s['refunded'] / 100, 2, '.', '')],
                        'details' => array_filter(['consumerName' => 'Ada Lovelace', 'failureMessage' => $s['status'] === 'failed' ? 'Your card was declined.' : null]),
                    ];
                });
            },
            // Mollie's classic notification is unsigned: it only names the payment, which is then fetched. Its
            // signed event webhooks carry X-Mollie-Signature; a forged one has a wrong signature.
            'notify' => static function(FakeProvider $fake, array $payment, string $eventId, bool $genuine) use ($url) {
                if ($genuine) {
                    return new WebhookRequest('id=' . $payment['providerId'], ['content-type' => 'application/x-www-form-urlencoded'], $url('mollie'));
                }
                $body = json_encode(['resource' => 'event', 'id' => $eventId, 'type' => 'payment.paid', 'entityId' => $payment['providerId']]);

                return new WebhookRequest($body, ['x-mollie-signature' => 'sha256=' . hash_hmac('sha256', $body, 'guessed-secret')], $url('mollie'));
            },
            'refundNotice' => static fn(FakeProvider $fake, array $payment, string $eventId) => new WebhookRequest('id=' . $payment['providerId'], ['content-type' => 'application/x-www-form-urlencoded'], $url('mollie')),
        ],
        'square' => [
            'config' => ['enabled' => true, 'accessToken' => 'EAAAl-sandbox-token', 'locationId' => 'L88917AVBK2S5', 'signatureKey' => 'sq-signature-key', 'notificationUrl' => '', 'sandbox' => true],
            'createPath' => '/v2/online-checkout/payment-links',
            'idempotencyKey' => static fn(array $request, string $key): bool => (json_decode($request['body'], true)['idempotency_key'] ?? null) === substr(hash('sha256', $key), 0, 45),
            'routes' => function(FakeProvider $fake) use ($json, $next) {
                $fake->on('POST', '/v2/online-checkout/payment-links', function(RequestInterface $r) use ($fake, $json, $next) {
                    $body = $json($r);
                    $id = $next($fake, 'CAISENgvlJ6jLWAzERDzjyHVybY');
                    $money = $body['order']['line_items'][0]['base_price_money'];
                    $fake->state['objects'][$id] = ['status' => 'open', 'amount' => (int)$money['amount'], 'currency' => $money['currency'], 'payment' => 'bP9mAsEMYPUGjjGNaNO5ZDVyLhSZY' . $fake->state['n'], 'refunded' => 0];

                    return ['payment_link' => ['id' => 'PL' . $fake->state['n'], 'version' => 1, 'order_id' => $id, 'url' => "https://sandbox.square.link/u/$id", 'long_url' => "https://checkout.square.site/merchant/ML/order/$id"]];
                });
                $fake->on('GET', '/v2/orders/(?<id>[^/]+)', function(RequestInterface $r, array $m) use ($fake) {
                    $s = $fake->state['objects'][$m['id']];

                    return ['order' => ['id' => $m['id'], 'state' => $s['status'] === 'paid' ? 'COMPLETED' : 'OPEN'] + ($s['status'] === 'open' ? [] : ['tenders' => [['id' => 'T1', 'type' => 'CARD', 'payment_id' => $s['payment']]]])];
                });
                $fake->on('GET', '/v2/payments/(?<id>[^/]+)', function(RequestInterface $r, array $m) use ($fake) {
                    foreach ($fake->state['objects'] as $order => $s) {
                        if ($s['payment'] === $m['id']) {
                            return ['payment' => [
                                'id' => $m['id'],
                                'order_id' => $order,
                                'status' => $s['status'] === 'paid' ? 'COMPLETED' : 'FAILED',
                                'amount_money' => ['amount' => $s['amount'], 'currency' => $s['currency']],
                                'refunded_money' => ['amount' => $s['refunded'], 'currency' => $s['currency']],
                                'buyer_email_address' => 'ada@example.com',
                            ]];
                        }
                    }

                    return [404, ['errors' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'NOT_FOUND', 'detail' => 'Payment not found.']]]];
                });
            },
            'notify' => static function(FakeProvider $fake, array $payment, string $eventId, bool $genuine) use ($squareSigned) {
                $paymentId = $fake->state['objects'][$payment['providerId']]['payment'];

                return $squareSigned(json_encode(['merchant_id' => '6SSW7HV8K2ST5', 'type' => 'payment.updated', 'event_id' => $eventId, 'data' => ['type' => 'payment', 'id' => $paymentId, 'object' => ['payment' => ['id' => $paymentId, 'order_id' => $payment['providerId'], 'status' => 'COMPLETED']]]]), $genuine);
            },
            'refundNotice' => static fn(FakeProvider $fake, array $payment, string $eventId) => $squareSigned(json_encode(['merchant_id' => '6SSW7HV8K2ST5', 'type' => 'refund.updated', 'event_id' => $eventId, 'data' => ['type' => 'refund', 'id' => 'UNOE3kv2BZwqHlJ830RCt5YCuaB', 'object' => ['refund' => ['id' => 'UNOE3kv2BZwqHlJ830RCt5YCuaB', 'payment_id' => $payment['providerPaymentId'], 'status' => 'COMPLETED']]]]), true),
        ],
    };
}

/**
 * The contact form with a gift people type, and a payment.
 *
 * @param array<string, mixed> $payment The payment field's settings to change
 * @param array<string, mixed> $settings The form's
 * @return array<string, mixed>
 */
function pfDocument(array $payment = [], array $settings = [], array $extraFields = [], string $handle = 'donate'): array
{
    $document = Forms::contact($handle, ['name' => 'Donate', 'settings' => ['submitLabel' => 'Donate', ...$settings]]);
    $document['pages'][0]['rows'][] = ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('number', 'gift', 'Your gift', ['min' => 0, 'max' => 100000, 'step' => 0.01])]];
    foreach ($extraFields as $field) {
        $document['pages'][0]['rows'][] = ['uid' => StringHelper::UUID(), 'fields' => [$field]];
    }
    // An amount from a field names it by handle here.
    $uids = [];
    foreach ($document['pages'][0]['rows'] as $row) {
        foreach ($row['fields'] as $field) {
            $uids[$field['handle']] = $field['uid'];
        }
    }
    if (isset($payment['amountField'])) {
        $payment['amountField'] = $uids[$payment['amountField']] ?? $payment['amountField'];
    }
    $document['pages'][0]['rows'][] = ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('payment', 'payment', 'Payment', [
        'gateway' => 'stripe',
        'currency' => 'EUR',
        'amountFrom' => isset($payment['amountField']) ? 'field' : 'fixed',
        'amount' => isset($payment['amountField']) ? '' : '25',
        'description' => 'Donation from {field:firstName}',
        ...$payment,
    ])]];

    return $document;
}

function pfForm(array $payment = [], array $settings = [], array $extraFields = [], string $handle = 'donate'): Form
{
    return Plugin::getInstance()->getForms()->save(pfDocument($payment, $settings, $extraFields, $handle), 'console');
}

function pfUid(Form $form, string $handle): string
{
    return array_column(array_values(Plugin::getInstance()->getDocuments()->fieldsOf($form->document)), 'uid', 'handle')[$handle];
}

/** @param array<string, mixed> $changes */
function pfSubmit(Form $form, array $changes = []): SubmitResult
{
    return Plugin::getInstance()->getSubmit()->submit($form, [
        'firstName' => 'Ada',
        'lastName' => 'Lovelace',
        'email' => 'ada@example.com',
        'topic' => 'sales',
        'message' => 'For the library.',
        'agree' => '1',
        ...$changes,
        'qf' => Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
}

/** @return array<string, mixed> */
function pfPayment(SubmitResult $result): array
{
    return Plugin::getInstance()->getPayments()->forSubmission((int)$result->submission?->id) ?? throw new RuntimeException('No payment.');
}

function pfState(SubmitResult $result): ?string
{
    return Submission::find()->id($result->submission?->id)->status(null)->one()?->paymentState;
}

/** The webhook deliveries queued for a form: what a paid payment lets go. */
function pfDeliveries(Form $form): int
{
    return (int)(new Query())->from(Table::DELIVERIES)->where(['formId' => $form->id])->count();
}

/** A webhook integration, so a paid payment's integrations can be counted. */
function pfIntegration(): array
{
    return ['uid' => StringHelper::UUID(), 'name' => 'To our CRM', 'enabled' => true, 'type' => 'webhook', 'settings' => ['url' => 'https://hooks.example.com/forms', 'secret' => ''], 'mapping' => [], 'when' => null];
}

beforeEach(function() {
    Deliveries::$resolver = static fn(string $host): array => ['93.184.215.14'];
    $this->settings = Plugin::getInstance()->getSettings();
    $this->saved = [$this->settings->gateways, $this->settings->paymentsPerIp, $this->settings->paymentsPerForm];
    $this->payments = Plugin::getInstance()->getPayments();
    $this->fake = FakeProvider::install();
    $this->setUp = function(string $handle): array {
        $scenario = pfScenario($handle);
        $this->settings->gateways = [$handle => $scenario['config']];
        $this->payments->reset();
        ($scenario['routes'])($this->fake);

        return $scenario;
    };
    $this->providerSays = function(array $payment, string $status, ?int $refunded = null): void {
        $this->fake->state['objects'][$payment['providerId']]['status'] = $status;
        if ($refunded !== null) {
            $this->fake->state['objects'][$payment['providerId']]['refunded'] = $refunded;
        }
    };
    $this->reload = fn(array $payment): array => $this->payments->one((int)$payment['id']);
});

afterEach(function() {
    FakeProvider::uninstall();
    Plugin::getInstance()->getPayments()->off(Payments::EVENT_AFTER_PAID);
    [$this->settings->gateways, $this->settings->paymentsPerIp, $this->settings->paymentsPerForm] = $this->saved;
    Plugin::getInstance()->getPayments()->reset();
});

dataset('gateways', ['stripe', 'paypal', 'mollie', 'square']);

it('takes a payment on the provider’s page and counts it only when the provider confirms it', function(string $handle) {
    $scenario = ($this->setUp)($handle);
    $form = Plugin::getInstance()->getForms()->save(['integrations' => [pfIntegration()]] + pfDocument(['gateway' => $handle]), 'console');

    $result = pfSubmit($form);
    $payment = pfPayment($result);
    parse_str((string)parse_url((string)$result->redirect, PHP_URL_QUERY), $query);
    expect($result->success)->toBeTrue()
        ->and($result->redirect)->toContain('quick-forms/payments/pay')
        ->and($this->payments->fromToken($query['t'] ?? null)['id'] ?? null)->toBe($payment['id'])
        ->and($payment['amount'])->toBe(2500)
        ->and($payment['currency'])->toBe('EUR')
        ->and($payment['state'])->toBe(Payments::NEW)
        ->and($payment['description'])->toBe('Donation from Ada')
        ->and(pfState($result))->toBe(Payments::NEW)
        // Nothing goes before the payment is confirmed.
        ->and(pfDeliveries($form))->toBe(0);

    $page = $this->payments->start($payment);
    $payment = ($this->reload)($payment);
    expect($page)->toStartWith('https://')
        ->and($payment['state'])->toBe(Payments::PENDING)
        ->and($payment['checkoutUrl'])->toBe($page)
        ->and($payment['attempts'])->toBe(1);
    $create = $this->fake->requestsTo('POST', '^' . $scenario['createPath'] . '$');
    expect($create)->toHaveCount(1)
        ->and(($scenario['idempotencyKey'])($create[0], $payment['uid'] . '-1'))->toBeTrue();
    if ($handle === 'stripe') {
        expect($create[0]['headers']['stripe-version'])->toBe(Stripe::API_VERSION);
    }

    // Opening the pay link again goes back to the same page, and coming back proves nothing.
    expect($this->payments->start($payment))->toBe($page)
        ->and($this->fake->requestsTo('POST', '^' . $scenario['createPath'] . '$'))->toHaveCount(1);
    expect($this->payments->sync($payment)['state'])->toBe(Payments::PENDING)
        ->and(pfDeliveries($form))->toBe(0);

    // Other plugins hear of it once.
    $paidEvents = [];
    $this->payments->on(Payments::EVENT_AFTER_PAID, static function(PaymentEvent $event) use (&$paidEvents): void {
        $paidEvents[] = [$event->form->handle, $event->submission->id, $event->payment['state']];
    });
    ($this->providerSays)($payment, 'paid');
    expect($this->payments->handleWebhook($handle, ($scenario['notify'])($this->fake, $payment, 'evt_paid_1', true)))->toBe(200);
    $payment = ($this->reload)($payment);
    expect($paidEvents)->toBe([[$form->handle, $result->submission->id, Payments::PAID]]);
    expect($payment['state'])->toBe(Payments::PAID)
        ->and($payment['datePaid'])->not->toBeNull()
        ->and($payment['providerPaymentId'])->not->toBeNull()
        ->and(pfState($result))->toBe(Payments::PAID)
        ->and(pfDeliveries($form))->toBe(1);

    // The same notification again, and the visitor coming back, change nothing and send nothing twice.
    expect($this->payments->handleWebhook($handle, ($scenario['notify'])($this->fake, $payment, 'evt_paid_1', true)))->toBe(200);
    $this->payments->sync($payment);
    expect(pfDeliveries($form))->toBe(1)
        ->and($paidEvents)->toHaveCount(1)
        ->and((new Query())->from(Table::ACTIVITY)->where(['submissionId' => $result->submission->id, 'action' => 'paid'])->count())->toEqual(1);
    if ($handle !== 'mollie') {
        expect((new Query())->from(Table::PAYMENT_EVENTS)->where(['gateway' => $handle, 'eventId' => 'evt_paid_1'])->select(['status'])->column())->toBe(['processed']);
    }
})->with('gateways');

it('refuses a forged notification without asking the provider about it', function(string $handle) {
    $scenario = ($this->setUp)($handle);
    $result = pfSubmit(pfForm(['gateway' => $handle]));
    $payment = pfPayment($result);
    $this->payments->start($payment);
    $payment = ($this->reload)($payment);
    ($this->providerSays)($payment, 'paid');
    $before = count($this->fake->requests);

    expect($this->payments->handleWebhook($handle, ($scenario['notify'])($this->fake, $payment, 'evt_forged', false)))->toBe(400)
        ->and(($this->reload)($payment)['state'])->toBe(Payments::PENDING)
        ->and((new Query())->from(Table::PAYMENT_EVENTS)->where(['eventId' => 'evt_forged'])->exists())->toBeFalse();
    // PayPal is asked only whether the signature is its own.
    $fetched = array_filter(array_slice($this->fake->requests, $before), static fn(array $r) => !str_contains($r['url'], 'verify-webhook-signature') && !str_contains($r['url'], 'oauth2'));
    expect($fetched)->toBe([]);
})->with('gateways');

it('asks Mollie about a payment only so often for notifications that prove nothing', function() {
    $scenario = ($this->setUp)('mollie');
    $result = pfSubmit(pfForm(['gateway' => 'mollie']));
    $payment = pfPayment($result);
    $this->payments->start($payment);
    $payment = ($this->reload)($payment);
    $before = count($this->fake->requests);

    for ($i = 0; $i < Payments::UNSIGNED_NOTICES_PER_HOUR + 5; $i++) {
        expect($this->payments->handleWebhook('mollie', ($scenario['notify'])($this->fake, $payment, '', true)))->toBe(200);
    }
    expect(count($this->fake->requests) - $before)->toBe(Payments::UNSIGNED_NOTICES_PER_HOUR);
});

it('marks a declined payment as failed, and lets the visitor try again with a new page', function(string $handle) {
    $scenario = ($this->setUp)($handle);
    $form = pfForm(['gateway' => $handle]);
    $result = pfSubmit($form);
    $payment = pfPayment($result);
    $this->payments->start($payment);
    $payment = ($this->reload)($payment);
    ($this->providerSays)($payment, 'failed');

    $payment = $this->payments->sync($payment);
    expect($payment['state'])->toBe(Payments::FAILED)
        ->and($payment['error'])->not->toBeEmpty()
        ->and(pfState($result))->toBe(Payments::FAILED);

    // The form's page says so, with a way to pay again.
    $shown = $this->payments->shownAfterPaying($form, $this->payments->token($payment));
    expect($shown['message'])->toContain('didn’t go through')
        ->and($shown['link']['url'])->toBe($this->payments->payUrl($payment));

    $again = $this->payments->start($payment);
    $payment = ($this->reload)($payment);
    $creates = $this->fake->requestsTo('POST', '^' . $scenario['createPath'] . '$');
    expect($creates)->toHaveCount(2)
        ->and(($scenario['idempotencyKey'])($creates[1], $payment['uid'] . '-2'))->toBeTrue()
        ->and($payment['state'])->toBe(Payments::PENDING)
        ->and($payment['checkoutUrl'])->toBe($again);

    ($this->providerSays)($payment, 'paid');
    expect($this->payments->sync($payment)['state'])->toBe(Payments::PAID)
        ->and(pfState($result))->toBe(Payments::PAID);
})->with('gateways');

it('keeps a payment paid whatever comes after, and marks it refunded once the provider has refunded all of it', function(string $handle) {
    $scenario = ($this->setUp)($handle);
    $result = pfSubmit(pfForm(['gateway' => $handle]));
    $payment = pfPayment($result);
    $this->payments->start($payment);
    $payment = ($this->reload)($payment);
    ($this->providerSays)($payment, 'paid');
    expect($this->payments->handleWebhook($handle, ($scenario['notify'])($this->fake, $payment, 'evt_1', true)))->toBe(200);
    $payment = ($this->reload)($payment);

    // A late notice of a failed attempt doesn't undo the payment, whatever it says.
    $failed = new \wedevstudios\quickforms\payments\ProviderPayment(\wedevstudios\quickforms\payments\ProviderPayment::FAILED, 2500, 'EUR', null, null, null, 'Declined');
    (fn() => $this->apply($payment, $failed))->call($this->payments);
    expect(($this->reload)($payment)['state'])->toBe(Payments::PAID);

    // Part of it refunded: still paid, with the refund shown.
    ($this->providerSays)($payment, 'paid', 1000);
    expect($this->payments->handleWebhook($handle, ($scenario['refundNotice'])($this->fake, $payment, 'evt_refund_1')))->toBe(200);
    expect(($this->reload)($payment))->toMatchArray(['state' => Payments::PAID, 'refunded' => 1000]);

    // All of it.
    ($this->providerSays)($payment, 'paid', 2500);
    expect($this->payments->handleWebhook($handle, ($scenario['refundNotice'])($this->fake, $payment, 'evt_refund_2')))->toBe(200);
    expect(($this->reload)($payment))->toMatchArray(['state' => Payments::REFUNDED, 'refunded' => 2500])
        ->and(pfState($result))->toBe(Payments::REFUNDED);

    // The first notification, out of order and again: still refunded.
    $this->payments->handleWebhook($handle, ($scenario['notify'])($this->fake, $payment, 'evt_1', true));
    $this->payments->handleWebhook($handle, ($scenario['notify'])($this->fake, $payment, 'evt_1_late', true));
    expect(($this->reload)($payment)['state'])->toBe(Payments::REFUNDED);
})->with('gateways');

it('works out the amount from the answers on the server, and refuses one that was changed', function() {
    $scenario = ($this->setUp)('stripe');
    $tiers = Forms::field('radios', 'tier', 'Tier', ['options' => [['label' => 'Friend', 'value' => '10'], ['label' => 'Patron', 'value' => '100']]]);
    $quantity = Forms::field('number', 'tickets', 'Tickets', ['min' => 1, 'max' => 10]);
    $total = Forms::field('calculation', 'total', 'Total', ['formula' => '{tickets} * 12.5', 'format' => 'currency', 'currency' => 'EUR', 'decimals' => 2]);

    // A gift people type, with limits.
    $form = pfForm(['amountField' => 'gift', 'minAmount' => '5', 'maxAmount' => '500']);
    $result = pfSubmit($form, ['gift' => '42.50', 'amount' => '1', 'payment' => '1']);
    expect($result->success)->toBeTrue()
        ->and(pfPayment($result)['amount'])->toBe(4250);
    $low = pfSubmit($form, ['gift' => '2']);
    expect($low->success)->toBeFalse()
        ->and($low->errors[pfUid($form, 'gift')][0])->toContain('€5.00')
        ->and($low->submission)->toBeNull();
    expect(pfSubmit($form, ['gift' => '9999'])->errors[pfUid($form, 'gift')][0])->toContain('€500.00');
    // No gift: nothing to pay, and the form goes as any other.
    $none = pfSubmit($form, ['gift' => '']);
    expect($none->success)->toBeTrue()
        ->and($none->redirect)->toBeNull()
        ->and($this->payments->forSubmission((int)$none->submission->id))->toBeNull();

    // A choice whose values are amounts: a value that isn't one of them isn't accepted.
    $form = pfForm(['amountField' => 'tier'], [], [$tiers], 'tiers');
    expect(pfPayment(pfSubmit($form, ['tier' => '100']))['amount'])->toBe(10000);
    $tampered = pfSubmit($form, ['tier' => '0.5']);
    expect($tampered->success)->toBeFalse()
        ->and($this->payments->forSubmission((int)$tampered->submission?->id))->toBeNull();

    // A calculation, worked out again on the server: the browser's total counts for nothing.
    $form = pfForm(['amountField' => 'total'], [], [$quantity, $total], 'tickets');
    expect(pfPayment(pfSubmit($form, ['tickets' => '3', 'total' => '0.01']))['amount'])->toBe(3750);

    // But not from a hidden field, which a visitor can change, even through another calculation.
    $price = Forms::field('hidden', 'price', 'Price', ['default' => '25']);
    $sum = Forms::field('calculation', 'sum', 'Sum', ['formula' => '{price} * 2']);
    $due = Forms::field('calculation', 'due', 'Due', ['formula' => '{sum} + 1']);
    $errors = Plugin::getInstance()->getDocuments()->check(pfDocument(['amountField' => 'due'], [], [$price, $sum, $due], 'hidden'));
    expect(implode(' ', $errors))->toContain('can’t be worked out from a hidden field');
});

it('takes no payment the provider says is for another amount', function() {
    ($this->setUp)('stripe');
    $result = pfSubmit(pfForm());
    $payment = pfPayment($result);
    $this->payments->start($payment);
    $payment = ($this->reload)($payment);
    // Someone changed the amount on the way: the provider took less than the form asks.
    $this->fake->state['objects'][$payment['providerId']]['amount'] = 100;
    ($this->providerSays)($payment, 'paid');

    $payment = $this->payments->sync($payment);
    expect($payment['state'])->toBe(Payments::PENDING)
        ->and($payment['error'])->toContain('instead of')
        ->and(pfState($result))->toBe(Payments::PENDING);
});

it('takes payments that repeat with Stripe, and follows the subscription', function() {
    $scenario = ($this->setUp)('stripe');
    $this->fake->on('GET', '/v1/subscriptions/(?<id>[^/]+)', fn(RequestInterface $r, array $m) => ['id' => $m['id'], 'object' => 'subscription', 'status' => $this->fake->state['subscription'] ?? 'active']);
    $result = pfSubmit(pfForm(['repeats' => 'month']));
    $payment = pfPayment($result);
    expect($payment['repeats'])->toBe('month');
    $this->payments->start($payment);
    $params = array_values($this->fake->state['objects'])[0]['params'];
    expect($params['mode'])->toBe('subscription')
        ->and($params['line_items'][0]['price_data']['recurring']['interval'])->toBe('month');

    $payment = ($this->reload)($payment);
    ($this->providerSays)($payment, 'paid');
    $this->fake->state['objects'][$payment['providerId']]['subscription'] = 'sub_1Qi';
    // The recorded session doesn't carry a subscription; it's added as Stripe adds it once paid.
    $this->fake->on('GET', '/v1/checkout/sessions/(?<id>[^/]+)', fn(RequestInterface $r, array $m) => [
        'id' => $m['id'], 'object' => 'checkout.session', 'currency' => 'eur', 'amount_total' => 2500, 'status' => 'complete', 'payment_status' => 'paid',
        'payment_intent' => null, 'subscription' => ['id' => 'sub_1Qi', 'status' => 'active'],
    ]);
    // Routes match in order; the new one goes first.
    (fn() => array_unshift($this->routes, array_pop($this->routes)))->call($this->fake);
    $payment = $this->payments->sync($payment);
    expect($payment)->toMatchArray(['state' => Payments::PAID, 'subscriptionId' => 'sub_1Qi', 'subscriptionStatus' => 'active']);

    $this->fake->state['subscription'] = 'canceled';
    $t = time();
    $body = json_encode(['id' => 'evt_sub_1', 'object' => 'event', 'type' => 'customer.subscription.deleted', 'data' => ['object' => ['id' => 'sub_1Qi', 'object' => 'subscription', 'status' => 'canceled']]]);
    expect($this->payments->handleWebhook('stripe', new WebhookRequest($body, ['stripe-signature' => "t=$t,v1=" . hash_hmac('sha256', "$t.$body", 'whsec_test_secret')], $this->payments->webhookUrl('stripe'))))->toBe(200)
        ->and(($this->reload)($payment)['subscriptionStatus'])->toBe('canceled')
        // The payment that was taken stays paid.
        ->and(($this->reload)($payment)['state'])->toBe(Payments::PAID);
});

it('keeps a caught post that owed a payment as unpaid when it’s marked not spam, and sends nothing for it', function() {
    ($this->setUp)('stripe');
    $blocked = $this->settings->blockedEmails;
    $this->settings->blockedEmails = 'ada@example.com';
    try {
        $document = pfDocument();
        $document['integrations'] = [pfIntegration()];
        $document['notifications'] = [['uid' => StringHelper::UUID(), 'name' => 'To the team', 'to' => 'team@example.com', 'subject' => 'A gift', 'body' => '{allAnswers}']];
        $form = Plugin::getInstance()->getForms()->save($document, 'console');
        expect(pfSubmit($form)->spamReasons)->not->toBe([]);

        $row = Plugin::getInstance()->getSpam()->find($form->id)[0];
        $submission = Plugin::getInstance()->getSpam()->promote((int)$row['id']);

        expect($submission->paymentState)->toBe(Payments::NEW)
            ->and($this->payments->forSubmission((int)$submission->id))->toBeNull()
            ->and(pfDeliveries($form))->toBe(0)
            ->and((int)(new Query())->from(Table::EMAILS)->where(['submissionId' => $submission->id])->count())->toBe(0);
    } finally {
        $this->settings->blockedEmails = $blocked;
    }
});

it('limits payments against card testing', function() {
    $scenario = ($this->setUp)('stripe');
    $form = pfForm();

    // Per connection: each payment kept counts.
    $this->settings->paymentsPerIp = 2;
    $ip = '203.0.113.7-' . bin2hex(random_bytes(4));
    expect($this->payments->tooMany($ip))->toBeFalse();
    $site = Craft::$app->getSites()->getPrimarySite();
    $plan = ['fieldUid' => pfUid($form, 'payment'), 'gateway' => 'stripe', 'amount' => 2500, 'currency' => 'EUR', 'repeats' => null, 'description' => 'Test', 'email' => null];
    $submission = pfSubmit($form)->submission;
    $this->payments->create($form, $submission, $plan, $site, 'https://test.example.test/donate', $ip);
    $this->payments->create($form, $submission, $plan, $site, 'https://test.example.test/donate', $ip);
    expect($this->payments->tooMany($ip))->toBeTrue();

    // Per payment: five pages at most.
    $payment = pfPayment(pfSubmit($form));
    foreach (range(1, Payments::MAX_ATTEMPTS) as $attempt) {
        $this->payments->start($payment);
        $payment = ($this->reload)($payment);
        ($this->providerSays)($payment, 'expired');
        $payment = $this->payments->sync($payment);
        expect($payment['state'])->toBe(Payments::CANCELLED);
    }
    expect(fn() => $this->payments->start($payment))->toThrow(GatewayException::class, 'too many times');

    // Per form: pages wait once a form has opened too many in the hour.
    $this->settings->paymentsPerForm = 1;
    $other = pfForm([], [], [], 'other');
    $first = pfPayment(pfSubmit($other));
    $this->payments->start($first);
    expect(fn() => $this->payments->start(pfPayment(pfSubmit($other))))->toThrow(GatewayException::class, 'Too many payments');
});

it('refuses to save a payment form that card testers could use, or that can’t be paid', function() {
    ($this->setUp)('stripe');
    $documents = Plugin::getInstance()->getDocuments();
    $paymentPath = 'pages.0.rows.8.fields.0';

    expect($documents->check(pfDocument()))->toBe([]);
    $errors = $documents->check(pfDocument([], ['storeData' => false, 'honeypot' => false, 'proofOfWork' => false, 'minSeconds' => 0, 'rateLimit' => 0, 'acceptWithoutScript' => true, 'allowEditing' => true]));
    expect(array_keys($errors))->toContain('settings.storeData', 'settings.honeypot', 'settings.proofOfWork', 'settings.minSeconds', 'settings.rateLimit', 'settings.acceptWithoutScript', 'settings.allowEditing');

    // A link to change the answers a payment was worked out from never works, whatever the form says.
    $form = Plugin::getInstance()->getForms()->save(pfDocument(), 'console');
    $submission = new wedevstudios\quickforms\elements\Submission(['formId' => $form->id, 'formVersion' => $form->version, 'title' => 'x']);
    Craft::$app->getElements()->saveElement($submission, false);
    $token = Plugin::getInstance()->getInbox()->editToken($submission);
    $document = $form->document;
    $document['settings']['allowEditing'] = true;
    $editable = new wedevstudios\quickforms\models\Form($form->id, $form->uid, $form->handle, $form->name, $form->groupName, $form->status, $document, $form->version, $form->dateCreated, $form->dateUpdated, null);
    expect(Plugin::getInstance()->getInbox()->submissionForEditToken($editable, $token))->toBeNull();

    // Two payments, an amount from a field that can't hold one, an email from a field that isn't one.
    $doc = pfDocument(['amountField' => 'message']);
    $doc['pages'][0]['rows'][8]['fields'][0]['settings']['emailField'] = $doc['pages'][0]['rows'][0]['fields'][0]['uid'];
    $doc['pages'][0]['rows'][] = ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('payment', 'second', 'Second', ['gateway' => 'stripe', 'currency' => 'EUR', 'amount' => '5'])]];
    $errors = $documents->check($doc);
    expect($errors)->toHaveKeys(["$paymentPath.settings.amountField", "$paymentPath.settings.emailField", 'pages.0.rows.9.fields.0.type']);

    // A choice whose values aren't amounts.
    expect($documents->check(pfDocument(['amountField' => 'topic'])))->toHaveKey("$paymentPath.settings.amountField");

    // A currency the provider doesn't take, and a repeat with a provider that has none.
    expect($documents->check(pfDocument(['gateway' => 'square', 'currency' => 'XAF'])))->toHaveKey("$paymentPath.settings.currency")
        ->and($documents->check(pfDocument(['gateway' => 'paypal', 'repeats' => 'month'])))->toHaveKey("$paymentPath.settings.repeats")
        ->and($documents->check(pfDocument(['amount' => '0'])))->toHaveKey("$paymentPath.settings.amount")
        ->and($documents->check(pfDocument(['description' => 'For {field:nothing}'])))->toHaveKey("$paymentPath.settings.description");

    // Only people who may change advanced settings add, change or remove payments.
    $with = pfDocument();
    $without = $with;
    array_pop($without['pages'][0]['rows']);
    $cheaper = $with;
    $cheaper['pages'][0]['rows'][8]['fields'][0]['settings']['amount'] = '1';
    expect($documents->advancedChanges($without, $with))->not->toBe([])
        ->and($documents->advancedChanges($with, $without))->not->toBe([])
        ->and($documents->advancedChanges($with, $cheaper))->not->toBe([]);
});

it('keeps keys out of project config', function() {
    $settings = clone $this->settings;
    $settings->gateways = ['stripe' => ['enabled' => true, 'secretKey' => 'sk_live_51Qi', 'webhookSecret' => '$STRIPE_WEBHOOK_SECRET']];
    expect($settings->validate(['gateways']))->toBeFalse()
        ->and($settings->getErrors('gateways.stripe.secretKey'))->not->toBe([])
        ->and($settings->getErrors('gateways.stripe.webhookSecret'))->toBe([]);

    Compat::$httpHandler = null;
    $this->settings->gateways = ['stripe' => ['enabled' => true, 'secretKey' => '$QF_TEST_UNSET_STRIPE', 'webhookSecret' => '$QF_TEST_UNSET_STRIPE_HOOK']];
    $this->payments->reset();
    expect($this->payments->isEnabled('stripe'))->toBeFalse()
        ->and($this->payments->handleWebhook('stripe', new WebhookRequest('{}', [], $this->payments->webhookUrl('stripe'))))->toBe(404);
});

it('says how the payment went where the form was, from a link no one can forge', function() {
    ($this->setUp)('stripe');
    $form = pfForm([], ['successMessage' => 'Thank you, {field:firstName}.']);
    $result = pfSubmit($form);
    $payment = pfPayment($result);
    $token = $this->payments->token($payment);
    $shown = fn(mixed $token): ?array => $this->payments->shownAfterPaying($form, $token);

    expect($this->payments->fromToken($token)['id'])->toBe($payment['id'])
        ->and($this->payments->fromToken(substr($token, 0, -1) . (str_ends_with($token, '0') ? '1' : '0')))->toBeNull()
        ->and($this->payments->fromToken(preg_replace('/\.\d{10}\./', '.' . (time() + 10 * 86400) . '.', $token)))->toBeNull()
        ->and($this->payments->fromToken(['not', 'a token']))->toBeNull()
        // Another form's page shows nothing of it.
        ->and($this->payments->shownAfterPaying(Forms::save('contact'), $token))->toBeNull();

    $this->payments->start($payment);
    expect($shown($token)['message'])->toContain('waiting for Stripe');
    ($this->providerSays)(($this->reload)($payment), 'paid');
    $this->payments->sync(($this->reload)($payment));
    expect($shown($token))->toBe(['message' => 'Thank you, Ada.', 'link' => null])
        ->and($this->payments->afterReturn(($this->reload)($payment)))->toContain('qf-payment=');
});

it('keeps why a payment couldn’t start, for the visitor and the submission', function() {
    ($this->setUp)('stripe');
    $form = pfForm();
    $payment = pfPayment(pfSubmit($form));
    $this->settings->gateways = [];
    $this->payments->reset();

    expect(fn() => $this->payments->start($payment))->toThrow(GatewayException::class, 'can’t take payments');
    $payment = ($this->reload)($payment);
    expect($payment)->toMatchArray(['state' => Payments::NEW, 'attempts' => 0, 'error' => 'This form can’t take payments at the moment.'])
        ->and($this->payments->shownAfterPaying($form, $this->payments->token($payment))['message'])->toContain('can’t take payments at the moment');
});

it('tells the visitor a provider refused, but not what it said, which is for staff in the logs', function() {
    $scenario = ($this->setUp)('stripe');
    $form = pfForm();
    $payment = pfPayment(pfSubmit($form));
    $this->fake->instead('POST', $scenario['createPath'], static fn() => [401, ['error' => ['message' => 'Invalid API Key provided: sk_test_****wxyz']]]);

    expect(fn() => $this->payments->start($payment))->toThrow(GatewayException::class, 'sk_test_****wxyz');
    $payment = ($this->reload)($payment);
    $shown = $this->payments->shownAfterPaying($form, $this->payments->token($payment))['message'];
    expect($payment['error'])->toBe('Stripe refused the request. Why is in Craft’s logs.')
        ->and($shown)->toContain('Stripe refused the request.')
        ->and($shown)->not->toContain('sk_test');
});

it('finds payments whose notification never came, and closes pages left unpaid', function() {
    ($this->setUp)('stripe');
    $form = pfForm(['gateway' => 'stripe']);
    $paid = pfPayment(pfSubmit($form));
    $this->payments->start($paid);
    ($this->providerSays)(($this->reload)($paid), 'paid');
    $left = pfPayment(pfSubmit($form));
    Db::update(Table::PAYMENTS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-4 days'))], ['id' => $left['id']]);

    $result = $this->payments->reconcile();
    expect($result['paid'])->toBe(1)
        ->and($result['closed'])->toBe(1)
        ->and(($this->reload)($paid)['state'])->toBe(Payments::PAID)
        ->and(($this->reload)($left)['state'])->toBe(Payments::CANCELLED);
});

it('puts the payment in receipts, on the submission and in exports', function() {
    ($this->setUp)('stripe');
    $form = pfForm();
    $result = pfSubmit($form);
    $payment = pfPayment($result);
    $this->payments->start($payment);
    ($this->providerSays)(($this->reload)($payment), 'paid');
    $this->payments->sync(($this->reload)($payment));

    $plugin = Plugin::getInstance();
    $context = $plugin->getNotifications()->context($form->document, [], null, $result->submission);
    expect($plugin->getPlaceholders()->resolve('{payment.amount} {payment.status} via {payment.provider}', $context))->toBe('€25.00 Paid via Stripe')
        ->and($plugin->getPlaceholders()->resolve('{payment.reference}', $context))->toStartWith('pi_')
        ->and($context['allAnswers']['text'])->toContain('Payment: €25.00 (Paid)');

    $submission = Submission::find()->id($result->submission->id)->status(null)->one();
    expect($submission->paymentState)->toBe(Payments::PAID)
        ->and(Submission::find()->formId($form->id)->paymentState(Payments::PAID)->status(null)->count())->toEqual(1);

    $columns = array_column($plugin->getExports()->columns($form), 'key');
    expect($columns)->toContain('payment', 'paymentAmount', 'paymentReference');
});
