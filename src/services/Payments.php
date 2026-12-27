<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\Site;
use DateTime;
use DateTimeZone;
use Throwable;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\events\PaymentEvent;
use wedevstudios\quickforms\fields\Payment;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Money;
use wedevstudios\quickforms\logic\Expression;
use wedevstudios\quickforms\logic\ExpressionError;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\payments\CheckoutRequest;
use wedevstudios\quickforms\payments\Gateway;
use wedevstudios\quickforms\payments\GatewayException;
use wedevstudios\quickforms\payments\Mollie;
use wedevstudios\quickforms\payments\PaymentRef;
use wedevstudios\quickforms\payments\PayPal;
use wedevstudios\quickforms\payments\ProviderPayment;
use wedevstudios\quickforms\payments\Square;
use wedevstudios\quickforms\payments\Stripe;
use wedevstudios\quickforms\payments\WebhookException;
use wedevstudios\quickforms\payments\WebhookNotice;
use wedevstudios\quickforms\payments\WebhookRequest;
use wedevstudios\quickforms\Plugin;

/**
 * Payments that forms take on a provider's own page.
 *
 * The server decides the amount, from the form and the answers it accepts: never from what a browser sends. A
 * submission is kept first, with a row here for its payment; the visitor then goes to the provider's page. The
 * payment counts only when the provider says so when asked, after a verified notification, the visitor's return or
 * the scheduler; then, once, the form's notifications and integrations go. A notification only says which payment
 * to ask about, so one that comes twice, late or out of order changes nothing the provider doesn't confirm.
 */
class Payments extends Component
{
    /**
     * A payment the provider says is paid, before the form's emails and integrations go.
     *
     * @see PaymentEvent
     */
    public const EVENT_AFTER_PAID = 'afterPaid';

    public const NEW = 'new';
    public const PENDING = 'pending';
    public const PAID = 'paid';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    public const REFUNDED = 'refunded';

    /** @var list<class-string<Gateway>> */
    public const GATEWAYS = [Stripe::class, PayPal::class, Mollie::class, Square::class];

    /** How many payment pages one payment may start, against card testing. */
    public const MAX_ATTEMPTS = 5;

    /** Notifications that prove nothing a payment may cause in an hour: each makes the site ask the provider. */
    public const UNSIGNED_NOTICES_PER_HOUR = 20;

    /** How long a visitor's links to pay and to come back work, in days. */
    private const TOKEN_DAYS = 7;

    /** @var array<string, Gateway> */
    private array $instances = [];

    // Gateways
    // -------------------------------------------------------------------------

    /**
     * @return array<string, class-string<Gateway>> By handle
     */
    public function types(): array
    {
        $types = [];
        foreach (self::GATEWAYS as $class) {
            $types[$class::handle()] = $class;
        }

        return $types;
    }

    public function label(string $handle): string
    {
        $class = $this->types()[$handle] ?? null;

        return $class !== null ? $class::displayName() : $handle;
    }

    /**
     * A gateway with its saved settings.
     *
     * @throws GatewayException when there's no such gateway
     */
    public function get(string $handle): Gateway
    {
        if (!isset($this->instances[$handle])) {
            $class = $this->types()[$handle] ?? throw new GatewayException(Craft::t('quick-forms', 'There’s no payment provider “{handle}”.', ['handle' => $handle]));
            $this->instances[$handle] = new $class($this->config($handle));
        }

        return $this->instances[$handle];
    }

    /**
     * A gateway's saved settings, environment variable references unresolved.
     *
     * @return array<string, mixed>
     */
    public function config(string $handle): array
    {
        $config = Plugin::getInstance()->getSettings()->gateways[$handle] ?? [];

        return is_array($config) ? $config : [];
    }

    /** Whether a gateway is on, and has every setting it needs. */
    public function isEnabled(string $handle): bool
    {
        return !empty($this->config($handle)['enabled']) && isset($this->types()[$handle]) && $this->get($handle)->isConfigured();
    }

    /** Forgets built gateways, after their settings change. */
    public function reset(): void
    {
        $this->instances = [];
    }

    /**
     * Where a provider sends its notifications. Add it in the provider's dashboard.
     */
    public function webhookUrl(string $handle): string
    {
        return $this->actionUrl('quick-forms/payments/webhook', ['gateway' => $handle], null);
    }

    // Forms
    // -------------------------------------------------------------------------

    /**
     * A form's payment field, if it has one at the top level.
     *
     * @param array<string, mixed> $document Normalised
     * @return array<string, mixed>|null
     */
    public function fieldOf(array $document): ?array
    {
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $field) {
            if ($field['type'] === Payment::type()) {
                return $field;
            }
        }

        return null;
    }

    /**
     * What's wrong with a form's payment, by path in the document: one payment field at most, outside groups, with
     * an amount field it can use, and the spam checks that stop card testing on.
     *
     * @param array<string, mixed> $document Normalised, with each field already checked
     * @return array<string, string>
     */
    public function check(array $document): array
    {
        $errors = [];
        $fields = Plugin::getInstance()->getDocuments()->fieldsOf($document);
        $payments = [];
        $paths = [];
        foreach ($document['pages'] as $p => $page) {
            foreach ($page['rows'] as $r => $row) {
                foreach ($row['fields'] as $f => $field) {
                    $paths[$field['uid']] = "pages.$p.rows.$r.fields.$f";
                    if ($field['type'] === Payment::type()) {
                        $payments[] = $field;
                    }
                    foreach ($field['settings']['fields'] ?? [] as $i => $sub) {
                        if (($sub['type'] ?? null) === Payment::type()) {
                            $errors["pages.$p.rows.$r.fields.$f.settings.fields.$i.type"] = Craft::t('quick-forms', 'A payment can’t be inside a group, repeater or table.');
                        }
                    }
                }
            }
        }
        if ($payments === []) {
            return $errors;
        }
        foreach (array_slice($payments, 1) as $extra) {
            $errors[$paths[$extra['uid']] . '.type'] = Craft::t('quick-forms', 'A form can take one payment.');
        }
        $field = $payments[0];
        $path = $paths[$field['uid']];
        $settings = $field['settings'];
        if ($settings['amountFrom'] === 'field' && $settings['amountField'] !== null) {
            $from = $fields[$settings['amountField']] ?? null;
            if ($from === null || !isset($paths[$from['uid']]) || !in_array($from['type'], Payment::AMOUNT_TYPES, true)) {
                $errors["$path.settings.amountField"] = Craft::t('quick-forms', 'The amount must come from a number, a dropdown, radio buttons or a calculation in the form.');
            } elseif ($from['type'] === 'calculation' && $this->readsHiddenField($document, $from)) {
                $errors["$path.settings.amountField"] = Craft::t('quick-forms', 'The amount can’t be worked out from a hidden field: a visitor can change what it holds.');
            } elseif (in_array($from['type'], ['dropdown', 'radios'], true)) {
                // Each choice's value is what it costs.
                $digits = Money::isCurrency((string)$settings['currency']) ? Money::digits((string)$settings['currency']) : 2;
                foreach ($from['settings']['options'] ?? [] as $option) {
                    if (Money::toMinor((string)($option['value'] ?? ''), $digits) === null) {
                        $errors["$path.settings.amountField"] = Craft::t('quick-forms', 'The choices of “{label}” need amounts as their values, such as 25 or 9.99.', ['label' => $from['label'] ?: $from['handle']]);
                        break;
                    }
                }
            }
        }
        if ($settings['emailField'] !== null && (($fields[$settings['emailField']]['type'] ?? null) !== 'email' || !isset($paths[$settings['emailField']]))) {
            $errors["$path.settings.emailField"] = Craft::t('quick-forms', 'Choose an email field of the form.');
        } elseif ($settings['emailField'] !== null && !empty($fields[$settings['emailField']]['settings']['encrypt'])) {
            $errors["$path.settings.emailField"] = Craft::t('quick-forms', 'The payer’s email can’t come from an encrypted field: the provider needs it, and the payment keeps it.');
        }
        $unknown = Plugin::getInstance()->getPlaceholders()->unknown((string)$settings['description'], $document);
        if ($unknown !== []) {
            $errors["$path.settings.description"] = Craft::t('quick-forms', 'These placeholders don’t exist: {names}', ['names' => implode(', ', $unknown)]);
        }
        $class = $this->types()[$settings['gateway']] ?? null;
        if ($class !== null && !(new $class([]))->supportsCurrency((string)$settings['currency'])) {
            $errors["$path.settings.currency"] = Craft::t('quick-forms', '{provider} doesn’t take payments in {currency}.', ['provider' => $class::displayName(), 'currency' => $settings['currency']]);
        }

        // Payments keep their submission, and card testers meet every check that costs a bot.
        $form = $document['settings'];
        $required = Craft::t('quick-forms', 'Forms that take payments keep this on, against card testing.');
        if (!$form['storeData']) {
            $errors['settings.storeData'] = Craft::t('quick-forms', 'Forms that take payments keep their submissions.');
        }
        foreach (['honeypot', 'proofOfWork'] as $name) {
            if (!$form[$name]) {
                $errors["settings.$name"] = $required;
            }
        }
        if ($form['allowEditing']) {
            $errors['settings.allowEditing'] = Craft::t('quick-forms', 'Forms that take payments can’t let people change their answers: the amount was worked out from them.');
        }
        if ($form['acceptWithoutScript']) {
            $errors['settings.acceptWithoutScript'] = Craft::t('quick-forms', 'Forms that take payments need the script, which solves the proof of work, against card testing.');
        }
        if ($form['minSeconds'] < 1) {
            $errors['settings.minSeconds'] = Craft::t('quick-forms', 'Forms that take payments wait at least a second, against card testing.');
        }
        if ($form['rateLimit'] < 1 || $form['rateLimit'] > 20) {
            $errors['settings.rateLimit'] = Craft::t('quick-forms', 'Forms that take payments take at most 20 posts an hour from one connection, against card testing.');
        }

        return $errors;
    }

    /**
     * Whether a calculation reads a hidden field, itself or through other calculations.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $calculation
     * @param array<string, true> $seen
     */
    private function readsHiddenField(array $document, array $calculation, array $seen = []): bool
    {
        $seen[$calculation['uid']] = true;
        try {
            $handles = Expression::references((string)($calculation['settings']['formula'] ?? ''));
        } catch (ExpressionError) {
            return false;
        }
        foreach ($handles as $handle) {
            $field = Plugin::getInstance()->getDocuments()->fieldByHandle($document, explode('.', $handle)[0]);
            if ($field === null || isset($seen[$field['uid']])) {
                continue;
            }
            if ($field['type'] === 'hidden' || ($field['type'] === 'calculation' && $this->readsHiddenField($document, $field, $seen))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The payment a post owes, worked out on the server from the form and the answers it accepted: null when there's
     * none (no payment field, a hidden one, or an amount of zero), else the plan, or what's wrong with the amount.
     *
     * @param array<string, mixed> $document Normalised
     * @param array{fields: array<string, bool>, values: array<string, mixed>} $logic What the form shows, and the answers that count
     * @return array{plan?: array{fieldUid: string, gateway: string, amount: int, currency: string, repeats: string|null, description: string, email: string|null}, errors?: array<string, string[]>, formError?: string}|null
     */
    public function due(array $document, array $logic, Site $site): ?array
    {
        $field = $this->fieldOf($document);
        if ($field === null || !($logic['fields'][$field['uid']] ?? true)) {
            return null;
        }
        $settings = $field['settings'];
        $currency = (string)$settings['currency'];
        if (!Money::isCurrency($currency)) {
            return ['formError' => Craft::t('quick-forms', 'This form can’t take payments at the moment.')];
        }
        $digits = Money::digits($currency);
        $values = $logic['values'];
        $fields = Plugin::getInstance()->getDocuments()->fieldsOf($document);
        $label = (string)($field['label'] ?: $field['handle']);
        $errorUid = null;
        if ($settings['amountFrom'] === 'fixed') {
            $amount = Money::toMinor((string)$settings['amount'], $digits);
        } else {
            $from = $fields[(string)$settings['amountField']] ?? null;
            if ($from === null || !in_array($from['type'], Payment::AMOUNT_TYPES, true)) {
                return ['formError' => Craft::t('quick-forms', 'This form can’t take payments at the moment.')];
            }
            $label = (string)($from['label'] ?: $from['handle']);
            // Answers people type or choose get the message; a calculation's goes above the form.
            $errorUid = in_array($from['type'], ['number', 'dropdown', 'radios'], true) ? $from['uid'] : null;
            $value = $values[$from['uid']] ?? null;
            if ($value === null || $value === '') {
                return null;
            }
            $amount = is_int($value) || is_float($value) || is_string($value) ? Money::fromNumber($value, $digits) : null;
        }
        $problem = null;
        if ($amount === null) {
            $problem = Craft::t('quick-forms', '“{label}” isn’t an amount that can be paid.', ['label' => $label]);
        } elseif ($amount === 0 && $settings['amountFrom'] === 'field' && $settings['minAmount'] === '') {
            return null;
        } elseif ($settings['minAmount'] !== '' && $amount < (Money::toMinor((string)$settings['minAmount'], $digits) ?? 0)) {
            $problem = Craft::t('quick-forms', 'The least that can be paid is {amount}.', ['amount' => Money::format((int)Money::toMinor((string)$settings['minAmount'], $digits), $currency)]);
        } elseif ($settings['maxAmount'] !== '' && $amount > (Money::toMinor((string)$settings['maxAmount'], $digits) ?? PHP_INT_MAX)) {
            $problem = Craft::t('quick-forms', 'The most that can be paid is {amount}.', ['amount' => Money::format((int)Money::toMinor((string)$settings['maxAmount'], $digits), $currency)]);
        } elseif ($amount <= 0) {
            $problem = Craft::t('quick-forms', '“{label}” isn’t an amount that can be paid.', ['label' => $label]);
        }
        if ($problem !== null || $amount === null) {
            return $errorUid !== null ? ['errors' => [$errorUid => [(string)$problem]]] : ['formError' => (string)$problem];
        }

        $context = ['document' => $document, 'values' => $values, 'site' => $site];
        $description = trim(Plugin::getInstance()->getPlaceholders()->resolve((string)$settings['description'], $context, Placeholders::HEADER));
        $email = $settings['emailField'] !== null ? ($values[$settings['emailField']] ?? null) : null;

        return ['plan' => [
            'fieldUid' => (string)$field['uid'],
            'gateway' => (string)$settings['gateway'],
            'amount' => $amount,
            'currency' => $currency,
            'repeats' => $settings['repeats'] !== '' ? (string)$settings['repeats'] : null,
            'description' => mb_substr($description !== '' ? $description : (string)$document['name'], 0, 250),
            'email' => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null,
        ]];
    }

    /**
     * Whether a connection has started too many payments in the last hour, against card testing.
     */
    public function tooMany(?string $ip): bool
    {
        $limit = Plugin::getInstance()->getSettings()->paymentsPerIp;

        return $ip !== null && $limit > 0 && Compat::hits("payments|ip|$ip", 3600) >= $limit;
    }

    /**
     * Keeps a submission's payment, ready for its page.
     *
     * @param array{fieldUid: string, gateway: string, amount: int, currency: string, repeats: string|null, description: string, email: string|null} $plan From {@see self::due()}
     * @return array<string, mixed> The row
     */
    public function create(Form $form, Submission $submission, array $plan, Site $site, string $pageUrl, ?string $ip): array
    {
        $uid = StringHelper::UUID();
        Db::insert(Table::PAYMENTS, [
            'formId' => $form->id,
            'submissionId' => $submission->id,
            'siteId' => $site->id,
            'fieldUid' => $plan['fieldUid'],
            'gateway' => $plan['gateway'],
            'repeats' => $plan['repeats'],
            'amount' => $plan['amount'],
            'currency' => $plan['currency'],
            'description' => $plan['description'],
            'state' => self::NEW,
            'payerEmail' => $plan['email'],
            'pageUrl' => $this->pageUrl($pageUrl, $site),
            'uid' => $uid,
        ]);
        if ($ip !== null) {
            Compat::countHit("payments|ip|$ip", 3600);
        }

        return $this->byUid($uid) ?? throw new \RuntimeException('The payment wasn’t kept.');
    }

    // Paying
    // -------------------------------------------------------------------------

    /**
     * Where to send a visitor to pay: the payment page that's open, else a new one. Once it's paid, back to the site.
     *
     * @param array<string, mixed> $payment
     * @throws GatewayException with a message for the visitor when the page can't be started
     */
    public function start(array $payment): string
    {
        if ($payment['providerId'] !== null && $payment['state'] === self::PENDING) {
            $payment = $this->sync($payment);
        }
        if (in_array($payment['state'], [self::PAID, self::REFUNDED], true)) {
            return $this->returnUrl($payment);
        }
        // A page that's still open is used again: it may be paid yet, and a new one would leave it unmatched.
        if ($payment['state'] === self::PENDING && $payment['checkoutUrl'] !== null) {
            return (string)$payment['checkoutUrl'];
        }
        try {
            $session = $this->open($payment);
        } catch (GatewayException $e) {
            // The visitor and the submission's page both say why. A provider's own answer to the site (a key it
            // refused, say) isn't for visitors: it's in Craft's logs.
            $error = $e->statusCode !== 0
                ? Craft::t('quick-forms', '{provider} refused the request. Why is in Craft’s logs.', ['provider' => $this->label((string)$payment['gateway'])])
                : $e->getMessage();
            Db::update(Table::PAYMENTS, ['error' => mb_substr($error, 0, 1000)], ['id' => $payment['id']]);

            throw $e;
        }
        Db::update(Table::PAYMENTS, [
            'state' => self::PENDING,
            'providerId' => $session->providerId,
            'providerPaymentId' => $session->providerPaymentId,
            'checkoutUrl' => $session->url,
            'error' => null,
        ], ['id' => $payment['id']]);
        $this->stateOfSubmission($payment['submissionId'], self::PENDING);

        return $session->url;
    }

    /**
     * A new page at the provider, within the limits.
     *
     * @param array<string, mixed> $payment
     * @throws GatewayException
     */
    private function open(array $payment): \wedevstudios\quickforms\payments\CheckoutSession
    {
        if ((int)$payment['attempts'] >= self::MAX_ATTEMPTS) {
            throw new GatewayException(Craft::t('quick-forms', 'This payment was started too many times. Contact us to pay.'));
        }
        $handle = (string)$payment['gateway'];
        if (!$this->isEnabled($handle)) {
            throw new GatewayException(Craft::t('quick-forms', 'This form can’t take payments at the moment.'));
        }
        $limit = Plugin::getInstance()->getSettings()->paymentsPerForm;
        if ($limit > 0 && Compat::countHit('payments|form|' . (int)$payment['formId'], 3600) > $limit) {
            Craft::warning("Form {$payment['formId']} started more than $limit payment pages in an hour; payments wait.", __METHOD__);

            throw new GatewayException(Craft::t('quick-forms', 'Too many payments are being started at the moment. Try again in a while.'));
        }
        $attempt = (int)$payment['attempts'] + 1;
        Db::update(Table::PAYMENTS, ['attempts' => $attempt], ['id' => $payment['id']]);
        $site = $payment['siteId'] !== null ? Craft::$app->getSites()->getSiteById((int)$payment['siteId']) : null;

        return $this->get($handle)->createCheckout(new CheckoutRequest(
                (int)$payment['amount'],
                (string)$payment['currency'],
                (string)$payment['description'],
                (string)$payment['uid'],
                $payment['uid'] . '-' . $attempt,
                $this->returnUrl($payment),
                $this->returnUrl($payment, true),
                $this->webhookUrl($handle),
                $payment['payerEmail'] !== null ? (string)$payment['payerEmail'] : null,
                $site?->language,
            $payment['repeats'] !== null ? (string)$payment['repeats'] : null,
        ));
    }

    /**
     * Asks the provider about a payment and does what it says. Returns the row as it is now.
     *
     * @param array<string, mixed> $payment
     * @return array<string, mixed>
     * @throws GatewayException
     */
    public function sync(array $payment): array
    {
        if ($payment['providerId'] === null || !isset($this->types()[$payment['gateway']])) {
            return $payment;
        }
        $state = $this->get((string)$payment['gateway'])->fetchPayment(PaymentRef::fromRow($payment));
        $this->apply($payment, $state);

        return $this->one((int)$payment['id']) ?? $payment;
    }

    /**
     * What the provider says, applied. States only move forward: a paid payment never becomes failed again, so a
     * late or repeated notification can't undo one. Each move is one conditional update, which only one request
     * can make; that one sends what follows.
     *
     * @param array<string, mixed> $payment
     */
    private function apply(array $payment, ProviderPayment $state): void
    {
        $id = (int)$payment['id'];
        Db::update(Table::PAYMENTS, array_filter([
            'providerPaymentId' => $state->providerPaymentId,
            'payerName' => $state->payerName !== null ? mb_substr($state->payerName, 0, 255) : null,
            'payerEmail' => $state->payerEmail !== null ? mb_substr($state->payerEmail, 0, 255) : null,
            'subscriptionId' => $state->subscriptionId,
            'subscriptionStatus' => $state->subscriptionStatus,
        ], static fn($value) => $value !== null) + [
            'refunded' => $state->refunded,
            'dateChecked' => Db::prepareDateForDb(new DateTime()),
        ], ['id' => $id]);
        $db = Craft::$app->getDb();

        if ($state->status === ProviderPayment::SUCCEEDED) {
            $expected = (int)$payment['amount'];
            if (($state->currency !== null && $state->currency !== $payment['currency']) || ($state->amount !== null && $state->amount < $expected)) {
                $error = Craft::t('quick-forms', '{provider} took {taken} instead of {amount}. Check the payment there.', [
                    'provider' => $this->label((string)$payment['gateway']),
                    'taken' => Money::format((int)$state->amount, (string)($state->currency ?? $payment['currency'])),
                    'amount' => Money::format($expected, (string)$payment['currency']),
                ]);
                Db::update(Table::PAYMENTS, ['error' => $error], ['id' => $id]);
                Craft::error("Payment $id: $error", __METHOD__);

                return;
            }
            $moved = $db->createCommand()->update(Table::PAYMENTS, [
                'state' => self::PAID,
                'error' => null,
                'datePaid' => Db::prepareDateForDb(new DateTime()),
            ], ['and', ['id' => $id], ['state' => [self::NEW, self::PENDING, self::FAILED, self::CANCELLED]]])->execute();
            if ($moved === 1) {
                $this->stateOfSubmission($payment['submissionId'], self::PAID);
                $this->afterPaid($id);
            }
            if ($state->refunded > 0 && $state->refunded >= $expected) {
                $refunded = $db->createCommand()->update(Table::PAYMENTS, ['state' => self::REFUNDED], ['id' => $id, 'state' => self::PAID])->execute();
                if ($refunded === 1) {
                    $this->stateOfSubmission($payment['submissionId'], self::REFUNDED);
                    $this->log($payment, 'paymentRefunded');
                }
            }

            return;
        }
        if (in_array($state->status, [ProviderPayment::FAILED, ProviderPayment::CANCELLED], true)) {
            $to = $state->status === ProviderPayment::FAILED ? self::FAILED : self::CANCELLED;
            $moved = $db->createCommand()->update(Table::PAYMENTS, [
                'state' => $to,
                'error' => $state->failureReason !== null ? mb_substr($state->failureReason, 0, 1000) : null,
            ], ['and', ['id' => $id], ['state' => [self::NEW, self::PENDING]]])->execute();
            if ($moved === 1) {
                $this->stateOfSubmission($payment['submissionId'], $to);
                $this->log($payment, $to === self::FAILED ? 'paymentFailed' : 'paymentCancelled');
            }
        }
    }

    /**
     * Once a payment is paid: the activity log, then the form's notifications and integrations, as they'd have gone
     * for a form without a payment. The form is as it was when the answers came.
     */
    private function afterPaid(int $id): void
    {
        $payment = $this->one($id);
        if ($payment === null) {
            return;
        }
        $this->log($payment, 'paid');
        $plugin = Plugin::getInstance();
        $submission = $payment['submissionId'] !== null ? Submission::find()->id((int)$payment['submissionId'])->status(null)->one() : null;
        $form = $payment['formId'] !== null ? $plugin->getForms()->getById((int)$payment['formId'], true) : null;
        if (!$submission instanceof Submission || $form === null) {
            return;
        }
        if ($this->hasEventHandlers(self::EVENT_AFTER_PAID)) {
            $this->trigger(self::EVENT_AFTER_PAID, new PaymentEvent(['form' => $form, 'submission' => $submission, 'payment' => $payment]));
        }
        $documents = $plugin->getDocuments();
        $site = ($submission->fromSiteId !== null ? Craft::$app->getSites()->getSiteById($submission->fromSiteId) : null) ?? Craft::$app->getSites()->getPrimarySite();
        // The version that was sent, in the language of the site it was sent from.
        $document = $plugin->getTranslations()->forDocument($form->id, $documents->normalize($plugin->getForms()->versionDocument($form, (int)$submission->formVersion) ?? $form->document), $site);
        foreach (['getNotifications', 'getIntegrations'] as $service) {
            try {
                Compat::withLanguage($submission->language ?: $site->language, static function() use ($plugin, $service, $form, $document, $submission, $site): void {
                    $values = $plugin->getLogic()->resolve($document, $submission->getAnswers())['values'];
                    if ($service === 'getNotifications') {
                        $plugin->getNotifications()->queue($form, $document, $values, $site, $submission, null);
                    } else {
                        $plugin->getIntegrations()->queue($form, $document, $values, $site, $submission);
                    }
                });
            } catch (Throwable $e) {
                Craft::$app->getErrorHandler()->logException($e);
            }
        }
    }

    // Notifications from providers
    // -------------------------------------------------------------------------

    /**
     * Handles a provider's notification. Returns the HTTP status to answer with: 200 when it's handled (or isn't
     * about one of these payments), 400 when it isn't genuine, 404 for a provider that's off, and 503 when the
     * provider should send it again later.
     */
    public function handleWebhook(string $handle, WebhookRequest $request): int
    {
        if (!isset($this->types()[$handle]) || !$this->isEnabled($handle)) {
            return 404;
        }
        try {
            $notice = $this->get($handle)->parseWebhook($request);
        } catch (WebhookException $e) {
            Craft::warning("Refused a $handle notification: " . $e->getMessage(), __METHOD__);

            return 400;
        } catch (GatewayException $e) {
            Craft::warning("Couldn’t verify a $handle notification: " . $e->getMessage(), __METHOD__);

            return 503;
        }
        if ($notice->kind === WebhookNotice::IGNORE) {
            return 200;
        }
        // A notification that proves nothing (Mollie's classic ones) only makes the site ask the provider: a few
        // an hour for one payment are plenty, so nobody can spend the site's API limit with their own payment's ID.
        if ($notice->eventId === '') {
            $key = 'payment-notice|' . $handle . '|' . hash('sha256', (string)$notice->objectId);
            if (Compat::hits($key, 3600) >= self::UNSIGNED_NOTICES_PER_HOUR) {
                return 200;
            }
            Compat::countHit($key, 3600);
        }
        $event = $notice->eventId !== '' ? $this->claimEvent($handle, $notice) : null;
        if ($event === false) {
            // Handled before.
            return 200;
        }
        try {
            $found = $notice->kind === WebhookNotice::SUBSCRIPTION
                ? $this->subscriptionNotice($handle, $notice)
                : $this->paymentNotice($handle, $notice);
        } catch (Throwable $e) {
            Craft::error("A $handle notification ($notice->eventType) failed: " . $e->getMessage(), __METHOD__);
            if ($event !== null) {
                Db::update(Table::PAYMENT_EVENTS, ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000)], ['id' => $event]);
            }

            return 503;
        }
        if ($event !== null) {
            Db::update(Table::PAYMENT_EVENTS, [
                'status' => $found ? 'processed' : 'unmatched',
                'error' => null,
                'dateProcessed' => Db::prepareDateForDb(new DateTime()),
            ], ['id' => $event]);
        }

        return 200;
    }

    /**
     * Notes a notification as being handled: its row's ID, or false when it was handled before.
     */
    private function claimEvent(string $handle, WebhookNotice $notice): int|false
    {
        $eventId = mb_substr($notice->eventId, 0, 255);
        $row = (new Query())->select(['id', 'status'])->from(Table::PAYMENT_EVENTS)->where(['gateway' => $handle, 'eventId' => $eventId])->one();
        if (is_array($row)) {
            if (in_array($row['status'], ['processed', 'unmatched'], true)) {
                return false;
            }
            Craft::$app->getDb()->createCommand()->update(Table::PAYMENT_EVENTS, ['attempts' => new \yii\db\Expression('[[attempts]] + 1')], ['id' => $row['id']])->execute();

            return (int)$row['id'];
        }
        try {
            Db::insert(Table::PAYMENT_EVENTS, [
                'gateway' => $handle,
                'eventId' => $eventId,
                'eventType' => $notice->eventType !== null ? mb_substr($notice->eventType, 0, 100) : null,
                'status' => 'received',
            ]);
        } catch (\yii\db\IntegrityException) {
            // The same notification twice at once: the other request handles it.
            return false;
        }

        return (int)Craft::$app->getDb()->getLastInsertID(Table::PAYMENT_EVENTS);
    }

    private function paymentNotice(string $handle, WebhookNotice $notice): bool
    {
        $payment = $this->find($handle, $notice->objectId, $notice->paymentObjectId);
        if ($payment === null) {
            return false;
        }
        $this->sync($payment);

        return true;
    }

    private function subscriptionNotice(string $handle, WebhookNotice $notice): bool
    {
        if ($notice->objectId === null) {
            return false;
        }
        $payment = (new Query())->from(Table::PAYMENTS)->where(['gateway' => $handle, 'subscriptionId' => $notice->objectId])->one();
        if (!is_array($payment)) {
            return false;
        }
        $status = $this->get($handle)->fetchSubscriptionStatus($notice->objectId);
        if ($status !== null) {
            Db::update(Table::PAYMENTS, ['subscriptionStatus' => mb_substr($status, 0, 30)], ['id' => $payment['id']]);
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function find(string $handle, ?string $providerId, ?string $providerPaymentId): ?array
    {
        $query = (new Query())->from(Table::PAYMENTS)->where(['gateway' => $handle]);
        if ($providerId !== null) {
            $row = (clone $query)->andWhere(['providerId' => $providerId])->one();
            if (is_array($row)) {
                return $row;
            }
        }
        foreach (array_filter([$providerPaymentId, $providerId]) as $id) {
            $row = (clone $query)->andWhere(['providerPaymentId' => $id])->one();
            if (is_array($row)) {
                return $row;
            }
        }

        return null;
    }

    // The scheduler
    // -------------------------------------------------------------------------

    /**
     * Asks providers about payments still waiting, in case a notification didn't come, and cancels those whose page
     * was never opened, or never paid, long after any provider keeps one open.
     *
     * @return array{checked: int, paid: int, closed: int, errors: int}
     */
    public function reconcile(int $maxAgeDays = 30, int $abandonAfterHours = 72): array
    {
        $result = ['checked' => 0, 'paid' => 0, 'closed' => 0, 'errors' => 0];
        $since = (new DateTime("-$maxAgeDays days", new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $abandon = (new DateTime("-$abandonAfterHours hours", new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $rows = (new Query())->from(Table::PAYMENTS)
            ->where(['state' => [self::NEW, self::PENDING]])
            ->andWhere(['>=', 'dateCreated', $since])
            ->orderBy(['id' => SORT_ASC])
            ->limit(500)
            ->all();
        foreach ($rows as $payment) {
            $result['checked']++;
            try {
                if ($payment['providerId'] !== null) {
                    $payment = $this->sync($payment);
                }
                if ($payment['state'] === self::PAID) {
                    $result['paid']++;
                } elseif (in_array($payment['state'], [self::NEW, self::PENDING], true) && $payment['dateCreated'] < $abandon && $payment['providerPaymentId'] === null) {
                    $closed = Craft::$app->getDb()->createCommand()->update(Table::PAYMENTS, [
                        'state' => self::CANCELLED,
                        'error' => Craft::t('quick-forms', 'The payment page was left without paying.'),
                    ], ['id' => $payment['id'], 'state' => [self::NEW, self::PENDING]])->execute();
                    if ($closed === 1) {
                        $this->stateOfSubmission($payment['submissionId'], self::CANCELLED);
                        $result['closed']++;
                    }
                }
            } catch (Throwable $e) {
                $result['errors']++;
                Craft::warning("Checking payment {$payment['id']}: " . $e->getMessage(), __METHOD__);
            }
        }

        return $result;
    }

    // Rows, links and screens
    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    public function one(int $id): ?array
    {
        $row = (new Query())->from(Table::PAYMENTS)->where(['id' => $id])->one();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function byUid(string $uid): ?array
    {
        $row = (new Query())->from(Table::PAYMENTS)->where(['uid' => $uid])->one();

        return is_array($row) ? $row : null;
    }

    /**
     * A submission's payment: its latest.
     *
     * @return array<string, mixed>|null
     */
    public function forSubmission(int $submissionId): ?array
    {
        $row = (new Query())->from(Table::PAYMENTS)->where(['submissionId' => $submissionId])->orderBy(['id' => SORT_DESC])->one();

        return is_array($row) ? $row : null;
    }

    /**
     * Payments by submission ID, for exports.
     *
     * @param int[] $submissionIds
     * @return array<int, array<string, mixed>>
     */
    public function forSubmissions(array $submissionIds): array
    {
        if ($submissionIds === []) {
            return [];
        }
        $rows = [];
        foreach ((new Query())->from(Table::PAYMENTS)->where(['submissionId' => $submissionIds])->orderBy(['id' => SORT_ASC])->all() as $row) {
            $rows[(int)$row['submissionId']] = $row;
        }

        return $rows;
    }

    /**
     * A signed link's token for a payment, which works for a week: to pay, and to come back from paying.
     *
     * @param array<string, mixed> $payment
     */
    public function token(array $payment): string
    {
        $expires = time() + self::TOKEN_DAYS * 86400;

        return $payment['uid'] . '.' . $expires . '.' . $this->signature((string)$payment['uid'], $expires);
    }

    /**
     * The payment of a token, if it's genuine and hasn't expired.
     *
     * @return array<string, mixed>|null
     */
    public function fromToken(mixed $token): ?array
    {
        if (!is_string($token) || preg_match('/^([0-9a-f-]{36})\.(\d{10})\.([0-9a-f]{64})$/', $token, $m) !== 1) {
            return null;
        }
        if ((int)$m[2] < time() || !hash_equals($this->signature($m[1], (int)$m[2]), $m[3])) {
            return null;
        }

        return $this->byUid($m[1]);
    }

    /**
     * Where a visitor goes to pay: the plugin, which sends them on to the provider's page.
     *
     * @param array<string, mixed> $payment
     */
    public function payUrl(array $payment): string
    {
        return $this->actionUrl('quick-forms/payments/pay', ['t' => $this->token($payment)], $payment['siteId'] !== null ? (int)$payment['siteId'] : null);
    }

    /**
     * Where the provider sends a visitor back.
     *
     * @param array<string, mixed> $payment
     */
    public function returnUrl(array $payment, bool $cancelled = false): string
    {
        $params = ['t' => $this->token($payment)] + ($cancelled ? ['cancelled' => 1] : []);

        return $this->actionUrl('quick-forms/payments/return', $params, $payment['siteId'] !== null ? (int)$payment['siteId'] : null);
    }

    /**
     * The page the form was on, with what the form shows for the payment.
     *
     * @param array<string, mixed> $payment
     */
    public function backUrl(array $payment): string
    {
        $page = (string)($payment['pageUrl'] ?? '') ?: UrlHelper::siteUrl('');

        return UrlHelper::urlWithParams($page, ['qf-payment' => $this->token($payment)]);
    }

    /**
     * The `qf-payment` link a visitor came back to the form's page with, if any.
     */
    public static function tokenInRequest(): ?string
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof \craft\web\Request || $request->getIsConsoleRequest()) {
            return null;
        }
        $token = $request->getQueryParam('qf-payment');

        return is_string($token) ? $token : null;
    }

    /**
     * What a form shows in its place when a visitor comes back from paying, from the `qf-payment` link of
     * {@see self::backUrl()}; null when the page wasn't reached that way, or the link is for another form.
     *
     * @param mixed $token From {@see self::tokenInRequest()}
     * @return array{message: string, link: array{url: string, label: string}|null}|null
     */
    public function shownAfterPaying(Form $form, mixed $token): ?array
    {
        $payment = $token !== null ? $this->fromToken($token) : null;
        if ($payment === null || (int)$payment['formId'] !== (int)$form->id) {
            return null;
        }
        $provider = $this->label((string)$payment['gateway']);
        $again = (int)$payment['attempts'] < self::MAX_ATTEMPTS;
        $link = fn(string $label): ?array => $again ? ['url' => $this->payUrl($payment), 'label' => $label] : null;

        return match ($payment['state']) {
            self::PAID, self::REFUNDED => ['message' => $this->successMessage($form, $payment), 'link' => null],
            self::PENDING => ['message' => Craft::t('quick-forms', 'Thank you. We have your answers, and we’re waiting for {provider} to confirm your payment.', ['provider' => $provider]), 'link' => null],
            self::FAILED => ['message' => Craft::t('quick-forms', 'The payment didn’t go through: {reason} Your answers are saved.', ['reason' => rtrim((string)($payment['error'] ?? ''), '.') . '.']), 'link' => $link(Craft::t('quick-forms', 'Try paying again'))],
            self::CANCELLED => ['message' => Craft::t('quick-forms', 'The payment was cancelled. Your answers are saved, and you can still pay.'), 'link' => $link(Craft::t('quick-forms', 'Pay now'))],
            default => ['message' => Craft::t('quick-forms', 'Your answers are saved, but the payment couldn’t be started. {reason}', ['reason' => (string)($payment['error'] ?? '')]), 'link' => $link(Craft::t('quick-forms', 'Try again'))],
        };
    }

    /**
     * Where a visitor goes once they're back from paying: the form's own page or redirect for a paid payment.
     *
     * @param array<string, mixed> $payment
     */
    public function afterReturn(array $payment): string
    {
        if (in_array($payment['state'], [self::PAID, self::REFUNDED], true) && ($form = $this->formOf($payment)) !== null) {
            [$submission, $document, $values, $site] = $this->submissionContext($form, $payment);
            if ($submission !== null) {
                [, $redirect] = Plugin::getInstance()->getSubmit()->destination($document, $values, $site, $submission);
                if ($redirect !== null) {
                    return $redirect;
                }
            }
        }

        return $this->backUrl($payment);
    }

    /**
     * A payment's state and amount for people.
     *
     * @param array<string, mixed> $payment
     * @return array{state: string, label: string, amount: string, refunded: string|null, provider: string}
     */
    public function describe(array $payment): array
    {
        $labels = self::stateLabels();

        return [
            'state' => (string)$payment['state'],
            'label' => $labels[$payment['state']] ?? (string)$payment['state'],
            'amount' => self::amountText($payment),
            'refunded' => (int)$payment['refunded'] > 0 ? Money::format((int)$payment['refunded'], (string)$payment['currency']) : null,
            'provider' => $this->label((string)$payment['gateway']),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function stateLabels(): array
    {
        return [
            self::NEW => Craft::t('quick-forms', 'Not started'),
            self::PENDING => Craft::t('quick-forms', 'Waiting for payment'),
            self::PAID => Craft::t('quick-forms', 'Paid'),
            self::FAILED => Craft::t('quick-forms', 'Payment failed'),
            self::CANCELLED => Craft::t('quick-forms', 'Payment cancelled'),
            self::REFUNDED => Craft::t('quick-forms', 'Refunded'),
        ];
    }

    /**
     * An amount, with how often it repeats.
     *
     * @param array<string, mixed> $payment
     */
    public static function amountText(array $payment): string
    {
        $amount = Money::format((int)$payment['amount'], (string)$payment['currency']);

        return match ($payment['repeats']) {
            'week' => Craft::t('quick-forms', '{amount} every week', ['amount' => $amount]),
            'month' => Craft::t('quick-forms', '{amount} every month', ['amount' => $amount]),
            'year' => Craft::t('quick-forms', '{amount} every year', ['amount' => $amount]),
            default => $amount,
        };
    }

    /**
     * The `payment.*` placeholders of a submission's payment.
     *
     * @return array<string, string>
     */
    public function placeholders(?int $submissionId): array
    {
        $payment = $submissionId !== null ? $this->forSubmission($submissionId) : null;
        if ($payment === null) {
            return [];
        }
        $described = $this->describe($payment);

        return [
            'amount' => $described['amount'],
            'status' => $described['label'],
            'provider' => $described['provider'],
            'reference' => (string)($payment['providerPaymentId'] ?? $payment['providerId'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $payment
     */
    private function log(array $payment, string $action): void
    {
        if ($payment['submissionId'] === null) {
            return;
        }
        $submission = Submission::find()->id((int)$payment['submissionId'])->status(null)->one();
        if ($submission instanceof Submission) {
            Plugin::getInstance()->getInbox()->log($action, $submission, null, Inbox::SOURCE_SITE, [
                'amount' => self::amountText($payment),
                'provider' => $this->label((string)$payment['gateway']),
            ]);
        }
    }

    private function stateOfSubmission(mixed $submissionId, string $state): void
    {
        if ($submissionId !== null) {
            Db::update(Table::SUBMISSIONS, ['paymentState' => $state], ['id' => (int)$submissionId], [], false);
        }
    }

    /**
     * @param array<string, mixed> $payment
     */
    private function successMessage(Form $form, array $payment): string
    {
        [$submission, $document, $values, $site] = $this->submissionContext($form, $payment);
        if ($submission === null) {
            return Craft::t('quick-forms', 'Thank you. We’ve received your answers.');
        }
        [$message] = Plugin::getInstance()->getSubmit()->destination($document, $values, $site, $submission);

        return (string)($message ?? Craft::t('quick-forms', 'Thank you. We’ve received your answers.'));
    }

    /**
     * @param array<string, mixed> $payment
     */
    private function formOf(array $payment): ?Form
    {
        return $payment['formId'] !== null ? Plugin::getInstance()->getForms()->getById((int)$payment['formId']) : null;
    }

    /**
     * The submission of a payment, with the form as it was sent, its answers that count, and its site.
     *
     * @param array<string, mixed> $payment
     * @return array{0: Submission|null, 1: array<string, mixed>, 2: array<string, mixed>, 3: Site}
     */
    private function submissionContext(Form $form, array $payment): array
    {
        $plugin = Plugin::getInstance();
        $submission = $payment['submissionId'] !== null ? Submission::find()->id((int)$payment['submissionId'])->status(null)->one() : null;
        $site = ($payment['siteId'] !== null ? Craft::$app->getSites()->getSiteById((int)$payment['siteId']) : null) ?? Craft::$app->getSites()->getCurrentSite();
        if (!$submission instanceof Submission) {
            return [null, $form->document, [], $site];
        }
        $document = $plugin->getDocuments()->normalize($plugin->getForms()->versionDocument($form, (int)$submission->formVersion) ?? $form->document);

        return [$submission, $document, $plugin->getLogic()->resolve($document, $submission->getAnswers())['values'], $site];
    }

    /**
     * An action's URL on a site, for visitors and providers: never the control panel's.
     *
     * @param array<string, scalar> $params
     */
    private function actionUrl(string $action, array $params, ?int $siteId): string
    {
        return UrlHelper::siteUrl(Compat::actionTrigger() . "/$action", $params, null, $siteId);
    }

    /**
     * The page a form was sent from, on the site's own host; else the site's home page.
     */
    private function pageUrl(string $url, Site $site): string
    {
        $home = (string)($site->getBaseUrl() ?? UrlHelper::siteUrl('', null, null, $site->id));
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || !in_array(strtolower($host), [strtolower((string)parse_url($home, PHP_URL_HOST)), strtolower((string)parse_url(UrlHelper::siteUrl(''), PHP_URL_HOST))], true)) {
            return $home;
        }
        // Without an earlier visit's result.
        $url = (string)preg_replace('/([?&])qf-payment=[^&#]*&?/', '$1', $url);

        return mb_substr(rtrim($url, '?&'), 0, 2000);
    }

    private function signature(string $uid, int $expires): string
    {
        return hash_hmac('sha256', "payment|$uid|$expires", Compat::siteSecret());
    }
}
