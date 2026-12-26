<?php

namespace wedevstudios\quickforms\elements;

use Craft;
use craft\base\Element;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Json;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\concerns\ValidatesOnAnyCraft;
use wedevstudios\quickforms\elements\db\SubmissionQuery;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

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
        $this->answers = self::jsonArray($value);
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
        $sources = [[
            'key' => '*',
            'label' => Craft::t('quick-forms', 'All submissions'),
            'criteria' => [],
            'defaultSort' => ['dateCreated', 'desc'],
        ]];
        $forms = Plugin::getInstance()->getForms()->all();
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

        return $sources;
    }

    protected static function defineSortOptions(): array
    {
        return [
            'title' => Craft::t('quick-forms', 'Summary'),
            [
                'label' => Craft::t('app', 'Date Created'),
                'orderBy' => 'elements.dateCreated',
                'attribute' => 'dateCreated',
                'defaultDir' => 'desc',
            ],
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'form' => ['label' => Craft::t('quick-forms', 'Form')],
            'dateCreated' => ['label' => Craft::t('app', 'Date Created')],
            'id' => ['label' => Craft::t('app', 'ID')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['form', 'dateCreated'];
    }

    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'form' => Html::encode(($form = $this->getForm()) !== null ? Craft::t('site', $form->name) : ''),
            default => parent::attributeHtml($attribute),
        };
    }

    // Permissions. The control panel screens for submissions come with the inbox (phase 8).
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
                'userId' => $this->userId,
                'answers' => Compat::json($this->answers),
                'meta' => Compat::json($this->meta),
            ];
            if ($isNew) {
                Db::insert(Table::SUBMISSIONS, ['id' => $this->id, 'uid' => $this->uid] + $row);
            } else {
                Db::update(Table::SUBMISSIONS, $row, ['id' => $this->id]);
            }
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
