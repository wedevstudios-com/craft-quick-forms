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

    /**
     * The values of the field's choices.
     *
     * @return string[]
     */
    public function optionValues(): array
    {
        return array_map(static fn(array $option): string => (string)$option['value'], $this->setting('options') ?? []);
    }

    public function defaultValue(): mixed
    {
        $selected = array_values(array_map(
            static fn(array $option): string => (string)$option['value'],
            array_filter($this->setting('options') ?? [], static fn(array $option): bool => (bool)$option['selected']),
        ));
        if (static::allowsMany()) {
            return $selected === [] ? null : $selected;
        }

        return $selected[0] ?? null;
    }

    public static function valueKind(): string
    {
        return static::allowsMany() ? 'list' : 'choice';
    }

    public function normalizeValue(mixed $raw): mixed
    {
        if (static::allowsMany()) {
            $items = is_array($raw) ? $raw : [$raw];
            $chosen = [];
            foreach ($items as $item) {
                $item = self::cleanText($item);
                if ($item !== null && !in_array($item, $chosen, true)) {
                    $chosen[] = $item;
                }
            }
            if ($chosen === []) {
                return null;
            }
            // In the order of the choices; anything else at the end, for validation to report.
            $order = array_flip($this->optionValues());
            usort($chosen, static fn(string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

            return array_slice($chosen, 0, 1000);
        }

        return self::cleanText($raw);
    }

    protected function requiredMessage(): string
    {
        return Craft::t('quick-forms', 'Choose an answer for “{label}”.', ['label' => $this->label()]);
    }

    protected function checkValue(mixed $value): array
    {
        $values = $this->optionValues();
        foreach (is_array($value) ? $value : [$value] as $item) {
            if (!in_array($item, $values, true)) {
                return [Craft::t('quick-forms', 'Choose one of the answers listed for “{label}”.', ['label' => $this->label()])];
            }
        }

        return [];
    }
}
