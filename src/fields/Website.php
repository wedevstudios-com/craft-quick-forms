<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * A web address.
 */
class Website extends TextLike
{
    public static function type(): string
    {
        return 'website';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Website');
    }

    protected static function defaultAutocomplete(): string
    {
        return 'url';
    }
}
