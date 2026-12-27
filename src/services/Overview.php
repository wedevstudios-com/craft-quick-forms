<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use DateTime;
use DateTimeZone;
use wedevstudios\quickforms\db\Table;

/**
 * The figures of the section's overview, from the plugin's own rows only: the funnel's daily counts, the spam
 * folder, the email log and the integration calls. Nothing about visitors, and no page views.
 */
class Overview extends Component
{
    /** Days the overview covers, against the same number before them. */
    public const DAYS = 7;

    /**
     * @return array{
     *     days: list<array{date: string, label: string, sent: int}>,
     *     sent: int, sentBefore: int, change: ?float,
     *     spam: int, started: int, finishRate: ?float,
     *     emails: array{sent: int, failed: int, waiting: int},
     *     calls: array{done: int, failed: int, retrying: int},
     *     forms: list<array{id: int, name: string, handle: string, status: string, sent: int, finishRate: ?float, spam: int, last: ?DateTime}>
     * }
     */
    public function figures(?DateTime $now = null): array
    {
        $zone = new DateTimeZone(Craft::$app->getTimeZone());
        $today = (clone ($now ?? new DateTime()))->setTimezone($zone)->setTime(0, 0);
        $from = (clone $today)->modify('-' . (self::DAYS - 1) . ' days');
        $before = (clone $from)->modify('-' . self::DAYS . ' days');
        $since = Db::prepareDateForDb($from);

        // Sent forms and starts by day and form, from the funnel (in the site's time zone, like the days here).
        $funnel = (new Query())->select(['formId', 'day', 'step', 'hits'])->from(Table::FUNNEL)
            ->where(['step' => ['start', 'submit']])
            ->andWhere(['>=', 'day', $before->format('Y-m-d')])
            ->all();
        $byDay = [];
        $sentBefore = 0;
        $perForm = [];
        foreach ($funnel as $row) {
            $day = substr((string)$row['day'], 0, 10);
            $hits = (int)$row['hits'];
            if ($day < $from->format('Y-m-d')) {
                $sentBefore += $row['step'] === 'submit' ? $hits : 0;
                continue;
            }
            $perForm[(int)$row['formId']][$row['step']] = ($perForm[(int)$row['formId']][$row['step']] ?? 0) + $hits;
            if ($row['step'] === 'submit') {
                $byDay[$day] = ($byDay[$day] ?? 0) + $hits;
            }
        }
        $days = [];
        $formatter = Craft::$app->getFormatter();
        for ($i = 0; $i < self::DAYS; $i++) {
            $date = (clone $from)->modify("+$i days");
            $days[] = ['date' => $date->format('Y-m-d'), 'label' => $formatter->asDate($date, 'EEE'), 'sent' => $byDay[$date->format('Y-m-d')] ?? 0];
        }
        $sent = array_sum(array_column($days, 'sent'));
        $started = array_sum(array_map(static fn(array $steps): int => $steps['start'] ?? 0, $perForm));
        $finished = array_sum(array_map(static fn(array $steps): int => $steps['submit'] ?? 0, $perForm));

        $spam = (new Query())->select(['formId', 'count' => 'COUNT(*)'])->from(Table::SPAM)->where(['>=', 'dateCreated', $since])->groupBy(['formId'])->pairs();
        $emailKinds = ['not in', 'kind', [Emails::KIND_TEST]];
        $emailStates = (new Query())->select(['state', 'count' => 'COUNT(*)'])->from(Table::EMAILS)->where(['>=', 'dateCreated', $since])->andWhere($emailKinds)->groupBy(['state'])->pairs();
        $callStates = (new Query())->select(['state', 'count' => 'COUNT(*)'])->from(Table::DELIVERIES)->where(['>=', 'dateCreated', $since])->groupBy(['state'])->pairs();
        $last = (new Query())->select(['formId', 'last' => 'MAX([[s.dateCreated]])'])->from(['s' => Table::SUBMISSIONS])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[s.id]]')
            ->where(['e.dateDeleted' => null])
            ->groupBy(['formId'])
            ->pairs();

        $forms = [];
        foreach ((new Query())->select(['id', 'name', 'handle', 'status'])->from(Table::FORMS)->where(['dateDeleted' => null])->orderBy(['name' => SORT_ASC])->all() as $row) {
            $id = (int)$row['id'];
            $steps = $perForm[$id] ?? [];
            $forms[] = [
                'id' => $id,
                'name' => (string)$row['name'],
                'handle' => (string)$row['handle'],
                'status' => (string)$row['status'],
                'sent' => $steps['submit'] ?? 0,
                'finishRate' => self::rate($steps['submit'] ?? 0, $steps['start'] ?? 0),
                'spam' => (int)($spam[$id] ?? 0),
                'last' => isset($last[$id]) ? (\craft\helpers\DateTimeHelper::toDateTime($last[$id]) ?: null) : null,
            ];
        }

        return [
            'days' => $days,
            'sent' => $sent,
            'sentBefore' => $sentBefore,
            'change' => $sentBefore > 0 ? (float)($sent - $sentBefore) / $sentBefore : null,
            'spam' => (int)array_sum($spam),
            'started' => max(0, $started - $finished),
            'finishRate' => self::rate($finished, $started),
            'emails' => [
                'sent' => (int)($emailStates[Emails::SENT] ?? 0),
                'failed' => (int)($emailStates[Emails::FAILED] ?? 0),
                'waiting' => (int)($emailStates[Emails::QUEUED] ?? 0) + (int)($emailStates[Emails::SENDING] ?? 0),
            ],
            'calls' => [
                'done' => (int)($callStates[Deliveries::DONE] ?? 0),
                'failed' => (int)($callStates[Deliveries::FAILED] ?? 0) + (int)($callStates[Deliveries::STOPPED] ?? 0),
                'retrying' => (int)($callStates[Deliveries::RETRYING] ?? 0) + (int)($callStates[Deliveries::QUEUED] ?? 0) + (int)($callStates[Deliveries::SENDING] ?? 0),
            ],
            'forms' => $forms,
        ];
    }

    /**
     * The share of starts that were sent, at most all of them (a form sent without its script has no start), or
     * null when nobody started.
     */
    private static function rate(int $finished, int $started): ?float
    {
        return $started > 0 ? min(1.0, $finished / $started) : null;
    }
}
