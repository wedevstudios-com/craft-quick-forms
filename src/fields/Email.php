<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * An email address.
 */
class Email extends TextLike
{
    public static function type(): string
    {
        return 'email';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Email');
    }

    protected static function defaultAutocomplete(): string
    {
        return 'email';
    }

    protected static function inputType(): string
    {
        return 'email';
    }

    protected static function maxLength(): int
    {
        return 254;
    }

    public function inputAttributes(): array
    {
        return [...parent::inputAttributes(), 'spellcheck' => 'false'];
    }

    protected function checkValue(mixed $value): array
    {
        $value = (string)$value;
        // Domains in other scripts are checked as the DNS has them (exämple.com is xn--exmple-cua.com).
        $at = strrpos($value, '@');
        if ($at !== false && preg_match('/[^\x00-\x7F]/', substr($value, $at + 1)) === 1 && function_exists('idn_to_ascii')) {
            $domain = idn_to_ascii(substr($value, $at + 1), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $value = $domain !== false ? substr($value, 0, $at + 1) . $domain : $value;
        }
        if (mb_strlen($value) > static::maxLength() || filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            return [Craft::t('quick-forms', 'Enter an email address for “{label}”, like name@example.com.', ['label' => $this->label()])];
        }

        return [];
    }
}
