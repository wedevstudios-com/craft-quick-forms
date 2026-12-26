<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * A heading between fields. Its label is the heading.
 */
class Heading extends FieldType
{
    public static function type(): string
    {
        return 'heading';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Heading');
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
            'level' => ['type' => 'int', 'min' => 2, 'max' => 4, 'default' => 2],
        ];
    }

    public static function inputTemplate(): string
    {
        return 'heading';
    }
}
