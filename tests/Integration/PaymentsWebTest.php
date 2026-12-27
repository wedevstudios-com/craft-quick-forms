<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * Payments over HTTP: providers' notifications reach the plugin without Craft's token on both versions, and only
 * genuine ones count; visitors' links are signed, and the form's page says how the payment went. No request here
 * goes to a provider. These requests see only committed rows, so each test removes what it made.
 */

/** @return array<string, string> */
function pwStripeHeaders(string $body, string $secret): array
{
    $t = time();

    return ['Stripe-Signature' => "t=$t,v1=" . hash_hmac('sha256', "$t.$body", $secret), 'Content-Type' => 'application/json'];
}

it('takes providers’ notifications without Craft’s token', function() {
    $this->withoutTransaction();
    // Stripe isn't set up on this site: the action itself answers, so Craft's token check let the post through.
    $response = Web::get(Plugin::getInstance()->getPayments()->webhookUrl('stripe'), ['Content-Type' => 'application/json'], 'visitors', 'POST', ['body' => '{"id":"evt_1"}']);

    expect($response->getStatusCode())->toBe(404)
        ->and($response->getHeaderLine('Cache-Control'))->toContain('no-store');
});

it('counts only genuine notifications', function() {
    $this->withoutTransaction();
    Craft::$app->getProjectConfig()->set('plugins.quick-forms.settings.gateways', ['stripe' => ['enabled' => true, 'secretKey' => 'sk_test_51Qi', 'webhookSecret' => 'whsec_web_secret']]);
    $url = Plugin::getInstance()->getPayments()->webhookUrl('stripe');
    $eventId = 'evt_web_' . bin2hex(random_bytes(4));
    // A session no form started: handled, and noted as about nothing of the site's, without asking Stripe.
    $body = json_encode(['id' => $eventId, 'object' => 'event', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_test_unknown', 'object' => 'checkout.session']]]);
    try {
        $genuine = Web::get($url, pwStripeHeaders($body, 'whsec_web_secret'), 'production', 'POST', ['body' => $body]);
        $forged = Web::get($url, pwStripeHeaders($body, 'whsec_guessed'), 'production', 'POST', ['body' => $body]);

        expect($genuine->getStatusCode())->toBe(200)
            ->and($forged->getStatusCode())->toBe(400)
            ->and((new Query())->from(Table::PAYMENT_EVENTS)->where(['eventId' => $eventId])->select(['status'])->column())->toBe(['unmatched']);
    } finally {
        Db::delete(Table::PAYMENT_EVENTS, ['eventId' => $eventId]);
    }
});

it('sends a visitor back to the form when the payment can’t start, and says so there', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    $document = Forms::contact('donate', ['settings' => ['submitLabel' => 'Donate']]);
    $document['pages'][0]['rows'][] = ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('payment', 'payment', 'Payment', ['gateway' => 'stripe', 'currency' => 'EUR', 'amount' => '25'])]];
    $form = Plugin::getInstance()->getForms()->save($document, 'console');
    try {
        $result = Plugin::getInstance()->getSubmit()->submit($form, [
            'firstName' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hello', 'agree' => '1', 'qf' => Visitor::qf($form),
        ], Craft::$app->getSites()->getPrimarySite());
        $payments = Plugin::getInstance()->getPayments();
        $payment = $payments->forSubmission((int)$result->submission->id);
        Db::update(Table::PAYMENTS, ['pageUrl' => 'https://test.example.test/qf/form?form=donate'], ['id' => $payment['id']]);

        expect(Web::get($payments->payUrl($payment) . 'x')->getStatusCode())->toBe(404);

        // Stripe isn't set up: back to the form's page, which says so, with a way to try again.
        $back = Web::get($payments->payUrl($payment), [], 'production', 'GET', ['allow_redirects' => false]);
        $location = $back->getHeaderLine('Location');
        expect($back->getStatusCode())->toBe(302)
            ->and($location)->toStartWith('https://test.example.test/qf/form?form=donate&qf-payment=');
        $page = (string)Web::get($location)->getBody();
        expect($page)->toContain('the payment couldn’t be started')
            ->and($page)->toContain('Try again')
            ->and($page)->not->toContain('name="firstName"');
    } finally {
        Db::delete(Table::PAYMENTS, ['formId' => $form->id]);
        Forms::removeAll();
    }
});
