<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * One type of field. Each type says which settings it has and how they're checked, how an answer is cleaned up
 * and checked, how it's rendered, and how it reads as text. Later phases add condition operators and the export
 * format here.
 *
 * Settings that every field has (`uid`, `handle`, `label`, `instructions`, `required`, `hideLabel`, `prefill`) are
 * described in {@see self::COMMON}; a type's own are in `settings()`.
 */
abstract class FieldType
{
    /** What every field has, apart from `uid`, `type`, `handle` and `settings`. */
    public const COMMON = [
        'label' => ['type' => 'string', 'max' => 255, 'translatable' => true],
        'instructions' => ['type' => 'text', 'max' => 1000, 'default' => '', 'translatable' => true],
        'required' => ['type' => 'bool', 'default' => false],
        'hideLabel' => ['type' => 'bool', 'default' => false],
        // The URL parameter that fills the field in, such as `utm_source` or `product`; none when empty.
        'prefill' => ['type' => 'string', 'max' => 64, 'default' => ''],
    ];

    /** What a URL parameter for {@see self::COMMON}'s `prefill` may be called. */
    public const PARAMETER_PATTERN = '/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/';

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

    /** Whether the builder offers it: a type that needs another plugin is offered only where that plugin is. */
    public static function isAvailable(): bool
    {
        return true;
    }

    /** Whether people answer it. Headings and text blocks don't. */
    public static function hasValue(): bool
    {
        return true;
    }

    /**
     * The kind of answer, which says how conditions compare it ({@see \wedevstudios\quickforms\logic\Resolver::OPERATORS})
     * and what calculations get: `text`, `number`, `date`, `choice`, `list`, `bool`, `calc`, `group` or `items`.
     */
    public static function valueKind(): string
    {
        return 'text';
    }

    /** Whether the form works the answer out (a calculation): it has no input and isn't required. */
    public static function isComputed(): bool
    {
        return false;
    }

    /** Whether the field can be required. */
    public static function canBeRequired(): bool
    {
        return static::hasValue() && !static::isComputed();
    }

    /**
     * The types a field of this type can hold, for groups, repeaters and tables; none for others.
     *
     * @return string[]
     */
    public static function subFieldTypes(): array
    {
        return [];
    }

    /**
     * An answer as conditions and calculations read it. The same, except where a stored answer is by field UID and
     * they read it by handle.
     */
    public function logicValue(mixed $value): mixed
    {
        return $value;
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

    /**
     * The template under `_quick-forms/inputs/` that renders the type's input: `text`, `textarea`, `select`,
     * `choices`, `consent`, `hidden`, `heading` or `paragraph`.
     */
    public static function inputTemplate(): string
    {
        return 'text';
    }

    /**
     * Whether the field is a group of inputs under one name (radios, checkboxes, a consent box), rendered as a
     * fieldset with a legend instead of a label.
     */
    public static function isGroup(): bool
    {
        return false;
    }

    /** The field's label, or its handle when it has none. */
    public function label(): string
    {
        $label = trim((string)($this->field['label'] ?? ''));

        return $label !== '' ? $label : (string)$this->field['handle'];
    }

    /** The answer a form starts with. */
    public function defaultValue(): mixed
    {
        return null;
    }

    /**
     * An answer from a request, cleaned up: a string, a list of strings, a number or a boolean, or null for no
     * answer. Input of the wrong shape (a list for a text field) counts as no answer; input of the right shape
     * that isn't valid stays as it was typed, for {@see validateValue()} to report and the form to show again.
     */
    public function normalizeValue(mixed $raw): mixed
    {
        return null;
    }

    /** Whether an answer from {@see normalizeValue()} is no answer. */
    public function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [] || $value === false;
    }

    /**
     * What's wrong with an answer from {@see normalizeValue()}, as messages for the visitor.
     *
     * @return string[]
     */
    public function validateValue(mixed $value): array
    {
        if (!static::hasValue()) {
            return [];
        }
        if ($this->isEmpty($value)) {
            return $this->field['required'] && static::canBeRequired() ? [$this->requiredMessage()] : [];
        }

        return $this->checkValue($value);
    }

    /**
     * HTML attributes of the type's input, or of each of its inputs, apart from `id`, `name`, `value`, `required`
     * and the ARIA attributes, which the renderer adds.
     *
     * @return array<string, scalar|null>
     */
    public function inputAttributes(): array
    {
        return [];
    }

    /**
     * What's wrong with an answer that isn't empty.
     *
     * @return string[]
     */
    protected function checkValue(mixed $value): array
    {
        return [];
    }

    protected function requiredMessage(): string
    {
        return Craft::t('quick-forms', 'Enter an answer for “{label}”.', ['label' => $this->label()]);
    }

    /**
     * Text from a request: a string with invalid UTF-8 replaced, line breaks unified and control characters
     * removed (all of them, line breaks too, unless `$multiline`), trimmed; null when there's none or it isn't text.
     */
    protected static function cleanText(mixed $raw, bool $multiline = false): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            $raw = (string)$raw;
        }
        if (!is_string($raw)) {
            return null;
        }
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($raw, 'UTF-8'));
        $text = $multiline
            ? (string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $text)
            : (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    /**
     * @return string[]
     */
    protected function lengthErrors(string $value, ?int $min, ?int $max): array
    {
        $length = mb_strlen($value);
        if ($max !== null && $length > $max) {
            return [Craft::t('quick-forms', '“{label}” can be at most {max, number} characters long.', ['label' => $this->label(), 'max' => $max])];
        }
        if ($min !== null && $length < $min) {
            return [Craft::t('quick-forms', '“{label}” must be at least {min, number} characters long.', ['label' => $this->label(), 'min' => $min])];
        }

        return [];
    }

    /** One of the field's own settings, or its default. */
    protected function setting(string $name): mixed
    {
        return $this->field['settings'][$name] ?? static::settings()[$name]['default'] ?? null;
    }
}
