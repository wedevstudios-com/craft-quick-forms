<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * One line of text.
 */
class Text extends TextLike
{
    public static function type(): string
    {
        return 'text';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Text');
    }

    public static function settings(): array
    {
        return [
            ...parent::settings(),
            'minLength' => ['type' => 'int', 'min' => 1, 'max' => 10000, 'nullable' => true, 'default' => null],
            'maxLength' => ['type' => 'int', 'min' => 1, 'max' => 10000, 'nullable' => true, 'default' => null],
        ];
    }

    public function inputAttributes(): array
    {
        return [
            ...parent::inputAttributes(),
            'minlength' => $this->setting('minLength'),
            'maxlength' => $this->setting('maxLength') ?? static::maxLength(),
        ];
    }

    protected function checkValue(mixed $value): array
    {
        return $this->lengthErrors((string)$value, $this->setting('minLength'), $this->setting('maxLength') ?? static::maxLength());
    }

    public static function validateSettings(array $settings): array
    {
        if ($settings['minLength'] !== null && $settings['maxLength'] !== null && $settings['minLength'] > $settings['maxLength']) {
            return ['maxLength' => Craft::t('quick-forms', 'The longest must be at least the shortest.')];
        }

        return [];
    }
}
