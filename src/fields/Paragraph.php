<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * Text between fields, such as an explanation. Plain text: line breaks are kept and nothing is markup.
 */
class Paragraph extends FieldType
{
    public static function type(): string
    {
        return 'paragraph';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Text block');
    }

    public static function group(): string
    {
        return 'layout';
    }

    public static function hasValue(): bool
    {
        return false;
    }

    public static function settings(): array
    {
        return [
            'text' => ['type' => 'text', 'max' => 10000, 'default' => '', 'translatable' => true],
        ];
    }

    public static function inputTemplate(): string
    {
        return 'paragraph';
    }
}
