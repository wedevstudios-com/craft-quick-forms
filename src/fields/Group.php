<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * Fields that belong together, such as the parts of an address, shown together under one label.
 */
class Group extends Composite
{
    public static function type(): string
    {
        return 'group';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Group');
    }

    public static function valueKind(): string
    {
        return 'group';
    }

    public static function hasItems(): bool
    {
        return false;
    }

    /** Its fields are required or not; the group itself isn't. */
    public static function canBeRequired(): bool
    {
        return false;
    }

    public static function inputTemplate(): string
    {
        return 'group';
    }
}
