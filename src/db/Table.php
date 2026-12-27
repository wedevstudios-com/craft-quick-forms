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
    public const DRAFTS = '{{%quickforms_drafts}}';
    public const FUNNEL = '{{%quickforms_funnel}}';
    public const UPLOADS = '{{%quickforms_uploads}}';
    public const EMAILS = '{{%quickforms_emails}}';
    public const NOTES = '{{%quickforms_notes}}';
    public const ACTIVITY = '{{%quickforms_activity}}';
    public const EXPORT_PROFILES = '{{%quickforms_exportprofiles}}';
    public const EXPORTS = '{{%quickforms_exports}}';
    public const DELIVERIES = '{{%quickforms_deliveries}}';
    public const INTEGRATION_STATE = '{{%quickforms_integrationstate}}';
    public const PAYMENTS = '{{%quickforms_payments}}';
    public const PAYMENT_EVENTS = '{{%quickforms_paymentevents}}';
    public const PEOPLE = '{{%quickforms_people}}';
    public const CONSENTS = '{{%quickforms_consents}}';
    public const ALERTS = '{{%quickforms_alerts}}';
    public const STATE = '{{%quickforms_state}}';
    public const AI_USAGE = '{{%quickforms_aiusage}}';
    public const IMPORTS = '{{%quickforms_imports}}';

    /**
     * Every table the plugin makes, in the order they can be dropped.
     *
     * @return string[]
     */
    public static function all(): array
    {
        return [
            self::IMPORTS,
            self::AI_USAGE,
            self::STATE,
            self::ALERTS,
            self::CONSENTS,
            self::PEOPLE,
            self::PAYMENT_EVENTS,
            self::PAYMENTS,
            self::INTEGRATION_STATE,
            self::DELIVERIES,
            self::EXPORTS,
            self::EXPORT_PROFILES,
            self::ACTIVITY,
            self::NOTES,
            self::EMAILS,
            self::UPLOADS,
            self::FUNNEL,
            self::DRAFTS,
            self::SPAM,
            self::SUBMISSIONS,
            self::TRANSLATIONS,
            self::FORM_VERSIONS,
            self::FORMS,
        ];
    }
}
