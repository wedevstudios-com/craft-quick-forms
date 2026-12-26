<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;

/**
 * The plugin's settings.
 */
final class SettingsController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::MANAGE_SETTINGS),
        ];
    }

    public function actionIndex(): Response
    {
        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Settings'))
            ->selectedSubnavItem('settings')
            ->contentTemplate('quick-forms/_settings/index', [
                'settings' => Plugin::getInstance()->getSettings(),
                'readOnly' => !$this->allowsAdminChanges(),
            ]);
    }
}
