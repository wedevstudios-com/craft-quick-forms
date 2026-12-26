<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\web\Access;

/**
 * The list of forms.
 */
final class FormsController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::VIEW_FORMS),
        ];
    }

    public function actionIndex(): Response
    {
        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Forms'))
            ->selectedSubnavItem('forms')
            ->contentTemplate('quick-forms/_forms/index', [
                'forms' => [],
            ]);
    }
}
