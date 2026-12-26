<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * A value that the form sends without showing it, such as where a visitor came from.
 */
class Hidden extends FieldType
{
    public static function type(): string
    {
        return 'hidden';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Hidden');
    }

    public static function group(): string
    {
        return 'advanced';
    }

    public static function settings(): array
    {
        return [
            'default' => ['type' => 'string', 'max' => 1000, 'default' => ''],
        ];
    }

    public static function inputTemplate(): string
    {
        return 'hidden';
    }

    public function defaultValue(): mixed
    {
        return self::cleanText($this->setting('default'));
    }

    public function inputAttributes(): array
    {
        return ['type' => 'hidden'];
    }

    /** A hidden field's answer is whatever the page put in it, such as a campaign code; it's kept as text. */
    public function normalizeValue(mixed $raw): mixed
    {
        return self::cleanText($raw);
    }

    protected function checkValue(mixed $value): array
    {
        return $this->lengthErrors((string)$value, null, 1000);
    }
}
