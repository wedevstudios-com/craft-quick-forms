<?php

namespace wedevstudios\quickforms\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use wedevstudios\quickforms\importers\DatabaseSource;
use wedevstudios\quickforms\Plugin;
use yii\console\ExitCode;

/**
 * Moves forms, notifications, submissions and files over from Formie, Freeform, Wheel Form and Contact Form.
 *
 * `php craft quick-forms/import` lists what there is to import; `php craft quick-forms/import formie --dry-run`
 * says what an import would do, and without `--dry-run` it imports. Running it again brings only what's new.
 */
class ImportController extends Controller
{
    /**
     * @var string|null The forms to import, by handle, separated by commas; every form when it's left out.
     */
    public ?string $forms = null;

    /**
     * @var bool Whether to only say what an import would do.
     */
    public bool $dryRun = false;

    public $defaultAction = 'index';

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'forms', 'dryRun'];
    }

    /**
     * Lists the plugins there's something to import from, or imports from one.
     *
     * @param string|null $source formie, freeform, wheelform or contact-form
     */
    public function actionIndex(?string $source = null): int
    {
        $importers = Plugin::getInstance()->getImporters();
        $database = new DatabaseSource();
        if ($source === null) {
            $found = false;
            foreach ($importers->all() as $importer) {
                if (!$importer->isPresent($database)) {
                    continue;
                }
                $found = true;
                $this->stdout("{$importer->name()} ({$importer->handle()})\n", Console::BOLD);
                foreach ($importer->forms($database) as $form) {
                    $this->stdout(sprintf("  %-30s %-30s %d submissions\n", $form['handle'], $form['name'], $form['submissions']));
                }
            }
            if (!$found) {
                $this->stdout("There’s nothing to import: no tables of Formie, Freeform, Wheel Form or Contact Form are here.\n");
            }

            return ExitCode::OK;
        }
        $importer = $importers->get($source);
        if ($importer === null) {
            $this->stderr("There’s no importer “{$source}”. Use one of: " . implode(', ', array_keys($importers->all())) . ".\n", Console::FG_RED);

            return ExitCode::USAGE;
        }
        if (!$importer->isPresent($database)) {
            $this->stderr("{$importer->name()}’s tables aren’t here, so there’s nothing to import.\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }
        $keys = $this->forms !== null ? array_values(array_filter(array_map('trim', explode(',', $this->forms)))) : null;
        if ($this->dryRun) {
            $this->stdout("A dry run: nothing is kept.\n", Console::FG_YELLOW);
        }
        $reports = $importers->run($importer, $database, $keys, $this->dryRun, null, function(string $name): void {
            $this->stdout("{$name}…\n");
        });
        if ($reports === []) {
            $this->stderr("None of the forms named are there.\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }
        $failed = false;
        foreach ($reports as $report) {
            $failed = $failed || $report['action'] === 'failed' || $report['submissions']['failed'] > 0;
            $this->stdout(self::summary($report, $this->dryRun));
        }

        return $failed ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /**
     * A form's report as lines of text.
     *
     * @param array<string, mixed> $report
     */
    public static function summary(array $report, bool $dryRun): string
    {
        $action = match ($report['action']) {
            'created' => $dryRun ? 'would be made' : 'made',
            'exists' => 'imported before',
            default => 'failed',
        };
        $s = $report['submissions'];
        $lines = [sprintf('%s (%s): form %s, %d notifications', $report['name'], $report['handle'], $action, $report['notifications'])];
        if ($report['action'] !== 'failed') {
            $lines[] = sprintf(
                '  submissions: %d %s, %d imported before, %d failed; left out: %d spam, %d unfinished, %d in the trash',
                $s['imported'],
                $dryRun ? 'to import' : 'imported',
                $s['already'],
                $s['failed'],
                $s['spam'],
                $s['incomplete'],
                $s['trashed'],
            );
            $lines[] = sprintf('  files: %d %s, %d left out', $report['files']['copied'], $dryRun ? 'to copy' : 'copied', $report['files']['left']);
        }
        foreach ($report['notes'] as $note) {
            $lines[] = '  - ' . $note;
        }

        return implode("\n", $lines) . "\n";
    }
}
