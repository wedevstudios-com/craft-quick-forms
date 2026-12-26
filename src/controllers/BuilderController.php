<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Response;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Forms;
use wedevstudios\quickforms\web\Access;
use wedevstudios\quickforms\web\assets\builder\BuilderAsset;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * The form builder: its screen, and what it asks of the server. A save is checked like an import (the whole
 * document, against its schema), and refused when it changes what the user may not: advanced settings need
 * "Change advanced form settings", whatever the builder showed.
 */
final class BuilderController extends BaseController
{
    public static function access(): array
    {
        return [
            'edit' => Access::view(Permissions::EDIT_FORMS),
            'save' => Access::change(Permissions::EDIT_FORMS),
            'preview' => Access::change(Permissions::EDIT_FORMS),
            'versions' => Access::change(Permissions::EDIT_FORMS),
        ];
    }

    public function actionEdit(int $formId): Response
    {
        $form = $this->form($formId);
        $this->getView()->registerAssetBundle(BuilderAsset::class);
        $url = UrlHelper::cpUrl("quick-forms/forms/$form->id");

        return $this->asCpScreen()
            ->title($form->name)
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->contentTemplate('quick-forms/_forms/builder', [
                'form' => $form,
                'config' => Plugin::getInstance()->getBuilder()->config($form, $url),
            ]);
    }

    /**
     * Saves the builder's document as the form's next version. `version` is the version the builder started from:
     * when someone else has saved since, the save is refused unless `overwrite` is set.
     */
    public function actionSave(): YiiResponse
    {
        $form = $this->form((int)$this->request->getRequiredBodyParam('formId'));
        $document = $this->document($form);
        if ($document instanceof YiiResponse) {
            return $document;
        }
        $plugin = Plugin::getInstance();
        if ((int)$this->request->getBodyParam('version') !== $form->version && !$this->request->getBodyParam('overwrite')) {
            return $this->answer(409, [
                'message' => Craft::t('quick-forms', 'Someone else saved this form while you were changing it.'),
                'version' => $form->version,
            ]);
        }
        $changes = $plugin->getDocuments()->advancedChanges($form->document, $document);
        if ($changes !== [] && !Permissions::can(Permissions::EDIT_ADVANCED)) {
            return $this->answer(403, [
                'message' => Craft::t('quick-forms', 'Only people who may change advanced form settings can change handles, hidden fields, spam protection, privacy settings or redirects.'),
                'changes' => $changes,
            ]);
        }
        try {
            $saved = $plugin->getForms()->save($document, Forms::SOURCE_CP, null, $this->user()->id);
        } catch (InvalidFormException $e) {
            return $this->answer(400, ['message' => Craft::t('quick-forms', 'The form wasn’t saved.'), 'errors' => $e->errors]);
        }

        return $this->asJson([
            'message' => $saved->version === $form->version ? Craft::t('quick-forms', 'Nothing has changed.') : Craft::t('quick-forms', 'Form saved.'),
            'version' => $saved->version,
            'document' => $saved->document,
        ]);
    }

    /**
     * The document as a visitor would see it, without saving it.
     */
    public function actionPreview(): YiiResponse
    {
        $form = $this->form((int)$this->request->getRequiredBodyParam('formId'));
        $document = $this->document($form);
        if ($document instanceof YiiResponse) {
            return $document;
        }

        $answers = json_decode((string)$this->request->getBodyParam('answers', '{}'), true);

        return $this->asJson(['html' => Plugin::getInstance()->getBuilder()->preview($form, Plugin::getInstance()->getDocuments()->normalize($document), is_array($answers) ? $answers : [])]);
    }

    /**
     * The form's versions, newest first, for the builder's history.
     */
    public function actionVersions(): YiiResponse
    {
        $form = $this->form((int)$this->request->getRequiredBodyParam('formId'));
        $formatter = Craft::$app->getFormatter();
        $sources = [
            Forms::SOURCE_CONSOLE => Craft::t('quick-forms', 'Console'),
            Forms::SOURCE_IMPORT => Craft::t('quick-forms', 'Import'),
        ];

        return $this->asJson([
            'current' => $form->version,
            'versions' => array_map(static fn(array $version): array => [
                'num' => $version['num'],
                'date' => $formatter->asDatetime($version['dateCreated'], 'short'),
                'by' => $version['author'] ?? $sources[$version['source']] ?? Craft::t('quick-forms', 'Control panel'),
                'note' => (string)$version['note'],
            ], Plugin::getInstance()->getForms()->versions($form)),
        ]);
    }

    /**
     * The posted document, checked, or the answer that says what's wrong with it.
     *
     * @return array<string, mixed>|YiiResponse
     */
    private function document(Form $form): array|YiiResponse
    {
        $documents = Plugin::getInstance()->getDocuments();
        $document = $documents->decode((string)$this->request->getRequiredBodyParam('document'));
        if ($document === null) {
            return $this->answer(400, ['message' => Craft::t('quick-forms', 'A form must be a JSON object.')]);
        }
        // A builder edits one form: its document can't become another's.
        if (strtolower((string)($document['uid'] ?? '')) !== $form->uid) {
            return $this->answer(400, ['message' => Craft::t('quick-forms', 'This isn’t the form being edited.')]);
        }
        $errors = $documents->check($document);
        if ($errors !== []) {
            return $this->answer(400, ['message' => Craft::t('quick-forms', 'Some settings need fixing.'), 'errors' => $errors]);
        }

        return $document;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function answer(int $status, array $data): YiiResponse
    {
        $response = $this->asJson($data);
        $response->setStatusCode($status);

        return $response;
    }

    private function form(int $formId): Form
    {
        return Plugin::getInstance()->getForms()->getById($formId)
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'There’s no such form.'));
    }
}
