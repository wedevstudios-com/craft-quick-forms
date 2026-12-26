<?php

namespace wedevstudios\quickforms\elements\conditions;

use Craft;
use craft\base\conditions\BaseMultiSelectConditionRule;
use craft\base\ElementInterface;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\ElementQueryInterface;
use wedevstudios\quickforms\elements\db\SubmissionQuery;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\services\Inbox;

/**
 * Where submissions are in their form's approval steps.
 */
class ApprovalConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface
{
    private const NONE = 'none';

    public function getLabel(): string
    {
        return Craft::t('quick-forms', 'Approval');
    }

    public function getExclusiveQueryParams(): array
    {
        return ['approvalState'];
    }

    protected function options(): array
    {
        return [
            ['value' => Inbox::PENDING, 'label' => Craft::t('quick-forms', 'Waiting for approval')],
            ['value' => Inbox::APPROVED, 'label' => Craft::t('quick-forms', 'Approved')],
            ['value' => Inbox::REJECTED, 'label' => Craft::t('quick-forms', 'Rejected')],
            ['value' => self::NONE, 'label' => Craft::t('quick-forms', 'No approval steps')],
        ];
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        if (!$query instanceof SubmissionQuery) {
            return;
        }
        $values = array_map(static fn(string $value): string => $value === self::NONE ? ':empty:' : $value, $this->getValues());
        if ($values === []) {
            $values = ['-'];
        }
        $query->approvalState($this->operator === self::OPERATOR_NOT_IN
            ? array_merge(['and'], array_map(static fn(string $value): string => $value === ':empty:' ? ':notempty:' : "not $value", $values))
            : $values);
    }

    public function matchElement(ElementInterface $element): bool
    {
        return $element instanceof Submission && $this->matchValue($element->approvalState ?? self::NONE);
    }
}
