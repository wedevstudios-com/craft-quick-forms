<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use craft\web\UploadedFile;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Documents;
use wedevstudios\quickforms\services\FormFiles;
use wedevstudios\quickforms\services\Forms;
use wedevstudios\quickforms\web\Access;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * The list of forms, the trash, versions, and what can be done to a whole form: create, copy, turn on and off,
 * delete, restore, export and import. The form builder comes with its own controller.
 */
final class FormsController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::VIEW_FORMS),
            'trash' => Access::view(Permissions::DELETE_FORMS),
            'new' => Access::view(Permissions::CREATE_FORMS),
            'create' => Access::change(Permissions::CREATE_FORMS),
            'duplicate' => Access::change(Permissions::CREATE_FORMS),
            'set-status' => Access::change(Permissions::EDIT_FORMS),
            'delete' => Access::change(Permissions::DELETE_FORMS),
            'restore' => Access::change(Permissions::DELETE_FORMS),
            'versions' => Access::view(Permissions::EDIT_FORMS),
            'restore-version' => Access::change(Permissions::EDIT_FORMS),
            'export' => Access::view(Permissions::EDIT_FORMS),
            // A file can set everything, advanced settings too.
            'import' => Access::change(Permissions::CREATE_FORMS, Permissions::EDIT_FORMS, Permissions::EDIT_ADVANCED),
        ];
    }

    public function actionIndex(): Response
    {
        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Forms'))
            ->selectedSubnavItem('forms')
            ->contentTemplate('quick-forms/_forms/index', [
                'forms' => Plugin::getInstance()->getForms()->all(),
                'trashed' => count(Plugin::getInstance()->getForms()->all(true)),
                'can' => $this->can(),
            ]);
    }

    public function actionTrash(): Response
    {
        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Trash'))
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->contentTemplate('quick-forms/_forms/trash', [
                'forms' => Plugin::getInstance()->getForms()->all(true),
            ]);
    }

    public function actionNew(): Response
    {
        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'New form'))
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->action('quick-forms/forms/create')
            ->submitButtonLabel(Craft::t('quick-forms', 'Create'))
            ->contentTemplate('quick-forms/_forms/new', [
                'groups' => Plugin::getInstance()->getForms()->groups(),
            ]);
    }

    public function actionCreate(): ?YiiResponse
    {
        $request = $this->request;
        $name = trim((string)$request->getBodyParam('name'));
        $handle = trim((string)$request->getBodyParam('handle'));
        $plugin = Plugin::getInstance();
        try {
            $form = $plugin->getForms()->save(
                $plugin->getDocuments()->blank($name, $handle),
                Forms::SOURCE_CP,
                Craft::t('quick-forms', 'Created'),
                $this->user()->id,
                ['groupName' => (string)$request->getBodyParam('groupName'), 'status' => 'disabled'],
            );
        } catch (InvalidFormException $e) {
            return $this->asFailure(implode(' ', $e->errors), routeParams: ['errors' => $e->errors]);
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Form created.'), ['id' => $form->id], 'quick-forms/forms');
    }

    public function actionDuplicate(): ?YiiResponse
    {
        $copy = Plugin::getInstance()->getForms()->duplicate($this->form(), $this->user()->id);

        return $this->asSuccess(Craft::t('quick-forms', 'Form copied.'), ['id' => $copy->id], 'quick-forms/forms');
    }

    public function actionSetStatus(): ?YiiResponse
    {
        $status = (string)$this->request->getRequiredBodyParam('status');
        try {
            Plugin::getInstance()->getForms()->setStatus($this->form(), $status);
        } catch (InvalidFormException $e) {
            return $this->asFailure(implode(' ', $e->errors));
        }

        return $this->asSuccess($status === 'enabled' ? Craft::t('quick-forms', 'Form turned on.') : Craft::t('quick-forms', 'Form turned off.'));
    }

    public function actionDelete(): ?YiiResponse
    {
        Plugin::getInstance()->getForms()->delete($this->form());

        return $this->asSuccess(Craft::t('quick-forms', 'Form moved to the trash.'));
    }

    public function actionRestore(): ?YiiResponse
    {
        try {
            Plugin::getInstance()->getForms()->restore($this->form(true));
        } catch (InvalidFormException $e) {
            return $this->asFailure(implode(' ', $e->errors));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Form restored.'));
    }

    public function actionVersions(int $formId): Response
    {
        $form = $this->form(false, $formId);

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Versions of “{name}”', ['name' => $form->name]))
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->contentTemplate('quick-forms/_forms/versions', [
                'form' => $form,
                'versions' => Plugin::getInstance()->getForms()->versions($form),
            ]);
    }

    public function actionRestoreVersion(): ?YiiResponse
    {
        $form = $this->form();
        $num = (int)$this->request->getRequiredBodyParam('num');
        $document = Plugin::getInstance()->getForms()->versionDocument($form, $num);
        if ($document === null) {
            throw new NotFoundHttpException();
        }
        // Bringing back other redirects, retention or privacy settings is an advanced change.
        foreach (Documents::ADVANCED_SETTINGS as $name) {
            if (($document['settings'][$name] ?? null) !== ($form->document['settings'][$name] ?? null)) {
                $this->requirePermission(Permissions::EDIT_ADVANCED);
                break;
            }
        }
        try {
            Plugin::getInstance()->getForms()->restoreVersion($form, $num, $this->user()->id);
        } catch (InvalidFormException $e) {
            return $this->asFailure(implode(' ', $e->errors));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Version {num} restored.', ['num' => $num]));
    }

    public function actionExport(int $formId): YiiResponse
    {
        $form = $this->form(false, $formId);

        return Craft::$app->getResponse()->sendContentAsFile(
            Plugin::getInstance()->getFormFiles()->export($form),
            Plugin::getInstance()->getFormFiles()->fileName($form),
            ['mimeType' => 'application/json'],
        );
    }

    public function actionImport(): ?YiiResponse
    {
        $file = UploadedFile::getInstanceByName('file');
        $json = $file !== null && $file->size <= FormFiles::MAX_BYTES ? file_get_contents($file->tempName) : false;
        if ($json === false) {
            return $this->asFailure(Craft::t('quick-forms', 'Choose a Quick Forms file of 2 MB at most.'));
        }
        try {
            $outcome = Plugin::getInstance()->getFormFiles()->import($json, false, $this->user()->id);
        } catch (InvalidFormException $e) {
            return $this->asFailure(Craft::t('quick-forms', 'The file wasn’t imported: {errors}', ['errors' => $e->getMessage()]));
        }

        return $this->asSuccess(match ($outcome['result']) {
            FormFiles::CREATED => Craft::t('quick-forms', 'Form imported.'),
            FormFiles::UPDATED => Craft::t('quick-forms', 'Form updated from the file.'),
            default => Craft::t('quick-forms', 'The form was already the same as the file.'),
        });
    }

    /**
     * What the current user may do, for the list's buttons.
     *
     * @return array<string, bool>
     */
    private function can(): array
    {
        return [
            'create' => Permissions::can(Permissions::CREATE_FORMS),
            'edit' => Permissions::can(Permissions::EDIT_FORMS),
            'delete' => Permissions::can(Permissions::DELETE_FORMS),
            'import' => Permissions::can(Permissions::CREATE_FORMS) && Permissions::can(Permissions::EDIT_ADVANCED),
        ];
    }

    /**
     * The form the request is about.
     */
    private function form(bool $trashed = false, ?int $formId = null): Form
    {
        $formId ??= (int)$this->request->getRequiredBodyParam('formId');
        $form = Plugin::getInstance()->getForms()->getById($formId, $trashed);
        if ($form === null || ($trashed && !$form->isTrashed())) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'There’s no such form.'));
        }

        return $form;
    }
}
