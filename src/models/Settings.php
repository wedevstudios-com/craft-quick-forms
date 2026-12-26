<?php

namespace wedevstudios\quickforms\models;

use craft\base\Model;

/**
 * Quick Forms' settings, kept in project config under `plugins.quick-forms.settings`. A site can fix any of
 * them in `config/quick-forms.php` (`config/craft/quick-forms.php` on Craft 6).
 */
final class Settings extends Model
{
    /** How long submissions are kept by default, in days. Every form gets its own period when it's created. */
    public int $defaultRetentionDays = 365;

    /** Whether submissions record the visitor's IP address. Off by default: an IP address is personal data. */
    public bool $storeIpAddresses = false;

    protected function defineRules(): array
    {
        return [
            [['defaultRetentionDays'], 'integer', 'min' => 1, 'max' => 3650],
            [['storeIpAddresses'], 'boolean'],
        ];
    }
}
