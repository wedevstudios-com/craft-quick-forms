<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * A phone number, with the country it's most likely from.
 */
class Phone extends TextLike
{
    public static function type(): string
    {
        return 'phone';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Phone');
    }

    public static function settings(): array
    {
        return [
            ...parent::settings(),
            // ISO 3166-1 alpha-2, for numbers written without their country code.
            'country' => ['type' => 'string', 'max' => 2, 'default' => ''],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        if ($settings['country'] !== '' && preg_match('/^[A-Z]{2}$/', $settings['country']) !== 1) {
            return ['country' => Craft::t('quick-forms', 'This must be a country code of two capital letters, such as GB.')];
        }

        return [];
    }

    protected static function defaultAutocomplete(): string
    {
        return 'tel';
    }

    protected static function inputType(): string
    {
        return 'tel';
    }

    protected static function maxLength(): int
    {
        return 40;
    }

    protected function checkValue(mixed $value): array
    {
        $value = (string)$value;
        $digits = strlen((string)preg_replace('/\D/', '', $value));
        if (preg_match('/^\+?[0-9 ().\/-]+$/', $value) !== 1 || $digits < 4 || $digits > 20 || mb_strlen($value) > static::maxLength()) {
            return [Craft::t('quick-forms', 'Enter a phone number for “{label}”, using numbers, spaces and + ( ) - only.', ['label' => $this->label()])];
        }

        return [];
    }
}
