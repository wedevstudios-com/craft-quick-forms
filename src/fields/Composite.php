<?php

namespace wedevstudios\quickforms\fields;

use Craft;
use wedevstudios\quickforms\Plugin;

/**
 * A field made of other fields: a group, a repeater or a table. Its own fields are in its `fields` setting, with the
 * same shape as any field, but can't hold fields themselves. Answers are stored by the inner fields' UIDs, and
 * posted and read by conditions and calculations by their handles: `{guests.age}` is the ages in a repeater.
 */
abstract class Composite extends FieldType
{
    /** The most fields a group, repeater or table can hold. */
    public const MAX_FIELDS = 20;

    /** The most rows a repeater or table can have. */
    public const MAX_ITEMS = 50;

    public static function group(): string
    {
        return 'advanced';
    }

    public static function valueKind(): string
    {
        return 'items';
    }

    /** Whether the answer is a list of items (a repeater, a table) rather than one set of answers (a group). */
    public static function hasItems(): bool
    {
        return true;
    }

    public static function isGroup(): bool
    {
        return true;
    }

    public static function subFieldTypes(): array
    {
        return ['text', 'textarea', 'email', 'number', 'phone', 'website', 'date', 'dropdown', 'radios', 'checkboxes', 'consent'];
    }

    public static function settings(): array
    {
        $settings = ['fields' => ['type' => 'fields', 'max' => self::MAX_FIELDS, 'default' => []]];
        if (static::hasItems()) {
            $settings += [
                'min' => ['type' => 'int', 'min' => 0, 'max' => self::MAX_ITEMS, 'default' => 0],
                'max' => ['type' => 'int', 'min' => 1, 'max' => self::MAX_ITEMS, 'default' => 10],
                'addLabel' => ['type' => 'string', 'max' => 100, 'default' => '', 'translatable' => true],
                'itemLabel' => ['type' => 'string', 'max' => 100, 'default' => '', 'translatable' => true],
            ];
        }

        return $settings;
    }

    public static function validateSettings(array $settings): array
    {
        $errors = [];
        if ($settings['fields'] === []) {
            $errors['fields'] = Craft::t('quick-forms', 'Add at least one field to it.');
        }
        if (static::hasItems() && $settings['min'] > $settings['max']) {
            $errors['min'] = Craft::t('quick-forms', 'The least can’t be more than the most.');
        }

        return $errors;
    }

    /**
     * The inner fields, ready to use, by UID.
     *
     * @return array<string, FieldType>
     */
    public function subFields(): array
    {
        $types = Plugin::getInstance()->getFieldTypes();
        $fields = [];
        foreach ($this->field['settings']['fields'] ?? [] as $field) {
            $fields[$field['uid']] = $types->of($field);
        }

        return $fields;
    }

    /**
     * Posted as `handle[sub]` for a group, `handle[0][sub]` for a repeater or table. Items with no answers are
     * dropped, and at most `max` are kept.
     */
    public function normalizeValue(mixed $raw): mixed
    {
        if (!is_array($raw)) {
            return null;
        }
        if (!static::hasItems()) {
            return $this->normalizeItem($raw);
        }
        ksort($raw, SORT_NUMERIC);
        $items = [];
        foreach ($raw as $key => $item) {
            if (!is_int($key) || !is_array($item)) {
                continue;
            }
            $item = $this->normalizeItem($item);
            if ($item !== null) {
                $items[] = $item;
            }
            if (count($items) >= (int)$this->setting('max')) {
                break;
            }
        }

        return $items === [] ? null : $items;
    }

    public function isEmpty(mixed $value): bool
    {
        return $value === null || $value === [];
    }

    public function validateValue(mixed $value): array
    {
        $items = static::hasItems() ? (is_array($value) ? $value : []) : [is_array($value) ? $value : []];
        $messages = [];
        if (static::hasItems()) {
            $min = max((int)$this->setting('min'), $this->field['required'] ? 1 : 0);
            if (count($items) < $min) {
                $messages[] = $min === 1
                    ? Craft::t('quick-forms', 'Add at least one answer to “{label}”.', ['label' => $this->label()])
                    : Craft::t('quick-forms', 'Add at least {min, number} answers to “{label}”.', ['label' => $this->label(), 'min' => $min]);
            }
        }
        foreach ($items as $i => $item) {
            foreach ($this->subFields() as $uid => $type) {
                foreach ($type->validateValue($item[$uid] ?? null) as $message) {
                    $messages[] = static::hasItems()
                        ? Craft::t('quick-forms', '{item} {number, number}: {message}', ['item' => $this->itemLabel(), 'number' => $i + 1, 'message' => $message])
                        : $message;
                }
            }
        }

        return $messages;
    }

    public function logicValue(mixed $value): mixed
    {
        $byHandle = function(array $item): array {
            $answers = [];
            foreach ($this->subFields() as $uid => $type) {
                $answers[$type->field['handle']] = $type->logicValue($item[$uid] ?? null);
            }

            return $answers;
        };
        if (!is_array($value)) {
            return static::hasItems() ? [] : null;
        }

        return static::hasItems() ? array_map($byHandle, $value) : $byHandle($value);
    }

    public function valueAsText(mixed $value): string
    {
        if (!is_array($value)) {
            return '';
        }
        $describe = function(array $item): string {
            $parts = [];
            foreach ($this->subFields() as $uid => $type) {
                $text = $type->valueAsText($item[$uid] ?? null);
                if ($text !== '') {
                    $parts[] = $type->label() . ': ' . $text;
                }
            }

            return implode('; ', $parts);
        };
        if (!static::hasItems()) {
            return $describe($value);
        }
        $lines = [];
        foreach ($value as $i => $item) {
            $lines[] = $this->itemLabel() . ' ' . ($i + 1) . ': ' . $describe(is_array($item) ? $item : []);
        }

        return implode("\n", $lines);
    }

    /** What each item is called, such as “Guest”: the setting, or the field's label. */
    public function itemLabel(): string
    {
        $label = trim((string)$this->setting('itemLabel'));

        return $label !== '' ? $label : $this->label();
    }

    /**
     * @param array<array-key, mixed> $raw By inner field handle
     * @return array<string, mixed>|null By inner field UID; null when nothing was answered
     */
    private function normalizeItem(array $raw): ?array
    {
        $item = [];
        $answered = false;
        foreach ($this->subFields() as $uid => $type) {
            $value = $type->normalizeValue($raw[$type->field['handle']] ?? null);
            $item[$uid] = $value;
            $answered = $answered || !$type->isEmpty($value);
        }

        return $answered ? $item : null;
    }
}
