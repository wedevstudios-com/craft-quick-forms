<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * A box to tick to agree to something, such as how the answers are used. It is never ticked at first.
 */
class Consent extends FieldType
{
    public static function type(): string
    {
        return 'consent';
    }

    public static function valueKind(): string
    {
        return 'bool';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Consent');
    }

    public static function group(): string
    {
        return 'choice';
    }

    public static function settings(): array
    {
        return [
            'text' => ['type' => 'text', 'max' => 2000, 'default' => Craft::t('quick-forms', 'I agree to how my answers are used, as the privacy notice says.'), 'translatable' => true],
            'noticeVersion' => ['type' => 'string', 'max' => 50, 'default' => ''],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        return trim($settings['text']) === '' ? ['text' => Craft::t('quick-forms', 'Say what people agree to.')] : [];
    }

    public static function inputTemplate(): string
    {
        return 'consent';
    }

    public static function isGroup(): bool
    {
        return true;
    }

    public function defaultValue(): mixed
    {
        return false;
    }

    /** Ticked or not. */
    public function normalizeValue(mixed $raw): mixed
    {
        return in_array($raw, ['1', 'on', 'yes', 'true', 1, true], true);
    }

    public function inputAttributes(): array
    {
        return ['type' => 'checkbox'];
    }

    protected function requiredMessage(): string
    {
        return Craft::t('quick-forms', 'Tick the box for “{label}” to continue.', ['label' => $this->label()]);
    }
}
