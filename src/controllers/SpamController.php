<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * The spam folder's actions. Its screen comes with the inbox (phase 8).
 */
final class SpamController extends BaseController
{
    public static function access(): array
    {
        return [
            'not-spam' => Access::change(Permissions::MANAGE_SPAM),
            'delete' => Access::change(Permissions::MANAGE_SPAM),
        ];
    }

    /**
     * "Not spam": makes a submission from a caught post.
     */
    public function actionNotSpam(): YiiResponse
    {
        $id = (int)$this->request->getRequiredBodyParam('id');
        if (Plugin::getInstance()->getSpam()->one($id) === null) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'This post isn’t in the spam folder.'));
        }
        $submission = Plugin::getInstance()->getSpam()->promote($id);

        return $this->asSuccess(Craft::t('quick-forms', 'Moved to submissions.'), ['submissionId' => $submission->id]);
    }

    /**
     * Deletes caught posts.
     */
    public function actionDelete(): YiiResponse
    {
        $ids = array_filter(array_map('intval', (array)$this->request->getRequiredBodyParam('ids')));
        $count = Plugin::getInstance()->getSpam()->delete($ids);

        return $this->asSuccess(Craft::t('quick-forms', '{count, plural, =1{Deleted one post.} other{Deleted # posts.}}', ['count' => $count]), ['count' => $count]);
    }
}
