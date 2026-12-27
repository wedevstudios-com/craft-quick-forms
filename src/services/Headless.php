<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\models\Site;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;

/**
 * Forms for sites that draw them themselves: one public description of a form, a start token, and a submit that
 * runs the same checks as a post from a page. The JSON endpoints ({@see \wedevstudios\quickforms\controllers\HeadlessController})
 * and GraphQL ({@see \wedevstudios\quickforms\gql\Queries}, {@see \wedevstudios\quickforms\gql\Mutations}) both
 * call this, and only this.
 *
 * A headless submit needs a start token, from {@see start()}, or a passed captcha: without either it's refused
 * before anything else is looked at. Everything after that is {@see Submit::submit()}: the time trap, the proof
 * of work, the rate limit, the rules, validation, the content checks, and a token that can only be used once.
 */
final class Headless extends Component
{
    /** The form settings a description includes: what a front end needs to draw the form and its buttons. */
    public const PUBLIC_SETTINGS = ['submitLabel', 'nextLabel', 'backLabel', 'saveLabel', 'errorMessage', 'showProgress', 'display', 'showResults'];

    /**
     * A form a headless site may describe or send: one that exists and is on, by handle or UID.
     */
    public function form(mixed $reference): ?Form
    {
        if (!is_string($reference) || $reference === '' || strlen($reference) > 64) {
            return null;
        }
        $forms = Plugin::getInstance()->getForms();
        $form = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-/', $reference) === 1 ? $forms->getByUid($reference) : $forms->getByHandle($reference);

        return $form !== null && $form->isEnabled() ? $form : null;
    }

    /**
     * A site by handle, or the current site. Null for a handle that isn't a site.
     */
    public function site(mixed $handle): ?Site
    {
        $sites = Craft::$app->getSites();
        if ($handle === null || $handle === '') {
            return $sites->getCurrentSite();
        }

        return is_string($handle) ? $sites->getSiteByHandle($handle) : null;
    }

    /**
     * What a front end needs to draw a form, in a site's language: its pages, rows and fields with their settings,
     * its rules, and what a submit needs. Nothing about where answers go: no notifications, integrations or
     * storage settings.
     *
     * @return array<string, mixed>
     */
    public function schema(Form $form, Site $site): array
    {
        $plugin = Plugin::getInstance();
        $document = $plugin->getTranslations()->forDocument($form->id, $form->document, $site);
        $types = $plugin->getFieldTypes();
        $settings = $document['settings'];
        $describe = static function(array $field) use (&$describe, $types): ?array {
            $type = $types->classOf((string)$field['type']);
            if ($type === null) {
                return null;
            }
            $fieldSettings = $field['settings'];
            $options = null;
            if (isset($fieldSettings['options']) && is_array($fieldSettings['options'])) {
                // Scores stay on the server, or a quiz would give its answers away.
                $options = array_map(static fn(array $option): array => [
                    'value' => (string)$option['value'],
                    'label' => (string)$option['label'],
                    'selected' => (bool)($option['selected'] ?? false),
                ], $fieldSettings['options']);
            }
            $subfields = null;
            if (isset($fieldSettings['fields']) && is_array($fieldSettings['fields'])) {
                $subfields = array_values(array_filter(array_map($describe, $fieldSettings['fields'])));
            }
            unset($fieldSettings['options'], $fieldSettings['fields']);

            return [
                'uid' => $field['uid'],
                'handle' => $field['handle'],
                'type' => $field['type'],
                'label' => (string)$field['label'],
                'instructions' => (string)$field['instructions'],
                'required' => (bool)$field['required'],
                'hideLabel' => (bool)$field['hideLabel'],
                'hasValue' => $type::hasValue(),
                'valueKind' => $type::hasValue() ? $type::valueKind() : null,
                'options' => $options,
                'fields' => $subfields,
                'settings' => $fieldSettings,
            ];
        };
        $pages = [];
        foreach ($document['pages'] as $page) {
            $rows = [];
            foreach ($page['rows'] as $row) {
                $fields = array_values(array_filter(array_map($describe, $row['fields'])));
                if ($fields !== []) {
                    $rows[] = ['fields' => $fields];
                }
            }
            $pages[] = ['uid' => $page['uid'], 'label' => (string)$page['label'], 'rows' => $rows];
        }
        $providers = $plugin->getSpam()->providers();
        $captcha = $settings['captcha'] !== '' && $providers->hasCaptcha($settings['captcha'])
            ? ['provider' => $settings['captcha'], 'siteKey' => $providers->siteKey($settings['captcha'])]
            : null;

        return [
            'uid' => $form->uid,
            'handle' => $form->handle,
            'name' => (string)$document['name'],
            'language' => $site->language,
            'settings' => array_intersect_key($settings, array_flip(self::PUBLIC_SETTINGS)),
            'pages' => $pages,
            'rules' => $plugin->getLogic()->spec($document)['rules'],
            'protection' => [
                'wait' => (int)$settings['minSeconds'],
                'proofOfWork' => (bool)$settings['proofOfWork'],
                'captcha' => $captcha,
            ],
        ];
    }

    /**
     * A start token for one submit, with what to do before sending it: wait at least `wait` seconds (the time
     * trap) and solve `proof`, the proof of work, when the form asks for one. Counts a start in the form's funnel.
     *
     * @return array{form: string, token: string, wait: int, proof: array<string, mixed>|null, today: string}
     */
    public function start(Form $form): array
    {
        $plugin = Plugin::getInstance();
        $tokens = $plugin->getTokens();
        $settings = $form->document['settings'];
        $token = $tokens->issue($form->uid);
        $plugin->getFunnel()->count($form, 'start');

        return [
            'form' => $form->uid,
            'token' => $token,
            'wait' => (int)$settings['minSeconds'],
            'proof' => $settings['proofOfWork'] ? $tokens->challenge(explode('.', $token)[1]) : null,
            'today' => $plugin->getLogic()->today(),
        ];
    }

    /**
     * Sends a form's answers, by field handle. Refused, with status 400, without a start token or a captcha
     * answer; otherwise the status is 200 for a result that went through and 422 for one with errors, and the
     * body is what the page's own script gets.
     *
     * @param array<string, mixed> $answers By field handle
     * @param array{token?: mixed, captcha?: mixed, proof?: mixed} $protection
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function submit(Form $form, array $answers, array $protection, Site $site): array
    {
        $token = is_string($protection['token'] ?? null) ? $protection['token'] : '';
        $captcha = is_string($protection['captcha'] ?? null) ? $protection['captcha'] : '';
        $provider = (string)$form->document['settings']['captcha'];
        $hasCaptcha = $provider !== '' && Plugin::getInstance()->getSpam()->providers()->hasCaptcha($provider);
        if ($token === '' && ($captcha === '' || !$hasCaptcha)) {
            return [400, ['success' => false, 'message' => self::refusal()]];
        }

        $input = $answers;
        // The plugin's own values never come from the answers.
        unset($input['qf']);
        $input['qf'] = array_filter([
            'form' => $form->uid,
            'stamp' => $token,
            'pow' => is_string($protection['proof'] ?? null) ? $protection['proof'] : null,
        ], static fn($value) => $value !== null && $value !== '');
        if ($captcha !== '' && $hasCaptcha) {
            $input[\wedevstudios\quickforms\spam\Providers::RESPONSE_FIELDS[$provider]] = $captcha;
        }
        $submit = Plugin::getInstance()->getSubmit();
        $result = $submit->submit($form, $input, $site, captchaForStamp: $token === '', anonymous: true);

        return [$result->success ? 200 : 422, $submit->json($form, $result)];
    }

    /**
     * Keeps one file for a form's upload field, sent with the start token, and answers with the token to put in
     * the field's answer. Status 400 without a start token.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function upload(Form $form, mixed $field, mixed $token, Site $site): array
    {
        if (!is_string($token) || $token === '') {
            return [400, ['success' => false, 'message' => self::refusal()]];
        }

        return Plugin::getInstance()->getSubmit()->act($form, 'upload', ['qf' => ['form' => $form->uid, 'field' => $field, 'stamp' => $token]], $site);
    }

    public static function refusal(): string
    {
        return Craft::t('quick-forms', 'Start the form first: a submit needs its start token, or the answer to its captcha.');
    }

    /**
     * A result's errors as a list, for GraphQL: each with the field's handle, or none for the form's own.
     *
     * @param array<string, mixed> $json From {@see Submit::json()}
     * @return list<array{field: string|null, message: string}>
     */
    public static function errorList(array $json): array
    {
        $list = [];
        foreach ($json['errors'] ?? [] as $handle => $messages) {
            foreach ((array)$messages as $message) {
                $list[] = ['field' => is_string($handle) && $handle !== '' ? $handle : null, 'message' => (string)$message];
            }
        }

        return $list;
    }

    /** Whether a result is what {@see SubmitResult} gives for a post that went through. */
    public static function succeeded(array $json): bool
    {
        return ($json['success'] ?? false) === true;
    }
}
