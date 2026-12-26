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

    /** The theme forms use unless a template asks for another: `plain`, `tailwind` or `bootstrap`. */
    public string $theme = 'plain';

    /** Whether the plain theme brings its own stylesheet. Off for sites that style the `qf-` classes themselves. */
    public bool $includeCss = true;

    protected function defineRules(): array
    {
        return [
            [['defaultRetentionDays'], 'integer', 'min' => 1, 'max' => 3650],
            [['storeIpAddresses', 'includeCss'], 'boolean'],
            [['theme'], 'in', 'range' => ['plain', 'tailwind', 'bootstrap']],
        ];
    }
}
