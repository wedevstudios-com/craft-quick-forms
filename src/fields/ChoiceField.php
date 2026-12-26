<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * What fields with a list of choices share.
 */
abstract class ChoiceField extends FieldType
{
    public static function group(): string
    {
        return 'choice';
    }

    public static function settings(): array
    {
        return [
            'options' => ['type' => 'options', 'max' => 1000, 'default' => [
                ['label' => Craft::t('quick-forms', 'Option 1'), 'value' => 'option1', 'selected' => false],
                ['label' => Craft::t('quick-forms', 'Option 2'), 'value' => 'option2', 'selected' => false],
            ]],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        if (!static::allowsMany() && count(array_filter($settings['options'], static fn(array $option): bool => $option['selected'])) > 1) {
            return ['options' => Craft::t('quick-forms', 'Only one choice can be chosen at first.')];
        }

        return [];
    }

    /** Whether more than one choice can be chosen. */
    public static function allowsMany(): bool
    {
        return false;
    }

    /** A choice's label instead of its value. */
    public function valueAsText(mixed $value): string
    {
        $labels = array_column($this->setting('options') ?? [], 'label', 'value');
        $values = is_array($value) ? $value : [$value];

        return implode(', ', array_map(static fn($item) => is_scalar($item) ? (string)($labels[(string)$item] ?? $item) : '', array_filter($values, static fn($item) => $item !== null && $item !== '')));
    }
}
