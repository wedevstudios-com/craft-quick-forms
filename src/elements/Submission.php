<?php

namespace wedevstudios\quickforms\elements;

use Craft;
use craft\base\Element;
use craft\elements\actions\Delete;
use craft\elements\conditions\ElementConditionInterface;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Json;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\actions\Assign;
use wedevstudios\quickforms\elements\actions\ChangeStatus;
use wedevstudios\quickforms\elements\actions\MarkAsSpam;
use wedevstudios\quickforms\elements\actions\ResendNotifications;
use wedevstudios\quickforms\elements\concerns\ValidatesOnAnyCraft;
use wedevstudios\quickforms\elements\conditions\SubmissionCondition;
use wedevstudios\quickforms\elements\db\SubmissionQuery;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Inbox;
use wedevstudios\quickforms\services\Payments;

/**
 * One set of answers sent to a form.
 *
 * The answers are kept by field UID ({@see $answers}), so renaming a field's handle keeps them; `formVersion`
 * says which version of the form they were checked against. The title is a summary for lists (the first email
 * address or name in the answers). Statuses are the ones in project config (`quickForms.statuses`).
 *
 * Submissions are made only by the submission pipeline (`services\Submit`), which validates the answers against
 * the form first, so the element itself only checks what keeps its row consistent.
 *
 * @property array<string, mixed> $answers
 * @property array<string, mixed> $meta
 */
class Submission extends Element
{
    use ValidatesOnAnyCraft;

    public ?int $formId = null;

    /** The number of the form version the answers were checked against. */
    public ?int $formVersion = null;

    /** The site it was sent from. */
    public ?int $fromSiteId = null;

    /** The language the visitor saw the form in. */
    public string $language = '';

    /** The UID of its submission status; the default status when null. */
    public ?string $statusUid = null;

    public ?int $assigneeId = null;

    /** Where the form's approval steps are: `pending`, `approved` or `rejected`; null for a form without steps. */
    public ?string $approvalState = null;

    /** The pending step, from 0. */
    public ?int $approvalStep = null;

    /**
     * Where the form's payment is: `new`, `pending`, `paid`, `failed`, `cancelled` or `refunded`; null for a form
     * that takes none. Only the payments service changes it ({@see \wedevstudios\quickforms\services\Payments}).
     */
    public ?string $paymentState = null;

    /** The signed-in user who sent it, if any. */
    public ?int $userId = null;

    /** @var array<string, mixed> Answers by field UID */
    private array $answers = [];

    /** @var array<string, mixed> Where and how it was sent: `page`, and `ip` when the form keeps it */
    private array $meta = [];

    /** @var list<array{id: int|string, assetId: int|string|null}> Uploads to delete once the submission is deleted for good */
    private array $uploadsToDelete = [];

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Submission');
    }

    public static function lowerDisplayName(): string
    {
        return Craft::t('quick-forms', 'submission');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('quick-forms', 'Submissions');
    }

    public static function pluralLowerDisplayName(): string
    {
        return Craft::t('quick-forms', 'submissions');
    }

    public static function refHandle(): ?string
    {
        return 'submission';
    }

    public static function hasTitles(): bool
    {
        return true;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function isLocalized(): bool
    {
        return false;
    }

    public static function statuses(): array
    {
        $statuses = [];
        foreach (Plugin::getInstance()->getStatuses()->all() as $status) {
            $statuses[$status['handle']] = ['label' => Craft::t('site', $status['name']), 'color' => $status['color']];
        }

        return $statuses;
    }

    public function getStatus(): ?string
    {
        $service = Plugin::getInstance()->getStatuses();
        $status = ($this->statusUid !== null ? ($service->all()[$this->statusUid] ?? null) : null) ?? $service->default();

        return $status['handle'] ?? null;
    }

    /**
     * @return SubmissionQuery<static>
     */
    public static function find(): SubmissionQuery
    {
        return new SubmissionQuery(static::class);
    }

    public static function createCondition(): ElementConditionInterface
    {
        return Craft::createObject(SubmissionCondition::class, [static::class]);
    }

    public function attributes(): array
    {
        return array_merge(parent::attributes(), ['answers', 'meta']);
    }

    /**
     * @return array<string, mixed>
     */
    public function getAnswers(): array
    {
        return $this->answers;
    }

    /**
     * @param array<string, mixed>|string|null $value An array, or JSON as the database returns it
     */
    public function setAnswers(array|string|null $value): void
    {
        // Encrypted answers are read back whatever the form says now; without their key they read as null.
        $answers = self::jsonArray($value);
        $this->answers = Plugin::getInstance()?->getEncryption()->decryptAnswers($answers) ?? $answers;
    }

    /**
     * The UIDs of this submission's fields that are kept encrypted: those set so in the form now or in the version the
     * submission was sent with.
     *
     * @return string[]
     */
    public function encryptedFields(): array
    {
        $form = $this->getForm();
        if ($form === null) {
            return [];
        }
        $plugin = Plugin::getInstance();
        $uids = $plugin->getEncryption()->fieldsOf($form->document);
        if ($this->formVersion !== null && $this->formVersion !== (int)$form->version) {
            $uids = array_merge($uids, $plugin->getEncryption()->fieldsOf($plugin->getForms()->versionDocument($form, $this->formVersion) ?? []));
        }

        return array_values(array_unique($uids));
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    /**
     * @param array<string, mixed>|string|null $value
     */
    public function setMeta(array|string|null $value): void
    {
        $this->meta = self::jsonArray($value);
    }

    public function getForm(): ?Form
    {
        return $this->formId !== null ? Plugin::getInstance()->getForms()->getById($this->formId, true) : null;
    }

    protected static function defineSources(string $context): array
    {
        if (!Permissions::can(Permissions::VIEW_SUBMISSIONS)) {
            return [];
        }
        $userId = Craft::$app->getUser()->getId();
        $sources = [
            [
                'key' => '*',
                'label' => Craft::t('quick-forms', 'All submissions'),
                'criteria' => [],
                'defaultSort' => ['dateCreated', 'desc'],
            ],
            [
                'key' => 'assigned',
                'label' => Craft::t('quick-forms', 'Assigned to me'),
                'criteria' => ['assigneeId' => $userId ?? 0],
                'defaultSort' => ['dateCreated', 'desc'],
            ],
        ];
        $plugin = Plugin::getInstance();
        $forms = $plugin->getForms()->all();
        if (array_filter($forms, static fn(Form $form): bool => $plugin->getInbox()->steps($form) !== []) !== []) {
            $sources[] = [
                'key' => 'approval',
                'label' => Craft::t('quick-forms', 'Waiting for my approval'),
                'criteria' => ['approvableBy' => $userId ?? 0],
                'defaultSort' => ['dateCreated', 'asc'],
            ];
        }
        if ($forms !== []) {
            $sources[] = ['heading' => Craft::t('quick-forms', 'Forms')];
            foreach ($forms as $form) {
                $sources[] = [
                    'key' => "form:$form->uid",
                    'label' => Craft::t('site', $form->name),
                    'criteria' => ['formId' => $form->id],
                    'defaultSort' => ['dateCreated', 'desc'],
                ];
            }
        }
        $statuses = $plugin->getStatuses()->all();
        if (count($statuses) > 1) {
            $sources[] = ['heading' => Craft::t('quick-forms', 'Statuses')];
            foreach ($statuses as $status) {
                $sources[] = [
                    'key' => "status:{$status['uid']}",
                    'label' => Craft::t('site', $status['name']),
                    'status' => $status['color'],
                    'criteria' => ['status' => $status['handle']],
                    'defaultSort' => ['dateCreated', 'desc'],
                ];
            }
        }

        return $sources;
    }

    /**
     * The form a source is about, if it's one form's.
     */
    public static function formOfSource(string $source): ?Form
    {
        if (!str_starts_with($source, 'form:')) {
            return null;
        }
        $uid = substr($source, 5);
        foreach (Plugin::getInstance()->getForms()->all() as $form) {
            if ($form->uid === $uid) {
                return $form;
            }
        }

        return null;
    }

    /**
     * Columns for a form's answers, for that form's source: one for each field with an answer, except files and
     * signatures, and fields inside a group, repeater or table.
     *
     * @return array<string, array{label: string}>
     */
    public static function answerColumns(Form $form): array
    {
        $plugin = Plugin::getInstance();
        $columns = [];
        foreach ($form->document['pages'] ?? [] as $page) {
            foreach ($page['rows'] ?? [] as $row) {
                foreach ($row['fields'] ?? [] as $field) {
                    $type = $plugin->getFieldTypes()->of($field);
                    if ($type::hasValue() && !Inbox::keepsAnswer($field) && !$type::isGroup()) {
                        $columns["answer:{$field['uid']}"] = ['label' => Craft::t('site', (string)($field['label'] ?? '') ?: (string)$field['handle'])];
                    }
                }
            }
        }

        return $columns;
    }

    protected static function defineSortOptions(): array
    {
        return [
            'title' => Craft::t('quick-forms', 'Summary'),
            [
                'label' => Craft::t('app', 'Date Created'),
                // The same date in the plugin's table, where an index of each form's keeps the sort quick.
                'orderBy' => 'quickforms_submissions.dateCreated',
                'attribute' => 'dateCreated',
                'defaultDir' => 'desc',
            ],
            [
                'label' => Craft::t('app', 'Date Updated'),
                'orderBy' => 'elements.dateUpdated',
                'attribute' => 'dateUpdated',
                'defaultDir' => 'desc',
            ],
            [
                'label' => Craft::t('app', 'ID'),
                'orderBy' => 'elements.id',
                'attribute' => 'id',
            ],
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'form' => ['label' => Craft::t('quick-forms', 'Form')],
            'submissionStatus' => ['label' => Craft::t('quick-forms', 'Status')],
            'assignee' => ['label' => Craft::t('quick-forms', 'Assigned to')],
            'approval' => ['label' => Craft::t('quick-forms', 'Approval')],
            'payment' => ['label' => Craft::t('quick-forms', 'Payment')],
            'fromSite' => ['label' => Craft::t('quick-forms', 'Site')],
            'language' => ['label' => Craft::t('quick-forms', 'Language')],
            'dateCreated' => ['label' => Craft::t('app', 'Date Created')],
            'dateUpdated' => ['label' => Craft::t('app', 'Date Updated')],
            'id' => ['label' => Craft::t('app', 'ID')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        $attributes = str_starts_with($source, 'form:') ? [] : ['form'];
        array_push($attributes, 'submissionStatus', 'assignee', 'dateCreated');
        $form = self::formOfSource($source);
        if ($form !== null) {
            array_splice($attributes, 0, 0, array_slice(array_keys(self::answerColumns($form)), 0, 3));
        }

        return $attributes;
    }

    protected static function defineActions(string $source): array
    {
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user instanceof User) {
            return [];
        }
        $actions = [];
        if (Permissions::can(Permissions::EDIT_SUBMISSIONS, $user)) {
            foreach (Plugin::getInstance()->getStatuses()->all() as $status) {
                if (!$status['restricted'] || Permissions::can(Permissions::setStatus($status['uid']), $user)) {
                    $actions[] = ['type' => ChangeStatus::class, 'statusUid' => $status['uid']];
                }
            }
            $actions[] = ['type' => Assign::class, 'toMe' => true];
            $actions[] = ['type' => Assign::class, 'toMe' => false];
            $actions[] = ResendNotifications::class;
        }
        if (Permissions::can(Permissions::MANAGE_SPAM, $user) && Permissions::can(Permissions::DELETE_SUBMISSIONS, $user)) {
            $actions[] = MarkAsSpam::class;
        }
        if (Permissions::can(Permissions::DELETE_SUBMISSIONS, $user)) {
            $actions[] = Delete::class;
        }

        return $actions;
    }

    /**
     * Exports go through the plugin's own exports, which run in the background in steps and keep CSV safe in
     * spreadsheets; Craft's would build the whole file in one request.
     */
    protected static function defineExporters(string $source): array
    {
        return [];
    }

    protected function cpEditUrl(): ?string
    {
        return $this->id !== null ? "quick-forms/submissions/$this->id" : null;
    }

    protected function attributeHtml(string $attribute): string
    {
        $plugin = Plugin::getInstance();
        if (str_starts_with($attribute, 'answer:')) {
            return $this->answerHtml(substr($attribute, 7));
        }

        return match ($attribute) {
            'form' => Html::encode(($form = $this->getForm()) !== null ? Craft::t('site', $form->name) : ''),
            'submissionStatus' => ($status = $plugin->getStatuses()->of($this->statusUid)) !== null
                ? Html::tag('span', '', ['class' => ['status', $status['color']], 'aria-hidden' => 'true']) . Html::encode(Craft::t('site', $status['name']))
                : '',
            // The names of everyone the page's submissions are assigned to, found at once for its first row.
            'assignee' => Html::encode($this->assigneeId !== null ? ($plugin->getInbox()->userNames(array_map(
                static fn($submission) => $submission instanceof self ? $submission->assigneeId : null,
                $this->elementQueryResult ?? [$this],
            ) + [-1 => $this->assigneeId])[$this->assigneeId] ?? '') : ''),
            'approval' => Html::encode(match ($this->approvalState) {
                Inbox::PENDING => Craft::t('quick-forms', 'Waiting: step {step}', ['step' => (int)$this->approvalStep + 1]),
                Inbox::APPROVED => Craft::t('quick-forms', 'Approved'),
                Inbox::REJECTED => Craft::t('quick-forms', 'Rejected'),
                default => '',
            }
            ),
            'payment' => $this->paymentState !== null
                ? Html::tag('span', '', ['class' => ['status', match ($this->paymentState) {
                    Payments::PAID => 'green',
                    Payments::PENDING, Payments::NEW => 'orange',
                    Payments::REFUNDED => 'grey',
                    default => 'red',
                }], 'aria-hidden' => 'true']) . Html::encode(Payments::stateLabels()[$this->paymentState] ?? $this->paymentState)
                : '',
            'fromSite' => Html::encode($this->fromSiteId !== null ? (string)Craft::$app->getSites()->getSiteById($this->fromSiteId)?->getName() : ''),
            'language' => Html::encode($this->language),
            default => parent::attributeHtml($attribute),
        };
    }

    /**
     * One answer as short text for a column.
     */
    private function answerHtml(string $uid): string
    {
        $form = $this->getForm();
        $answers = $this->getAnswers();
        if ($form === null || !array_key_exists($uid, $answers)) {
            return '';
        }
        $field = Plugin::getInstance()->getDocuments()->fieldsOf($form->document)[$uid] ?? null;
        if ($field === null) {
            return '';
        }
        $text = trim(Plugin::getInstance()->getFieldTypes()->of($field)->valueAsText($answers[$uid]));
        $text = (string)preg_replace('/\s+/u', ' ', $text);

        return Html::encode(mb_strlen($text) > 80 ? mb_substr($text, 0, 79) . '…' : $text);
    }

    // Permissions
    // -------------------------------------------------------------------------

    public function canView(User $user): bool
    {
        return Permissions::can(Permissions::VIEW_SUBMISSIONS, $user);
    }

    public function canSave(User $user): bool
    {
        return Permissions::can(Permissions::EDIT_SUBMISSIONS, $user);
    }

    public function canDuplicate(User $user): bool
    {
        return false;
    }

    public function canDelete(User $user): bool
    {
        return Permissions::can(Permissions::DELETE_SUBMISSIONS, $user);
    }

    protected function validationErrors(): array
    {
        $required = Craft::t('quick-forms', 'This is required.');

        return [
            'formId' => [$this->formId === null ? $required : null],
            'formVersion' => [$this->formVersion === null ? $required : null],
        ];
    }

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            $row = [
                'formId' => $this->formId,
                'formVersion' => $this->formVersion,
                'fromSiteId' => $this->fromSiteId,
                'language' => $this->language,
                'statusUid' => $this->statusUid,
                'assigneeId' => $this->assigneeId,
                'approvalState' => $this->approvalState,
                'approvalStep' => $this->approvalStep,
                'userId' => $this->userId,
                'answers' => Compat::json(Plugin::getInstance()->getEncryption()->encryptAnswers($this->answers, $this->encryptedFields())),
                'meta' => Compat::json($this->meta),
            ];
            if ($isNew) {
                // A payment's state is set here once, then only by the payments service: a save of an older copy
                // mustn't undo what a provider confirmed meanwhile.
                Db::insert(Table::SUBMISSIONS, ['id' => $this->id, 'uid' => $this->uid, 'paymentState' => $this->paymentState] + $row);
            } else {
                Db::update(Table::SUBMISSIONS, $row, ['id' => $this->id]);
            }
            Plugin::getInstance()->getPrivacy()->index(['submissionId' => (int)$this->id], $this->formId, $this->answers);
        }

        parent::afterSave($isNew);
    }

    /**
     * A submission deleted for good takes its uploads with it. One that Craft's garbage collection deletes from the
     * trash leaves them without a submission, and the next cleanup deletes them ({@see \wedevstudios\quickforms\services\Uploads::deleteAbandoned()}).
     */
    public function beforeDelete(): bool
    {
        if (!parent::beforeDelete()) {
            return false;
        }
        // Craft deletes the row before afterDelete(), and the uploads then lose their link to the submission.
        if ($this->hardDelete && $this->id !== null) {
            $this->uploadsToDelete = Plugin::getInstance()->getUploads()->ofSubmissions([(int)$this->id]);
        }

        return true;
    }

    public function afterDelete(): void
    {
        if ($this->uploadsToDelete !== []) {
            Plugin::getInstance()->getUploads()->delete($this->uploadsToDelete);
            $this->uploadsToDelete = [];
        }

        parent::afterDelete();
    }

    /**
     * @param array<string, mixed>|string|null $value
     * @return array<string, mixed>
     */
    private static function jsonArray(array|string|null $value): array
    {
        if (is_string($value)) {
            $value = $value === '' ? [] : Json::decode($value);
        }

        return is_array($value) ? $value : [];
    }
}
