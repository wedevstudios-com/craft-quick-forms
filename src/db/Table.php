<?php

namespace wedevstudios\quickforms\db;

/**
 * The plugin's table names.
 */
final class Table
{
    public const FORMS = '{{%quickforms_forms}}';
    public const FORM_VERSIONS = '{{%quickforms_formversions}}';
    public const TRANSLATIONS = '{{%quickforms_translations}}';
    public const SUBMISSIONS = '{{%quickforms_submissions}}';
    public const SPAM = '{{%quickforms_spam}}';

    /**
     * Every table the plugin makes, in the order they can be dropped.
     *
     * @return string[]
     */
    public static function all(): array
    {
        return [
            self::SPAM,
            self::SUBMISSIONS,
            self::TRANSLATIONS,
            self::FORM_VERSIONS,
            self::FORMS,
        ];
    }
}
