<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * One type of field. Each type says which settings it has, how they're checked, and how its value reads as text.
 * Later phases add its rendering, value checks, condition operators and export format here.
 *
 * Settings that every field has (`uid`, `handle`, `label`, `instructions`, `required`, `hideLabel`) are described
 * in {@see self::COMMON}; a type's own are in `settings()`.
 */
abstract class FieldType
{
    /** What every field has, apart from `uid`, `type`, `handle` and `settings`. */
    public const COMMON = [
        'label' => ['type' => 'string', 'max' => 255, 'translatable' => true],
        'instructions' => ['type' => 'text', 'max' => 1000, 'default' => '', 'translatable' => true],
        'required' => ['type' => 'bool', 'default' => false],
        'hideLabel' => ['type' => 'bool', 'default' => false],
    ];

    /**
     * @param array<string, mixed> $field The field as it is in the form document
     */
    public function __construct(public readonly array $field)
    {
    }

    /** The type's name in form documents, such as `text`. */
    abstract public static function type(): string;

    /** The type's name for people. */
    abstract public static function displayName(): string;

    /** Where the builder lists it: `basic`, `choice`, `advanced` or `layout`. */
    public static function group(): string
    {
        return 'basic';
    }

    /** Whether people answer it. Headings and text blocks don't. */
    public static function hasValue(): bool
    {
        return true;
    }

    /**
     * The type's own settings, described for {@see \wedevstudios\quickforms\helpers\Schema}.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function settings(): array
    {
        return [];
    }

    /**
     * Checks that look at more than one setting, after each was checked on its own.
     *
     * @param array<string, mixed> $settings Complete and of the right types
     * @return array<string, string> Messages by setting name
     */
    public static function validateSettings(array $settings): array
    {
        return [];
    }

    /**
     * An answer as plain text, for placeholders and summaries.
     */
    public function valueAsText(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? Craft::t('quick-forms', 'Yes') : Craft::t('quick-forms', 'No'),
            is_array($value) => implode(', ', array_map(fn($item) => $this->valueAsText($item), $value)),
            $value instanceof \DateTime => Craft::$app->getFormatter()->asDate($value, 'short'),
            is_scalar($value) => (string)$value,
            default => '',
        };
    }

    /** One of the field's own settings, or its default. */
    protected function setting(string $name): mixed
    {
        return $this->field['settings'][$name] ?? static::settings()[$name]['default'] ?? null;
    }
}
