<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\helpers\Html;
use craft\helpers\Json;
use Twig\Markup;
use wedevstudios\quickforms\cache\Blitz;
use wedevstudios\quickforms\events\RenderEvent;
use wedevstudios\quickforms\fields\Composite;
use wedevstudios\quickforms\fields\FileUpload;
use wedevstudios\quickforms\fields\Payment;
use wedevstudios\quickforms\fields\Product;
use wedevstudios\quickforms\fields\Scale;
use wedevstudios\quickforms\fields\Signature;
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
    /**
     * A form about to be drawn on a page: change its options.
     *
     * @see RenderEvent
     */
    public const EVENT_BEFORE_RENDER = 'beforeRender';

    /** The template root of the form templates. */
    public const TEMPLATE_ROOT = '_quick-forms';

    /** @var array<string, SubmitResult> Posts in this request, by form UID */
    private array $results = [];

    /** @var array<string, int> How often each form has been rendered in this request, by UID */
    private array $counts = [];

    /** @var array<string, mixed> The document of the form being rendered */
    private array $document = [];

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
     * @param array<array-key, mixed> $options `theme`, `classes`, `templates`, `includeCss`, `includeJs`, and
     *   `display` (`standard` or `conversational`) to show it other than its setting says
     */
    public function render(Form|string|null $form, array $options = []): Markup
    {
        if (is_string($form)) {
            $form = Plugin::getInstance()->getForms()->getByHandle($form);
        }
        if ($form === null || !$form->isEnabled() || $form->isTrashed()) {
            return new Markup('', 'UTF-8');
        }
        if ($this->hasEventHandlers(self::EVENT_BEFORE_RENDER)) {
            $event = new RenderEvent(['form' => $form, 'options' => $options]);
            $this->trigger(self::EVENT_BEFORE_RENDER, $event);
            $options = $event->options;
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
        $this->document = $document;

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
            'templates' => ['field' => $template('field'), 'results' => $template('results')],
        ];

        // Pages that show the form are refreshed when it changes; a page with one visitor's own state isn't cached.
        Blitz::tagPage((int)$form->id);
        if ($result !== null) {
            Blitz::dontCachePage();
        }
        if ($result !== null && $result->success) {
            return Compat::renderSiteTemplate($template('success'), $common + [
                'paragraphs' => self::paragraphs((string)$result->message),
                'link' => null,
                'results' => $result->results !== null ? $plugin->getResults()->forVisitors($result->results) : null,
            ]);
        }
        // Back from paying: how the payment went, from the signed link the visitor came back with.
        $paid = $result === null ? $plugin->getPayments()->shownAfterPaying($form, Payments::tokenInRequest()) : null;
        if ($paid !== null) {
            Blitz::dontCachePage();

            return Compat::renderSiteTemplate($template('success'), $common + [
                'paragraphs' => self::paragraphs($paid['message']),
                'link' => $paid['link'],
                'results' => null,
            ]);
        }

        // What shows, and what calculations come to, for the answers so far: the defaults, or what was posted.
        $types = $plugin->getFieldTypes();
        $values = [];
        foreach ($plugin->getDocuments()->fieldsOf($document) as $uid => $field) {
            $type = $types->of($field);
            if ($type::hasValue()) {
                $values[$uid] = match (true) {
                    $result !== null => $result->values[$uid] ?? null,
                    // The builder's preview, with test answers.
                    is_array($options['values'] ?? null) && array_key_exists($uid, $options['values']) => $options['values'][$uid],
                    default => $type->defaultValue(),
                };
            }
        }
        $logic = $plugin->getLogic();
        $state = $logic->resolve($document, $values);
        $multiPage = count($document['pages']) > 1;
        // One question at a time: the form's setting, or what the template asks for.
        $display = is_string($options['display'] ?? null) && in_array($options['display'], ['standard', 'conversational'], true)
            ? $options['display'] : (string)($document['settings']['display'] ?? 'standard');
        $conversational = $display === 'conversational';

        $pages = [];
        $summary = [];
        $anyRequired = false;
        foreach ($document['pages'] as $p => $page) {
            $rows = [];
            foreach ($page['rows'] as $row) {
                $fields = [];
                foreach ($row['fields'] as $field) {
                    $uid = $field['uid'];
                    $value = $types->of($field)::isComputed() ? ($state['values'][$uid] ?? null) : ($values[$uid] ?? null);
                    $view = $this->field($field, $id, $classes, $value, $result->errors[$uid] ?? [], $template, shown: $state['fields'][$uid] ?? true);
                    foreach ($view['errors'] as $message) {
                        $summary[] = ['href' => '#' . $view['focusId'], 'message' => $message];
                    }
                    $anyRequired = $anyRequired || !empty($view['required']);
                    $fields[] = $view;
                }
                $rows[] = ['fields' => $fields];
            }
            $pages[] = [
                'uid' => $page['uid'],
                'label' => $multiPage ? (trim((string)$page['label']) !== '' ? (string)$page['label'] : Craft::t('quick-forms', 'Page {number}', ['number' => $p + 1])) : (string)$page['label'],
                'titleId' => "$id-page-" . ($p + 1),
                'rows' => $rows,
                'attributes' => Html::renderTagAttributes([
                    'class' => $classes['page'] ?: null,
                    'data-qf-page' => $page['uid'],
                    'aria-labelledby' => $multiPage ? "$id-page-" . ($p + 1) : null,
                    'hidden' => !($state['pages'][$page['uid']] ?? true),
                    // Skipped by a rule, for the script, which hides the other pages too.
                    'data-qf-off' => !($state['pages'][$page['uid']] ?? true),
                ]),
            ];
        }
        $formSettings = $document['settings'];
        $capture = array_values(array_unique(array_filter([
            ...($formSettings['captureUtm'] ? Documents::UTM_PARAMETERS : []),
            ...(preg_split('/[\s,]+/', trim((string)$formSettings['captureParameters'])) ?: []),
        ])));

        $formError = $result?->formError;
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
            // What the asterisk after a label means, said once (WCAG 3.3.2). Screen readers hear "required" from each field.
            'requiredNote' => $anyRequired ? Craft::t('quick-forms', 'Fields marked * are required.') : null,
            'multiPage' => $multiPage,
            'conversational' => $conversational,
            'nextLabel' => (string)$formSettings['nextLabel'],
            'backLabel' => (string)$formSettings['backLabel'],
            'saveLabel' => $formSettings['allowResume'] ? (string)$formSettings['saveLabel'] : null,
            'progress' => $multiPage && $formSettings['showProgress'] ? ['id' => "$id-progress"] : null,
            'review' => $multiPage && $formSettings['showSummary'] ? ['id' => "$id-review", 'title' => Craft::t('quick-forms', 'Check your answers')] : null,
            'submitHidden' => !$state['submit'],
            // A field only bots fill in. People don't see it, and screen readers and the tab key skip it.
            'honeypot' => $formSettings['honeypot'] ? [
                'id' => "$id-url",
                'label' => Craft::t('quick-forms', 'Leave this field empty'),
            ] : null,
            'captcha' => $captcha,
            'formAttributes' => Html::renderTagAttributes([
                'method' => 'post',
                'accept-charset' => 'UTF-8',
                // Without the script, files go with the post.
                'enctype' => array_filter($plugin->getUploads()->fileFields($document), static fn(array $field) => $field['type'] === 'file') !== [] ? 'multipart/form-data' : null,
                'class' => $classes['form'] ?: null,
                'data-qf' => true,
                'data-qf-form' => $form->uid,
                // A form AI agents in the browser may fill in (WebMCP). Never `toolautosubmit`: the visitor sends it.
                'toolname' => $formSettings['agentTool'] ? $form->handle : null,
                'tooldescription' => $formSettings['agentTool']
                    ? (trim((string)$formSettings['agentDescription']) ?: (trim((string)$formSettings['description']) ?: (string)$document['name']))
                    : null,
                'data-qf-context' => Compat::contextUrl($form->uid),
                'data-qf-classes' => Json::encode(array_intersect_key($classes, array_flip([
                    'fieldInvalid', 'error', 'inputInvalid', 'summary', 'summaryLink', 'success', 'visuallyHidden',
                    'reviewList', 'reviewTerm', 'reviewAnswer', 'secondaryButton', 'savedLink',
                    'results', 'resultsTitle', 'resultsField', 'resultsTable', 'resultsBar', 'questionCount',
                ]))),
                'data-qf-text' => Json::encode([
                    'sending' => Craft::t('quick-forms', 'Sending your answers…'),
                    'failed' => Craft::t('quick-forms', 'We couldn’t send your answers. Check your connection and try again.'),
                    'error' => Craft::t('quick-forms', 'Error:'),
                ] + ($multiPage ? [
                    'progress' => Craft::t('quick-forms', 'Page {page} of {pages}'),
                    'change' => Craft::t('quick-forms', 'Change'),
                    'notAnswered' => Craft::t('quick-forms', 'Not answered'),
                ] : []) + ($multiPage || $conversational ? [
                    'checking' => Craft::t('quick-forms', 'Checking your answers…'),
                ] : []) + ($conversational ? [
                    'question' => Craft::t('quick-forms', 'Question {number} of {total}'),
                ] : []) + ($formSettings['allowResume'] ? [
                    'saving' => Craft::t('quick-forms', 'Saving your answers…'),
                    'saved' => Craft::t('quick-forms', 'Your answers are saved until {date}. To carry on, open this link on this or another device. Anyone with the link can see your answers, so keep it to yourself.'),
                    'copy' => Craft::t('quick-forms', 'Copy the link'),
                    'copied' => Craft::t('quick-forms', 'The link is copied.'),
                    'resumed' => Craft::t('quick-forms', 'Welcome back. Your saved answers are filled in.'),
                    'resumeFailed' => Craft::t('quick-forms', 'This link to your saved answers has expired or was already used.'),
                ] : []) + ($formSettings['allowEditing'] && $formSettings['storeData'] ? [
                    'editing' => Craft::t('quick-forms', 'You’re changing the answers you sent. Files and signatures stay as they were.'),
                    'editFailed' => Craft::t('quick-forms', 'This link to change your answers has expired.'),
                ] : [])),
                'data-qf-logic' => $logic->hasLogic($document) ? Json::encode($logic->spec($document) + ['language' => $site->language]) : null,
                'data-qf-paged' => $multiPage ? Json::encode([
                    'resume' => $formSettings['allowResume'],
                    'partials' => $formSettings['savePartials'],
                ]) : null,
                'data-qf-resume' => !$multiPage && $formSettings['allowResume'] ? true : null,
                'data-qf-conversation' => $conversational ? true : null,
                'data-qf-edit' => $formSettings['allowEditing'] && $formSettings['storeData'] ? true : null,
                'data-qf-capture' => $capture !== [] ? implode(',', $capture) : null,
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
     * @param string[] $errors
     * @param callable(string): string $template
     * @param string|null $name The input's name: the handle, or `parent[handle]` inside a group
     * @param string|null $id The input's ID
     * @param string|null $ariaLabel A label for the input itself, for a table's cells
     * @return array<string, mixed>
     */
    private function field(array $field, string $formId, array $classes, mixed $value, array $errors, callable $template, ?string $name = null, ?string $id = null, ?string $ariaLabel = null, bool $shown = true): array
    {
        $type = Plugin::getInstance()->getFieldTypes()->of($field);
        // A field inside a group, repeater or table: its handle is only unique there.
        $isSub = $name !== null;
        $name ??= $field['handle'];
        $id ??= "$formId-{$field['handle']}";
        $instructions = trim((string)$field['instructions']);
        $describedBy = implode(' ', array_filter([
            $instructions !== '' ? "$id-help" : null,
            $errors !== [] ? "$id-error" : null,
        ])) ?: null;
        $invalid = $errors !== [] ? 'true' : null;
        $required = $type::canBeRequired() && $field['required'];
        $control = [
            'aria-invalid' => $invalid,
            'aria-label' => $ariaLabel,
            'data-qf-control' => true,
            // For AI agents in the browser (WebMCP), which read the label when there's no more to say.
            'toolparamdescription' => ($this->document['settings']['agentTool'] ?? false) && $instructions !== ''
                ? rtrim((string)$field['label'], '.?:') . '. ' . $instructions
                : null,
        ];

        $options = [];
        $parts = [];
        $extra = $type instanceof Payment ? ['payment' => $type->describe($this->document)] : [];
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
                        'name' => $name . ($many ? '[]' : ''),
                        'value' => (string)$option['value'],
                        'class' => trim($classes['choiceInput'] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null,
                        'checked' => in_array((string)$option['value'], $chosen, true),
                        'required' => $required && !$many,
                    ] + $control),
                ];
            }
        } elseif ($type instanceof Scale) {
            $chosen = is_scalar($value) ? (string)$value : '';
            $points = $type->points();
            $stars = ($field['settings']['style'] ?? '') === 'stars';
            $low = trim((string)($field['settings']['lowLabel'] ?? ''));
            $high = trim((string)($field['settings']['highLabel'] ?? ''));
            foreach ($points as $i => $point) {
                $optionId = "$id-" . ($i + 1);
                $focusId = $i === 0 ? $optionId : $focusId;
                $options[] = [
                    'id' => $optionId,
                    'label' => $stars ? Craft::t('quick-forms', '{num, plural, =1{# star} other{# stars}}', ['num' => $point]) : (string)$point,
                    'hint' => match (true) {
                        $i === 0 && $low !== '' => $low,
                        $i === count($points) - 1 && $high !== '' => $high,
                        default => null,
                    },
                    'attributes' => Html::renderTagAttributes([
                        'type' => 'radio',
                        'id' => $optionId,
                        'name' => $name,
                        'value' => (string)$point,
                        'class' => trim($classes['scaleInput'] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null,
                        'checked' => (string)$point === $chosen,
                        'required' => $required,
                    ] + $control),
                ];
            }
            $extra['scale'] = ['stars' => $stars, 'low' => $low, 'high' => $high];
        } elseif ($input === 'consent') {
            $attributes = Html::renderTagAttributes([
                'type' => 'checkbox',
                'id' => $id,
                'name' => $name,
                'value' => '1',
                'class' => trim($classes['choiceInput'] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null,
                'checked' => $value === true,
                'required' => $required,
            ] + $control);
        } elseif ($input === 'select') {
            $chosen = is_scalar($value) ? (string)$value : '';
            $attributes = Html::renderTagAttributes([
                'id' => $id,
                'name' => $name,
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
        } elseif ($type instanceof Product) {
            // Variants on sale now, with their price, and how many when the field asks.
            $chosen = is_array($value) ? (string)($value['variant'] ?? '') : '';
            $attributes = Html::renderTagAttributes([
                'id' => $id,
                'name' => "{$name}[variant]",
                'class' => trim($classes['select'] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null,
                'required' => $required,
                'aria-describedby' => $describedBy,
            ] + $control);
            $options[] = ['label' => (string)($field['settings']['placeholder'] ?? ''), 'value' => '', 'selected' => $chosen === ''];
            foreach ($type->variants((int)Craft::$app->getSites()->getCurrentSite()->id) as $variant) {
                $options[] = ['label' => $variant['label'], 'value' => (string)$variant['id'], 'selected' => (string)$variant['id'] === $chosen];
            }
            if ($field['settings']['quantity'] ?? false) {
                $extra['quantity'] = [
                    'id' => "$id-qty",
                    'label' => Craft::t('quick-forms', 'How many'),
                    'attributes' => Html::renderTagAttributes([
                        'type' => 'number',
                        'id' => "$id-qty",
                        'name' => "{$name}[qty]",
                        'value' => is_array($value) && isset($value['qty']) ? (string)$value['qty'] : '1',
                        'min' => 1,
                        'max' => (int)($field['settings']['maxQuantity'] ?? 10),
                        'step' => 1,
                        'inputmode' => 'numeric',
                        'class' => $classes['input'] ?: null,
                        'required' => true,
                    ]),
                ];
            }
        } elseif ($type instanceof FileUpload) {
            // The files sent already, which stay unless the visitor unticks them (the script shows Remove buttons).
            $uploads = Plugin::getInstance()->getUploads();
            $files = $isSub ? [] : $uploads->shown($field, $value);
            $describedBy = implode(' ', array_filter([$instructions !== '' ? "$id-help" : null, "$id-rules", $errors !== [] ? "$id-error" : null]));
            $attributes = Html::renderTagAttributes([
                'id' => $id,
                'name' => $name . '[]',
                ...$type->inputAttributes(),
                'class' => trim($classes['fileInput'] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null,
                'required' => $required && $files === [],
                'aria-describedby' => $describedBy,
                'data-qf-upload' => Json::encode([
                    'max' => $type->maxFiles(),
                    'bytes' => $type->maxBytes(),
                    'extensions' => $uploads->extensions($field),
                    'text' => [
                        'sending' => Craft::t('quick-forms', 'Sending “{name}”…'),
                        'sent' => Craft::t('quick-forms', '“{name}” is sent.'),
                        'removed' => Craft::t('quick-forms', '“{name}” is removed.'),
                        'remove' => Craft::t('quick-forms', 'Remove'),
                        'failed' => Craft::t('quick-forms', '“{name}” couldn’t be sent. Check your connection and try again.'),
                        'tooBig' => Craft::t('quick-forms', '“{name}” is too big. Files can be at most {max}.', ['max' => Uploads::size($type->maxBytes())]),
                        'wrongType' => Craft::t('quick-forms', '“{name}” isn’t a kind of file this field takes. It takes {list}.', ['list' => implode(', ', array_map(static fn($item) => ".$item", $uploads->extensions($field)))]),
                        'tooMany' => Craft::t('quick-forms', '“{label}” takes {count, plural, =1{one file} other{# files}} at most.', ['label' => $type->label(), 'count' => $type->maxFiles()]),
                    ],
                ]),
            ] + $control);
            $extra = [
                'files' => $files,
                'rules' => $type->rules(),
                'name' => $name,
                'keepLabel' => Craft::t('quick-forms', 'Keep'),
            ];
        } elseif ($type instanceof Signature) {
            $draw = (bool)($field['settings']['allowDrawing'] ?? true) && Plugin::getInstance()->getUploads()->volume() !== null;
            $attributes = Html::renderTagAttributes([
                'type' => 'text',
                'id' => $id,
                'name' => "{$name}[typed]",
                'value' => is_array($value) ? (string)($value['typed'] ?? '') : '',
                'autocomplete' => 'name',
                'class' => trim($classes['input'] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null,
                'required' => $required && !$draw,
                'data-qf-typed' => true,
            ] + $control);
            $extra = [
                'name' => $name,
                'signature' => [
                    'draw' => $draw,
                    'typedLabel' => $draw ? Craft::t('quick-forms', 'Or type your full name') : Craft::t('quick-forms', 'Type your full name'),
                    'padLabel' => Craft::t('quick-forms', 'Draw your signature'),
                    'clearLabel' => Craft::t('quick-forms', 'Clear the drawing'),
                    'config' => Json::encode([
                        'empty' => Craft::t('quick-forms', 'Signature pad, empty. If you can’t draw, type your full name instead.'),
                        'signed' => Craft::t('quick-forms', 'Signature pad, with your signature.'),
                        'cleared' => Craft::t('quick-forms', 'The drawing is cleared.'),
                        'drawn' => Craft::t('quick-forms', 'Signed with a drawing'),
                    ]),
                ],
            ];
        } elseif ($type instanceof Composite) {
            $parts = $this->parts($type, $formId, $classes, $value, $template, $name, $id);
        } elseif ($type::isComputed()) {
            $attributes = Html::renderTagAttributes([
                'id' => $id,
                'class' => $classes['output'] ?: null,
                'data-qf-calc' => $field['handle'],
                'aria-describedby' => $describedBy,
            ]);
        } elseif ($type::hasValue()) {
            $classPart = $input === 'textarea' ? 'textarea' : 'input';
            $attributes = Html::renderTagAttributes([
                'id' => $id,
                'name' => $name,
                ...($input === 'textarea' ? [] : ['value' => is_scalar($value) ? (string)$value : null]),
                ...$type->inputAttributes(),
                'class' => $input === 'hidden' ? null : (trim($classes[$classPart] . ($errors !== [] ? " {$classes['inputInvalid']}" : '')) ?: null),
                'required' => $required,
                'aria-describedby' => $describedBy,
            ] + $control);
        }

        return $parts + $extra + [
            'uid' => $field['uid'],
            'type' => $field['type'],
            'handle' => $field['handle'],
            'id' => $id,
            'focusId' => $type instanceof Composite ? ($parts['focusId'] ?? $id) : $focusId,
            'label' => (string)$field['label'],
            'hideLabel' => (bool)$field['hideLabel'],
            'instructions' => $instructions,
            'required' => $required,
            'errors' => $errors,
            'isGroup' => $type::isGroup(),
            'hasValue' => $type::hasValue(),
            'value' => is_scalar($value) ? (string)$value : '',
            'display' => $type::isComputed() ? $type->valueAsText($value) : '',
            'settings' => $field['settings'],
            'paragraphs' => $field['type'] === 'paragraph' ? self::paragraphs((string)($field['settings']['text'] ?? '')) : [],
            'inputTemplate' => $template('inputs/' . $input),
            'attributes' => $attributes,
            'options' => $options,
            'describedBy' => $describedBy,
            'wrapperAttributes' => Html::renderTagAttributes([
                'class' => trim($classes['field'] . ($errors !== [] ? " {$classes['fieldInvalid']}" : '')) ?: null,
                'data-qf-field' => $isSub ? null : $field['handle'],
                'data-qf-sub' => $isSub ? $field['handle'] : null,
                'data-qf-focus' => !$isSub && $type::hasValue() && !$type::isComputed() ? ($type instanceof Composite ? ($parts['focusId'] ?? $id) : $focusId) : null,
                'data-qf-prefill' => !$isSub && $field['prefill'] !== '' ? $field['prefill'] : null,
                'hidden' => !$shown,
            ]),
        ];
    }

    /**
     * The inner fields of a group, repeater or table: a group's once, a repeater's or table's for each item, and
     * once more with `__qfi__` for the index, for the script to copy when a visitor adds an item.
     *
     * @param array<string, string> $classes
     * @param callable(string): string $template
     * @return array<string, mixed>
     */
    private function parts(Composite $type, string $formId, array $classes, mixed $value, callable $template, string $name, string $id): array
    {
        $subs = $type->field['settings']['fields'];
        $isTable = $type::inputTemplate() === 'table';
        $item = function(array $answers, int|string $index) use ($type, $subs, $formId, $classes, $template, $name, $id, $isTable): array {
            $views = [];
            $number = is_int($index) ? $index + 1 : '__qfn__';
            foreach ($subs as $sub) {
                $subType = Plugin::getInstance()->getFieldTypes()->of($sub);
                $prefix = $type::hasItems() ? "{$name}[$index]" : $name;
                $idPrefix = $type::hasItems() ? "$id-$index" : $id;
                $views[] = $this->field(
                    $sub,
                    $formId,
                    $classes,
                    array_key_exists($sub['uid'], $answers) ? $answers[$sub['uid']] : ($answers === [] ? $subType->defaultValue() : null),
                    [],
                    $template,
                    "{$prefix}[{$sub['handle']}]",
                    "$idPrefix-{$sub['handle']}",
                    $isTable ? Craft::t('quick-forms', '{column}, row {number}', ['column' => $subType->label(), 'number' => $number]) : null,
                );
            }

            return [
                'title' => Craft::t('quick-forms', '{item} {number}', ['item' => $type->itemLabel(), 'number' => $number]),
                'fields' => $views,
            ];
        };

        if (!$type::hasItems()) {
            $group = $item(is_array($value) ? $value : [], 0);

            return ['subfields' => $group['fields'], 'focusId' => $group['fields'][0]['focusId'] ?? $id];
        }
        $answers = is_array($value) ? array_values($value) : [];
        $count = max(count($answers), (int)$type->field['settings']['min'], 1);
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = $item(is_array($answers[$i] ?? null) ? $answers[$i] : [], $i);
        }
        $columns = [];
        foreach ($subs as $sub) {
            $subType = Plugin::getInstance()->getFieldTypes()->of($sub);
            $columns[] = ['label' => $subType->label(), 'required' => $sub['required'], 'instructions' => trim((string)$sub['instructions'])];
        }
        $addLabel = trim((string)$type->field['settings']['addLabel']);

        return [
            'items' => $items,
            'itemTemplate' => $item([], '__qfi__'),
            'columns' => $columns,
            'min' => (int)$type->field['settings']['min'],
            'max' => (int)$type->field['settings']['max'],
            'addLabel' => $addLabel !== '' ? $addLabel : Craft::t('quick-forms', 'Add another {item}', ['item' => mb_strtolower($type->itemLabel())]),
            'removeLabel' => Craft::t('quick-forms', 'Remove'),
            'focusId' => $items[0]['fields'][0]['focusId'] ?? $id,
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
