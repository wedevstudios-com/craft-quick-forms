<?php

namespace wedevstudios\quickforms\elements\db;

use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\Plugin;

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
    public mixed $formId = null;
    public mixed $fromSiteId = null;
    public mixed $statusUid = null;
    public mixed $assigneeId = null;
    public mixed $userId = null;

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

    protected static function declaredTable(): string
    {
        return 'quickforms_submissions';
    }

    protected function declaredColumns(): array
    {
        $columns = ['formId', 'formVersion', 'fromSiteId', 'language', 'statusUid', 'assigneeId', 'userId', 'answers', 'meta'];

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
        ];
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

        return $found['isDefault'] ? ['or', $condition, ['null', "$t.statusUid"]] : $condition;
    }
}
