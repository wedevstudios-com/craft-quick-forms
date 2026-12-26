<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * The same fields as many times as a visitor needs, such as one set per guest. Required means at least one.
 */
class Repeater extends Composite
{
    public static function type(): string
    {
        return 'repeater';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Repeater');
    }

    public static function inputTemplate(): string
    {
        return 'repeater';
    }
}
