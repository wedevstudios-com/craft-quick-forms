<?php

use craft\helpers\StringHelper;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Documents;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Inert;
use wedevstudios\quickforms\tests\Support\Visitor;

/*
 * The published budgets (docs/performance.md): what a page with a form loads for each field type, the database
 * queries of a page and of a submission, and a form at the field limit. `QF_WEIGHTS=1` prints the weights table.
 */

const BUDGET_PAGE_QUERIES = 5;
const BUDGET_SUBMISSION_QUERIES = 40;
const BUDGET_SCRIPT_GZIP = 30 * 1024;
const BUDGET_FIELD_HTML = 6 * 1024;

/**
 * The script modules a form's markup asks for, as `modulesOf()` in quick-forms.js finds them, with their imports.
 *
 * @return string[] Files in the front end's dist folder
 */
function scriptsFor(string $html): array
{
    $files = ['quick-forms.js'];
    foreach ([
        'captcha' => 'data-qf-captcha',
        'prefill' => 'data-qf-prefill|data-qf-capture',
        'items' => 'data-qf-items',
        'rules' => 'data-qf-logic',
        'pages' => 'data-qf-paged|data-qf-resume|data-qf-edit|data-qf-conversation',
        'uploads' => 'data-qf-upload',
        'signature' => 'data-qf-signature',
    ] as $module => $attributes) {
        if (preg_match("/\\s($attributes)(=|\\s|>)/", $html) === 1) {
            $files[] = "fields/$module.js";
        }
    }
    // What the modules import.
    $imports = ['fields/pages.js' => ['fields/prefill.js', 'fields/conversation.js'], 'fields/rules.js' => ['logic.js']];
    foreach ($files as $file) {
        array_push($files, ...($imports[$file] ?? []));
    }

    return array_values(array_unique($files));
}

function gzippedSize(string $file): int
{
    return strlen((string)gzencode((string)file_get_contents(dirname(__DIR__, 2) . "/src/web/assets/front/dist/$file"), 9));
}

beforeEach(function() {
    $this->volume = Plugin::getInstance()->getSettings()->uploadVolume;
    Plugin::getInstance()->getSettings()->uploadVolume = useUploadsVolume();
});

afterEach(function() {
    Plugin::getInstance()->getSettings()->uploadVolume = $this->volume;
});

it('loads, for a form of each field type, only the script it needs, within the published weights', function() {
    $plugin = Plugin::getInstance();
    $css = gzippedSize('quick-forms.css');
    $weights = [];
    foreach (Inert::everyField()['pages'][0]['rows'] as $row) {
        $field = $row['fields'][0];
        $field['label'] = 'A label';
        $document = $plugin->getDocuments()->blank("Only {$field['type']}", 'only' . ucfirst($field['type']));
        $document['pages'][0]['rows'] = [['uid' => StringHelper::UUID(), 'fields' => [$field]]];
        if ($field['type'] === 'payment') {
            $document['settings']['acceptWithoutScript'] = false;
        }
        $form = $plugin->getForms()->save($document, 'console');
        $html = (string)$plugin->getRenderer()->render($form);
        $scripts = scriptsFor($html);
        $weights[$field['type']] = [
            'scripts' => $scripts,
            'script' => array_sum(array_map('gzippedSize', $scripts)),
            'css' => $css,
            'html' => strlen($html),
        ];
    }
    $baseline = (string)$plugin->getRenderer()->render($plugin->getForms()->save($plugin->getDocuments()->blank('Empty', 'emptyForm'), 'console'));
    $folder = dirname(__DIR__, 2) . '/.test-runs';
    @mkdir($folder);
    file_put_contents("$folder/front-weights.json", json_encode(['emptyForm' => strlen($baseline)] + $weights, JSON_PRETTY_PRINT));
    if (getenv('QF_WEIGHTS')) {
        $lines = ['| Field type | Script (gzipped) | Modules | Markup of the field |', '|---|---|---|---|'];
        foreach ($weights as $type => $weight) {
            $modules = array_map(static fn(string $file): string => basename($file, '.js'), array_slice($weight['scripts'], 1));
            $lines[] = sprintf('| %s | %.1f KB | %s | %.1f KB |', $type, $weight['script'] / 1024, $modules === [] ? '—' : implode(', ', $modules), (strlen((string)$weight['html']) > 0 ? ($weight['html'] - strlen($baseline)) : 0) / 1024);
        }
        fwrite(STDERR, implode("\n", $lines) . "\n");
    }

    $over = array_filter($weights, static fn(array $weight): bool => $weight['script'] > BUDGET_SCRIPT_GZIP || $weight['html'] - strlen($baseline) > BUDGET_FIELD_HTML);
    expect($over)->toBe([])
        // Plain fields need the core alone.
        ->and($weights['text']['scripts'])->toBe(['quick-forms.js'])
        ->and($weights['email']['scripts'])->toBe(['quick-forms.js'])
        ->and($weights['signature']['scripts'])->toContain('fields/signature.js');
});

it('shows a form with a few queries, whatever its size, and takes a post within its query budget', function() {
    $plugin = Plugin::getInstance();
    $site = Craft::$app->getSites()->getPrimarySite();
    $form = Forms::save('contact', ['notifications' => [['name' => 'To us', 'to' => 'team@example.com', 'subject' => 'New', 'body' => '{allAnswers}']]]);
    $answers = ['firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.com', 'message' => 'Hello', 'agree' => '1'];

    $page = queriesDuring(fn() => (string)$plugin->getRenderer()->render('contact'));
    $post = queriesDuring(function() use ($plugin, $form, $answers, $site, &$result) {
        $result = $plugin->getSubmit()->submit($form, $answers + ['qf' => Visitor::qf($form)], $site);
    });

    expect($result->success)->toBeTrue()
        ->and($page)->toBeLessThanOrEqual(BUDGET_PAGE_QUERIES)
        ->and($post)->toBeLessThanOrEqual(BUDGET_SUBMISSION_QUERIES);
});

it('saves, shows and takes a form at the field limit in time, with the same queries as a small one', function() {
    $plugin = Plugin::getInstance();
    $site = Craft::$app->getSites()->getPrimarySite();
    $rows = [];
    for ($i = 0; $i < Documents::MAX_FIELDS; $i++) {
        $rows[] = ['uid' => StringHelper::UUID(), 'fields' => [Forms::field($i % 5 === 4 ? 'dropdown' : 'text', "f$i", "Field $i", $i % 5 === 4 ? ['options' => [['label' => 'Yes', 'value' => 'yes'], ['label' => 'No', 'value' => 'no']]] : [], $i % 3 === 0)]];
    }
    $pages = array_map(static fn(array $chunk, int $n): array => ['uid' => StringHelper::UUID(), 'label' => "Page $n", 'rows' => $chunk], array_chunk($rows, 100), range(1, 5));
    $document = Forms::contact('large', ['pages' => $pages]);
    $input = [];
    foreach ($rows as $i => $row) {
        $input["f$i"] = $i % 5 === 4 ? 'yes' : "Answer $i";
    }

    $time = static function(callable $callback): float {
        $start = hrtime(true);
        $callback();

        return (hrtime(true) - $start) / 1e6;
    };
    $timings = [];
    $timings['check'] = $time(fn() => expect($plugin->getDocuments()->check($document))->toBe([]));
    $timings['save'] = $time(function() use ($plugin, $document, &$form) {
        $form = $plugin->getForms()->save($document, 'console');
    });
    $queries = [];
    $timings['show'] = $time(function() use ($plugin, &$queries, &$html) {
        $queries['show'] = queriesDuring(function() use ($plugin, &$html) {
            $html = (string)$plugin->getRenderer()->render('large');
        });
    });
    $timings['post'] = $time(function() use ($plugin, $form, $input, $site, &$queries, &$result) {
        $queries['post'] = queriesDuring(function() use ($plugin, $form, $input, $site, &$result) {
            $result = $plugin->getSubmit()->submit($form, $input + ['qf' => Visitor::qf($form)], $site);
        });
    });
    $folder = dirname(__DIR__, 2) . '/.test-runs';
    @mkdir($folder);
    file_put_contents("$folder/large-form.json", json_encode(['fields' => Documents::MAX_FIELDS, 'ms' => array_map(static fn(float $ms): int => (int)round($ms), $timings), 'queries' => $queries, 'html' => strlen($html)], JSON_PRETTY_PRINT));

    expect($result->success)->toBeTrue()
        ->and($queries['show'])->toBeLessThanOrEqual(BUDGET_PAGE_QUERIES)
        ->and($queries['post'])->toBeLessThanOrEqual(BUDGET_SUBMISSION_QUERIES)
        ->and($timings['check'])->toBeLessThan(500.0)
        ->and($timings['save'])->toBeLessThan(2000.0)
        ->and($timings['show'])->toBeLessThan(2000.0)
        ->and($timings['post'])->toBeLessThan(3000.0);

    // More than that is refused, with the reason: PHP's default max_input_vars of 1,000 would drop answers.
    $twice = $document;
    $twice['pages'] = [...$pages, ...array_map(static fn(array $page): array => ['uid' => StringHelper::UUID()] + $page, $pages)];
    foreach ($twice['pages'] as $p => $page) {
        foreach ($page['rows'] as $r => $row) {
            $twice['pages'][$p]['rows'][$r] = ['uid' => StringHelper::UUID(), 'fields' => [['uid' => StringHelper::UUID(), 'handle' => "g{$p}x$r"] + $row['fields'][0]]];
        }
    }
    expect($plugin->getDocuments()->check($twice)['pages'] ?? null)->toBe('A form can have 500 fields at most.');
});
