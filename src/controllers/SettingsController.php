<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Settings;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\spam\Providers;
use wedevstudios\quickforms\web\Access;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response as YiiResponse;

/**
 * The plugin's settings, kept in project config by Craft under `plugins.quick-forms.settings`.
 */
final class SettingsController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::MANAGE_SETTINGS),
            'save' => Access::change(Permissions::MANAGE_SETTINGS),
            'layouts' => Access::view(Permissions::MANAGE_SETTINGS),
            'save-layout' => Access::change(Permissions::MANAGE_SETTINGS),
            'delete-layout' => Access::change(Permissions::MANAGE_SETTINGS),
        ];
    }

    /**
     * @param Settings|null $settings Settings that didn't save, with their errors
     */
    public function actionIndex(?Settings $settings = null): Response
    {
        $readOnly = !$this->allowsAdminChanges();
        $screen = $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Settings'))
            ->selectedSubnavItem('settings')
            ->contentTemplate('quick-forms/_settings/index', [
                'settings' => $settings ?? Plugin::getInstance()->getSettings(),
                'readOnly' => $readOnly,
                'services' => self::services(),
                'volumes' => self::volumes(),
            ]);
        if (!$readOnly) {
            $screen->action('quick-forms/settings/save');
        }

        return $screen;
    }

    public function actionSave(): ?YiiResponse
    {
        if (!$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-forms', 'Settings can’t be changed in this environment, because admin changes are turned off.'));
        }
        $plugin = Plugin::getInstance();
        $posted = (array)$this->request->getBodyParam('settings', []);
        // Craft keeps only the settings it's given, so every one is here: what was posted, else what's set now.
        $current = $plugin->getSettings();
        $settings = [];
        foreach ($current->getAttributes() as $name => $value) {
            if (!array_key_exists($name, $posted)) {
                $settings[$name] = $value;
                continue;
            }
            $new = $posted[$name];
            $settings[$name] = match (true) {
                is_bool($value) => (bool)$new,
                is_int($value) => is_numeric($new) ? (int)$new : -1,
                is_float($value) => is_numeric($new) ? (float)$new : -1.0,
                default => is_string($new) ? trim($new) : '',
            };
        }
        $model = clone $plugin->getSettings();
        $model->setAttributes($settings, false);
        if (!$model->validate() || !Craft::$app->getPlugins()->savePluginSettings($plugin, $settings)) {
            return $this->asModelFailure($model, Craft::t('quick-forms', 'Couldn’t save the settings.'), 'settings');
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Settings saved.'));
    }

    /**
     * Email layouts: templates of the site's that notifications can be wrapped in.
     *
     * @param array<string, string> $errors Errors of a layout that didn't save, by setting
     * @param array<string, string>|null $layout What was posted
     */
    public function actionLayouts(array $errors = [], ?array $layout = null): Response
    {
        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Email layouts'))
            ->selectedSubnavItem('settings')
            ->addCrumb(Craft::t('quick-forms', 'Settings'), 'quick-forms/settings')
            ->contentTemplate('quick-forms/_settings/layouts', [
                'layouts' => Plugin::getInstance()->getEmailLayouts()->all(),
                'readOnly' => !$this->allowsAdminChanges(),
                'errors' => $errors,
                'posted' => $layout,
            ]);
    }

    public function actionSaveLayout(): ?YiiResponse
    {
        if (!$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-forms', 'Settings can’t be changed in this environment, because admin changes are turned off.'));
        }
        $layout = [
            'uid' => $this->request->getBodyParam('uid') ?: null,
            'name' => (string)$this->request->getBodyParam('name', ''),
            'handle' => (string)$this->request->getBodyParam('handle', ''),
            'template' => (string)$this->request->getBodyParam('template', ''),
        ];
        if ($layout['uid'] !== null && !isset(Plugin::getInstance()->getEmailLayouts()->all()[$layout['uid']])) {
            throw new BadRequestHttpException();
        }
        try {
            Plugin::getInstance()->getEmailLayouts()->save($layout);
        } catch (InvalidFormException $e) {
            return $this->asFailure(Craft::t('quick-forms', 'The layout wasn’t saved.'), ['errors' => $e->errors], [
                'errors' => $e->errors,
                'layout' => $layout,
            ]);
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Layout saved.'));
    }

    public function actionDeleteLayout(): ?YiiResponse
    {
        if (!$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-forms', 'Settings can’t be changed in this environment, because admin changes are turned off.'));
        }
        Plugin::getInstance()->getEmailLayouts()->delete((string)$this->request->getRequiredBodyParam('uid'));

        return $this->asSuccess(Craft::t('quick-forms', 'Layout deleted.'));
    }

    /**
     * The volumes uploads can go to: those whose files have no public URLs.
     *
     * @return list<array{label: string, value: string}>
     */
    private static function volumes(): array
    {
        $options = [['label' => Craft::t('quick-forms', 'None: forms can’t take files'), 'value' => '']];
        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            if (!Compat::volumeHasUrls($volume)) {
                $options[] = ['label' => Craft::t('site', $volume->name), 'value' => (string)$volume->uid];
            }
        }

        return $options;
    }

    /**
     * The optional services, as the settings screen lists them.
     *
     * @return list<array{handle: string, name: string, sends: string, keys: list<array{name: string, label: string}>}>
     */
    private static function services(): array
    {
        $siteKey = Craft::t('quick-forms', 'Site key');
        $secretKey = Craft::t('quick-forms', 'Secret key');
        $apiKey = Craft::t('quick-forms', 'API key');
        $list = [
            ['turnstile', 'Cloudflare Turnstile', ['turnstileSiteKey' => $siteKey, 'turnstileSecretKey' => $secretKey]],
            ['recaptcha', 'Google reCAPTCHA v3', ['recaptchaSiteKey' => $siteKey, 'recaptchaSecretKey' => $secretKey]],
            ['hcaptcha', 'hCaptcha', ['hcaptchaSiteKey' => $siteKey, 'hcaptchaSecretKey' => $secretKey]],
            ['friendlycaptcha', 'Friendly Captcha', ['friendlyCaptchaSiteKey' => $siteKey, 'friendlyCaptchaApiKey' => $apiKey]],
            ['akismet', 'Akismet', ['akismetApiKey' => $apiKey]],
            ['cleantalk', 'CleanTalk', ['cleantalkApiKey' => $apiKey]],
            ['oopspam', 'OOPSpam', ['oopspamApiKey' => $apiKey]],
        ];

        return array_map(static fn(array $service) => [
            'handle' => $service[0],
            'name' => $service[1],
            'sends' => Providers::sends($service[0]),
            'keys' => array_map(static fn(string $name, string $label) => ['name' => $name, 'label' => $label], array_keys($service[2]), $service[2]),
        ], $list);
    }
}
