<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\helpers\FileHelper;
use craft\web\Response;
use craft\web\UploadedFile;
use wedevstudios\quickforms\ai\Generator;
use wedevstudios\quickforms\ai\Outline;
use wedevstudios\quickforms\errors\AiException;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Forms;
use wedevstudios\quickforms\services\TranslationFiles;
use wedevstudios\quickforms\web\Access;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * AI in the control panel: drafting a form from a description, a PDF or a screenshot, changing a form in the
 * builder, translating a form, and summarizing answers. Each answer is a suggestion: nothing is saved until
 * somebody accepts it, and the builder's Undo takes an accepted change back.
 */
class AiController extends BaseController
{
    public static function access(): array
    {
        return [
            'new' => Access::view(Permissions::CREATE_FORMS, Permissions::USE_AI),
            'draft' => Access::change(Permissions::CREATE_FORMS, Permissions::USE_AI),
            'create' => Access::change(Permissions::CREATE_FORMS, Permissions::USE_AI),
            'change' => Access::change(Permissions::EDIT_FORMS, Permissions::USE_AI),
            'translate' => Access::change(Permissions::EDIT_FORMS, Permissions::USE_AI),
            'summarize' => Access::change(Permissions::VIEW_SUBMISSIONS, Permissions::USE_AI),
        ];
    }

    /**
     * A new form from a description: what it's for, and a file of a form people fill in now.
     *
     * @param array<string, string> $errors
     */
    public function actionNew(array $errors = []): Response
    {
        $ai = Plugin::getInstance()->getAi();
        $problem = $ai->problem();

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'New form with AI'))
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->contentTemplate('quick-forms/_forms/ai-new', [
                'problem' => $problem !== null ? AiException::explain($problem) : null,
                'readsPdf' => $ai->reads(Generator::PDF),
                'readsImages' => $ai->reads('image/png'),
                'errors' => $errors,
                'retentionDefault' => (string)Plugin::getInstance()->getSettings()->defaultRetentionDays,
                'retentionOptions' => FormsController::retentionOptions(),
            ]);
    }

    /**
     * Asks AI for the form and shows it. Nothing is saved.
     */
    public function actionDraft(): ?YiiResponse
    {
        $request = $this->request;
        $name = trim((string)$request->getBodyParam('name'));
        $handle = trim((string)$request->getBodyParam('handle'));
        $errors = [];
        if ($name === '') {
            $errors['name'] = Craft::t('quick-forms', 'Give the form a name.');
        }
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $handle) !== 1) {
            $errors['handle'] = Craft::t('quick-forms', 'Use letters, digits and underscores, starting with a letter.');
        } elseif (Plugin::getInstance()->getForms()->getByHandle($handle) !== null) {
            $errors['handle'] = Craft::t('quick-forms', 'Another form has the handle “{handle}”.', ['handle' => $handle]);
        }
        $file = null;
        $upload = UploadedFile::getInstanceByName('file');
        if ($upload !== null && $upload->error !== UPLOAD_ERR_NO_FILE) {
            $type = $upload->error === UPLOAD_ERR_OK ? (string)FileHelper::getMimeType($upload->tempName, null, false) : '';
            if ($upload->size > Generator::MAX_FILE_BYTES || !in_array($type, [...Generator::IMAGE_TYPES, Generator::PDF], true)) {
                $errors['file'] = AiException::explain(AiException::FILE);
            } else {
                $file = ['type' => $type, 'data' => (string)file_get_contents($upload->tempName)];
            }
        }
        if ($errors !== []) {
            return $this->asFailure(Craft::t('quick-forms', 'Nothing was asked yet.'), routeParams: ['errors' => $errors]);
        }
        try {
            $draft = Plugin::getInstance()->getAi()->draft((string)$request->getBodyParam('description', ''), $file, $this->user(), $name, $handle);
        } catch (AiException $e) {
            return $this->asFailure($this->message($e), routeParams: ['errors' => ['' => $this->message($e)]]);
        }

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'New form with AI'))
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->addCrumb(Craft::t('quick-forms', 'New form with AI'), 'quick-forms/forms/new-ai')
            ->contentTemplate('quick-forms/_forms/ai-draft', [
                'document' => $draft['document'],
                'outline' => Outline::of($draft['document']),
                'note' => $draft['note'],
                'json' => Plugin::getInstance()->getDocuments()->encode($draft['document']),
                'types' => array_map(static fn(array $type): string => $type['name'], Plugin::getInstance()->getBuilder()->types()),
            ]);
    }

    /**
     * Saves the form somebody accepted, switched off, and opens it in the builder.
     */
    public function actionCreate(): ?YiiResponse
    {
        $plugin = Plugin::getInstance();
        $documents = $plugin->getDocuments();
        $document = $documents->decode((string)$this->request->getRequiredBodyParam('document'));
        if ($document === null || $documents->check($document) !== []) {
            throw new BadRequestHttpException('The form isn’t one that can be saved.');
        }
        // Always a new form: a document carrying another form's UID would otherwise replace that form.
        $document = $documents->normalize($documents->withNewUids($document));
        $blank = $documents->blank($document['name'], $document['handle']);
        if ($documents->advancedChanges($blank, $document) !== []) {
            $this->requirePermission(Permissions::EDIT_ADVANCED);
        }
        if ($documents->adminChanges($blank, $document) !== []) {
            $this->requireAdmin(false);
        }
        $retention = (string)$this->request->getBodyParam('retention', '');
        if ($retention === 'none') {
            $document['settings']['storeData'] = false;
        } elseif (ctype_digit($retention)) {
            $document['settings']['retentionDays'] = max(1, min(3650, (int)$retention));
        }
        try {
            $form = $plugin->getForms()->save($document, Forms::SOURCE_AI, Craft::t('quick-forms', 'Drafted with AI'), $this->user()->id, ['status' => 'disabled']);
        } catch (InvalidFormException $e) {
            return $this->asFailure(implode(' ', $e->errors));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Form created. It’s off until you turn it on.'), ['id' => $form->id], "quick-forms/forms/$form->id");
    }

    /**
     * The builder's form with the change somebody asked for. Nothing is saved: the builder shows the change, and
     * applies it only when they accept it.
     */
    public function actionChange(): YiiResponse
    {
        $form = $this->form();
        $plugin = Plugin::getInstance();
        $documents = $plugin->getDocuments();
        $document = $this->request->getBodyParam('document');
        $document = is_string($document) ? $documents->decode($document) : $document;
        if (!is_array($document) || $documents->check($document) !== [] || strtolower((string)($document['uid'] ?? '')) !== strtolower($form->uid)) {
            return $this->asFailure(Craft::t('quick-forms', 'Fix the form’s errors first, then ask again.'));
        }
        try {
            $result = $plugin->getAi()->change($documents->normalize($document), (string)$this->request->getBodyParam('request', ''), $this->user());
        } catch (AiException $e) {
            return $this->asFailure($this->message($e));
        }

        return $this->asJson([
            'success' => true,
            'document' => $result['document'],
            'changes' => $result['changes'],
            'note' => $result['note'],
        ]);
    }

    /**
     * Translations of a form's texts for a site or a language. Nothing is saved: the screen fills them in for
     * somebody to read, change and save.
     */
    public function actionTranslate(): YiiResponse
    {
        $form = $this->form();
        $chosen = TranslationFiles::target($this->request->getBodyParam('target')) ?? throw new BadRequestHttpException('Unknown target.');
        $texts = Plugin::getInstance()->getTranslations()->keys($form->document);
        $only = $this->request->getBodyParam('keys');
        if (is_array($only)) {
            $texts = array_intersect_key($texts, array_flip(array_filter($only, 'is_string')));
        }
        try {
            $translations = Plugin::getInstance()->getAi()->translate($texts, $chosen['code'], $this->user());
        } catch (AiException $e) {
            return $this->asFailure($this->message($e));
        }

        return $this->asJson(['success' => true, 'texts' => $translations]);
    }

    /**
     * A summary of what people wrote in one field. Nothing is saved.
     */
    public function actionSummarize(): YiiResponse
    {
        $form = $this->form();
        try {
            $summary = Plugin::getInstance()->getAi()->summarize($form, (string)$this->request->getRequiredBodyParam('handle'), $this->user());
        } catch (AiException $e) {
            return $this->asFailure($this->message($e));
        }

        return $this->asJson(['success' => true] + $summary);
    }

    private function message(AiException $e): string
    {
        return $e->getMessage() !== '' && !str_starts_with($e->getMessage(), 'No answer from AI') ? $e->getMessage() : AiException::explain($e->reason);
    }

    private function form(): \wedevstudios\quickforms\models\Form
    {
        return Plugin::getInstance()->getForms()->getById((int)$this->request->getRequiredBodyParam('formId'))
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'There’s no such form.'));
    }
}
