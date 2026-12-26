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

    protected static function inputType(): string
    {
        return 'url';
    }

    protected static function maxLength(): int
    {
        return 2048;
    }

    public function inputAttributes(): array
    {
        return [...parent::inputAttributes(), 'spellcheck' => 'false'];
    }

    /** A web address typed without `https://` gets it. */
    public function normalizeValue(mixed $raw): mixed
    {
        $value = self::cleanText($raw);
        if ($value !== null && preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) !== 1 && preg_match('/^[^\s\/]+\.[^\s\/]+/', $value) === 1) {
            $value = "https://$value";
        }

        return $value;
    }

    protected function checkValue(mixed $value): array
    {
        $value = (string)$value;
        $scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME));
        if (mb_strlen($value) > static::maxLength() || !in_array($scheme, ['http', 'https'], true) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return [Craft::t('quick-forms', 'Enter a web address for “{label}”, like https://example.com.', ['label' => $this->label()])];
        }

        return [];
    }
}
