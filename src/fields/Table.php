<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * Rows of short answers in columns, such as items and quantities. Its fields are the columns.
 */
class Table extends Composite
{
    public static function type(): string
    {
        return 'table';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Table');
    }

    public static function subFieldTypes(): array
    {
        return ['text', 'email', 'number', 'phone', 'website', 'date', 'dropdown'];
    }

    public static function inputTemplate(): string
    {
        return 'table';
    }
}
