<?php

namespace wedevstudios\quickforms\tests\Support;

use craft\helpers\StringHelper;

/**
 * Text that would do something if anything ran it as Twig, HTML or script, or read it again for placeholders. The
 * inert tests put it into every text property of a form and check each channel that shows or sends it.
 */
final class Inert
{
    /** Twig that prints 24690, HTML and script that run, a Twig tag and a placeholder. */
    public const PAYLOAD = '{{ 12345*2 }}<script>alert(1)</script><img src=x onerror=alert(1)>{% set qf = 1 %}{form.name}';

    /** For properties that only take a few characters. */
    public const SHORT = '<b>{{1}}</b>';

    /** What any of the above shows when something ran it. */
    public const RAN = ['24690', '<script>alert(1)</script>', '<img src=x onerror', '<b>{{1}}</b>'];

    /**
     * A form with the payload in every text property that can hold it, with its translations.
     *
     * @return array<string, mixed>
     */
    public static function document(): array
    {
        $p = self::PAYLOAD;
        $options = [['label' => $p, 'value' => $p], ['label' => "$p 2", 'value' => 'second']];
        $field = static fn(string $type, string $handle, array $settings = []): array => [
            'uid' => StringHelper::UUID(),
            'type' => $type,
            'handle' => $handle,
            'label' => $p,
            'instructions' => "$p\n$p",
            'settings' => $settings,
        ];

        return [
            'uid' => StringHelper::UUID(),
            'handle' => 'inert',
            'name' => $p,
            'settings' => [
                'submitLabel' => $p,
                'successMessage' => $p,
                'errorMessage' => $p,
                'description' => $p,
                'spamMessage' => $p,
                'spamResponse' => 'message',
                // The tests post as a browser without JavaScript.
                'acceptWithoutScript' => true,
            ],
            'pages' => [[
                'uid' => StringHelper::UUID(),
                'label' => $p,
                'rows' => [
                    ['uid' => StringHelper::UUID(), 'fields' => [
                        $field('text', 'text', ['placeholder' => $p, 'default' => $p]),
                        $field('email', 'email', ['placeholder' => $p, 'default' => $p]),
                    ]],
                    ['uid' => StringHelper::UUID(), 'fields' => [
                        $field('textarea', 'textarea', ['placeholder' => $p, 'default' => $p]),
                        $field('number', 'number', ['placeholder' => $p, 'prefix' => self::SHORT, 'suffix' => self::SHORT]),
                    ]],
                    ['uid' => StringHelper::UUID(), 'fields' => [
                        $field('dropdown', 'dropdown', ['options' => $options, 'placeholder' => $p]),
                        $field('radios', 'radios', ['options' => $options]),
                        $field('checkboxes', 'checkboxes', ['options' => $options]),
                    ]],
                    ['uid' => StringHelper::UUID(), 'fields' => [
                        $field('consent', 'consent', ['text' => $p]),
                        $field('hidden', 'hidden', ['default' => $p]),
                        $field('phone', 'phone', ['placeholder' => $p]),
                        $field('website', 'website', ['placeholder' => $p]),
                    ]],
                    ['uid' => StringHelper::UUID(), 'fields' => [
                        $field('heading', 'heading'),
                        $field('paragraph', 'paragraph', ['text' => $p]),
                        $field('date', 'date'),
                    ]],
                ],
            ]],
        ];
    }

    /**
     * A form with one field of every field type there is, built from each type's settings: the payload (or the short
     * one, where a setting takes only a few characters) in every label, instruction, option and translatable setting,
     * and a text field inside each field with fields inside. Types that need what the site may lack (Commerce for
     * products) come only when it's there.
     *
     * @return array<string, mixed>
     */
    public static function everyField(): array
    {
        $p = self::PAYLOAD;
        $options = [['label' => $p, 'value' => $p], ['label' => "$p 2", 'value' => 'second']];
        $rows = [];
        foreach (\wedevstudios\quickforms\Plugin::getInstance()->getFieldTypes()->all() as $type => $class) {
            if (!$class::isAvailable()) {
                continue;
            }
            $settings = [];
            foreach ($class::settings() as $name => $setting) {
                $kind = $setting['type'] ?? '';
                if ($kind === 'options') {
                    $settings[$name] = $options;
                } elseif ($kind === 'fields') {
                    $settings[$name] = [self::field('text', "{$type}Inner", ['placeholder' => $p])];
                } elseif (in_array($kind, ['string', 'text'], true) && ($setting['translatable'] ?? false)) {
                    $max = (int)($setting['max'] ?? PHP_INT_MAX);
                    if ($max >= mb_strlen($p)) {
                        $settings[$name] = $p;
                    } elseif ($max >= mb_strlen(self::SHORT)) {
                        $settings[$name] = self::SHORT;
                    }
                }
            }
            $settings += match ($type) {
                'calculation' => ['formula' => '1 + 1'],
                'payment' => ['amount' => '10', 'currency' => 'EUR'],
                default => [],
            };
            $rows[] = ['uid' => StringHelper::UUID(), 'fields' => [self::field($type, $type, $settings)]];
        }

        return [
            'uid' => StringHelper::UUID(),
            'handle' => 'everyField',
            'name' => $p,
            'settings' => ['submitLabel' => $p, 'successMessage' => $p, 'errorMessage' => $p, 'description' => $p, 'acceptWithoutScript' => true],
            'pages' => [['uid' => StringHelper::UUID(), 'label' => $p, 'rows' => $rows]],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function field(string $type, string $handle, array $settings = []): array
    {
        return [
            'uid' => StringHelper::UUID(),
            'type' => $type,
            'handle' => $handle,
            'label' => self::PAYLOAD,
            'instructions' => self::PAYLOAD . "\n" . self::PAYLOAD,
            'settings' => $settings,
        ];
    }

    /**
     * Every string in a value, with its path.
     *
     * @return array<string, string>
     */
    public static function strings(mixed $value, string $path = ''): array
    {
        if (is_string($value)) {
            return [$path => $value];
        }
        if (!is_array($value)) {
            return [];
        }
        $strings = [];
        foreach ($value as $key => $item) {
            $strings += self::strings($item, ltrim("$path.$key", '.'));
        }

        return $strings;
    }

    /**
     * A page as the browser gets its text. Craft 6's control panel sends screens inside JSON, with `\u003C` for `<`
     * and `\/` for `/`.
     */
    public static function readable(string $html): string
    {
        return stripslashes((string)preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', static fn(array $m): string => mb_chr((int)hexdec($m[1])), $html));
    }

    /**
     * What in a page shows that a payload ran or was printed as markup. Craft 6 also sends a screen's title as JSON
     * text (`\u003Cscript\u003E…`), which its interface shows as text; that isn't markup, so only the page's own
     * HTML and the HTML inside its JSON (`<\/script>`) count.
     *
     * @return string[]
     */
    public static function ranIn(string $html): array
    {
        $unslashed = stripslashes($html);

        return array_values(array_filter(self::RAN, static fn(string $sign): bool => str_contains($html, $sign) || str_contains($unslashed, $sign)));
    }
}
