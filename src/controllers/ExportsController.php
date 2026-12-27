<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\elements\User;
use craft\web\Response;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Exports;
use wedevstudios\quickforms\web\Access;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * Exports of submissions: starting one, its progress, downloading it, and saved export profiles that can run on a
 * schedule. Each needs "Export submissions" as well as "View submissions"; a file is only for the person who
 * started it, the people its profile emails, and admins.
 */
class ExportsController extends BaseController
{
    public static function access(): array
    {
        $export = [Permissions::VIEW_SUBMISSIONS, Permissions::EXPORT_SUBMISSIONS];

        return [
            'index' => Access::view(...$export),
            'new' => Access::view(...$export),
            'start' => Access::change(...$export),
            'status' => Access::view(...$export),
            'download' => Access::view(...$export),
            'run-profile' => Access::change(...$export),
            'delete-profile' => Access::change(...$export),
        ];
    }

    public function actionIndex(): Response
    {
        $exports = Plugin::getInstance()->getExports();
        $user = $this->user();

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Exports'))
            ->selectedSubnavItem('exports')
            ->contentTemplate('quick-forms/_exports/index', [
                'exports' => array_map(fn(array $export): array => $export + ['canDownload' => $exports->canDownload($export, $user)], $exports->recent($user->admin ? null : (int)$user->id)),
                'profiles' => $exports->profiles(null, $user->admin ? null : (int)$user->id),
                'formNames' => $this->formNames(),
                'formats' => self::formatLabels(),
                'schedules' => self::scheduleLabels(),
            ]);
    }

    /**
     * The form for a new export, or to change a profile (`?profileId=`). `?formId=` and `?ids=` start it with a
     * form and the submissions chosen in the index.
     *
     * @param array<string, string> $errors
     * @param array<string, mixed>|null $posted
     */
    public function actionNew(array $errors = [], ?array $posted = null): Response
    {
        $exports = Plugin::getInstance()->getExports();
        $profileId = (int)$this->request->getQueryParam('profileId');
        $profile = $profileId > 0 ? $this->ownProfile($profileId) : null;
        $values = $posted ?? ($profile !== null ? [
            'profileId' => $profile['id'],
            'name' => $profile['name'],
            'formId' => $profile['formId'],
            'format' => $profile['format'],
            'criteria' => $profile['settings'],
            'schedule' => $profile['schedule'],
            'recipients' => $profile['recipients'],
            'save' => true,
        ] : [
            'formId' => (int)$this->request->getQueryParam('formId') ?: null,
            'format' => Exports::CSV,
            'criteria' => $exports->criteria(['ids' => (string)$this->request->getQueryParam('ids', '')]),
            'recipients' => [],
        ]);

        return $this->asCpScreen()
            ->title($profile !== null ? $profile['name'] : Craft::t('quick-forms', 'New export'))
            ->selectedSubnavItem('exports')
            ->addCrumb(Craft::t('quick-forms', 'Exports'), 'quick-forms/exports')
            ->action('quick-forms/exports/start')
            ->submitButtonLabel(Craft::t('quick-forms', 'Export'))
            ->contentTemplate('quick-forms/_exports/new', [
                'values' => $values,
                'errors' => array_map(static fn(string $message): array => [$message], $errors),
                'formNames' => $this->formNames(),
                'formats' => array_intersect_key(self::formatLabels(), array_flip($exports->formats())),
                'schedules' => self::scheduleLabels(),
                'statuses' => array_values(Plugin::getInstance()->getStatuses()->all()),
                'recipientUsers' => ($values['recipients'] ?? []) !== [] ? User::find()->id($values['recipients'])->status(null)->all() : [],
            ]);
    }

    /**
     * Starts an export, and with "Save these settings" keeps them as a profile first.
     */
    public function actionStart(): ?YiiResponse
    {
        $exports = Plugin::getInstance()->getExports();
        $posted = [
            'profileId' => (int)$this->request->getBodyParam('profileId') ?: null,
            'name' => (string)$this->request->getBodyParam('name', ''),
            'formId' => (int)$this->request->getBodyParam('formId'),
            'format' => (string)$this->request->getBodyParam('format', Exports::CSV),
            'criteria' => (array)$this->request->getBodyParam('criteria', []),
            'schedule' => (string)$this->request->getBodyParam('schedule', ''),
            'recipients' => (array)($this->request->getBodyParam('recipients') ?: []),
            'save' => (bool)$this->request->getBodyParam('save'),
        ];
        $user = $this->user();
        $form = Plugin::getInstance()->getForms()->getById($posted['formId']);
        try {
            if ($form === null) {
                throw new InvalidFormException(['formId' => Craft::t('quick-forms', 'Choose a form.')]);
            }
            if ($posted['profileId'] !== null) {
                $this->ownProfile($posted['profileId']);
            }
            if ($posted['save'] || $posted['profileId'] !== null) {
                $profileId = $exports->saveProfile(['id' => $posted['profileId']] + $posted, (int)$user->id);
                $id = $exports->runProfile($profileId, (int)$user->id);
            } else {
                $id = $exports->start($form, $posted['format'], $exports->criteria($posted['criteria']), (int)$user->id);
            }
        } catch (InvalidFormException $e) {
            return $this->asFailure(Craft::t('quick-forms', 'The export didn’t start.'), ['errors' => $e->errors], [
                'errors' => $e->errors,
                'posted' => $posted,
            ]);
        }

        return $this->asSuccess(Craft::t('quick-forms', 'The export has started. It’s listed here until it’s ready.'), ['exportId' => $id], 'quick-forms/exports');
    }

    /**
     * How far an export got, for the list to show while it runs.
     */
    public function actionStatus(int $exportId): YiiResponse
    {
        $export = $this->export($exportId);

        return $this->asJson([
            'state' => $export['state'],
            'done' => $export['done'],
            'total' => $export['total'],
            'error' => $export['error'],
        ]);
    }

    public function actionDownload(int $exportId): YiiResponse
    {
        $exports = Plugin::getInstance()->getExports();
        $export = $this->export($exportId);
        $path = $exports->path($export);
        if ($export['state'] !== Exports::DONE || !is_file($path)) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'That export isn’t ready, or it was deleted.'));
        }
        Compat::setHeader('X-Content-Type-Options', 'nosniff');
        Compat::setHeader('Cache-Control', 'private, no-store');

        return Craft::$app->getResponse()->sendFile($path, (string)$export['fileName'], [
            'mimeType' => $exports->writer((string)$export['format'])->mimeType(),
            'inline' => false,
        ]);
    }

    public function actionRunProfile(): ?YiiResponse
    {
        $profile = $this->ownProfile((int)$this->request->getRequiredBodyParam('profileId'));
        $id = Plugin::getInstance()->getExports()->runProfile((int)$profile['id'], (int)$this->user()->id);
        if ($id === null) {
            return $this->asFailure(Craft::t('quick-forms', 'That export profile or its form doesn’t exist.'));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'The export has started. It’s listed here until it’s ready.'), ['exportId' => $id], 'quick-forms/exports');
    }

    public function actionDeleteProfile(): ?YiiResponse
    {
        $profile = $this->ownProfile((int)$this->request->getRequiredBodyParam('profileId'));
        Plugin::getInstance()->getExports()->deleteProfile((int)$profile['id']);

        return $this->asSuccess(Craft::t('quick-forms', 'Export profile deleted.'), [], 'quick-forms/exports');
    }

    /**
     * A profile the user may change, run or delete: their own, or any for an admin.
     *
     * @return array<string, mixed>
     */
    private function ownProfile(int $id): array
    {
        $exports = Plugin::getInstance()->getExports();
        $profile = $exports->profile($id);
        if ($profile === null) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'That export profile doesn’t exist.'));
        }
        if (!$exports->canChangeProfile($profile, $this->user())) {
            throw new ForbiddenHttpException(Craft::t('quick-forms', 'Only the person who made an export profile, or an admin, can change, run or delete it.'));
        }

        return $profile;
    }

    /**
     * An export the user may download.
     *
     * @return array<string, mixed>
     */
    private function export(int $id): array
    {
        $exports = Plugin::getInstance()->getExports();
        $export = $exports->one($id) ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'That export doesn’t exist.'));
        if (!$exports->canDownload($export, $this->user())) {
            throw new ForbiddenHttpException(Craft::t('app', 'User is not authorized to perform this action.'));
        }

        return $export;
    }

    /**
     * @return array<int, string>
     */
    private function formNames(): array
    {
        $names = [];
        foreach (Plugin::getInstance()->getForms()->all() as $form) {
            $names[(int)$form->id] = Craft::t('site', $form->name);
        }

        return $names;
    }

    /**
     * @return array<string, string>
     */
    private static function formatLabels(): array
    {
        return [
            Exports::CSV => Craft::t('quick-forms', 'CSV'),
            Exports::XLSX => Craft::t('quick-forms', 'Excel'),
            Exports::JSON => Craft::t('quick-forms', 'JSON'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function scheduleLabels(): array
    {
        return [
            '' => Craft::t('quick-forms', 'Only when run'),
            'daily' => Craft::t('quick-forms', 'Every day'),
            'weekly' => Craft::t('quick-forms', 'Every week'),
            'monthly' => Craft::t('quick-forms', 'Every month'),
        ];
    }
}
