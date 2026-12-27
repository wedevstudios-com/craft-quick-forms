<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\StringHelper;
use craft\web\Response;
use craft\web\UploadedFile;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Documents;
use wedevstudios\quickforms\services\FormFiles;
use wedevstudios\quickforms\services\Forms;
use wedevstudios\quickforms\services\Inbox;
use wedevstudios\quickforms\services\Starters;
use wedevstudios\quickforms\web\Access;
use yii\web\BadRequestHttpException;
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
            'settings' => Access::view(Permissions::EDIT_FORMS),
            'save-settings' => Access::change(Permissions::EDIT_FORMS),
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
                'starters' => Plugin::getInstance()->getStarters()->all(),
                'retentionOptions' => self::retentionOptions(),
                'defaultRetention' => (string)Plugin::getInstance()->getSettings()->defaultRetentionDays,
                'aiOn' => Plugin::getInstance()->getAi()->isFor(),
            ]);
    }

    /**
     * The periods a new form can keep answers for, by days; `none` keeps nothing and only sends emails.
     *
     * @return array<int, array{label: string, value: string}>
     */
    public static function retentionOptions(): array
    {
        $t = static fn(string $message, array $params = []): string => Craft::t('quick-forms', $message, $params);
        $options = [];
        foreach ([30, 90, 182, 365, 730, 1095, 2190] as $days) {
            $options[(string)$days] = match ($days) {
                30, 90 => $t('{count} days', ['count' => $days]),
                182 => $t('6 months'),
                365 => $t('1 year'),
                default => $t('{count} years', ['count' => intdiv($days, 365)]),
            };
        }
        $default = (string)Plugin::getInstance()->getSettings()->defaultRetentionDays;
        if (!isset($options[$default])) {
            $options[$default] = $t('{count} days', ['count' => (int)$default]);
            ksort($options, SORT_NUMERIC);
        }
        $list = [];
        foreach ($options as $value => $label) {
            $list[] = ['label' => $label, 'value' => (string)$value];
        }
        $list[] = ['label' => $t('Nothing: only send the notifications'), 'value' => 'none'];

        return $list;
    }

    public function actionCreate(): ?YiiResponse
    {
        $request = $this->request;
        $name = trim((string)$request->getBodyParam('name'));
        $handle = trim((string)$request->getBodyParam('handle'));
        $plugin = Plugin::getInstance();
        $starter = (string)($request->getBodyParam('starter') ?: Starters::BLANK);
        $document = $plugin->getStarters()->document($starter, $name, $handle) ?? throw new BadRequestHttpException();
        // Every form gets its retention period when it's made.
        $retention = (string)$request->getBodyParam('retention', '');
        if ($retention === 'none') {
            $document['settings']['storeData'] = false;
        } elseif (ctype_digit($retention)) {
            $document['settings']['retentionDays'] = max(1, min(3650, (int)$retention));
        }
        try {
            $form = $plugin->getForms()->save(
                $document,
                Forms::SOURCE_CP,
                Craft::t('quick-forms', 'Created'),
                $this->user()->id,
                ['groupName' => (string)$request->getBodyParam('groupName'), 'status' => 'disabled'],
            );
        } catch (InvalidFormException $e) {
            return $this->asFailure(implode(' ', $e->errors), routeParams: ['errors' => $e->errors]);
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Form created.'), ['id' => $form->id], "quick-forms/forms/$form->id");
    }

    /**
     * One section of a form's settings. Sections of advanced settings need "Change advanced form settings".
     *
     * @param array<string, string> $errors By path in the document, after a save that failed
     * @param array<string, mixed>|null $document What was posted, after a save that failed
     */
    public function actionSettings(int $formId, string $section = 'general', array $errors = [], ?array $document = null): Response
    {
        $form = $this->form(false, $formId);
        $advanced = Permissions::can(Permissions::EDIT_ADVANCED);
        $sections = self::sections();
        if (!isset($sections[$section])) {
            throw new NotFoundHttpException();
        }
        if ($sections[$section]['advanced']) {
            $this->requirePermission(Permissions::EDIT_ADVANCED);
        }
        $entryId = null;
        $entryUid = ($document ?? $form->document)['settings']['redirectEntry'] ?? null;
        if (is_string($entryUid)) {
            $entryId = Craft::$app->getElements()->getElementByUid($entryUid, Entry::class, null, ['status' => null])?->id;
        }

        return $this->asCpScreen()
            ->title($form->name)
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->addCrumb($form->name, "quick-forms/forms/$form->id")
            ->action('quick-forms/forms/save-settings')
            ->redirectUrl("quick-forms/forms/$form->id/settings/$section")
            ->contentTemplate('quick-forms/_forms/settings', [
                'form' => $form,
                'document' => $document ?? $form->document,
                'status' => $document['status'] ?? $form->status,
                'groupName' => $document['groupName'] ?? $form->groupName,
                'section' => $section,
                'sections' => array_filter($sections, static fn(array $item): bool => $advanced || !$item['advanced']),
                'advanced' => $advanced,
                // As lists, the way Craft's form macros take them.
                'errors' => array_map(static fn(string $message): array => [$message], $errors),
                'entry' => $entryId !== null ? Craft::$app->getElements()->getElementById($entryId, Entry::class, null, ['status' => null]) : null,
                'groups' => Plugin::getInstance()->getForms()->groups(),
                'providers' => Plugin::getInstance()->getSpam()->providers(),
                'approverUsers' => $section === 'inbox' ? self::approverUsers(($document ?? $form->document)['settings']['approvalSteps'] ?? []) : [],
                'statuses' => array_values(Plugin::getInstance()->getStatuses()->all()),
                'maxSteps' => Inbox::MAX_STEPS,
                'ai' => $section === 'ai' ? self::aiChoices($document ?? $form->document) : null,
            ]);
    }

    /**
     * Saves one section of a form's settings: only the settings of that section are read from the request, so the
     * others keep their values. Changing an advanced setting needs "Change advanced form settings".
     */
    public function actionSaveSettings(): ?YiiResponse
    {
        $form = $this->form();
        $section = (string)$this->request->getRequiredBodyParam('section');
        $sections = self::sections();
        if (!isset($sections[$section])) {
            throw new BadRequestHttpException();
        }
        $plugin = Plugin::getInstance();
        $document = $form->document;
        $schema = Documents::settingsSchema();
        $posted = (array)$this->request->getBodyParam('settings', []);
        foreach ($sections[$section]['settings'] as $name) {
            if (array_key_exists($name, $posted)) {
                // Fields chosen with checkboxes are kept as handles, separated by commas.
                if ($name === 'aiFields' && is_array($posted[$name])) {
                    $posted[$name] = implode(', ', array_filter($posted[$name], 'is_string'));
                }
                $document['settings'][$name] = self::cast($schema[$name], $posted[$name], $document['settings'][$name]);
            }
        }
        if ($section === 'general') {
            $document['name'] = trim((string)$this->request->getBodyParam('name', $document['name']));
            $document['handle'] = trim((string)$this->request->getBodyParam('handle', $document['handle']));
        }
        $attributes = $section === 'general' ? [
            'groupName' => (string)$this->request->getBodyParam('groupName'),
            'status' => $this->request->getBodyParam('enabled') ? 'enabled' : 'disabled',
        ] : [];

        $errors = $plugin->getDocuments()->check($document);
        if ($errors === [] && $plugin->getDocuments()->advancedChanges($form->document, $document) !== []) {
            $this->requirePermission(Permissions::EDIT_ADVANCED);
        }
        if ($errors === [] && $plugin->getDocuments()->adminChanges($form->document, $document) !== []) {
            $this->requireAdmin(false);
        }
        if ($errors === []) {
            try {
                $plugin->getForms()->save($document, Forms::SOURCE_CP, null, $this->user()->id, $attributes);
            } catch (InvalidFormException $e) {
                $errors = $e->errors;
            }
        }
        if ($errors !== []) {
            return $this->asFailure(Craft::t('quick-forms', 'The settings weren’t saved.'), ['errors' => $errors], [
                'errors' => $errors,
                'document' => $document + ['groupName' => $attributes['groupName'] ?? $form->groupName, 'status' => $attributes['status'] ?? $form->status],
            ]);
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Settings saved.'));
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
        // Bringing back other redirects, privacy settings, hidden fields or handles is an advanced change.
        if (Plugin::getInstance()->getDocuments()->advancedChanges($form->document, $document) !== []) {
            $this->requirePermission(Permissions::EDIT_ADVANCED);
        }
        // So is bringing back, or taking away, an integration that creates entries or users.
        if (Plugin::getInstance()->getDocuments()->adminChanges($form->document, $document) !== []) {
            $this->requireAdmin(false);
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
            $outcome = Plugin::getInstance()->getFormFiles()->import($json, false, $this->user()->id, $this->user()->admin, Permissions::can(Permissions::DELETE_FORMS));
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
     * The sections of a form's settings, with the settings each one saves.
     *
     * @return array<string, array{label: string, advanced: bool, settings: string[]}>
     */
    /**
     * What the AI section offers: the fields whose answers could go to AI, and the hidden fields for a category.
     *
     * @param array<string, mixed> $document
     * @return array{on: bool, fields: list<array{label: string, value: string}>, hidden: list<array{label: string, value: string}>, encrypted: string[]}
     */
    private static function aiChoices(array $document): array
    {
        $plugin = Plugin::getInstance();
        // Every field that could be listed, whatever the list says now.
        $all = $plugin->getAi()->allowedFields(['settings' => ['aiFields' => implode(',', array_column($plugin->getDocuments()->fieldsOf($document), 'handle'))]] + $document);
        $encrypted = array_flip($plugin->getEncryption()->fieldsOf($document));
        $hidden = [];
        $locked = [];
        foreach ($plugin->getDocuments()->fieldsOf($document) as $uid => $field) {
            if ($field['type'] === 'hidden') {
                $hidden[] = ['label' => "{$field['label']} ({$field['handle']})", 'value' => $field['handle']];
            }
            if (isset($encrypted[$uid])) {
                $locked[] = (string)$field['label'];
            }
        }

        return [
            'on' => $plugin->getSettings()->aiEnabled,
            'fields' => array_values(array_map(static fn(array $field): array => ['label' => "{$field['label']} ({$field['handle']})", 'value' => $field['handle']], $all)),
            'hidden' => $hidden,
            'encrypted' => $locked,
        ];
    }

    private static function sections(): array
    {
        $t = static fn(string $message): string => Craft::t('quick-forms', $message);

        return [
            'general' => ['label' => $t('General'), 'advanced' => false, 'settings' => ['description']],
            'after' => ['label' => $t('After sending'), 'advanced' => false, 'settings' => ['submitLabel', 'successMessage', 'errorMessage', 'afterSubmit', 'redirectEntry', 'redirectUrl']],
            'pages' => ['label' => $t('Pages and saving'), 'advanced' => false, 'settings' => ['display', 'nextLabel', 'backLabel', 'showProgress', 'showSummary', 'allowResume', 'resumeDays', 'saveLabel']],
            'spam' => ['label' => $t('Spam protection'), 'advanced' => true, 'settings' => ['honeypot', 'minSeconds', 'proofOfWork', 'rateLimit', 'contentRules', 'acceptWithoutScript', 'spamResponse', 'spamMessage', 'captcha', 'spamService']],
            'privacy' => ['label' => $t('Data and privacy'), 'advanced' => true, 'settings' => ['retentionDays', 'retentionUntil', 'storeData', 'storeIp', 'savePartials', 'captureUtm', 'captureParameters', 'pdfTemplate', 'agentTool', 'agentDescription']],
            'inbox' => ['label' => $t('Inbox'), 'advanced' => true, 'settings' => ['approvalSteps', 'approvedStatus', 'rejectedStatus', 'allowEditing', 'editDays', 'publicSubmissions', 'publicFields']],
            'results' => ['label' => $t('Scores and results'), 'advanced' => true, 'settings' => ['scoring', 'showResults', 'resultsMinimum']],
            'ai' => ['label' => $t('AI'), 'advanced' => true, 'settings' => ['aiFields', 'aiSpam', 'aiRouteField', 'aiRouteCategories']],
        ];
    }

    /**
     * A posted setting as the type its schema asks for. What can't be read as that type is kept as it was posted,
     * so the check says what's wrong with it.
     *
     * @param array<string, mixed> $rules
     */
    private static function cast(array $rules, mixed $posted, mixed $current): mixed
    {
        return match ($rules['type']) {
            'bool' => (bool)$posted,
            'int' => match (true) {
                is_string($posted) && trim($posted) === '' && ($rules['nullable'] ?? false) => null,
                is_string($posted) && preg_match('/^-?\d+$/', trim($posted)) === 1 => (int)trim($posted),
                default => is_scalar($posted) ? (string)$posted : $current,
            },
            'steps' => self::castSteps($posted),
            // An element select posts a list of IDs.
            'uid' => is_array($posted) && ($id = (int)reset($posted)) > 0
                ? Craft::$app->getElements()->getElementById($id, Entry::class, null, ['status' => null])?->uid
                : null,
            default => is_scalar($posted) ? trim((string)$posted) : $current,
        };
    }

    /**
     * The users the steps name, by UID, for the user selects.
     *
     * @return array<string, User>
     */
    private static function approverUsers(mixed $steps): array
    {
        $uids = [];
        foreach (is_array($steps) ? $steps : [] as $step) {
            foreach (is_array($step['approvers'] ?? null) ? $step['approvers'] : [] as $uid) {
                if (is_string($uid)) {
                    $uids[] = $uid;
                }
            }
        }
        $users = [];
        if ($uids !== []) {
            foreach (User::find()->uid(array_values(array_unique($uids)))->status(null)->all() as $user) {
                $users[(string)$user->uid] = $user;
            }
        }

        return $users;
    }

    /**
     * Posted approval steps: each with a name and its approvers from a user select, which posts IDs. Steps with
     * neither are left out.
     *
     * @return list<array{uid: string, name: string, approvers: list<string>}>|mixed
     */
    private static function castSteps(mixed $posted): mixed
    {
        if (!is_array($posted)) {
            return $posted;
        }
        $steps = [];
        foreach ($posted as $step) {
            if (!is_array($step)) {
                continue;
            }
            $name = is_string($step['name'] ?? null) ? trim($step['name']) : '';
            $ids = array_values(array_filter(array_map('intval', is_array($step['approvers'] ?? null) ? $step['approvers'] : []), static fn(int $id): bool => $id > 0));
            $uids = [];
            if ($ids !== []) {
                $byId = [];
                foreach (User::find()->id(array_slice($ids, 0, 50))->status(null)->all() as $user) {
                    $byId[(int)$user->id] = (string)$user->uid;
                }
                foreach ($ids as $id) {
                    if (isset($byId[$id]) && !in_array($byId[$id], $uids, true)) {
                        $uids[] = $byId[$id];
                    }
                }
            }
            if ($name === '' && $uids === []) {
                continue;
            }
            $uid = is_string($step['uid'] ?? null) && StringHelper::isUUID($step['uid']) ? strtolower($step['uid']) : StringHelper::UUID();
            $steps[] = ['uid' => $uid, 'name' => $name, 'approvers' => $uids];
        }

        return $steps;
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
