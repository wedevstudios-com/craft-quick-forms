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
}
