<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * One choice from a list that opens.
 */
class Dropdown extends ChoiceField
{
    public static function type(): string
    {
        return 'dropdown';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Dropdown');
    }

    public static function settings(): array
    {
        return [
            ...parent::settings(),
            'placeholder' => ['type' => 'string', 'max' => 255, 'default' => '', 'translatable' => true],
        ];
    }

    public static function inputTemplate(): string
    {
        return 'select';
    }
}
