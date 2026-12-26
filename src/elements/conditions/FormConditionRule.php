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

/**
 * Submissions to some forms.
 */
class FormConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface
{
    public function getLabel(): string
    {
        return Craft::t('quick-forms', 'Form');
    }

    public function getExclusiveQueryParams(): array
    {
        return ['formId'];
    }

    protected function options(): array
    {
        $options = [];
        foreach (Plugin::getInstance()->getForms()->all() as $form) {
            $options[] = ['value' => $form->uid, 'label' => Craft::t('site', $form->name)];
        }

        return $options;
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        if (!$query instanceof SubmissionQuery) {
            return;
        }
        $ids = [];
        foreach (Plugin::getInstance()->getForms()->all() as $form) {
            if (in_array($form->uid, $this->getValues(), true)) {
                $ids[] = (int)$form->id;
            }
        }
        $query->formId($this->operator === self::OPERATOR_NOT_IN ? array_merge(['not'], $ids === [] ? [0] : $ids) : ($ids === [] ? [0] : $ids));
    }

    public function matchElement(ElementInterface $element): bool
    {
        return $element instanceof Submission && $this->matchValue($element->getForm()?->uid);
    }
}
