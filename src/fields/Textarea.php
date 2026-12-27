<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * Text of several lines.
 */
class Textarea extends FieldType
{
    public static function type(): string
    {
        return 'textarea';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Paragraph text');
    }

    public static function settings(): array
    {
        return [
            'placeholder' => ['type' => 'string', 'max' => 255, 'default' => '', 'translatable' => true],
            'default' => ['type' => 'text', 'max' => 10000, 'default' => ''],
            'rows' => ['type' => 'int', 'min' => 2, 'max' => 30, 'default' => 5],
            'maxLength' => ['type' => 'int', 'min' => 1, 'max' => 100000, 'nullable' => true, 'default' => null],
            'encrypt' => ['type' => 'bool', 'default' => false],
        ];
    }

    /** The longest answer the type takes, whatever its settings say. */
    public const MAX_LENGTH = 100000;

    public static function inputTemplate(): string
    {
        return 'textarea';
    }

    public function defaultValue(): mixed
    {
        return self::cleanText($this->setting('default'), true);
    }

    public function normalizeValue(mixed $raw): mixed
    {
        return self::cleanText($raw, true);
    }

    public function inputAttributes(): array
    {
        return [
            'rows' => $this->setting('rows'),
            'placeholder' => $this->setting('placeholder') ?: null,
            'maxlength' => $this->setting('maxLength'),
            'dir' => 'auto',
        ];
    }

    protected function checkValue(mixed $value): array
    {
        return $this->lengthErrors((string)$value, null, $this->setting('maxLength') ?? self::MAX_LENGTH);
    }
}
