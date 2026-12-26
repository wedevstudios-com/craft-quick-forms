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
        ];
    }

    protected static function defaultAutocomplete(): string
    {
        return '';
    }
}
