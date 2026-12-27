<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Settings;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Statuses;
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
            'statuses' => Access::view(Permissions::MANAGE_SETTINGS),
            'save-status' => Access::change(Permissions::MANAGE_SETTINGS),
            'delete-status' => Access::change(Permissions::MANAGE_SETTINGS),
            'reorder-statuses' => Access::change(Permissions::MANAGE_SETTINGS),
            'payments' => Access::view(Permissions::MANAGE_SETTINGS),
            'save-payments' => Access::change(Permissions::MANAGE_SETTINGS),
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
                'tools' => \wedevstudios\quickforms\mcp\Tools::list(),
                'isAdmin' => (bool)$this->user()->admin,
                'isCraft6' => \wedevstudios\quickforms\helpers\Compat::isCraft6(),
                'aiProviders' => \wedevstudios\quickforms\ai\HttpGenerator::names(),
                'aiUsage' => Plugin::getInstance()->getAi()->usage((int)Craft::$app->getSites()->getCurrentSite()->id),
                'aiProblem' => ($problem = Plugin::getInstance()->getAi()->problem()) !== null ? \wedevstudios\quickforms\errors\AiException::explain($problem) : null,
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
        // Settings that send data to services outside the site stay as they are for anyone but an admin.
        $isAdmin = (bool)$this->user()->admin;
        $settings = [];
        foreach ($current->getAttributes() as $name => $value) {
            if (!array_key_exists($name, $posted) || in_array($name, Settings::CONFIG_ONLY, true) || (!$isAdmin && in_array($name, Settings::ADMIN_ONLY, true))) {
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
     * Submission statuses: the list, and the form to add one or change the one in `?uid=`.
     *
     * @param array<string, string> $errors Errors of a status that didn't save, by setting
     * @param array<string, mixed>|null $status What was posted
     */
    public function actionStatuses(array $errors = [], ?array $status = null): Response
    {
        $statuses = Plugin::getInstance()->getStatuses();
        $uid = $this->request->getQueryParam('uid');
        $editing = is_string($uid) ? $statuses->get($uid) : null;

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Submission statuses'))
            ->selectedSubnavItem('settings')
            ->addCrumb(Craft::t('quick-forms', 'Settings'), 'quick-forms/settings')
            ->contentTemplate('quick-forms/_settings/statuses', [
                'statuses' => array_values($statuses->all()),
                'colors' => array_map(static fn(string $color): array => ['value' => $color, 'label' => match ($color) {
                    'green' => Craft::t('quick-forms', 'Green'),
                    'orange' => Craft::t('quick-forms', 'Orange'),
                    'red' => Craft::t('quick-forms', 'Red'),
                    'yellow' => Craft::t('quick-forms', 'Yellow'),
                    'pink' => Craft::t('quick-forms', 'Pink'),
                    'purple' => Craft::t('quick-forms', 'Purple'),
                    'blue' => Craft::t('quick-forms', 'Blue'),
                    'turquoise' => Craft::t('quick-forms', 'Turquoise'),
                    'light' => Craft::t('quick-forms', 'Light grey'),
                    'grey' => Craft::t('quick-forms', 'Grey'),
                    default => Craft::t('quick-forms', 'Black'),
                }], Statuses::COLORS),
                'readOnly' => !$this->allowsAdminChanges(),
                'errors' => $errors,
                'posted' => $status ?? $editing,
            ]);
    }

    public function actionSaveStatus(): ?YiiResponse
    {
        $this->requireAdminChanges();
        $statuses = Plugin::getInstance()->getStatuses();
        $status = [
            'uid' => $this->request->getBodyParam('uid') ?: null,
            'name' => (string)$this->request->getBodyParam('name', ''),
            'handle' => (string)$this->request->getBodyParam('handle', ''),
            'color' => (string)$this->request->getBodyParam('color', 'grey'),
            'isDefault' => (bool)$this->request->getBodyParam('isDefault'),
            'restricted' => (bool)$this->request->getBodyParam('restricted'),
            'public' => (bool)$this->request->getBodyParam('public'),
        ];
        if ($status['uid'] !== null) {
            $current = $statuses->get($status['uid']) ?? throw new BadRequestHttpException();
            $status['sortOrder'] = $current['sortOrder'];
        }
        try {
            $statuses->save($status);
        } catch (InvalidFormException $e) {
            return $this->asFailure(Craft::t('quick-forms', 'The status wasn’t saved.'), ['errors' => $e->errors], [
                'errors' => $e->errors,
                'status' => $status,
            ]);
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Status saved.'), [], 'quick-forms/settings/statuses');
    }

    public function actionDeleteStatus(): ?YiiResponse
    {
        $this->requireAdminChanges();
        try {
            Plugin::getInstance()->getStatuses()->delete((string)$this->request->getRequiredBodyParam('uid'));
        } catch (InvalidFormException $e) {
            return $this->asFailure(implode(' ', $e->errors));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Status removed. Its submissions now count as having the default status.'), [], 'quick-forms/settings/statuses');
    }

    /**
     * Moves a status up or down the list.
     */
    public function actionReorderStatuses(): ?YiiResponse
    {
        $this->requireAdminChanges();
        $statuses = Plugin::getInstance()->getStatuses();
        $uids = array_keys($statuses->all());
        $uid = (string)$this->request->getRequiredBodyParam('uid');
        $at = array_search($uid, $uids, true);
        if ($at === false) {
            throw new BadRequestHttpException();
        }
        $to = $this->request->getBodyParam('direction') === 'up' ? $at - 1 : $at + 1;
        if ($to >= 0 && $to < count($uids)) {
            [$uids[$at], $uids[$to]] = [$uids[$to], $uids[$at]];
            $statuses->reorder($uids);
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Statuses reordered.'), [], 'quick-forms/settings/statuses');
    }

    /**
     * Payment providers: each one's account, the URL for its notifications, and the limits against card testing.
     *
     * @param Settings|null $settings Settings that didn't save, with their errors
     */
    public function actionPayments(?Settings $settings = null): Response
    {
        $plugin = Plugin::getInstance();
        $payments = $plugin->getPayments();
        $settings ??= $plugin->getSettings();
        $gateways = [];
        foreach ($payments->types() as $handle => $class) {
            $config = is_array($settings->gateways[$handle] ?? null) ? $settings->gateways[$handle] : [];
            $gateways[] = [
                'handle' => $handle,
                'name' => $class::displayName(),
                'apiVersion' => $class::apiVersion(),
                'subscriptions' => $class::supportsSubscriptions(),
                'enabled' => !empty($config['enabled']),
                'ready' => (new $class($config))->isConfigured(),
                'config' => $config,
                'fields' => $class::settingFields(),
                'webhookUrl' => $payments->webhookUrl($handle),
            ];
        }
        $readOnly = !$this->allowsAdminChanges() || !$this->user()->admin;
        $screen = $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Payments'))
            ->selectedSubnavItem('settings')
            ->addCrumb(Craft::t('quick-forms', 'Settings'), 'quick-forms/settings')
            ->contentTemplate('quick-forms/_settings/payments', [
                'settings' => $settings,
                'gateways' => $gateways,
                'readOnly' => $readOnly,
                'isAdmin' => (bool)$this->user()->admin,
            ]);
        if (!$readOnly) {
            $screen->action('quick-forms/settings/save-payments');
        }

        return $screen;
    }

    public function actionSavePayments(): ?YiiResponse
    {
        $this->requireAdminChanges();
        // Payment providers take money into an account: only admins choose them.
        $this->requireAdmin(false);
        $plugin = Plugin::getInstance();
        $posted = (array)$this->request->getBodyParam('gateways', []);
        $gateways = [];
        foreach ($plugin->getPayments()->types() as $handle => $class) {
            $values = is_array($posted[$handle] ?? null) ? $posted[$handle] : [];
            $config = ['enabled' => !empty($values['enabled'])];
            foreach ($class::settingFields() as $name => $field) {
                $value = $values[$name] ?? '';
                $config[$name] = ($field['type'] ?? 'text') === 'lightswitch' ? !empty($value) : (is_string($value) ? trim($value) : '');
            }
            $gateways[$handle] = $config;
        }
        $settings = $plugin->getSettings()->getAttributes();
        $settings['gateways'] = $gateways;
        foreach (['paymentsPerIp', 'paymentsPerForm'] as $name) {
            $value = $this->request->getBodyParam($name);
            $settings[$name] = is_numeric($value) ? (int)$value : -1;
        }
        $model = clone $plugin->getSettings();
        $model->setAttributes($settings, false);
        if (!$model->validate() || !Craft::$app->getPlugins()->savePluginSettings($plugin, $settings)) {
            return $this->asModelFailure($model, Craft::t('quick-forms', 'Couldn’t save the settings.'), 'settings');
        }
        $plugin->getPayments()->reset();

        return $this->asSuccess(Craft::t('quick-forms', 'Settings saved.'));
    }

    private function requireAdminChanges(): void
    {
        if (!$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-forms', 'Settings can’t be changed in this environment, because admin changes are turned off.'));
        }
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
