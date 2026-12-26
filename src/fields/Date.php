<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * A date, with an optional earliest and latest.
 */
class Date extends FieldType
{
    public static function type(): string
    {
        return 'date';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Date');
    }

    public static function settings(): array
    {
        return [
            'default' => ['type' => 'date', 'default' => ''],
            'min' => ['type' => 'date', 'default' => ''],
            'max' => ['type' => 'date', 'default' => ''],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        if ($settings['min'] !== '' && $settings['max'] !== '' && $settings['min'] > $settings['max']) {
            return ['max' => Craft::t('quick-forms', 'The latest must be on or after the earliest.')];
        }

        return [];
    }
}
