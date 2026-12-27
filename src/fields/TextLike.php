<?php

namespace wedevstudios\quickforms\fields;

/**
 * What one-line text inputs share.
 */
abstract class TextLike extends FieldType
{
    /** The values of HTML's `autocomplete` that a form field can ask for. */
    public const AUTOCOMPLETE = [
        '', 'off', 'name', 'honorific-prefix', 'given-name', 'additional-name', 'family-name', 'honorific-suffix', 'nickname',
        'organization', 'organization-title', 'street-address', 'address-line1', 'address-line2', 'address-line3',
        'address-level1', 'address-level2', 'postal-code', 'country', 'country-name', 'email', 'tel', 'url', 'bday',
        'language', 'username', 'transaction-amount',
    ];

    public static function settings(): array
    {
        return [
            'placeholder' => ['type' => 'string', 'max' => 255, 'default' => '', 'translatable' => true],
            'default' => ['type' => 'string', 'max' => 1000, 'default' => ''],
            'autocomplete' => ['type' => 'enum', 'values' => self::AUTOCOMPLETE, 'default' => static::defaultAutocomplete()],
            'encrypt' => ['type' => 'bool', 'default' => false],
        ];
    }

    protected static function defaultAutocomplete(): string
    {
        return '';
    }

    /** The input's `type`. */
    protected static function inputType(): string
    {
        return 'text';
    }

    /** The longest answer the type takes, whatever its settings say. */
    protected static function maxLength(): int
    {
        return 1000;
    }

    public function defaultValue(): mixed
    {
        return self::cleanText($this->setting('default'));
    }

    public function normalizeValue(mixed $raw): mixed
    {
        return self::cleanText($raw);
    }

    public function inputAttributes(): array
    {
        return [
            'type' => static::inputType(),
            'placeholder' => $this->setting('placeholder') ?: null,
            'autocomplete' => $this->setting('autocomplete') ?: null,
            'maxlength' => static::maxLength(),
            // What people type runs in its own direction, such as Arabic in an English form.
            'dir' => 'auto',
        ];
    }

    protected function checkValue(mixed $value): array
    {
        return $this->lengthErrors((string)$value, null, static::maxLength());
    }
}
