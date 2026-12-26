<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * Any number of choices from a list.
 */
class Checkboxes extends ChoiceField
{
    public static function type(): string
    {
        return 'checkboxes';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Checkboxes');
    }

    public static function allowsMany(): bool
    {
        return true;
    }

    public static function settings(): array
    {
        return [
            ...parent::settings(),
            'layout' => ['type' => 'enum', 'values' => ['vertical', 'horizontal'], 'default' => 'vertical'],
            'minChoices' => ['type' => 'int', 'min' => 1, 'max' => 1000, 'nullable' => true, 'default' => null],
            'maxChoices' => ['type' => 'int', 'min' => 1, 'max' => 1000, 'nullable' => true, 'default' => null],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        if ($settings['minChoices'] !== null && $settings['maxChoices'] !== null && $settings['minChoices'] > $settings['maxChoices']) {
            return ['maxChoices' => Craft::t('quick-forms', 'The most must be at least the fewest.')];
        }

        return parent::validateSettings($settings);
    }

    public static function inputTemplate(): string
    {
        return 'choices';
    }

    public static function isGroup(): bool
    {
        return true;
    }

    public function inputAttributes(): array
    {
        return ['type' => 'checkbox'];
    }

    protected function checkValue(mixed $value): array
    {
        $errors = parent::checkValue($value);
        if ($errors !== []) {
            return $errors;
        }
        $count = count((array)$value);
        $min = $this->setting('minChoices');
        $max = $this->setting('maxChoices');
        if ($min !== null && $count < $min) {
            return [Craft::t('quick-forms', 'Choose at least {min, plural, one{# answer} other{# answers}} for “{label}”.', ['label' => $this->label(), 'min' => $min])];
        }
        if ($max !== null && $count > $max) {
            return [Craft::t('quick-forms', 'Choose at most {max, plural, one{# answer} other{# answers}} for “{label}”.', ['label' => $this->label(), 'max' => $max])];
        }

        return [];
    }
}
