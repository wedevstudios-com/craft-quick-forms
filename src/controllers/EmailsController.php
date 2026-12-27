<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Emails;
use wedevstudios\quickforms\services\Inbox;
use wedevstudios\quickforms\web\Access;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * The delivery log: every email the plugin sent or tried to, as it went out, and resending one. Emails hold
 * answers, so seeing them takes "View submissions", and an email of a submission the user may not see is refused.
 */
class EmailsController extends BaseController
{
    private const PER_PAGE = 50;

    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::VIEW_SUBMISSIONS),
            'view' => Access::view(Permissions::VIEW_SUBMISSIONS),
            'resend' => Access::change(Permissions::EDIT_SUBMISSIONS),
        ];
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $state = $this->request->getQueryParam('state');
        $state = in_array($state, [Emails::QUEUED, Emails::SENDING, Emails::SENT, Emails::FAILED, Emails::SKIPPED], true) ? $state : null;
        $formId = (int)$this->request->getQueryParam('formId') ?: null;
        $page = max(1, (int)$this->request->getQueryParam('page', 1));
        $filters = ['state' => $state, 'formId' => $formId];
        $total = $plugin->getEmails()->count($filters);
        $forms = [];
        foreach ($plugin->getForms()->all() as $form) {
            $forms[$form->id] = $form->name;
        }

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Emails'))
            ->selectedSubnavItem('emails')
            ->contentTemplate('quick-forms/_emails/index', [
                'emails' => $plugin->getEmails()->find($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE),
                'forms' => $forms,
                'state' => $state,
                'formId' => $formId,
                'page' => $page,
                'pages' => max(1, (int)ceil($total / self::PER_PAGE)),
                'total' => $total,
            ]);
    }

    public function actionView(int $emailId): Response
    {
        $email = $this->email($emailId);
        $plugin = Plugin::getInstance();
        $form = $email['formId'] !== null ? $plugin->getForms()->getById($email['formId'], true) : null;
        // The visitor's link to change their answers is theirs: the log shows it without its token.
        foreach (['htmlBody', 'textBody'] as $body) {
            if (is_string($email[$body] ?? null)) {
                $email[$body] = Inbox::withoutEditTokens($email[$body]);
            }
        }

        return $this->asCpScreen()
            ->title($email['subject'] !== '' ? $email['subject'] : Craft::t('quick-forms', 'Email {id}', ['id' => $email['id']]))
            ->selectedSubnavItem('emails')
            ->addCrumb(Craft::t('quick-forms', 'Emails'), 'quick-forms/emails')
            ->contentTemplate('quick-forms/_emails/view', [
                'email' => $email,
                'form' => $form,
                'notification' => $form !== null && $email['notificationUid'] !== null
                    ? (array_column($form->document['notifications'] ?? [], null, 'uid')[$email['notificationUid']] ?? null)
                    : null,
                'canResend' => Permissions::can(Permissions::EDIT_SUBMISSIONS),
            ]);
    }

    public function actionResend(): ?YiiResponse
    {
        $email = $this->email((int)$this->request->getRequiredBodyParam('emailId'));
        $copy = Plugin::getInstance()->getEmails()->resend($email['id'], $this->user()->id);
        if ($copy === null) {
            return $this->asFailure(Craft::t('quick-forms', 'This email can’t be sent again: it’s still on its way, or its copy wasn’t kept.'));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'The email will be sent again.'), ['emailId' => $copy], "quick-forms/emails/$copy");
    }

    /**
     * An email the user may see: one of a submission they may see, or of no submission.
     *
     * @return array<string, mixed>
     */
    private function email(int $id): array
    {
        $email = Plugin::getInstance()->getEmails()->one($id)
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'That email doesn’t exist.'));
        if ($email['submissionId'] !== null) {
            $submission = Submission::find()->id($email['submissionId'])->status(null)->trashed(null)->one();
            if ($submission !== null && !Compat::canView($submission)) {
                throw new ForbiddenHttpException(Craft::t('app', 'User is not authorized to perform this action.'));
            }
        }

        return $email;
    }
}
