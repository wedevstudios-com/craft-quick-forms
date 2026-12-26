<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * An email address.
 */
class Email extends TextLike
{
    public static function type(): string
    {
        return 'email';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Email');
    }

    protected static function defaultAutocomplete(): string
    {
        return 'email';
    }
}
