<?php

namespace wedevstudios\quickforms\elements\conditions;

use Craft;
use craft\base\conditions\BaseMultiSelectConditionRule;
use craft\base\ElementInterface;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\ElementQueryInterface;
use wedevstudios\quickforms\elements\db\SubmissionQuery;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Inbox;

/**
 * Submissions assigned to some people, or to no one.
 */
class AssigneeConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface
{
    private const NOBODY = 'none';

    public function getLabel(): string
    {
        return Craft::t('quick-forms', 'Assigned to');
    }

    public function getExclusiveQueryParams(): array
    {
        return ['assigneeId'];
    }

    protected function options(): array
    {
        $options = [['value' => self::NOBODY, 'label' => Craft::t('quick-forms', 'No one')]];
        foreach (Plugin::getInstance()->getInbox()->assignableUsers() as $user) {
            $options[] = ['value' => (string)$user->id, 'label' => Inbox::userName($user)];
        }

        return $options;
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        if (!$query instanceof SubmissionQuery) {
            return;
        }
        $values = $this->getValues();
        $ids = array_values(array_map('intval', array_filter($values, static fn(string $value): bool => ctype_digit($value))));
        $nobody = in_array(self::NOBODY, $values, true);
        $param = array_merge($ids, $nobody ? [':empty:'] : []);
        if ($param === []) {
            $param = [0];
        }
        $query->assigneeId($this->operator === self::OPERATOR_NOT_IN
            ? array_merge(['and'], array_map(static fn($value): string => $value === ':empty:' ? ':notempty:' : "not $value", $param))
            : $param);
    }

    public function matchElement(ElementInterface $element): bool
    {
        return $element instanceof Submission && $this->matchValue($element->assigneeId !== null ? (string)$element->assigneeId : self::NOBODY);
    }
}
