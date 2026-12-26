<?php

namespace wedevstudios\quickforms\fields;

use Craft;
use wedevstudios\quickforms\logic\Expression;
use wedevstudios\quickforms\logic\ExpressionError;
use wedevstudios\quickforms\Plugin;

/**
 * A result the form works out from other answers, such as a total. Visitors see it update as they answer; the
 * server works it out again from the answers it accepts, and keeps that. The formula is in the language of
 * {@see Expression}.
 */
class Calculation extends FieldType
{
    public const FORMATS = ['number', 'currency', 'percent', 'text'];

    public static function type(): string
    {
        return 'calculation';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Calculation');
    }

    public static function group(): string
    {
        return 'advanced';
    }

    public static function valueKind(): string
    {
        return 'calc';
    }

    public static function isComputed(): bool
    {
        return true;
    }

    public static function settings(): array
    {
        return [
            'formula' => ['type' => 'text', 'max' => Expression::MAX_LENGTH, 'default' => ''],
            'format' => ['type' => 'enum', 'values' => self::FORMATS, 'default' => 'number'],
            'decimals' => ['type' => 'int', 'min' => 0, 'max' => 10, 'default' => 2],
            'currency' => ['type' => 'string', 'max' => 3, 'default' => ''],
            'prefix' => ['type' => 'string', 'max' => 20, 'default' => '', 'translatable' => true],
            'suffix' => ['type' => 'string', 'max' => 20, 'default' => '', 'translatable' => true],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        $errors = [];
        try {
            Expression::parse((string)$settings['formula']);
        } catch (ExpressionError $error) {
            $errors['formula'] = Plugin::getInstance()->getLogic()->message($error);
        }
        if ($settings['format'] === 'currency' && preg_match('/^[A-Z]{3}$/', (string)$settings['currency']) !== 1) {
            $errors['currency'] = Craft::t('quick-forms', 'Give a three-letter currency code, such as EUR.');
        }

        return $errors;
    }

    public static function inputTemplate(): string
    {
        return 'calculation';
    }

    /** What a visitor sends for a calculation is ignored: the server works it out. */
    public function normalizeValue(mixed $raw): mixed
    {
        return null;
    }

    public function validateValue(mixed $value): array
    {
        return [];
    }

    public function valueAsText(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (!is_int($value) && !is_float($value)) {
            return is_string($value) ? $value : '';
        }
        $formatter = Craft::$app->getFormatter();
        $decimals = (int)$this->setting('decimals');
        $options = [\NumberFormatter::MIN_FRACTION_DIGITS => $decimals, \NumberFormatter::MAX_FRACTION_DIGITS => $decimals];
        $text = match ($this->setting('format')) {
            'currency' => $formatter->asCurrency($value, (string)$this->setting('currency'), $options),
            'percent' => $formatter->asPercent($value, $decimals),
            'text' => (string)$value,
            default => $formatter->asDecimal($value, $decimals),
        };

        return trim($this->setting('prefix') . $text . $this->setting('suffix'));
    }
}
