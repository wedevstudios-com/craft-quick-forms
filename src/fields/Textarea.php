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
        ];
    }
}
