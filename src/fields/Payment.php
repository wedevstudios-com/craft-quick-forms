<?php

namespace wedevstudios\quickforms\fields;

use Craft;
use wedevstudios\quickforms\helpers\Money;
use wedevstudios\quickforms\Plugin;

/**
 * A payment the form takes when it's sent, on a provider's own page: Stripe, PayPal, Mollie or Square. The amount
 * is fixed, or what another field comes to (a number visitors type, a choice, or a calculation), and is always
 * worked out on the server. Visitors answer nothing here; the field shows what they'll pay and where.
 *
 * A form has one at most, at the top level, and only forms that keep their submissions take payments
 * ({@see \wedevstudios\quickforms\services\Payments::check()}).
 */
class Payment extends FieldType
{
    /** The kinds of field an amount can come from. */
    public const AMOUNT_TYPES = ['number', 'calculation', 'dropdown', 'radios'];

    public const INTERVALS = ['', 'week', 'month', 'year'];

    public static function type(): string
    {
        return 'payment';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Payment');
    }

    public static function group(): string
    {
        return 'advanced';
    }

    public static function hasValue(): bool
    {
        return false;
    }

    public static function settings(): array
    {
        return [
            'gateway' => ['type' => 'enum', 'values' => ['stripe', 'paypal', 'mollie', 'square'], 'default' => 'stripe'],
            'currency' => ['type' => 'string', 'max' => 3, 'default' => 'USD'],
            'amountFrom' => ['type' => 'enum', 'values' => ['fixed', 'field'], 'default' => 'fixed'],
            'amount' => ['type' => 'string', 'max' => 20, 'default' => ''],
            'amountField' => ['type' => 'uid', 'nullable' => true, 'default' => null],
            'minAmount' => ['type' => 'string', 'max' => 20, 'default' => ''],
            'maxAmount' => ['type' => 'string', 'max' => 20, 'default' => ''],
            'description' => ['type' => 'string', 'max' => 250, 'default' => '', 'translatable' => true],
            'repeats' => ['type' => 'enum', 'values' => self::INTERVALS, 'default' => ''],
            'emailField' => ['type' => 'uid', 'nullable' => true, 'default' => null],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        $errors = [];
        $currency = (string)$settings['currency'];
        if (!Money::isCurrency($currency)) {
            $errors['currency'] = Craft::t('quick-forms', 'Give a three-letter currency code, such as EUR.');

            return $errors;
        }
        $digits = Money::digits($currency);
        if ($settings['amountFrom'] === 'fixed') {
            $amount = Money::toMinor((string)$settings['amount'], $digits);
            if ($amount === null || $amount <= 0) {
                $errors['amount'] = Craft::t('quick-forms', 'Give an amount above zero, such as 25 or 19.99.');
            }
        } elseif ($settings['amountField'] === null) {
            $errors['amountField'] = Craft::t('quick-forms', 'Choose the field the amount comes from.');
        }
        foreach (['minAmount', 'maxAmount'] as $name) {
            if ($settings[$name] !== '' && Money::toMinor((string)$settings[$name], $digits) === null) {
                $errors[$name] = Craft::t('quick-forms', 'Give an amount, such as 5 or 2.50, or leave it empty.');
            }
        }
        if (!isset($errors['minAmount'], $errors['maxAmount']) && $settings['minAmount'] !== '' && $settings['maxAmount'] !== ''
            && Money::toMinor((string)$settings['minAmount'], $digits) > Money::toMinor((string)$settings['maxAmount'], $digits)) {
            $errors['maxAmount'] = Craft::t('quick-forms', 'The highest amount can’t be below the lowest.');
        }
        if ($settings['repeats'] !== '' && $settings['gateway'] !== 'stripe') {
            $errors['repeats'] = Craft::t('quick-forms', 'Only Stripe takes payments that repeat.');
        }

        return $errors;
    }

    public static function inputTemplate(): string
    {
        return 'payment';
    }

    /**
     * What the form shows: the amount, or which field it comes from, how often, and where it's paid.
     *
     * @param array<string, mixed> $document
     * @return array{amount: string, note: string}
     */
    public function describe(array $document): array
    {
        $currency = (string)$this->setting('currency');
        $gateway = Plugin::getInstance()->getPayments()->label((string)$this->setting('gateway'));
        if ($this->setting('amountFrom') === 'fixed' && Money::isCurrency($currency)) {
            $minor = Money::toMinor((string)$this->setting('amount'), Money::digits($currency)) ?? 0;
            $amount = Money::format($minor, $currency);
        } else {
            $fields = Plugin::getInstance()->getDocuments()->fieldsOf($document);
            $from = $fields[(string)$this->setting('amountField')] ?? null;
            $amount = $from !== null
                ? Craft::t('quick-forms', 'The amount in “{label}”', ['label' => (string)($from['label'] ?: $from['handle'])])
                : '';
        }
        $amount = match ($this->setting('repeats')) {
            'week' => Craft::t('quick-forms', '{amount} every week', ['amount' => $amount]),
            'month' => Craft::t('quick-forms', '{amount} every month', ['amount' => $amount]),
            'year' => Craft::t('quick-forms', '{amount} every year', ['amount' => $amount]),
            default => $amount,
        };

        return [
            'amount' => $amount,
            'note' => Craft::t('quick-forms', 'You’ll pay on {provider}’s secure page once you send the form.', ['provider' => $gateway]),
        ];
    }
}
