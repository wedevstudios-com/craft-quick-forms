<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * One choice from buttons that are all shown.
 */
class Radios extends ChoiceField
{
    public static function type(): string
    {
        return 'radios';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Radio buttons');
    }

    public static function settings(): array
    {
        return [
            ...parent::settings(),
            'layout' => ['type' => 'enum', 'values' => ['vertical', 'horizontal'], 'default' => 'vertical'],
        ];
    }

    public static function inputTemplate(): string
    {
        return 'choices';
    }

    public static function isGroup(): bool
    {
        return true;
    }

    public function inputAttributes(): array
    {
        return ['type' => 'radio'];
    }
}
