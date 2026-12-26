<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * A number, with an optional range and step.
 */
class Number extends FieldType
{
    public static function type(): string
    {
        return 'number';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Number');
    }

    public static function settings(): array
    {
        $bound = ['type' => 'number', 'nullable' => true, 'default' => null, 'min' => -1e15, 'max' => 1e15];

        return [
            'placeholder' => ['type' => 'string', 'max' => 255, 'default' => '', 'translatable' => true],
            'default' => $bound,
            'min' => $bound,
            'max' => $bound,
            'step' => ['type' => 'number', 'min' => 0.000001, 'max' => 1e9, 'default' => 1],
            'prefix' => ['type' => 'string', 'max' => 20, 'default' => '', 'translatable' => true],
            'suffix' => ['type' => 'string', 'max' => 20, 'default' => '', 'translatable' => true],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        $errors = [];
        if ($settings['min'] !== null && $settings['max'] !== null && $settings['min'] > $settings['max']) {
            $errors['max'] = Craft::t('quick-forms', 'The highest must be at least the lowest.');
        }
        if ($settings['default'] !== null && (($settings['min'] !== null && $settings['default'] < $settings['min']) || ($settings['max'] !== null && $settings['default'] > $settings['max']))) {
            $errors['default'] = Craft::t('quick-forms', 'The default must be between the lowest and the highest.');
        }

        return $errors;
    }
}
