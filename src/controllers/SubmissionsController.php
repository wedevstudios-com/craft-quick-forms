<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\web\Response;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Inbox;
use wedevstudios\quickforms\services\Payments;
use wedevstudios\quickforms\services\Uploads;
use wedevstudios\quickforms\web\Access;
use wedevstudios\quickforms\web\assets\cp\CpAsset;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * The inbox: the submissions index, one submission on its own page or in the index's slide-out (`?panel=1`, the
 * same content without the page around it), and what the team does there. Each change goes through
 * {@see Inbox}, which checks a status's own permission and logs it.
 */
class SubmissionsController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::VIEW_SUBMISSIONS),
            'view' => Access::view(Permissions::VIEW_SUBMISSIONS),
            'pdf' => Access::view(Permissions::VIEW_SUBMISSIONS),
            'edit' => Access::view(Permissions::EDIT_SUBMISSIONS),
            'save-answers' => Access::change(Permissions::EDIT_SUBMISSIONS),
            'update' => Access::change(Permissions::EDIT_SUBMISSIONS),
            'add-note' => Access::change(Permissions::EDIT_SUBMISSIONS),
            'reply' => Access::change(Permissions::EDIT_SUBMISSIONS),
            // Approvers need only see submissions; the step says who they are.
            'decide' => Access::change(Permissions::VIEW_SUBMISSIONS),
        ];
    }

    public function actionIndex(): YiiResponse
    {
        return $this->renderTemplate('quick-forms/_submissions/index', [
            'title' => Submission::pluralDisplayName(),
            'elementType' => Submission::class,
            'isCraft6' => Compat::isCraft6(),
            'canExport' => Permissions::can(Permissions::EXPORT_SUBMISSIONS),
            'formIds' => array_map(static fn($form): int => (int)$form->id, array_column(Plugin::getInstance()->getForms()->all(), null, 'uid')),
        ]);
    }

    /**
     * One submission: its own page, or with `panel=1` the slide-out's content as JSON.
     */
    public function actionView(int $submissionId): YiiResponse
    {
        $submission = $this->submission($submissionId);
        $variables = $this->screenVariables($submission);
        if ($this->request->getQueryParam('panel')) {
            return $this->asJson([
                'html' => Craft::$app->getView()->renderTemplate('quick-forms/_submissions/_submission', $variables + ['panel' => true]),
                'title' => (string)$submission->title,
                // The slide-out's own words, in the user's language.
                'strings' => [
                    'close' => Craft::t('app', 'Close'),
                    'loading' => Craft::t('quick-forms', 'Loading…'),
                    'loadError' => Craft::t('quick-forms', 'The submission couldn’t be opened here.'),
                    'openPage' => Craft::t('quick-forms', 'Open it on its own page'),
                    'saveError' => Craft::t('quick-forms', 'That didn’t work. Try again, or open the submission on its own page.'),
                ],
            ]);
        }

        return $this->asCpScreen()
            ->title((string)$submission->title ?: Craft::t('quick-forms', 'Submission {id}', ['id' => $submission->id]))
            ->selectedSubnavItem('submissions')
            ->addCrumb(Craft::t('quick-forms', 'Submissions'), 'quick-forms/submissions')
            ->contentTemplate('quick-forms/_submissions/_submission', $variables + ['panel' => false]);
    }

    /**
     * A submission as a PDF, for people who may see it.
     */
    public function actionPdf(int $submissionId): YiiResponse
    {
        $submission = $this->submission($submissionId);
        $pdfs = Plugin::getInstance()->getPdfs();
        Compat::setHeader('X-Content-Type-Options', 'nosniff');
        Compat::setHeader('Cache-Control', 'private, no-store');

        return Craft::$app->getResponse()->sendContentAsFile($pdfs->render($submission), $pdfs->fileName($submission), [
            'mimeType' => 'application/pdf',
            'inline' => false,
        ]);
    }

    /**
     * The answers in the form, to change them. Files and signatures stay as they were sent.
     *
     * @param array<string, string[]> $errors
     * @param array<string, mixed>|null $values By field UID
     */
    public function actionEdit(int $submissionId, array $errors = [], ?array $values = null): Response
    {
        $submission = $this->submission($submissionId);
        $form = $submission->getForm() ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'This submission’s form no longer exists.'));
        $plugin = Plugin::getInstance();
        $document = $plugin->getDocuments()->normalize($form->document);
        $fields = [];
        $types = $plugin->getFieldTypes();
        $answers = $values ?? $submission->getAnswers();
        foreach ($document['pages'] as $page) {
            foreach ($page['rows'] as $row) {
                foreach ($row['fields'] as $field) {
                    $type = $types->of($field);
                    if (!$type::hasValue()) {
                        continue;
                    }
                    $kind = $type::valueKind();
                    $fields[] = [
                        'handle' => $field['handle'],
                        // Craft's field macros print a label as HTML on Craft 5.
                        'label' => Compat::cpFieldLabel($type->label()),
                        'type' => $field['type'],
                        'kind' => $kind,
                        'kept' => !Inbox::editableInCp($field),
                        'text' => $type->valueAsText($answers[$field['uid']] ?? null),
                        'value' => $answers[$field['uid']] ?? null,
                        'options' => array_map(static fn(array $option): array => ['label' => Craft::t('site', (string)$option['label']), 'value' => (string)$option['value']], $field['settings']['options'] ?? []),
                        'errors' => $errors[$field['uid']] ?? [],
                    ];
                }
            }
        }

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Change the answers'))
            ->selectedSubnavItem('submissions')
            ->addCrumb(Craft::t('quick-forms', 'Submissions'), 'quick-forms/submissions')
            ->addCrumb((string)$submission->title, "quick-forms/submissions/$submission->id")
            ->action('quick-forms/submissions/save-answers')
            ->redirectUrl("quick-forms/submissions/$submission->id")
            ->submitButtonLabel(Craft::t('quick-forms', 'Save the answers'))
            ->contentTemplate('quick-forms/_submissions/edit', [
                'submission' => $submission,
                'form' => $form,
                'fields' => $fields,
                'errorCount' => count($errors),
            ]);
    }

    public function actionSaveAnswers(): ?YiiResponse
    {
        $submission = $this->submission((int)$this->request->getRequiredBodyParam('submissionId'));
        $input = $this->request->getBodyParam('answers');
        $errors = Plugin::getInstance()->getInbox()->saveAnswers($submission, is_array($input) ? $input : [], $this->user(), Inbox::SOURCE_CP, true);
        if ($errors !== []) {
            $this->setFailFlash(Craft::t('quick-forms', 'The answers weren’t saved: check the fields marked below.'));
            $form = $submission->getForm();
            $values = $form !== null ? Plugin::getInstance()->getSubmit()->answersFrom(Plugin::getInstance()->getDocuments()->normalize($form->document), is_array($input) ? $input : []) : null;
            $response = $this->actionEdit((int)$submission->id, $errors, $values !== null ? $values + $submission->getAnswers() : null);
            $response->setStatusCode(400);

            return $response;
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Answers saved.'), [], "quick-forms/submissions/$submission->id");
    }

    /**
     * Changes the status, the assignee, or both.
     */
    public function actionUpdate(): ?YiiResponse
    {
        $submission = $this->submission((int)$this->request->getRequiredBodyParam('submissionId'));
        $inbox = Plugin::getInstance()->getInbox();
        $user = $this->user();
        $statusUid = $this->request->getBodyParam('statusUid');
        if (is_string($statusUid) && $statusUid !== '' && $statusUid !== Plugin::getInstance()->getStatuses()->of($submission->statusUid)['uid']) {
            if (!$inbox->canSetStatus($submission, $statusUid, $user)) {
                throw new ForbiddenHttpException(Craft::t('quick-forms', 'Moving a submission into or out of this status needs its own permission.'));
            }
            $inbox->setStatus($submission, $statusUid, $user);
        }
        $assignee = $this->request->getBodyParam('assigneeId');
        if ($assignee !== null) {
            $assigneeId = $assignee === '' ? null : (int)$assignee;
            if ($assigneeId !== $submission->assigneeId && !$inbox->assign($submission, $assigneeId, $user)) {
                return $this->asFailure(Craft::t('quick-forms', 'That person can’t see submissions.'));
            }
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Submission saved.'), [], "quick-forms/submissions/$submission->id");
    }

    public function actionAddNote(): ?YiiResponse
    {
        $submission = $this->submission((int)$this->request->getRequiredBodyParam('submissionId'));
        $id = Plugin::getInstance()->getInbox()->addNote($submission, $this->user(), (string)$this->request->getBodyParam('note', ''));
        if ($id === null) {
            return $this->asFailure(Craft::t('quick-forms', 'Write a note of {max} characters at most.', ['max' => Inbox::MAX_NOTE]));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Note added.'), ['noteId' => $id], "quick-forms/submissions/$submission->id");
    }

    public function actionReply(): ?YiiResponse
    {
        $submission = $this->submission((int)$this->request->getRequiredBodyParam('submissionId'));
        $inbox = Plugin::getInstance()->getInbox();
        $user = $this->user();
        if ($inbox->replyAddress($submission) === null) {
            return $this->asFailure(Craft::t('quick-forms', 'There’s no email address in the answers to reply to.'));
        }
        if (!$inbox->allowReply((int)$user->id)) {
            return $this->asFailure(Craft::t('quick-forms', 'You’ve sent {count} replies in the last hour. Try again later.', ['count' => Inbox::REPLIES_PER_HOUR]));
        }
        $id = $inbox->reply($submission, $user, (string)$this->request->getBodyParam('subject', ''), (string)$this->request->getBodyParam('message', ''));
        if ($id === null) {
            return $this->asFailure(Craft::t('quick-forms', 'A reply needs a subject and a message.'));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Your reply will be sent.'), ['emailId' => $id], "quick-forms/submissions/$submission->id");
    }

    public function actionDecide(): ?YiiResponse
    {
        $submission = $this->submission((int)$this->request->getRequiredBodyParam('submissionId'));
        $approve = $this->request->getRequiredBodyParam('decision') === 'approve';
        if (!Plugin::getInstance()->getInbox()->decide($submission, $this->user(), $approve, (string)$this->request->getBodyParam('note', ''))) {
            throw new ForbiddenHttpException(Craft::t('quick-forms', 'You aren’t an approver of this step.'));
        }

        return $this->asSuccess($approve ? Craft::t('quick-forms', 'Approved.') : Craft::t('quick-forms', 'Rejected.'), [], "quick-forms/submissions/$submission->id");
    }

    /**
     * A submission the user may see.
     */
    private function submission(int $id): Submission
    {
        $submission = Submission::find()->id($id)->status(null)->one();
        if (!$submission instanceof Submission) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'That submission doesn’t exist.'));
        }
        if (!Compat::canView($submission)) {
            throw new ForbiddenHttpException(Craft::t('app', 'User is not authorized to perform this action.'));
        }

        return $submission;
    }

    /**
     * What the submission's screen shows.
     *
     * @return array<string, mixed>
     */
    private function screenVariables(Submission $submission): array
    {
        $this->getView()->registerAssetBundle(CpAsset::class);
        $plugin = Plugin::getInstance();
        $inbox = $plugin->getInbox();
        $user = $this->user();
        $form = $submission->getForm();
        $answers = $submission->getAnswers();
        $fields = [];
        $known = [];
        if ($form !== null) {
            foreach ($plugin->getDocuments()->fieldsOf($form->document) as $uid => $field) {
                $type = $plugin->getFieldTypes()->of($field);
                $known[$uid] = true;
                if (!$type::hasValue() || !array_key_exists($uid, $answers)) {
                    continue;
                }
                $value = $answers[$uid];
                $entry = [
                    'label' => $type->label(),
                    'type' => $field['type'],
                    'hidden' => $field['type'] === 'hidden',
                    'text' => $type->valueAsText($value),
                    'files' => [],
                ];
                if ($field['type'] === 'file') {
                    foreach (is_array($value) ? $value : [] as $file) {
                        if (is_array($file) && isset($file['uid'], $file['name'])) {
                            $entry['files'][] = ['name' => (string)$file['name'], 'size' => Uploads::size((int)($file['size'] ?? 0)), 'url' => "quick-forms/uploads/{$file['uid']}"];
                        }
                    }
                } elseif ($field['type'] === 'signature' && is_array($value) && is_string($value['drawing'] ?? null)) {
                    $entry['files'][] = ['name' => Craft::t('quick-forms', 'The drawn signature'), 'size' => null, 'url' => "quick-forms/uploads/{$value['drawing']}"];
                }
                $fields[] = $entry;
            }
        }
        $removed = array_diff_key($answers, $known);
        $statuses = $inbox->statusesFor($submission, $user);
        $steps = $form !== null ? $inbox->steps($form) : [];
        $meta = $submission->getMeta();
        $canEdit = Permissions::can(Permissions::EDIT_SUBMISSIONS, $user);

        return [
            'submission' => $submission,
            'form' => $form,
            'fields' => $fields,
            'removedCount' => count($removed),
            'status' => $plugin->getStatuses()->of($submission->statusUid),
            'statuses' => $statuses,
            'assignees' => $canEdit ? $inbox->assignableUsers() : [],
            'assigneeName' => $submission->assigneeId !== null ? ($inbox->userNames([$submission->assigneeId])[$submission->assigneeId] ?? null) : null,
            'notes' => $inbox->notes($submission),
            'timeline' => array_reverse($inbox->timeline($submission)),
            'replyTo' => $inbox->replyAddress($submission),
            'replySubject' => $form !== null ? Craft::t('quick-forms', 'Re: {form}', ['form' => Craft::t('site', $form->name)]) : '',
            'canEdit' => $canEdit,
            'canEditForm' => $form !== null && Permissions::can(Permissions::EDIT_FORMS, $user),
            'approval' => $steps !== [] ? [
                'state' => $submission->approvalState,
                'step' => $submission->approvalStep,
                'steps' => $steps,
                'approvers' => $submission->approvalState === Inbox::PENDING && $form !== null
                    ? array_map([Inbox::class, 'userName'], $inbox->approvers($form, (int)$submission->approvalStep))
                    : [],
                'canDecide' => $inbox->canApprove($submission, $user),
            ] : null,
            'payment' => self::payment($submission),
            'details' => array_filter([
                'page' => $meta['page'] ?? null,
                'ip' => $meta['ip'] ?? null,
                'parameters' => $meta['parameters'] ?? null,
                'site' => $submission->fromSiteId !== null ? Craft::$app->getSites()->getSiteById($submission->fromSiteId)?->getName() : null,
                'language' => $submission->language ?: null,
                'version' => $submission->formVersion,
                'sender' => $submission->userId !== null ? ($inbox->userNames([$submission->userId])[$submission->userId] ?? null) : null,
                'notSpam' => isset($meta['notSpam']),
                'agent' => ($meta['agent'] ?? false) === true,
                'cart' => isset($meta['cart']) ? [
                    'number' => isset($meta['cart']['number']) ? substr((string)$meta['cart']['number'], 0, 7) : null,
                    'url' => isset($meta['cart']['orderId']) ? Plugin::getInstance()->getCart()->orderUrl((int)$meta['cart']['orderId']) : null,
                    'failed' => $meta['cart']['failed'] ?? [],
                ] : null,
                'importedFrom' => isset($meta['importedFrom']) ? (Plugin::getInstance()->getImporters()->get((string)$meta['importedFrom'])?->name() ?? (string)$meta['importedFrom']) : null,
            ], static fn($value) => $value !== null && $value !== false && $value !== []),
        ];
    }

    /**
     * A submission's payment, as its page shows it.
     *
     * @return array<string, mixed>|null
     */
    private static function payment(Submission $submission): ?array
    {
        $payments = Plugin::getInstance()->getPayments();
        $payment = $submission->id !== null ? $payments->forSubmission((int)$submission->id) : null;
        if ($payment === null) {
            return null;
        }
        $described = $payments->describe($payment);
        $payer = trim(implode(' · ', array_filter([(string)$payment['payerName'], (string)$payment['payerEmail']])));

        return $described + [
            'id' => (int)$payment['id'],
            'color' => match ($payment['state']) {
                Payments::PAID => 'green',
                Payments::PENDING, Payments::NEW => 'orange',
                Payments::REFUNDED => 'grey',
                default => 'red',
            },
            'reference' => $payment['providerPaymentId'] ?? $payment['providerId'],
            'subscription' => $payment['subscriptionId'],
            'subscriptionStatus' => $payment['subscriptionStatus'],
            'payer' => $payer !== '' ? $payer : null,
            'datePaid' => $payment['datePaid'] !== null ? DateTimeHelper::toDateTime($payment['datePaid']) ?: null : null,
            'error' => $payment['error'],
            'canCheck' => $payment['providerId'] !== null && $payments->isEnabled((string)$payment['gateway']),
        ];
    }
}
