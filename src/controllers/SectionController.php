<?php

namespace wedevstudios\quickforms\controllers;

use craft\helpers\UrlHelper;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;
use yii\web\Response;

/**
 * The section's own address, `quick-forms`, which its item in the control panel's sidebar links to. Craft opens the
 * section in the sidebar on every screen under that address, so the item can't link to one of its screens.
 */
class SectionController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::signedIn('It only sends people on to the first of the section’s screens they may open, which checks its own permission.'),
        ];
    }

    public function actionIndex(): Response
    {
        return $this->redirect(UrlHelper::cpUrl(Plugin::getInstance()->firstScreen() ?? 'dashboard'));
    }
}
