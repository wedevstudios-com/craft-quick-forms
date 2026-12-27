<?php

namespace wedevstudios\quickforms\errors;

use Craft;
use RuntimeException;
use Throwable;

/**
 * Nothing came from the AI service, with a reason that code can act on.
 */
class AiException extends RuntimeException
{
    /** No admin has turned AI on. */
    public const OFF = 'off';
    /** The provider, its key or the model isn't set. */
    public const SETUP = 'setup';
    /** The service doesn't accept the key. */
    public const KEY = 'key';
    /** The service doesn't know the model, or the model can't do this. */
    public const MODEL = 'model';
    /** The account has no money left, or the service gets too many requests. */
    public const QUOTA = 'quota';
    public const BUSY = 'busy';
    /** The user or the site had as many answers as the settings allow. */
    public const USER_LIMIT = 'user-limit';
    public const SITE_LIMIT = 'site-limit';
    /** There's nothing it may send: no description, or no field on the form's allow-list. */
    public const NOTHING = 'nothing';
    /** Fewer people answered than a summary needs. */
    public const FEW = 'few';
    /** The file isn't one the service can read. */
    public const FILE = 'file';
    /** The service won't do it. */
    public const REFUSED = 'refused';
    /** What came back can't be used. */
    public const UNUSABLE = 'unusable';
    public const OTHER = 'other';

    /** Nothing came back, so it doesn't count against the limits. */
    public const FREE = [self::SETUP, self::KEY, self::MODEL, self::QUOTA, self::BUSY];

    public function __construct(public readonly string $reason, string $message = '', ?Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : "No answer from AI: $reason", 0, $previous);
    }

    /**
     * What happened and what to do about it.
     */
    public static function explain(string $reason): string
    {
        return match ($reason) {
            self::OFF => Craft::t('quick-forms', 'AI is off. An admin can turn it on in the Quick Forms settings.'),
            self::SETUP => Craft::t('quick-forms', 'No AI provider is set up yet.'),
            self::KEY => Craft::t('quick-forms', 'The AI provider doesn’t accept the key.'),
            self::MODEL => Craft::t('quick-forms', 'The AI provider can’t do this with the chosen model.'),
            self::QUOTA => Craft::t('quick-forms', 'The account with the AI provider has nothing left to spend.'),
            self::BUSY => Craft::t('quick-forms', 'The AI provider can’t be reached or has too much to do. Try again in a moment.'),
            self::USER_LIMIT => Craft::t('quick-forms', 'You’ve reached today’s limit for AI.'),
            self::SITE_LIMIT => Craft::t('quick-forms', 'This site has reached this month’s limit for AI.'),
            self::NOTHING => Craft::t('quick-forms', 'There’s nothing to send. Answers go to AI only from fields on the form’s list for AI.'),
            self::FEW => Craft::t('quick-forms', 'Not enough people have answered yet for a summary.'),
            self::FILE => Craft::t('quick-forms', 'The AI provider can’t read this file. Use a PNG, JPEG or WebP image, or a PDF where the provider reads PDFs, of 10 MB at most.'),
            self::REFUSED => Craft::t('quick-forms', 'The AI provider didn’t want to do this.'),
            self::UNUSABLE => Craft::t('quick-forms', 'The AI provider’s answer couldn’t be used. Try again, or ask in other words.'),
            default => Craft::t('quick-forms', 'The AI provider gave no usable answer. The details are in Craft’s log.'),
        };
    }
}
