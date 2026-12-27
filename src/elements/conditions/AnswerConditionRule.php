<?php

namespace wedevstudios\quickforms\elements\conditions;

use Craft;
use craft\base\conditions\BaseTextConditionRule;
use craft\base\ElementInterface;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\ElementQueryInterface;
use wedevstudios\quickforms\elements\db\SubmissionQuery;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * Submissions whose answer to one field matches: "Topic is Sales". One rule type per field, as Craft does for
 * custom fields. Text compares without case, a list (checkboxes) matches when it includes the value, and number
 * fields can be compared.
 */
class AnswerConditionRule extends BaseTextConditionRule implements ElementConditionRuleInterface
{
    /** The kinds of answer a rule can filter on, by the field type's value kind. */
    private const KINDS = ['text', 'number', 'date', 'choice', 'list', 'calc'];

    public ?string $formUid = null;

    public ?string $fieldUid = null;

    /** Whether the label names the form, when the index shows more than one. */
    public bool $withForm = false;

    /**
     * The fields of a form a rule can filter on, by UID: those with a value of a kind above, outside groups,
     * repeaters and tables.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fieldsOf(Form $form): array
    {
        $plugin = Plugin::getInstance();
        $fields = [];
        foreach ($form->document['pages'] ?? [] as $page) {
            foreach ($page['rows'] ?? [] as $row) {
                foreach ($row['fields'] ?? [] as $field) {
                    $type = $plugin->getFieldTypes()->of($field);
                    // An encrypted answer can't be compared in the database.
                    if ($type::hasValue() && in_array($type::valueKind(), self::KINDS, true) && empty($field['settings']['encrypt'])) {
                        $fields[$field['uid']] = $field;
                    }
                }
            }
        }

        return $fields;
    }

    public function getConfig(): array
    {
        return array_merge(parent::getConfig(), [
            'formUid' => $this->formUid,
            'fieldUid' => $this->fieldUid,
            'withForm' => $this->withForm,
        ]);
    }

    public function getLabel(): string
    {
        $form = $this->form();
        $field = $form !== null ? (self::fieldsOf($form)[(string)$this->fieldUid] ?? null) : null;
        $label = $field !== null ? Craft::t('site', (string)($field['label'] ?? '') ?: (string)$field['handle']) : Craft::t('quick-forms', 'Answer');

        return $this->withForm && $form !== null ? Craft::t('site', $form->name) . ': ' . $label : $label;
    }

    public function getGroupLabel(): ?string
    {
        return Craft::t('quick-forms', 'Answers');
    }

    public function getExclusiveQueryParams(): array
    {
        return [];
    }

    protected function operators(): array
    {
        return match ($this->kind()) {
            'list' => [self::OPERATOR_EQ, self::OPERATOR_NOT_EMPTY, self::OPERATOR_EMPTY],
            'number', 'calc' => [self::OPERATOR_EQ, self::OPERATOR_NE, self::OPERATOR_LT, self::OPERATOR_GT, self::OPERATOR_NOT_EMPTY, self::OPERATOR_EMPTY],
            'choice', 'date' => [self::OPERATOR_EQ, self::OPERATOR_NE, self::OPERATOR_BEGINS_WITH, self::OPERATOR_NOT_EMPTY, self::OPERATOR_EMPTY],
            default => [self::OPERATOR_EQ, self::OPERATOR_NE, self::OPERATOR_CONTAINS, self::OPERATOR_BEGINS_WITH, self::OPERATOR_NOT_EMPTY, self::OPERATOR_EMPTY],
        };
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        if (!$query instanceof SubmissionQuery || $this->fieldUid === null) {
            return;
        }
        $operator = match ($this->operator) {
            self::OPERATOR_EQ => $this->kind() === 'list' ? 'includes' : '=',
            self::OPERATOR_NE => '!=',
            self::OPERATOR_CONTAINS => 'contains',
            self::OPERATOR_BEGINS_WITH => 'starts',
            self::OPERATOR_LT => '<',
            self::OPERATOR_GT => '>',
            self::OPERATOR_EMPTY => 'empty',
            self::OPERATOR_NOT_EMPTY => 'notEmpty',
            default => null,
        };
        if ($operator !== null) {
            $query->answer($this->fieldUid, $operator, $this->value);
        }
    }

    public function matchElement(ElementInterface $element): bool
    {
        if (!$element instanceof Submission || $this->fieldUid === null) {
            return false;
        }
        $answer = $element->getAnswers()[$this->fieldUid] ?? null;
        if (is_array($answer) && $this->operator === self::OPERATOR_EQ) {
            return in_array(mb_strtolower($this->value), array_map(static fn($item): string => mb_strtolower((string)$item), $answer), true);
        }

        return $this->matchValue(is_scalar($answer) ? (string)$answer : ($answer === null || $answer === [] ? null : json_encode($answer)));
    }

    private function form(): ?Form
    {
        foreach (Plugin::getInstance()->getForms()->all() as $form) {
            if ($form->uid === $this->formUid) {
                return $form;
            }
        }

        return null;
    }

    private function kind(): string
    {
        $form = $this->form();
        $field = $form !== null ? (self::fieldsOf($form)[(string)$this->fieldUid] ?? null) : null;

        return $field !== null ? Plugin::getInstance()->getFieldTypes()->of($field)::valueKind() : 'text';
    }
}
