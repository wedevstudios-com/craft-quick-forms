<?php

namespace wedevstudios\quickforms\controllers;

use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\web\Access;
use yii\web\Response as YiiResponse;

/**
 * The submissions index. The inbox around it (the submission screen, notes, statuses, exports) comes in phase 8.
 */
class SubmissionsController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::VIEW_SUBMISSIONS),
        ];
    }

    public function actionIndex(): YiiResponse
    {
        return $this->renderTemplate('quick-forms/_submissions/index', [
            'title' => Submission::pluralDisplayName(),
            'elementType' => Submission::class,
            'isCraft6' => Compat::isCraft6(),
        ]);
    }
}
