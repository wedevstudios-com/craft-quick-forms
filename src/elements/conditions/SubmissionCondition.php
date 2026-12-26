<?php

namespace wedevstudios\quickforms\elements\conditions;

use craft\elements\conditions\ElementCondition;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\Plugin;

/**
 * The filters of the submissions index: Craft's own (date, status, title, ID), the form, the assignee, the approval
 * steps, and an "answer" rule for each field of the form a source shows, or of every form.
 */
class SubmissionCondition extends ElementCondition
{
    /** Craft's rules that mean nothing for submissions. */
    private const LEFT_OUT = ['SlugConditionRule', 'RelatedToConditionRule', 'NotRelatedToConditionRule', 'HasUrlConditionRule', 'UriConditionRule'];

    /** The most answer rules offered at once. */
    private const MAX_ANSWER_RULES = 200;

    protected function selectableConditionRules(): array
    {
        $types = [];
        foreach (parent::selectableConditionRules() as $type) {
            $class = is_array($type) ? (string)($type['class'] ?? '') : (string)$type;
            if (!in_array(substr((string)strrchr('\\' . $class, '\\'), 1), self::LEFT_OUT, true)) {
                $types[] = $type;
            }
        }
        $form = $this->sourceKey !== null ? Submission::formOfSource($this->sourceKey) : null;
        if ($form === null) {
            $types[] = FormConditionRule::class;
        }
        $types[] = AssigneeConditionRule::class;
        $types[] = ApprovalConditionRule::class;
        $forms = $form !== null ? [$form] : Plugin::getInstance()->getForms()->all();
        foreach ($forms as $one) {
            foreach (array_keys(AnswerConditionRule::fieldsOf($one)) as $uid) {
                if (count($types) >= self::MAX_ANSWER_RULES) {
                    break 2;
                }
                $types[] = ['class' => AnswerConditionRule::class, 'formUid' => $one->uid, 'fieldUid' => $uid, 'withForm' => $form === null];
            }
        }

        return $types;
    }
}
