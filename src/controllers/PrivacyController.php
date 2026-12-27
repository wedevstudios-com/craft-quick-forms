<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\db\Query;
use craft\web\Response;
use DateTime;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Privacy;
use wedevstudios\quickforms\web\Access;
use yii\web\ForbiddenHttpException;
use yii\web\Response as YiiResponse;

/**
 * The privacy centre: a person's data found, exported or erased by their email address, and an overview of what the
 * forms keep. The address is posted, never put in a URL, and isn't stored: the log keeps that a search happened.
 */
final class PrivacyController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::MANAGE_PRIVACY),
            'find' => Access::change(Permissions::MANAGE_PRIVACY),
            'export' => Access::change(Permissions::MANAGE_PRIVACY),
            'erase' => Access::change(Permissions::MANAGE_PRIVACY),
            'save-settings' => Access::change(Permissions::MANAGE_SETTINGS),
        ];
    }

    public function actionIndex(?string $email = null, ?array $found = null, ?array $errors = null): Response
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $encryption = $plugin->getEncryption();
        $privacy = $plugin->getPrivacy();

        $forms = [];
        $encrypted = ['fields' => 0, 'forms' => 0];
        $ipForms = 0;
        foreach ($plugin->getForms()->all() as $form) {
            $formSettings = $form->document['settings'];
            $cutoff = $privacy->cutoff($formSettings);
            $oldest = $formSettings['storeData'] ? (new Query())->from(Table::SUBMISSIONS)->where(['formId' => $form->id])->min('[[dateCreated]]') : null;
            $forms[] = [
                'name' => $form->name,
                'id' => $form->id,
                'storeData' => (bool)$formSettings['storeData'],
                'days' => (int)$formSettings['retentionDays'],
                'until' => (string)($formSettings['retentionUntil'] ?? ''),
                'oldest' => is_string($oldest) ? new DateTime($oldest, new \DateTimeZone('UTC')) : null,
                'due' => $cutoff !== null ? (int)Submission::find()->formId($form->id)->status(null)->trashed(null)->sentBetween(null, $cutoff)->count() : 0,
            ];
            $fields = count($encryption->fieldsOf($form->document));
            $encrypted['fields'] += $fields;
            $encrypted['forms'] += $fields > 0 ? 1 : 0;
            $ipForms += !empty($formSettings['storeIp']) ? 1 : 0;
        }

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Privacy'))
            ->selectedSubnavItem('privacy')
            ->contentTemplate('quick-forms/_privacy/index', [
                'email' => $email,
                'found' => $found,
                'errors' => $errors ?? [],
                'forms' => $forms,
                'lastSwept' => $privacy->lastSwept(),
                'storeIp' => $settings->storeIpAddresses,
                'ipForms' => $ipForms,
                'encrypted' => $encrypted,
                'keyProblem' => $encrypted['fields'] > 0 || $encryption->isReady() ? $encryption->problem() : null,
                'keySetting' => $settings->encryptionKey,
                'deletedUsers' => $settings->deletedUserSubmissions,
                'canChangeSettings' => Permissions::can(Permissions::MANAGE_SETTINGS) && $this->allowsAdminChanges(),
                'canCreateForms' => Permissions::can(Permissions::CREATE_FORMS),
            ]);
    }

    public function actionFind(): Response
    {
        $email = $this->email();
        if ($email === null) {
            return $this->actionIndex(null, null, ['email' => [Craft::t('quick-forms', 'Enter an email address.')]]);
        }
        $privacy = Plugin::getInstance()->getPrivacy();
        $found = $privacy->find($email);
        $privacy->log('privacySearch', $this->user(), $found);

        return $this->actionIndex($email, $this->summary($found));
    }

    public function actionExport(): YiiResponse
    {
        $email = $this->email() ?? throw new ForbiddenHttpException();
        $path = Plugin::getInstance()->getPrivacy()->export($email, $this->user());
        $contents = (string)file_get_contents($path);
        @unlink($path);
        Compat::setHeader('Cache-Control', 'private, no-store');

        return Craft::$app->getResponse()->sendContentAsFile($contents, 'personal-data-' . (new DateTime())->format('Y-m-d') . '.zip', [
            'mimeType' => 'application/zip',
            'inline' => false,
        ]);
    }

    public function actionErase(): ?YiiResponse
    {
        $email = $this->email();
        $confirm = mb_strtolower(trim((string)$this->request->getBodyParam('confirm')));
        if ($email === null) {
            return $this->asFailure(Craft::t('quick-forms', 'Enter an email address.'));
        }
        if ($confirm !== $email) {
            $found = Plugin::getInstance()->getPrivacy()->find($email);

            return $this->asFailure(Craft::t('quick-forms', 'Type the address again to confirm the erase.'), routeParams: [
                'email' => $email,
                'found' => $this->summary($found),
                'errors' => ['confirm' => [Craft::t('quick-forms', 'This isn’t the same address.')]],
            ]);
        }
        $done = Plugin::getInstance()->getPrivacy()->erase($email, $this->user());

        return $this->asSuccess(Craft::t('quick-forms', 'Erased: {submissions, plural, =1{one submission} other{# submissions}}, {drafts, plural, =1{one saved draft} other{# saved drafts}}, {spam, plural, =1{one caught post} other{# caught posts}} and {emails, plural, =1{one email} other{# emails}} in the log.', [
            'submissions' => $done['submissions'],
            'drafts' => $done['drafts'],
            'spam' => $done['spam'],
            'emails' => $done['emails'],
        ]), $done, 'quick-forms/privacy');
    }

    public function actionSaveSettings(): ?YiiResponse
    {
        if (!$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-forms', 'Settings can’t be changed in this environment, because admin changes are turned off.'));
        }
        $plugin = Plugin::getInstance();
        $value = (string)$this->request->getBodyParam('deletedUserSubmissions');
        $settings = $plugin->getSettings()->getAttributes();
        $settings['deletedUserSubmissions'] = in_array($value, [Privacy::KEEP, Privacy::DELETE], true) ? $value : Privacy::KEEP;
        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $settings)) {
            return $this->asFailure(Craft::t('quick-forms', 'Couldn’t save the settings.'));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Settings saved.'));
    }

    /**
     * What a search found, as counts for the screen.
     *
     * @param array<string, mixed> $found From {@see Privacy::find()}
     * @return array<string, int>
     */
    private function summary(array $found): array
    {
        return [
            'submissions' => count($found['submissions']),
            'forms' => count($found['forms']),
            'files' => (int)$found['files'],
            'emails' => count($found['emails']),
            'drafts' => count($found['drafts']),
            'spam' => count($found['spam']),
            'consents' => count($found['consents']),
            'payments' => count($found['payments']),
            'deliveries' => (int)$found['deliveries'],
            'exports' => (int)$found['exports'],
        ];
    }

    private function email(): ?string
    {
        $email = mb_strtolower(trim((string)$this->request->getBodyParam('email')));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }
}
