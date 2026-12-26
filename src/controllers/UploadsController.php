<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * Files visitors sent, for people who may see the submission they came with. The uploads volume has no public
 * URLs, so this is the only way to them. A file is always a download, never shown in the browser: it's sent with
 * `nosniff`, a sandbox policy and attachment disposition, so a file that slipped through can't run on the site.
 */
class UploadsController extends BaseController
{
    public static function access(): array
    {
        return [
            'download' => Access::view(Permissions::VIEW_SUBMISSIONS),
        ];
    }

    public function actionDownload(string $uid): YiiResponse
    {
        $uploads = Plugin::getInstance()->getUploads();
        $upload = StringHelper::isUUID($uid) ? $uploads->attached($uid) : null;
        $submission = $upload !== null ? Submission::find()->id($upload['submissionId'])->status(null)->one() : null;
        if ($upload === null || $submission === null) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'That file doesn’t exist.'));
        }
        if (!Compat::canView($submission)) {
            throw new ForbiddenHttpException(Craft::t('app', 'User is not authorized to perform this action.'));
        }
        $contents = $uploads->contents($upload['assetId']);
        if ($contents === null) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'That file doesn’t exist.'));
        }
        Compat::setHeader('X-Content-Type-Options', 'nosniff');
        Compat::setHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        Compat::setHeader('Cache-Control', 'private, no-store');
        Compat::setHeader('X-Robots-Tag', 'noindex');

        return Craft::$app->getResponse()->sendContentAsFile($contents, $upload['name'], [
            'mimeType' => $upload['mimeType'],
            'inline' => false,
        ]);
    }
}
