<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * A date, with an optional earliest and latest.
 */
class Date extends FieldType
{
    public static function type(): string
    {
        return 'date';
    }

    public static function valueKind(): string
    {
        return 'date';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Date');
    }

    public static function settings(): array
    {
        return [
            'default' => ['type' => 'date', 'default' => ''],
            'min' => ['type' => 'date', 'default' => ''],
            'max' => ['type' => 'date', 'default' => ''],
            'encrypt' => ['type' => 'bool', 'default' => false],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        if ($settings['min'] !== '' && $settings['max'] !== '' && $settings['min'] > $settings['max']) {
            return ['max' => Craft::t('quick-forms', 'The latest must be on or after the earliest.')];
        }

        return [];
    }

    public function defaultValue(): mixed
    {
        return $this->setting('default') ?: null;
    }

    /** A date as `YYYY-MM-DD`, which is what browsers send; anything else stays as typed. */
    public function normalizeValue(mixed $raw): mixed
    {
        return self::cleanText($raw);
    }

    public function inputAttributes(): array
    {
        return [
            'type' => 'date',
            'min' => $this->setting('min') ?: null,
            'max' => $this->setting('max') ?: null,
        ];
    }

    protected function checkValue(mixed $value): array
    {
        $label = ['label' => $this->label()];
        $value = (string)$value;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return [Craft::t('quick-forms', 'Enter a real date for “{label}”.', $label)];
        }
        $min = (string)$this->setting('min');
        $max = (string)$this->setting('max');
        if ($min !== '' && $value < $min) {
            return [Craft::t('quick-forms', '“{label}” must be on or after {date}.', $label + ['date' => self::format($min)])];
        }
        if ($max !== '' && $value > $max) {
            return [Craft::t('quick-forms', '“{label}” must be on or before {date}.', $label + ['date' => self::format($max)])];
        }

        return [];
    }

    private static function format(string $date): string
    {
        return Craft::$app->getFormatter()->asDate($date, 'long');
    }
}
