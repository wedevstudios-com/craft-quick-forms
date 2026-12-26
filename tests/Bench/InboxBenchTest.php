<?php

use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Exports;
use wedevstudios\quickforms\tests\Support\CraftApp;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * The inbox with many submissions: one form gets QF_BENCH_ROWS of them (100,000 by default), and the index, its
 * filters and an export of all of them are timed against their budgets. Run on its own, as it commits its rows
 * (and deletes them after):
 *
 *     QF_BENCH=1 QF_TEST_DB=pgsql vendor/bin/pest tests/Bench
 *
 * The timings go to .test-runs/bench-<craft>-<db>-<rows>.json as well.
 */

/** Milliseconds each may take, for 100,000 submissions on a developer's machine. */
const BENCH_BUDGETS = [
    // A page of the index as the control panel asks for it, rendered, and its count.
    'index page (HTTP)' => 1500,
    'index count (HTTP)' => 1000,
    // Not milliseconds: the queries of that page, which mustn't grow with its rows.
    'index page queries' => 30,
    // The queries behind the index, each a first page of 50 and a count. Most take under 150 ms; Craft 6 on
    // MariaDB starts its join from the sites table and sorts, about 500 ms (DEVELOPMENT.md).
    'newest first' => 750,
    'oldest first' => 750,
    'a status' => 300,
    'assigned to someone' => 300,
    'an answer equals' => 1500,
    'an answer contains' => 1500,
    'a choice includes' => 1500,
    'a page far in' => 1000,
    // One step of an export (1,000 submissions), the slowest of them.
    'export step (slowest)' => 5000,
];

function benchRows(): int
{
    return max(1000, (int)(getenv('QF_BENCH_ROWS') ?: 100000));
}

/**
 * The median of a few runs of the callback, in milliseconds.
 */
function benchTime(callable $callback, int $runs = 3): float
{
    $times = [];
    for ($i = 0; $i < $runs; $i++) {
        $start = hrtime(true);
        $callback();
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);

    return round($times[intdiv(count($times), 2)], 1);
}

/**
 * Copies a submission that was sent for real into `$rows` more, with answers, statuses, assignees and dates that
 * vary, in batches written straight to the tables.
 *
 * @param array<string, string> $uids Field UIDs by handle
 * @param list<string> $statuses
 */
function benchSeed(int $templateId, int $rows, array $uids, array $statuses, int $assigneeId): void
{
    $db = Craft::$app->getDb();
    $read = static function(string $table, array $where) use ($db): array {
        $row = (new Query())->from($table)->where($where)->one();
        $columns = $db->getTableSchema($table, true)->columns;
        foreach ($row as $name => $value) {
            // A JSON column reads as text, which inserting would encode again as a JSON string.
            if (is_string($value) && in_array($columns[$name]->dbType, ['json', 'jsonb'], true)) {
                $row[$name] = json_decode($value, true);
            }
        }

        return $row;
    };
    $element = $read(CraftTable::ELEMENTS, ['id' => $templateId]);
    $site = $read(CraftTable::ELEMENTS_SITES, ['elementId' => $templateId]);
    $submission = $read(Table::SUBMISSIONS, ['id' => $templateId]);
    unset($element['id'], $site['id']);
    $first = ['Ada', 'Grace', 'Alan', 'Edsger', 'Barbara', 'Donald', 'Margaret', 'Ken', 'Frances', 'John'];
    $last = ['Lovelace', 'Hopper', 'Turing', 'Dijkstra', 'Liskov', 'Knuth', 'Hamilton', 'Thompson', 'Allen', 'Backus'];
    $words = ['order', 'refund', 'delivery', 'invoice', 'account', 'password', 'damaged', 'late', 'question', 'thanks'];
    $topics = ['support', 'sales', 'press'];
    $now = time();
    $batch = 2000;

    for ($done = 0; $done < $rows; $done += $batch) {
        $count = min($batch, $rows - $done);
        $elements = [];
        $dates = [];
        for ($i = 0; $i < $count; $i++) {
            $n = $done + $i;
            // Spread over a year, oldest first, as they'd arrive.
            $dates[$n] = Db::prepareDateForDb(new DateTime('@' . ($now - (int)(($rows - $n) * (365 * 86400 / $rows)))));
            $elements[] = ['uid' => StringHelper::UUID(), 'dateCreated' => $dates[$n], 'dateUpdated' => $dates[$n]] + $element;
        }
        Db::batchInsert(CraftTable::ELEMENTS, array_keys($elements[0]), array_map('array_values', $elements));
        $ids = (new Query())->select(['id', 'uid'])->from(CraftTable::ELEMENTS)->where(['uid' => array_column($elements, 'uid')])->pairs();
        $byUid = array_flip(array_map('strval', $ids));

        $sites = [];
        $submissions = [];
        foreach ($elements as $i => $row) {
            $n = $done + $i;
            $id = (int)$byUid[$row['uid']];
            $name = $first[$n % 10] . ' ' . $last[intdiv($n, 10) % 10];
            $answers = $submission['answers'];
            $answers[$uids['firstName']] = $first[$n % 10];
            $answers[$uids['lastName']] = $last[intdiv($n, 10) % 10];
            $answers[$uids['email']] = "person$n@example.com";
            $answers[$uids['topic']] = $topics[$n % 3];
            $answers[$uids['message']] = implode(' ', [$words[$n % 10], $words[intdiv($n, 7) % 10], $words[intdiv($n, 13) % 10], "number $n"]);
            $answers[$uids['people']] = 1 + $n % 20;
            $answers[$uids['interests']] = array_values(array_slice($topics, $n % 3, 1 + $n % 2));
            $sites[] = ['elementId' => $id, 'title' => $name, 'uid' => StringHelper::UUID(), 'dateCreated' => $dates[$n], 'dateUpdated' => $dates[$n]] + $site;
            $submissions[] = [
                'id' => $id,
                'statusUid' => $statuses[$n % count($statuses)],
                'assigneeId' => $n % 4 === 0 ? $assigneeId : null,
                'answers' => $answers,
                'uid' => StringHelper::UUID(),
                'dateCreated' => $dates[$n],
                'dateUpdated' => $dates[$n],
            ] + $submission;
        }
        Db::batchInsert(CraftTable::ELEMENTS_SITES, array_keys($sites[0]), array_map('array_values', $sites));
        Db::batchInsert(Table::SUBMISSIONS, array_keys($submissions[0]), array_map('array_values', $submissions));
    }

    // What the planner knows about the tables, as it would after autovacuum on a live site.
    match ($db->getDriverName()) {
        'pgsql' => $db->createCommand('ANALYZE')->execute(),
        default => array_map(static fn(string $table) => $db->createCommand('ANALYZE TABLE ' . $db->quoteTableName($table))->execute(), [CraftTable::ELEMENTS, CraftTable::ELEMENTS_SITES, Table::SUBMISSIONS]),
    };
}

it('keeps the inbox and exports within their budgets with many submissions', function() {
    if (getenv('QF_BENCH') !== '1') {
        $this->markTestSkipped('Set QF_BENCH=1 to run the benchmark.');
    }
    $this->withoutTransaction();
    $rows = benchRows();
    $plugin = Plugin::getInstance();
    $form = $plugin->getForms()->save(Forms::contact('bench' . StringHelper::randomString(6)), 'console');
    $fields = [];
    foreach ($plugin->getDocuments()->fieldsOf($form->document) as $field) {
        $fields[$field['handle']] = $field['uid'];
    }
    $result = $plugin->getSubmit()->submit($form, [
        'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.com', 'topic' => 'support',
        'message' => 'Hello.', 'people' => '3', 'interests' => ['support'], 'agree' => '1', 'qf' => Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
    expect($result->success)->toBeTrue();
    $statuses = array_keys($plugin->getStatuses()->all());
    $assignee = savedUserWith('qf-bench-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS);
    $timings = [];

    try {
        $seedStart = hrtime(true);
        benchSeed((int)$result->submission->id, $rows - 1, $fields, $statuses, (int)$assignee->id);
        $seeded = round((hrtime(true) - $seedStart) / 1e9, 1);
        expect((int)Submission::find()->formId($form->id)->status(null)->count())->toBe($rows);

        $page = static fn(callable $criteria) => function() use ($form, $criteria) {
            $query = Submission::find()->formId($form->id)->status(null);
            $criteria($query);
            $query->limit(50)->all();
            (clone $query)->limit(null)->count();
        };
        $byAnswer = static function(string $handle, string $operator, mixed $value) use ($form, $fields) {
            return static function($query) use ($form, $fields, $handle, $operator, $value) {
                $query->answer($fields[$handle], $operator, $value);
            };
        };
        if (getenv('QF_BENCH_SQL') === '1' && CraftApp::isCraft6()) {
            // Each query of one run, with its time, to see where it goes.
            $explaining = false;
            \Illuminate\Support\Facades\DB::listen(static function($query) use (&$explaining): void {
                if ($explaining) {
                    return;
                }
                fwrite(STDERR, sprintf("%.1f ms: %s\n", $query->time, mb_substr($query->sql, 0, 1500)));
                $explaining = true;
                foreach (\Illuminate\Support\Facades\DB::select('EXPLAIN ' . $query->sql, $query->bindings) as $row) {
                    fwrite(STDERR, '    ' . json_encode($row) . "\n");
                }
                $explaining = false;
            });
            $page(static fn($query) => $query->newestFirst())();
        }
        $timings['newest first'] = benchTime($page(static fn($query) => $query->newestFirst()));
        $timings['oldest first'] = benchTime($page(static fn($query) => $query->oldestFirst()));
        $status = $plugin->getStatuses()->get($statuses[1] ?? $statuses[0]);
        $timings['a status'] = benchTime($page(static fn($query) => $query->status($status['handle'])->newestFirst()));
        $timings['assigned to someone'] = benchTime($page(static fn($query) => $query->assigneeId($assignee->id)->newestFirst()));
        $timings['an answer equals'] = benchTime($page($byAnswer('email', '=', 'person' . intdiv($rows, 2) . '@example.com')));
        $timings['an answer contains'] = benchTime($page($byAnswer('message', 'contains', 'refund damaged')));
        $timings['a choice includes'] = benchTime($page($byAnswer('interests', 'includes', 'press')));
        $timings['a page far in'] = benchTime(function() use ($form, $rows) {
            Submission::find()->formId($form->id)->status(null)->newestFirst()->offset(max(0, $rows - 100))->limit(50)->all();
        });

        // The index as the control panel asks for it: the form's source, a page of 50, then its count.
        asUser(Permissions::all(), function(string $name) use ($form, &$timings) {
            $body = [
                'elementType' => Submission::class,
                'source' => "form:{$form->uid}",
                'context' => 'index',
                'viewState' => ['mode' => 'table', 'order' => 'dateCreated', 'sort' => 'desc', 'static' => false],
                'paginated' => true,
                // A page as Craft's index asks for one.
                'criteria' => ['limit' => 100, 'offset' => 0],
            ];
            $timings['index page (HTTP)'] = benchTime(function() use ($name, $body) {
                expect(Web::cp($name, 'actions/element-indexes/get-elements', json: $body)->getStatusCode())->toBe(200);
            });
            $log = 'queries-' . bin2hex(random_bytes(6)) . '.json';
            Web::cp($name, 'actions/element-indexes/get-elements', json: $body, headers: ['X-Test-Queries' => $log]);
            $file = getenv('QF_TEST_RUN') . "/storage/$log";
            for ($i = 0; $i < 100 && !is_file($file); $i++) {
                usleep(20000);
            }
            $queries = json_decode((string)file_get_contents($file), true);
            unlink($file);
            $timings['index page queries'] = count($queries);
            if (getenv('QF_BENCH_QUERIES') === '1') {
                $shapes = array_count_values(array_map(static fn(string $sql): string => (string)preg_replace('/\b\d+\b|\'[^\']*\'/', '?', $sql), $queries));
                arsort($shapes);
                fwrite(STDERR, print_r(array_slice($shapes, 0, 15, true), true));
            }
            $timings['index count (HTTP)'] = benchTime(function() use ($name, $body) {
                expect(Web::cp($name, 'actions/element-indexes/count-elements', json: $body)->getStatusCode())->toBe(200);
            });
        });

        // An export of every submission, a step at a time as the queue runs it.
        $exports = $plugin->getExports();
        $exportStart = hrtime(true);
        $id = $exports->start($form, Exports::CSV, $exports->criteria([]), null);
        $steps = [];
        do {
            $start = hrtime(true);
            $more = $exports->step($id);
            $steps[] = (hrtime(true) - $start) / 1e6;
        } while ($more);
        $export = $exports->one($id);
        $timings['export step (slowest)'] = round(max($steps), 1);
        $exportTotal = round((hrtime(true) - $exportStart) / 1e9, 1);
        expect($export['state'])->toBe(Exports::DONE)->and($export['done'])->toBe($rows);
        $lines = 0;
        $handle = fopen($exports->path($export), 'r');
        while (fgets($handle) !== false) {
            $lines++;
        }
        fclose($handle);
        // Later steps take no longer than early ones: each starts after the last ID it wrote, not at an offset.
        $early = array_sum(array_slice($steps, 0, 5)) / min(5, count($steps));
        $late = array_sum(array_slice($steps, -6, 5)) / min(5, count($steps));

        $report = [
            'craft' => CraftApp::isCraft6() ? 6 : 5,
            'db' => Craft::$app->getDb()->getDriverName() . ' ' . Craft::$app->getDb()->getServerVersion(),
            'rows' => $rows,
            'seconds to seed' => $seeded,
            'timings (ms)' => $timings,
            'export' => ['seconds' => $exportTotal, 'steps' => count($steps), 'MB' => round($export['bytes'] / 1048576, 1), 'early step ms' => round($early), 'late step ms' => round($late)],
        ];
        $file = sprintf('%s/.test-runs/bench-craft%d-%s-%d.json', dirname(__DIR__, 2), $report['craft'], getenv('QF_TEST_DB') ?: 'pgsql', $rows);
        file_put_contents($file, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        fwrite(STDERR, "\n" . json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        expect($lines)->toBe($rows + 1)
            ->and($late)->toBeLessThan($early * 3 + 200);
        // The budgets are for 100,000; more rows get more time in proportion.
        $over = [];
        foreach (BENCH_BUDGETS as $name => $budget) {
            $scale = $name === 'index page queries' ? 1 : max(1, $rows / 100000);
            if (($timings[$name] ?? 0) > $budget * $scale) {
                $over[$name] = "{$timings[$name]} ms, budget " . ($budget * $scale);
            }
        }
        expect($over)->toBe([]);
    } finally {
        // Deleting the elements takes their submissions and site rows with them.
        $ids = (new Query())->select(['id'])->from(Table::SUBMISSIONS)->where(['formId' => $form->id])->column();
        foreach (array_chunk($ids, 5000) as $chunk) {
            Db::delete(CraftTable::ELEMENTS, ['id' => $chunk]);
        }
        Db::delete(Table::EXPORTS, ['formId' => $form->id]);
        Craft::$app->getElements()->deleteElement($assignee, true);
        $plugin->getForms()->delete($form);
    }
});
