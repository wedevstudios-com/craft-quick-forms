<?php

namespace wedevstudios\quickforms\fields;

use Craft;

/**
 * A number, with an optional range and step.
 */
class Number extends FieldType
{
    public static function type(): string
    {
        return 'number';
    }

    public static function valueKind(): string
    {
        return 'number';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Number');
    }

    public static function settings(): array
    {
        $bound = ['type' => 'number', 'nullable' => true, 'default' => null, 'min' => -1e15, 'max' => 1e15];

        return [
            'placeholder' => ['type' => 'string', 'max' => 255, 'default' => '', 'translatable' => true],
            'default' => $bound,
            'min' => $bound,
            'max' => $bound,
            'step' => ['type' => 'number', 'min' => 0.000001, 'max' => 1e9, 'default' => 1],
            'prefix' => ['type' => 'string', 'max' => 20, 'default' => '', 'translatable' => true],
            'suffix' => ['type' => 'string', 'max' => 20, 'default' => '', 'translatable' => true],
            'encrypt' => ['type' => 'bool', 'default' => false],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        $errors = [];
        if ($settings['min'] !== null && $settings['max'] !== null && $settings['min'] > $settings['max']) {
            $errors['max'] = Craft::t('quick-forms', 'The highest must be at least the lowest.');
        }
        if ($settings['default'] !== null && (($settings['min'] !== null && $settings['default'] < $settings['min']) || ($settings['max'] !== null && $settings['default'] > $settings['max']))) {
            $errors['default'] = Craft::t('quick-forms', 'The default must be between the lowest and the highest.');
        }

        return $errors;
    }

    public function defaultValue(): mixed
    {
        return $this->setting('default');
    }

    /**
     * A number, from digits with an optional minus sign and a decimal point or comma; anything else stays as
     * typed, for validation to report.
     */
    public function normalizeValue(mixed $raw): mixed
    {
        if (is_int($raw) || is_float($raw)) {
            return is_finite((float)$raw) ? $raw : null;
        }
        $text = self::cleanText($raw);
        if ($text === null) {
            return null;
        }
        $compact = str_replace([' ', "\u{00A0}", "\u{202F}"], '', $text);
        if (preg_match('/^[-\x{2212}]?\d{1,16}(?:[.,]\d{1,12})?$/u', $compact) !== 1) {
            return $text;
        }
        $compact = str_replace(["\u{2212}", ','], ['-', '.'], $compact);

        return str_contains($compact, '.') ? (float)$compact : (int)$compact;
    }

    public function inputAttributes(): array
    {
        $step = $this->setting('step');

        return [
            'type' => 'number',
            'inputmode' => is_numeric($step) && floor((float)$step) != $step ? 'decimal' : 'numeric',
            'min' => $this->setting('min'),
            'max' => $this->setting('max'),
            'step' => $step,
            'placeholder' => $this->setting('placeholder') ?: null,
        ];
    }

    protected function checkValue(mixed $value): array
    {
        $label = ['label' => $this->label()];
        if (!is_int($value) && !is_float($value)) {
            return [Craft::t('quick-forms', 'Enter a number for “{label}”.', $label)];
        }
        $min = $this->setting('min');
        $max = $this->setting('max');
        if ($min !== null && $value < $min) {
            return [Craft::t('quick-forms', '“{label}” must be at least {min}.', $label + ['min' => self::format($min)])];
        }
        if ($max !== null && $value > $max) {
            return [Craft::t('quick-forms', '“{label}” must be at most {max}.', $label + ['max' => self::format($max)])];
        }
        $step = (float)$this->setting('step');
        if ($step > 0) {
            $steps = ($value - ($min ?? 0)) / $step;
            if (abs($steps - round($steps)) > 1e-9 * max(1, abs($steps))) {
                return [Craft::t('quick-forms', '“{label}” must be in steps of {step}.', $label + ['step' => self::format($step)])];
            }
        }

        return [];
    }

    private static function format(int|float $number): string
    {
        return rtrim(rtrim(number_format((float)$number, 6, '.', ''), '0'), '.');
    }
}
