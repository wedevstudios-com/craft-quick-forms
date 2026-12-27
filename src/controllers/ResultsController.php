<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;
use yii\web\NotFoundHttpException;

/**
 * A form's results: the answers to its choice fields and ratings counted, and a quiz's scores.
 */
class ResultsController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::VIEW_SUBMISSIONS),
        ];
    }

    public function actionIndex(int $formId): Response
    {
        $form = Plugin::getInstance()->getForms()->getById($formId)
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'There’s no such form.'));
        // Counted afresh: people who look here want this minute's numbers.
        $results = Plugin::getInstance()->getResults()->of($form, null, false);

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Results of “{name}”', ['name' => $form->name]))
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->contentTemplate('quick-forms/_forms/results', [
                'form' => $form,
                'results' => $results,
                'canEditForms' => Permissions::can(Permissions::EDIT_FORMS),
            ]);
    }
}
