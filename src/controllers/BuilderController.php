<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Response;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Emails;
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
            'notifications' => Access::view(Permissions::EDIT_FORMS),
            'notification-preview' => Access::change(Permissions::EDIT_FORMS),
            'test-email' => Access::change(Permissions::EDIT_FORMS),
            'sender-check' => Access::change(Permissions::EDIT_FORMS),
            'integrations' => Access::view(Permissions::EDIT_FORMS),
            'integration-summary' => Access::change(Permissions::EDIT_FORMS),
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
     * The form's notifications: the same builder, on its emails.
     */
    public function actionNotifications(int $formId): Response
    {
        $form = $this->form($formId);
        $this->getView()->registerAssetBundle(BuilderAsset::class);
        $url = UrlHelper::cpUrl("quick-forms/forms/$form->id/notifications");

        return $this->asCpScreen()
            ->title($form->name)
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->contentTemplate('quick-forms/_forms/notifications', [
                'form' => $form,
                'config' => Plugin::getInstance()->getBuilder()->notificationsConfig($form, $url),
            ]);
    }

    public function actionIntegrations(int $formId): Response
    {
        $form = $this->form($formId);
        $this->getView()->registerAssetBundle(BuilderAsset::class);
        $url = UrlHelper::cpUrl("quick-forms/forms/$form->id/integrations");

        return $this->asCpScreen()
            ->title($form->name)
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->contentTemplate('quick-forms/_forms/integrations', [
                'form' => $form,
                'config' => Plugin::getInstance()->getBuilder()->integrationsConfig($form, $url),
            ]);
    }

    /**
     * Where an integration of the builder's unsaved document sends the answers, in one sentence.
     */
    public function actionIntegrationSummary(): YiiResponse
    {
        $form = $this->form((int)$this->request->getRequiredBodyParam('formId'));
        $document = $this->document($form);
        if ($document instanceof YiiResponse) {
            return $document;
        }
        $integrations = Plugin::getInstance()->getIntegrations();
        $normalized = Plugin::getInstance()->getDocuments()->normalize($document);
        $integration = $integrations->find($normalized, (string)$this->request->getRequiredBodyParam('integration'));
        if ($integration === null) {
            return $this->answer(404, ['message' => Craft::t('quick-forms', 'That integration isn’t in the form.')]);
        }

        return $this->asJson(['text' => $integrations->whereDataGoes($normalized, $integration)]);
    }

    /**
     * A notification of the builder's unsaved document as it would go out.
     */
    public function actionNotificationPreview(): YiiResponse
    {
        $form = $this->form((int)$this->request->getRequiredBodyParam('formId'));
        $document = $this->document($form);
        if ($document instanceof YiiResponse) {
            return $document;
        }
        $preview = Plugin::getInstance()->getBuilder()->notificationPreview(
            $form,
            Plugin::getInstance()->getDocuments()->normalize($document),
            (string)$this->request->getRequiredBodyParam('notification'),
            Permissions::can(Permissions::VIEW_SUBMISSIONS),
        );
        if ($preview === null) {
            return $this->answer(404, ['message' => Craft::t('quick-forms', 'That notification isn’t in the form.')]);
        }

        return $this->asJson(array_intersect_key($preview, array_flip(['subject', 'html', 'text', 'to', 'replyTo', 'from', 'source'])));
    }

    /**
     * Sends a notification of the builder's document to the user, and only to them: with made-up answers, or the
     * latest submission's when they may see submissions, and without attachments.
     */
    public function actionTestEmail(): YiiResponse
    {
        $form = $this->form((int)$this->request->getRequiredBodyParam('formId'));
        $user = $this->user();
        if ($user->email === null || $user->email === '') {
            return $this->answer(400, ['message' => Craft::t('quick-forms', 'Your account has no email address to send the test to.')]);
        }
        if (!Plugin::getInstance()->getEmails()->allowTest((int)$user->id)) {
            return $this->answer(429, ['message' => Craft::t('quick-forms', 'You’ve sent {max} tests in the last hour. Try again later.', ['max' => Emails::TESTS_PER_HOUR])]);
        }
        $document = $this->document($form);
        if ($document instanceof YiiResponse) {
            return $document;
        }
        $plugin = Plugin::getInstance();
        $preview = $plugin->getBuilder()->notificationPreview(
            $form,
            $plugin->getDocuments()->normalize($document),
            (string)$this->request->getRequiredBodyParam('notification'),
            Permissions::can(Permissions::VIEW_SUBMISSIONS),
        );
        if ($preview === null) {
            return $this->answer(404, ['message' => Craft::t('quick-forms', 'That notification isn’t in the form.')]);
        }
        $id = $plugin->getEmails()->create([
            'formId' => $form->id,
            'notificationUid' => $preview['notification']['uid'],
            'kind' => Emails::KIND_TEST,
            'siteId' => $preview['site']->id,
            'language' => $preview['submission']?->language ?: $preview['site']->language,
            'fromName' => $preview['fromName'],
            'fromEmail' => $preview['fromEmail'],
            'recipients' => [['email' => $user->email, 'visitor' => false]],
            'replyTo' => $preview['replyTo'],
            'subject' => Craft::t('quick-forms', 'Test: {subject}', ['subject' => $preview['subject']]),
            'htmlBody' => $preview['html'],
            'textBody' => $preview['text'],
            'userId' => $user->id,
        ]);
        $plugin->getEmails()->queue($id);

        return $this->asJson(['message' => Craft::t('quick-forms', 'A test is on its way to {email}.', ['email' => $user->email]), 'emailId' => $id]);
    }

    /**
     * Whether mail from an address's domain is likely to arrive; the site's own sender when none is given.
     */
    public function actionSenderCheck(): YiiResponse
    {
        $email = trim((string)$this->request->getBodyParam('email', ''));
        if ($email === '') {
            $email = Compat::mailFrom(null)['email'];
        } elseif (str_starts_with($email, '$')) {
            // Only admins may name environment variables: the answer shows part of the value.
            $email = $this->user()->admin ? Compat::env($email) : '';
        }
        $result = Plugin::getInstance()->getSenderCheck()->check($email);

        return $this->asJson($result ?? ['verdict' => null, 'summary' => Craft::t('quick-forms', 'There’s no address to check.')]);
    }

    /**
     * Saves the builder's document as the form's next version. `version` is the version the builder started from:
     * when someone else has saved since, the save is refused unless `overwrite` is set.
     */
    public function actionSave(): YiiResponse
    {
        $form = $this->form((int)$this->request->getRequiredBodyParam('formId'));
        $document = $this->postedDocument($form);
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
        $refused = $this->refusedChanges($form, $document);
        if ($refused !== null) {
            return $refused;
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
        // The form as visitors see it shows nothing of its settings that a save would refuse.
        $document = $this->postedDocument($form);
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
            Forms::SOURCE_MCP => Craft::t('quick-forms', 'AI assistant'),
            Forms::SOURCE_AI => Craft::t('quick-forms', 'Drafted with AI'),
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
        $document = $this->postedDocument($form);
        if ($document instanceof YiiResponse) {
            return $document;
        }

        // A preview is held to what a save would be: it shows the sender and where answers go.
        return $this->refusedChanges($form, $document) ?? $document;
    }

    /**
     * A 403 answer when the builder's document changes what the user may not change, else null.
     *
     * @param array<string, mixed> $document
     */
    private function refusedChanges(Form $form, array $document): ?YiiResponse
    {
        $documents = Plugin::getInstance()->getDocuments();
        $changes = $documents->advancedChanges($form->document, $document);
        if ($changes !== [] && !Permissions::can(Permissions::EDIT_ADVANCED)) {
            return $this->answer(403, [
                'message' => Craft::t('quick-forms', 'Only people who may change advanced form settings can change handles, hidden fields, payments, spam protection, privacy settings, redirects or who gets emails.'),
                'changes' => $changes,
            ]);
        }
        $adminChanges = $documents->adminChanges($form->document, $document);
        if ($adminChanges !== [] && !$this->user()->admin) {
            return $this->answer(403, [
                'message' => Craft::t('quick-forms', 'Only admins can add, change or remove integrations that create entries or users, or use environment variables in a notification’s sender.'),
                'changes' => $adminChanges,
            ]);
        }

        return null;
    }

    /**
     * The document the builder posted, checked.
     *
     * @return array<string, mixed>|YiiResponse
     */
    private function postedDocument(Form $form): array|YiiResponse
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
