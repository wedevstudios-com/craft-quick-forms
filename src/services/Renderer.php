<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\helpers\Html;
use craft\helpers\Json;
use Twig\Markup;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\assets\front\FrontAsset;
use wedevstudios\quickforms\web\assets\front\PlainThemeAsset;

/**
 * Renders forms for the front end, from their documents, through templates.
 *
 * The output is the same for every visitor: no session, cookie, token or per-visitor value goes into it, so a
 * page with a form can be cached as a whole. What differs per visitor (the start stamp, a CSRF token for old
 * browsers) comes from the context endpoint when the visitor starts the form. Without JavaScript the form posts
 * to the page it's on, and the page shows the result ({@see remember()}).
 *
 * Templates live under `_quick-forms/` (`src/templates/_front`): `form`, `field`, `success` and
 * `inputs/<input>`. A project replaces any of them with a file of the same name in its own
 * `templates/_quick-forms/`, or for one form with `quickForms('contact', {templates: '_my-forms'})`. Templates get
 * plain values and escape them; nothing from a form or a visitor is ever rendered as a template.
 */
final class Renderer extends Component
{
    /** The template root of the form templates. */
    public const TEMPLATE_ROOT = '_quick-forms';

    /** @var array<string, SubmitResult> Posts in this request, by form UID */
    private array $results = [];

    /** @var array<string, int> How often each form has been rendered in this request, by UID */
    private array $counts = [];

    /**
     * Keeps the result of a post without JavaScript, for the page it re-renders.
     */
    public function remember(string $formUid, SubmitResult $result): void
    {
        $this->results[$formUid] = $result;
    }

    /**
     * A form, by handle, ready to print. Empty for a form that doesn't exist, is off or is in the trash.
     *
     * @param array<array-key, mixed> $options `theme`, `classes`, `templates`, `includeCss`, `includeJs`
     */
    public function render(Form|string|null $form, array $options = []): Markup
    {
        if (is_string($form)) {
            $form = Plugin::getInstance()->getForms()->getByHandle($form);
        }
        if ($form === null || !$form->isEnabled() || $form->isTrashed()) {
            return new Markup('', 'UTF-8');
        }

        return new Markup($this->html($form, $options), 'UTF-8');
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public function html(Form $form, array $options = []): string
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $site = Craft::$app->getSites()->getCurrentSite();
        $translations = $plugin->getTranslations();
        $document = $translations->apply($form->document, $translations->forSite($form->id, $site));

        $themes = $plugin->getThemes();
        $theme = is_string($options['theme'] ?? null) && in_array($options['theme'], $themes->names(), true) ? $options['theme'] : $settings->theme;
        $classes = $themes->classes($theme, is_array($options['classes'] ?? null) ? $options['classes'] : []);
        $folder = is_string($options['templates'] ?? null) ? trim($options['templates'], '/') : '';

        $count = $this->counts[$form->uid] = ($this->counts[$form->uid] ?? 0) + 1;
        $id = 'qf-' . $form->handle . ($count > 1 ? "-$count" : '');
        $result = $this->results[$form->uid] ?? null;

        if (($options['includeJs'] ?? true) !== false) {
            Compat::view()->registerAssetBundle(FrontAsset::class);
        }
        if ($theme === Themes::PLAIN && ($options['includeCss'] ?? $settings->includeCss) !== false) {
            Compat::view()->registerAssetBundle(PlainThemeAsset::class);
        }

        $template = fn(string $name): string => $this->template($folder, $name);
        $common = [
            'id' => $id,
            'form' => ['uid' => $form->uid, 'handle' => $form->handle, 'name' => $document['name']],
            'classes' => $classes,
            'templates' => ['field' => $template('field')],
        ];

        if ($result !== null && $result->success) {
            return Compat::renderSiteTemplate($template('success'), $common + [
                'paragraphs' => self::paragraphs((string)$result->message),
            ]);
        }

        $pages = [];
        $summary = [];
        foreach ($document['pages'] as $page) {
            $rows = [];
            foreach ($page['rows'] as $row) {
                $fields = [];
                foreach ($row['fields'] as $field) {
                    $view = $this->field($field, $id, $classes, $result, $template);
                    foreach ($view['errors'] as $message) {
                        $summary[] = ['href' => '#' . $view['focusId'], 'message' => $message];
                    }
                    $fields[] = $view;
                }
                $rows[] = ['fields' => $fields];
            }
            $pages[] = ['uid' => $page['uid'], 'label' => $page['label'], 'rows' => $rows];
        }

        $formError = $result?->formError;
        $formSettings = $document['settings'];
        $providers = $plugin->getSpam()->providers();
        $captcha = $formSettings['captcha'] !== '' && $providers->hasCaptcha($formSettings['captcha']) ? [
            'provider' => $formSettings['captcha'],
            'attributes' => Html::renderTagAttributes([
                'class' => $classes['captcha'] ?: null,
                'data-qf-captcha' => $formSettings['captcha'],
                'data-qf-sitekey' => $providers->siteKey($formSettings['captcha']),
                'data-qf-consent' => $settings->captchaAfterConsent ? true : null,
                'data-qf-consent-message' => $settings->captchaAfterConsent ? Craft::t('quick-forms', 'This form can be sent once you allow its spam check, which loads from another service. Allow it in the cookie settings, then send the form again.') : null,
            ]),
        ] : null;

        return Compat::renderSiteTemplate($template('form'), $common + [
            'pages' => $pages,
            'summary' => [
                'visible' => $summary !== [] || $formError !== null,
                'title' => $formError ?? (string)$document['settings']['errorMessage'],
                'errors' => $summary,
            ],
            'submitLabel' => (string)$document['settings']['submitLabel'],
            // A field only bots fill in. People don't see it, and screen readers and the tab key skip it.
            'honeypot' => $formSettings['honeypot'] ? [
                'id' => "$id-url",
                'label' => Craft::t('quick-forms', 'Leave this field empty'),
            ] : null,
            'captcha' => $captcha,
            'formAttributes' => Html::renderTagAttributes([
                'method' => 'post',
                'accept-charset' => 'UTF-8',
                'class' => $classes['form'] ?: null,
                'data-qf' => true,
                'data-qf-form' => $form->uid,
                'data-qf-context' => Compat::contextUrl($form->uid),
                'data-qf-classes' => Json::encode(array_intersect_key($classes, array_flip([
                    'fieldInvalid', 'error', 'inputInvalid', 'summary', 'summaryLink', 'success', 'visuallyHidden',
                ]))),
                'data-qf-text' => Json::encode([
                    'sending' => Craft::t('quick-forms', 'Sending your answers…'),
                    'failed' => Craft::t('quick-forms', 'We couldn’t send your answers. Check your connection and try again.'),
                    'error' => Craft::t('quick-forms', 'Error:'),
                ]),
            ]),
            'hiddenInputs' => Compat::submitInputs($form->uid),
        ]);
    }

    /**
     * A success message as paragraphs of lines: a blank line starts a paragraph.
     *
     * @return string[][]
     */
    public static function paragraphs(string $text): array
    {
        $paragraphs = [];
        foreach (preg_split('/\n\s*\n/', trim(str_replace(["\r\n", "\r"], "\n", $text))) ?: [] as $paragraph) {
            if (trim($paragraph) !== '') {
                $paragraphs[] = array_map(trim(...), explode("\n", trim($paragraph)));
            }
        }

        return $paragraphs;
    }

    /**
     * What a field's templates get.
     *
     * @param array<string, mixed> $field In the site's language
     * @param array<string, string> $classes
     * @param callable(string): string $template
     * @return array<string, mixed>
     */
    private function field(array $field, string $formId, array $classes, ?SubmitResult $result, callable $template): array
    {
        $type = Plugin::getInstance()->getFieldTypes()->of($field);
        $id = "$formId-{$field['handle']}";
        $value = $result !== null ? ($result->values[$field['uid']] ?? null) : $type->defaultValue();
        $errors = $result->errors[$field['uid']] ?? [];
        $instructions = trim((string)$field['instructions']);
        $describedBy = implode(' ', array_filter([
            $instructions !== '' ? "$id-help" : null,
            $errors !== [] ? "$id-error" : null,
        ])) ?: null;
        $invalid = $errors !== [] ? 'true' : null;
        $required = $type::hasValue() && $field['required'];
        $control = [
            'aria-invalid' => $invalid,
            'data-qf-control' => true,
        ];

        $options = [];
        $attributes = null;
        $focusId = $id;
        $input = $type::inputTemplate();
        if ($input === 'choices' && method_exists($type, 'optionValues')) {
            $chosen = array_map('strval', is_array($value) ? $value : ($value === null ? [] : [$value]));
            $many = ($type->inputAttributes()['type'] ?? '') === 'checkbox';
            foreach ($field['settings']['options'] as $i => $option) {
                $optionId = "$id-" . ($i + 1);
                $focusId = $i === 0 ? $optionId : $focusId;
                $options[] = [
                    'id' => $optionId,
                    'label' => (string)$option['label'],
                    'attributes' => Html::renderTagAttributes([
                        'type' => $many ? 'checkbox' : 'radio',
                        'id' => $optionId,
                        'name' => $field['handle'] . ($many ? '[]' : ''),
                        'value' => (string)$option['value'],
                        'class' => trim($classes['choiceInput'] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null,
                        'checked' => in_array((string)$option['value'], $chosen, true),
                        'required' => $required && !$many,
                    ] + $control),
                ];
            }
        } elseif ($input === 'consent') {
            $attributes = Html::renderTagAttributes([
                'type' => 'checkbox',
                'id' => $id,
                'name' => $field['handle'],
                'value' => '1',
                'class' => trim($classes['choiceInput'] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null,
                'checked' => $value === true,
                'required' => $required,
            ] + $control);
        } elseif ($input === 'select') {
            $chosen = is_scalar($value) ? (string)$value : '';
            $attributes = Html::renderTagAttributes([
                'id' => $id,
                'name' => $field['handle'],
                'class' => trim($classes['select'] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null,
                'required' => $required,
                'aria-describedby' => $describedBy,
            ] + $control);
            if (($field['settings']['placeholder'] ?? '') !== '' || !$required || $chosen === '') {
                $options[] = ['label' => (string)($field['settings']['placeholder'] ?? ''), 'value' => '', 'selected' => $chosen === ''];
            }
            foreach ($field['settings']['options'] as $option) {
                $options[] = ['label' => (string)$option['label'], 'value' => (string)$option['value'], 'selected' => (string)$option['value'] === $chosen];
            }
        } elseif ($type::hasValue()) {
            $classPart = $input === 'textarea' ? 'textarea' : 'input';
            $attributes = Html::renderTagAttributes([
                'id' => $id,
                'name' => $field['handle'],
                ...($input === 'textarea' ? [] : ['value' => is_scalar($value) ? (string)$value : null]),
                ...$type->inputAttributes(),
                'class' => $input === 'hidden' ? null : (trim($classes[$classPart] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null),
                'required' => $required,
                'aria-describedby' => $describedBy,
            ] + $control);
        }

        return [
            'uid' => $field['uid'],
            'type' => $field['type'],
            'handle' => $field['handle'],
            'id' => $id,
            'focusId' => $focusId,
            'label' => (string)$field['label'],
            'hideLabel' => (bool)$field['hideLabel'],
            'instructions' => $instructions,
            'required' => $required,
            'errors' => $errors,
            'isGroup' => $type::isGroup(),
            'hasValue' => $type::hasValue(),
            'value' => is_scalar($value) ? (string)$value : '',
            'settings' => $field['settings'],
            'paragraphs' => $field['type'] === 'paragraph' ? self::paragraphs((string)($field['settings']['text'] ?? '')) : [],
            'inputTemplate' => $template('inputs/' . $input),
            'attributes' => $attributes,
            'options' => $options,
            'describedBy' => $describedBy,
            'wrapperAttributes' => Html::renderTagAttributes([
                'class' => trim($classes['field'] . ($errors !== [] ? " {$classes['fieldInvalid']}" : '')) ?: null,
                'data-qf-field' => $field['handle'],
                'data-qf-focus' => $type::hasValue() ? $focusId : null,
            ]),
        ];
    }

    /**
     * A template by name: the given folder's if it has one, else the plugin's (which the project's own
     * `templates/_quick-forms/` replaces).
     */
    private function template(string $folder, string $name): string
    {
        if ($folder !== '' && Compat::siteTemplateExists("$folder/$name")) {
            return "$folder/$name";
        }

        return self::TEMPLATE_ROOT . "/$name";
    }
}
