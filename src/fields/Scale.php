<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * A rating or an opinion scale: one whole number from a short range, such as 1 to 5 stars or 0 to 10, shown as
 * radio buttons with words for the two ends.
 */
class Scale extends FieldType
{
    public static function type(): string
    {
        return 'scale';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Rating or scale');
    }

    public static function group(): string
    {
        return 'choice';
    }

    public static function valueKind(): string
    {
        return 'number';
    }

    public static function settings(): array
    {
        return [
            'from' => ['type' => 'int', 'min' => 0, 'max' => 1, 'default' => 1],
            'to' => ['type' => 'int', 'min' => 2, 'max' => 10, 'default' => 5],
            'style' => ['type' => 'enum', 'values' => ['numbers', 'stars'], 'default' => 'numbers'],
            'lowLabel' => ['type' => 'string', 'max' => 100, 'default' => '', 'translatable' => true],
            'highLabel' => ['type' => 'string', 'max' => 100, 'default' => '', 'translatable' => true],
        ];
    }

    public static function inputTemplate(): string
    {
        return 'scale';
    }

    public static function isGroup(): bool
    {
        return true;
    }

    /**
     * The numbers to choose from.
     *
     * @return int[]
     */
    public function points(): array
    {
        return range((int)($this->setting('from') ?? 1), (int)($this->setting('to') ?? 5));
    }

    public function defaultValue(): mixed
    {
        return null;
    }

    public function normalizeValue(mixed $raw): mixed
    {
        if (is_int($raw)) {
            return $raw;
        }
        $text = self::cleanText($raw);
        if ($text === null) {
            return null;
        }

        return preg_match('/^\d{1,2}$/', $text) === 1 ? (int)$text : $text;
    }

    public function valueAsText(mixed $value): string
    {
        if (!is_int($value)) {
            return parent::valueAsText($value);
        }

        return $this->setting('style') === 'stars'
            ? Craft::t('quick-forms', '{value} of {max} stars', ['value' => $value, 'max' => $this->setting('to')])
            : Craft::t('quick-forms', '{value} on a scale of {from} to {to}', ['value' => $value, 'from' => $this->setting('from'), 'to' => $this->setting('to')]);
    }

    public function inputAttributes(): array
    {
        return ['type' => 'radio'];
    }

    protected function requiredMessage(): string
    {
        return Craft::t('quick-forms', 'Choose an answer for “{label}”.', ['label' => $this->label()]);
    }

    protected function checkValue(mixed $value): array
    {
        if (!is_int($value) || !in_array($value, $this->points(), true)) {
            return [Craft::t('quick-forms', 'Choose one of the numbers for “{label}”.', ['label' => $this->label()])];
        }

        return [];
    }
}
