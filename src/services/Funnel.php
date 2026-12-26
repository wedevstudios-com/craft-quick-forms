<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use DateTime;
use DateTimeZone;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\models\Form;
use yii\db\Expression;

/**
 * How far visitors get with a form, counted per day without cookies or anything about the visitor: how often it's
 * seen (`view`), started (`start`, when the visitor first moves into it), each later page reached (`page:<uid>`),
 * and sent (`submit`).
 */
final class Funnel extends Component
{
    /**
     * Counts one step. Unknown steps and pages the form doesn't have are ignored.
     */
    public function count(Form $form, string $step): bool
    {
        $pages = array_column($form->document['pages'], 'uid');
        if (!in_array($step, ['view', 'start', 'submit'], true) && !(str_starts_with($step, 'page:') && in_array(substr($step, 5), $pages, true))) {
            return false;
        }
        Db::upsert(Table::FUNNEL, [
            'formId' => $form->id,
            'day' => $this->today(),
            'step' => $step,
            'hits' => 1,
        ], [
            'hits' => new Expression('{{%quickforms_funnel}}.[[hits]] + 1'),
        ]);

        return true;
    }

    /**
     * A form's steps over the last days, in the order visitors take them, with the page labels.
     *
     * @return list<array{step: string, label: string, hits: int}>
     */
    public function report(Form $form, int $days = 30): array
    {
        $from = (new DateTime('now', new DateTimeZone(Craft::$app->getTimeZone())))->modify('-' . max(0, $days - 1) . ' days')->format('Y-m-d');
        $hits = (new Query())->select(['step', 'total' => 'SUM([[hits]])'])->from(Table::FUNNEL)
            ->where(['formId' => $form->id])->andWhere(['>=', 'day', $from])
            ->groupBy(['step'])->pairs();
        $steps = [
            ['step' => 'view', 'label' => Craft::t('quick-forms', 'Seen')],
            ['step' => 'start', 'label' => Craft::t('quick-forms', 'Started')],
        ];
        foreach (array_slice($form->document['pages'], 1) as $page) {
            $steps[] = ['step' => "page:{$page['uid']}", 'label' => Craft::t('quick-forms', 'Reached “{page}”', ['page' => $page['label']])];
        }
        $steps[] = ['step' => 'submit', 'label' => Craft::t('quick-forms', 'Sent')];

        return array_map(static fn(array $step): array => $step + ['hits' => (int)($hits[$step['step']] ?? 0)], $steps);
    }

    private function today(): string
    {
        return (new DateTime('now', new DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d');
    }
}
