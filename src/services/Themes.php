<?php

namespace wedevstudios\quickforms\services;

use craft\base\Component;

/**
 * Theme presets: the classes the form templates put on each part of a form.
 *
 * `plain` uses the plugin's own `qf-` classes and stylesheet; `tailwind` and `bootstrap` use those frameworks'
 * classes and expect the site to load the framework. A template can change any class
 * (`quickForms('contact', {classes: {button: 'btn btn-dark'}})`), and the templates themselves can be replaced
 * (see `Renderer`).
 */
final class Themes extends Component
{
    public const PLAIN = 'plain';
    public const TAILWIND = 'tailwind';
    public const BOOTSTRAP = 'bootstrap';

    /** Every part a theme gives classes to. */
    public const PARTS = [
        'root', 'form', 'page', 'row', 'field', 'fieldInvalid', 'label', 'legend', 'fieldset', 'required', 'help',
        'error', 'input', 'inputInvalid', 'textarea', 'select', 'choices', 'choice', 'choiceHorizontal',
        'choiceInput', 'choiceLabel', 'affix', 'affixText', 'heading', 'paragraph', 'summary', 'summaryTitle',
        'summaryList', 'summaryLink', 'captcha', 'actions', 'button', 'success', 'visuallyHidden',
    ];

    /**
     * @return string[]
     */
    public function names(): array
    {
        return [self::PLAIN, self::TAILWIND, self::BOOTSTRAP];
    }

    /**
     * A theme's classes with the given ones in their place. An unknown theme is `plain`; unknown parts and
     * classes that aren't text are left out.
     *
     * @param array<array-key, mixed> $overrides
     * @return array<string, string>
     */
    public function classes(string $theme, array $overrides = []): array
    {
        $classes = match ($theme) {
            self::TAILWIND => self::tailwind(),
            self::BOOTSTRAP => self::bootstrap(),
            default => self::plain(),
        };
        foreach ($overrides as $part => $value) {
            if (is_string($part) && isset($classes[$part]) && is_string($value)) {
                $classes[$part] = trim($value);
            }
        }

        return $classes;
    }

    /**
     * @return array<string, string>
     */
    private static function plain(): array
    {
        $classes = [];
        foreach (self::PARTS as $part) {
            $classes[$part] = 'qf-' . strtolower((string)preg_replace('/(?<!^)[A-Z]/', '-$0', $part));
        }
        $classes['textarea'] = 'qf-input qf-textarea';
        $classes['select'] = 'qf-input qf-select';

        return $classes;
    }

    /**
     * @return array<string, string>
     */
    private static function tailwind(): array
    {
        $input = 'block w-full rounded-md border border-gray-500 bg-white px-3 py-2 text-gray-900';

        return [
            'root' => '',
            'form' => 'space-y-6',
            'page' => 'space-y-6',
            'row' => 'grid gap-6 md:grid-flow-col md:auto-cols-fr',
            'field' => 'space-y-2',
            'fieldInvalid' => '',
            'label' => 'block font-medium text-gray-900',
            'legend' => 'mb-2 block font-medium text-gray-900',
            'fieldset' => '',
            'required' => 'text-red-700',
            'help' => 'text-sm text-gray-700',
            'error' => 'text-sm font-medium text-red-700',
            'input' => $input,
            'inputInvalid' => 'border-red-700',
            'textarea' => $input,
            'select' => $input,
            'choices' => 'space-y-2',
            'choice' => 'flex items-start gap-2',
            'choiceHorizontal' => 'inline-flex mr-6',
            'choiceInput' => 'mt-1 h-4 w-4',
            'choiceLabel' => 'text-gray-900',
            'affix' => 'flex items-stretch',
            'affixText' => 'inline-flex items-center border border-gray-500 bg-gray-100 px-3 text-gray-800',
            'heading' => 'text-xl font-semibold text-gray-900',
            'paragraph' => 'text-gray-800',
            'summary' => 'rounded-md border-2 border-red-700 p-4 text-gray-900',
            'summaryTitle' => 'text-lg font-semibold',
            'summaryList' => 'mt-2 list-disc pl-5 text-red-800 underline',
            'summaryLink' => 'inline-block py-1 font-semibold',
            'captcha' => 'mb-4',
            'actions' => '',
            'button' => 'rounded-md bg-gray-900 px-5 py-2 font-semibold text-white',
            'success' => 'rounded-md border-2 border-green-800 p-4 text-gray-900',
            'visuallyHidden' => 'sr-only',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function bootstrap(): array
    {
        return [
            'root' => '',
            'form' => '',
            'page' => '',
            'row' => 'row',
            'field' => 'col-md mb-3',
            'fieldInvalid' => '',
            'label' => 'form-label',
            'legend' => 'form-label fs-6',
            'fieldset' => '',
            'required' => 'text-danger',
            'help' => 'form-text',
            // Not `invalid-feedback`: it's shown only after its input, and `d-block` would beat `hidden`.
            'error' => 'form-text text-danger fw-semibold',
            'input' => 'form-control',
            'inputInvalid' => 'is-invalid',
            'textarea' => 'form-control',
            'select' => 'form-select',
            'choices' => '',
            'choice' => 'form-check',
            'choiceHorizontal' => 'form-check-inline',
            'choiceInput' => 'form-check-input',
            'choiceLabel' => 'form-check-label',
            'affix' => 'input-group',
            'affixText' => 'input-group-text',
            'heading' => 'h4 mt-2',
            'paragraph' => '',
            'summary' => 'alert alert-danger',
            'summaryTitle' => 'h5 alert-heading',
            'summaryList' => 'mb-0',
            'summaryLink' => 'd-inline-block py-1 link-danger fw-semibold',
            'captcha' => 'mb-3',
            'actions' => 'mt-3',
            'button' => 'btn btn-primary',
            'success' => 'alert alert-success',
            'visuallyHidden' => 'visually-hidden',
        ];
    }
}
