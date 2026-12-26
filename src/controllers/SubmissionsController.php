<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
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
            'pdf' => Access::view(Permissions::VIEW_SUBMISSIONS),
        ];
    }

    /**
     * A submission as a PDF, for people who may see it.
     */
    public function actionPdf(int $submissionId): YiiResponse
    {
        $submission = Submission::find()->id($submissionId)->status(null)->one();
        if ($submission === null) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'That submission doesn’t exist.'));
        }
        if (!Compat::canView($submission)) {
            throw new ForbiddenHttpException(Craft::t('app', 'User is not authorized to perform this action.'));
        }
        $pdfs = Plugin::getInstance()->getPdfs();
        Compat::setHeader('X-Content-Type-Options', 'nosniff');
        Compat::setHeader('Cache-Control', 'private, no-store');

        return Craft::$app->getResponse()->sendContentAsFile($pdfs->render($submission), $pdfs->fileName($submission), [
            'mimeType' => 'application/pdf',
            'inline' => false,
        ]);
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
