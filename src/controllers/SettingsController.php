<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;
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
        ];
    }

    public function actionIndex(): Response
    {
        $readOnly = !$this->allowsAdminChanges();
        $screen = $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Settings'))
            ->selectedSubnavItem('settings')
            ->contentTemplate('quick-forms/_settings/index', [
                'settings' => Plugin::getInstance()->getSettings(),
                'readOnly' => $readOnly,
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
        // Craft keeps only the settings it's given, so every one is here.
        $settings = [
            'defaultRetentionDays' => (int)($posted['defaultRetentionDays'] ?? 0),
            'storeIpAddresses' => (bool)($posted['storeIpAddresses'] ?? false),
            'theme' => (string)($posted['theme'] ?? ''),
            'includeCss' => (bool)($posted['includeCss'] ?? false),
        ];
        $model = clone $plugin->getSettings();
        $model->setAttributes($settings, false);
        if (!$model->validate() || !Craft::$app->getPlugins()->savePluginSettings($plugin, $settings)) {
            return $this->asModelFailure($model, Craft::t('quick-forms', 'Couldn’t save the settings.'), 'settings');
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Settings saved.'));
    }
}
