<?php

namespace wedevstudios\quickforms\elements\db;

use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use InvalidArgumentException;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Inbox;

/**
 * Finds submissions.
 *
 * @template TElement of Submission
 * @extends ElementQueryBase<TElement>
 * @method Submission[]|array all($db = null)
 * @method Submission|array|null one($db = null)
 */
class SubmissionQuery extends ElementQueryBase
{
    public const ANSWER_OPERATORS = ['=', '!=', 'contains', 'includes', 'starts', 'empty', 'notEmpty', '<', '<=', '>', '>='];

    public mixed $formId = null;
    public mixed $fromSiteId = null;
    public mixed $statusUid = null;
    public mixed $assigneeId = null;
    public mixed $userId = null;
    public mixed $approvalState = null;
    public mixed $paymentState = null;

    /**
     * @var list<array{0: string, 1: string, 2: mixed}> Filters on answers: a field's UID, an operator of
     * {@see \wedevstudios\quickforms\helpers\Compat::jsonCondition()} and a value
     */
    public array $answerFilters = [];

    /** A user whose approval the submissions wait for. */
    public ?int $approvableBy = null;

    public function formId(mixed $value): static
    {
        $this->formId = $value;

        return $this;
    }

    public function fromSiteId(mixed $value): static
    {
        $this->fromSiteId = $value;

        return $this;
    }

    public function statusUid(mixed $value): static
    {
        $this->statusUid = $value;

        return $this;
    }

    public function assigneeId(mixed $value): static
    {
        $this->assigneeId = $value;

        return $this;
    }

    public function userId(mixed $value): static
    {
        $this->userId = $value;

        return $this;
    }

    public function approvalState(mixed $value): static
    {
        $this->approvalState = $value;

        return $this;
    }

    /** Only submissions whose payment is in a state: `pending`, `paid`, and so on. */
    public function paymentState(mixed $value): static
    {
        $this->paymentState = $value;

        return $this;
    }

    /**
     * Only submissions whose answer to a field matches: `answer($fieldUid, 'contains', 'sales')`. Operators are
     * `=`, `!=`, `contains`, `includes` (one of a list's values), `starts`, `empty`, `notEmpty`, and `<`, `<=`, `>`,
     * `>=` for numbers. Text compares without case. Each call adds a filter.
     */
    public function answer(string $fieldUid, string $operator, mixed $value = null): static
    {
        $this->answerFilters[] = [$fieldUid, $operator, $value];

        return $this;
    }

    /** Only submissions with a higher ID, for going through them in batches. */
    public ?int $afterId = null;

    /** Only submissions sent at or after this time. */
    public ?\DateTimeInterface $sentFrom = null;

    /** Only submissions sent before this time. */
    public ?\DateTimeInterface $sentBefore = null;

    /**
     * Newest first, by the submissions' own dates: an index of each form's keeps a page of them quick on every
     * database, where Craft 6 on MySQL would otherwise sort all of a form's submissions by the elements' dates.
     */
    public function newestFirst(): static
    {
        $t = static::declaredTable();

        return Compat::orderElements($this, ["$t.dateCreated" => SORT_DESC, "$t.id" => SORT_DESC]);
    }

    public function oldestFirst(): static
    {
        $t = static::declaredTable();

        return Compat::orderElements($this, ["$t.dateCreated" => SORT_ASC, "$t.id" => SORT_ASC]);
    }

    public function afterId(?int $id): static
    {
        $this->afterId = $id;

        return $this;
    }

    public function sentBetween(?\DateTimeInterface $from, ?\DateTimeInterface $before): static
    {
        $this->sentFrom = $from;
        $this->sentBefore = $before;

        return $this;
    }

    /**
     * Only submissions whose current approval step the user decides.
     */
    public function approvableBy(?int $userId): static
    {
        $this->approvableBy = $userId;

        return $this;
    }

    protected static function declaredTable(): string
    {
        return 'quickforms_submissions';
    }

    protected function declaredColumns(): array
    {
        $columns = ['formId', 'formVersion', 'fromSiteId', 'language', 'statusUid', 'assigneeId', 'approvalState', 'approvalStep', 'paymentState', 'userId', 'answers', 'meta'];

        return array_combine($columns, $columns);
    }

    protected function declaredFilters(): array
    {
        $t = static::declaredTable();

        return [
            ['numeric', "$t.formId", $this->formId],
            ['numeric', "$t.fromSiteId", $this->fromSiteId],
            ['param', "$t.statusUid", $this->statusUid],
            ['numeric', "$t.assigneeId", $this->assigneeId],
            ['numeric', "$t.userId", $this->userId],
            ['param', "$t.approvalState", $this->approvalState],
            ['param', "$t.paymentState", $this->paymentState],
        ];
    }

    protected function declaredConditions(): array
    {
        $t = static::declaredTable();
        // Craft 5 joins the table under its name; Craft 6 queries it under its name with the table prefix.
        $answers = Compat::isCraft6() ? "{{%$t}}.answers" : "$t.answers";
        $conditions = [];
        foreach ($this->answerFilters as [$uid, $operator, $value]) {
            if (!is_string($uid) || !StringHelper::isUUID($uid) || !in_array($operator, self::ANSWER_OPERATORS, true)) {
                throw new InvalidArgumentException('An answer filter needs a field’s UID and one of: ' . implode(', ', self::ANSWER_OPERATORS) . '.');
            }
            $conditions[] = ['yii', Compat::jsonCondition($answers, [$uid], $operator, is_scalar($value) ? $value : null)];
        }
        if ($this->afterId !== null) {
            $conditions[] = ['>', "$t.id", $this->afterId];
        }
        if ($this->sentFrom !== null) {
            $conditions[] = ['>=', "$t.dateCreated", Db::prepareDateForDb($this->sentFrom)];
        }
        if ($this->sentBefore !== null) {
            $conditions[] = ['<', "$t.dateCreated", Db::prepareDateForDb($this->sentBefore)];
        }
        if ($this->approvableBy !== null) {
            $user = User::find()->id($this->approvableBy)->status(null)->one();
            $pairs = $user instanceof User ? Plugin::getInstance()->getInbox()->approvableBy($user) : [];
            $any = array_map(static fn(array $pair): array => ['and', ['=', "$t.formId", $pair[0]], ['=', "$t.approvalStep", $pair[1]]], $pairs);
            $conditions[] = ['=', "$t.approvalState", Inbox::PENDING];
            $conditions[] = $any === [] ? ['=', "$t.id", []] : ['or', ...$any];
        }

        return $conditions;
    }

    /**
     * Submission statuses are the ones in project config; a submission without one has the default status.
     */
    protected function declaredStatusCondition(string $status): ?array
    {
        $service = Plugin::getInstance()->getStatuses();
        $found = $service->getByHandle($status);
        if ($found === null) {
            return null;
        }
        $t = static::declaredTable();
        $condition = ['=', "$t.statusUid", $found['uid']];

        // A submission whose status was removed has the default one.
        return $found['isDefault']
            ? ['or', $condition, ['null', "$t.statusUid"], ['not', ['=', "$t.statusUid", array_keys($service->all())]]]
            : $condition;
    }
}
