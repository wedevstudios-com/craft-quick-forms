<?php

namespace wedevstudios\quickforms\helpers;

use Craft;
use craft\helpers\StringHelper;

/**
 * Checks and completes a group of settings against a description of them: a field type's settings, a form's
 * settings. Values of the wrong type are refused, not converted, so a broken import is noticed.
 *
 * A description maps each setting to its rules:
 * - `type`: `string` (one line), `text` (lines), `int`, `number`, `bool`, `enum`, `uid`, `date` (Y-m-d), `options`
 *   (the choices of a choice field) or `fields` (the fields a group, repeater or table holds);
 * - `default`: what a missing setting gets;
 * - `max` and `min`: the longest text, the most options, or the highest and lowest number;
 * - `values`: what an `enum` may be;
 * - `nullable`: whether `null` is allowed;
 * - `translatable`: whether the text can differ per language.
 */
final class Schema
{
    /**
     * The settings in the described order, with defaults for missing ones and without unknown ones.
     *
     * @param array<string, array<string, mixed>> $schema
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function normalize(array $schema, array $values): array
    {
        $normalized = [];
        foreach ($schema as $name => $rules) {
            $value = array_key_exists($name, $values) ? $values[$name] : ($rules['default'] ?? null);
            if (($rules['type'] ?? '') === 'steps' && is_array($value)) {
                $value = array_map(static fn($step) => is_array($step) ? [
                    'uid' => $step['uid'] ?? '',
                    'name' => $step['name'] ?? '',
                    'approvers' => is_array($step['approvers'] ?? null) ? array_values($step['approvers']) : [],
                ] : $step, array_values($value));
            }
            if (($rules['type'] ?? '') === 'options' && is_array($value)) {
                // A quiz's score is kept only where a choice has one, so other forms' documents stay as they were.
                $value = array_map(static fn($option) => is_array($option) ? [
                    'label' => $option['label'] ?? '',
                    'value' => $option['value'] ?? '',
                    'selected' => $option['selected'] ?? false,
                ] + (isset($option['score']) && $option['score'] !== '' ? ['score' => is_numeric($option['score']) ? $option['score'] + 0 : $option['score']] : []) : $option, array_values($value));
            }
            $normalized[$name] = $value;
        }

        return $normalized;
    }

    /**
     * What is wrong with the settings, by path.
     *
     * @param array<string, array<string, mixed>> $schema
     * @param array<mixed> $values
     * @return array<string, string>
     */
    public static function validate(array $schema, array $values, string $path): array
    {
        $errors = [];
        foreach (array_diff(array_keys($values), array_keys($schema)) as $unknown) {
            $errors["$path.$unknown"] = Craft::t('quick-forms', 'This setting doesn’t exist.');
        }
        foreach ($schema as $name => $rules) {
            if (!array_key_exists($name, $values)) {
                continue;
            }
            $error = self::check($rules, $values[$name]);
            if ($error !== null) {
                $errors["$path.$name"] = $error;
            }
        }

        return $errors;
    }

    /**
     * The settings whose text can differ per language.
     *
     * @param array<string, array<string, mixed>> $schema
     * @return string[]
     */
    public static function translatable(array $schema): array
    {
        return array_keys(array_filter($schema, static fn(array $rules): bool => $rules['translatable'] ?? false));
    }

    /**
     * @param array<string, mixed> $rules
     */
    private static function check(array $rules, mixed $value): ?string
    {
        if ($value === null) {
            return ($rules['nullable'] ?? false) ? null : Craft::t('quick-forms', 'This can’t be empty.');
        }
        $max = $rules['max'] ?? null;
        $min = $rules['min'] ?? null;

        return match ($rules['type']) {
            'string', 'text' => match (true) {
                !is_string($value) => Craft::t('quick-forms', 'This must be text.'),
                $rules['type'] === 'string' && preg_match('/[\r\n]/', $value) === 1 => Craft::t('quick-forms', 'This must be one line.'),
                !mb_check_encoding($value, 'UTF-8') => Craft::t('quick-forms', 'This must be text.'),
                mb_strlen($value) > ($max ?? 255) => Craft::t('quick-forms', 'This can be {max} characters at most.', ['max' => $max ?? 255]),
                default => null,
            },
            'int' => match (true) {
                !is_int($value) => Craft::t('quick-forms', 'This must be a whole number.'),
                $min !== null && $value < $min => Craft::t('quick-forms', 'This must be {min} or more.', ['min' => $min]),
                $max !== null && $value > $max => Craft::t('quick-forms', 'This must be {max} or less.', ['max' => $max]),
                default => null,
            },
            'number' => match (true) {
                (!is_int($value) && !is_float($value)) || !is_finite((float)$value) => Craft::t('quick-forms', 'This must be a number.'),
                $min !== null && $value < $min => Craft::t('quick-forms', 'This must be {min} or more.', ['min' => $min]),
                $max !== null && $value > $max => Craft::t('quick-forms', 'This must be {max} or less.', ['max' => $max]),
                default => null,
            },
            'bool' => is_bool($value) ? null : Craft::t('quick-forms', 'This must be true or false.'),
            'enum' => in_array($value, $rules['values'], true) ? null : Craft::t('quick-forms', 'This must be one of: {values}.', ['values' => implode(', ', $rules['values'])]),
            'uid' => is_string($value) && StringHelper::isUUID($value) ? null : Craft::t('quick-forms', 'This must be a UID.'),
            'date' => is_string($value) && ($value === '' || self::isDate($value)) ? null : Craft::t('quick-forms', 'This must be a date as YYYY-MM-DD.'),
            'options' => self::checkOptions($value, $max ?? 1000),
            // A submission status's UID, or none.
            'status' => is_string($value) && ($value === '' || StringHelper::isUUID($value)) ? null : Craft::t('quick-forms', 'This must be a submission status.'),
            'steps' => self::checkSteps($value, $max ?? 5),
            // A group's, repeater's or table's own fields; services\Documents checks each.
            'fields' => match (true) {
                !is_array($value) || !array_is_list($value) => Craft::t('quick-forms', 'This must be a list of fields.'),
                count($value) > ($max ?? 20) => Craft::t('quick-forms', 'This can hold {max} fields at most.', ['max' => $max ?? 20]),
                default => null,
            },
            default => Craft::t('quick-forms', 'This setting doesn’t exist.'),
        };
    }

    private static function isDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Approval steps: each with a UID, a name, and the UIDs of its approvers.
     */
    private static function checkSteps(mixed $steps, int $max): ?string
    {
        if (!is_array($steps) || !array_is_list($steps)) {
            return Craft::t('quick-forms', 'The steps must be a list.');
        }
        if (count($steps) > $max) {
            return Craft::t('quick-forms', 'A form can have {max} approval steps at most.', ['max' => $max]);
        }
        $uids = [];
        foreach ($steps as $step) {
            if (!is_array($step) || array_diff(array_keys($step), ['uid', 'name', 'approvers']) !== []
                || !is_string($step['uid'] ?? null) || !StringHelper::isUUID($step['uid'])
                || !is_string($step['name'] ?? null) || !is_array($step['approvers'] ?? null) || !array_is_list($step['approvers'])) {
                return Craft::t('quick-forms', 'Each step needs a name and its approvers.');
            }
            $name = trim($step['name']);
            if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\r\n]/', $name) === 1) {
                return Craft::t('quick-forms', 'Each step needs a name of one line, 100 characters at most.');
            }
            if ($step['approvers'] === [] || count($step['approvers']) > 20) {
                return Craft::t('quick-forms', 'Each step needs between 1 and {max} approvers.', ['max' => 20]);
            }
            foreach ($step['approvers'] as $approver) {
                if (!is_string($approver) || !StringHelper::isUUID($approver)) {
                    return Craft::t('quick-forms', 'Each step needs between 1 and {max} approvers.', ['max' => 20]);
                }
            }
            $uids[] = $step['uid'];
        }
        if (count(array_unique($uids)) !== count($uids)) {
            return Craft::t('quick-forms', 'Each step needs its own UID.');
        }

        return null;
    }

    private static function checkOptions(mixed $options, int $max): ?string
    {
        if (!is_array($options) || !array_is_list($options)) {
            return Craft::t('quick-forms', 'The choices must be a list.');
        }
        if ($options === []) {
            return Craft::t('quick-forms', 'Add at least one choice.');
        }
        if (count($options) > $max) {
            return Craft::t('quick-forms', 'A field can have {max} choices at most.', ['max' => $max]);
        }
        $values = [];
        foreach ($options as $option) {
            if (!is_array($option) || array_diff(array_keys($option), ['label', 'value', 'selected', 'score']) !== []
                || !is_string($option['label'] ?? null) || !is_string($option['value'] ?? null) || !is_bool($option['selected'] ?? false)) {
                return Craft::t('quick-forms', 'Each choice needs a label and a value.');
            }
            if (array_key_exists('score', $option) && (!is_int($option['score']) && !is_float($option['score']) || abs($option['score']) > 1000 || round($option['score'], 2) != $option['score'])) {
                return Craft::t('quick-forms', 'A choice’s score is a number from -1000 to 1000, with two decimals at most.');
            }
            if (trim($option['label']) === '' || $option['value'] === '' || mb_strlen($option['label']) > 255 || mb_strlen($option['value']) > 255
                || preg_match('/[\r\n]/', $option['label'] . $option['value']) === 1) {
                return Craft::t('quick-forms', 'Each choice needs a label and a value of one line, 255 characters at most.');
            }
            $values[] = $option['value'];
        }
        if (count(array_unique($values)) !== count($values)) {
            return Craft::t('quick-forms', 'Each choice needs its own value.');
        }

        return null;
    }
}
