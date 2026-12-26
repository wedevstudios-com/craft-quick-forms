<?php

namespace wedevstudios\quickforms\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\FileHelper;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\FormFiles;
use yii\console\ExitCode;

/**
 * Exports and imports forms as JSON files, matched by UID. For keeping forms in a repository and deploying them.
 */
class FormsController extends Controller
{
    /**
     * @var string|null A folder to write every form to, one file each, named after its handle.
     */
    public ?string $folder = null;

    /**
     * @var bool Whether to only show what an import would do.
     */
    public bool $dryRun = false;

    public function options($actionID): array
    {
        return [...parent::options($actionID), ...match ($actionID) {
            'export' => ['folder'],
            'import', 'import-folder' => ['dryRun'],
            default => [],
        }];
    }

    /**
     * Lists the forms.
     */
    public function actionIndex(): int
    {
        $forms = Plugin::getInstance()->getForms()->all();
        if ($forms === []) {
            $this->stdout("No forms yet.\n");

            return ExitCode::OK;
        }
        foreach ($forms as $form) {
            $this->stdout(sprintf("%s  %s  %s  version %d\n", $form->uid, $form->handle, $form->status, $form->version));
        }

        return ExitCode::OK;
    }

    /**
     * Exports a form to a file or the screen, or every form to a folder with --folder.
     *
     * @param string|null $handle The form's handle; leave it out with --folder
     * @param string|null $file The file's path; the screen when it's left out
     */
    public function actionExport(?string $handle = null, ?string $file = null): int
    {
        $plugin = Plugin::getInstance();
        if ($this->folder !== null) {
            FileHelper::createDirectory($this->folder);
            $forms = $handle !== null ? array_filter([$plugin->getForms()->getByHandle($handle)]) : $plugin->getForms()->all();
            foreach ($forms as $form) {
                $path = rtrim($this->folder, '/') . '/' . $plugin->getFormFiles()->fileName($form);
                if (file_put_contents($path, $plugin->getFormFiles()->export($form)) === false) {
                    $this->stderr("Can’t write $path.\n", Console::FG_RED);

                    return ExitCode::CANTCREAT;
                }
                $this->stdout("Exported {$form->handle} to $path.\n");
            }

            return ExitCode::OK;
        }
        if ($handle === null) {
            $this->stderr("Name a form, or give --folder to export every form.\n", Console::FG_RED);

            return ExitCode::USAGE;
        }
        $form = $plugin->getForms()->getByHandle($handle);
        if ($form === null) {
            $this->stderr("There’s no form “{$handle}”.\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }
        $json = $plugin->getFormFiles()->export($form);
        if ($file === null) {
            $this->stdout($json);
        } elseif (file_put_contents($file, $json) === false) {
            $this->stderr("Can’t write $file.\n", Console::FG_RED);

            return ExitCode::CANTCREAT;
        } else {
            $this->stdout("Exported to $file.\n");
        }

        return ExitCode::OK;
    }

    /**
     * Imports a form from a file. A form with the file's UID is updated; otherwise a form is created.
     *
     * @param string $file The file's path
     */
    public function actionImport(string $file): int
    {
        return $this->importFiles([$file]);
    }

    /**
     * Imports every .json file in a folder, such as one that `export --folder` wrote. Forms that aren't in the
     * folder stay as they are.
     *
     * @param string $folder The folder's path
     */
    public function actionImportFolder(string $folder): int
    {
        if (!is_dir($folder)) {
            $this->stderr("There’s no folder $folder.\n", Console::FG_RED);

            return ExitCode::NOINPUT;
        }
        $files = glob(rtrim($folder, '/') . '/*.json') ?: [];
        sort($files);
        if ($files === []) {
            $this->stdout("There are no .json files in $folder.\n");

            return ExitCode::OK;
        }

        return $this->importFiles($files);
    }

    /**
     * @param string[] $files
     */
    private function importFiles(array $files): int
    {
        $failed = 0;
        $counts = [FormFiles::CREATED => 0, FormFiles::UPDATED => 0, FormFiles::UNCHANGED => 0];
        foreach ($files as $file) {
            $json = is_file($file) ? file_get_contents($file) : false;
            if ($json === false) {
                $this->stderr("Can’t read $file.\n", Console::FG_RED);
                $failed++;
                continue;
            }
            try {
                $outcome = Plugin::getInstance()->getFormFiles()->import($json, $this->dryRun);
            } catch (InvalidFormException $e) {
                $this->stderr("$file wasn’t imported:\n", Console::FG_RED);
                foreach ($e->errors as $path => $error) {
                    $this->stderr('  ' . ($path !== '' ? "$path: " : '') . "$error\n");
                }
                $failed++;
                continue;
            }
            $counts[$outcome['result']]++;
            $verb = match ($outcome['result']) {
                FormFiles::CREATED => $this->dryRun ? 'would be created' : 'created',
                FormFiles::UPDATED => $this->dryRun ? 'would be updated' : 'updated',
                default => 'unchanged',
            };
            $this->stdout(basename($file) . ": $verb\n");
        }
        $this->stdout(sprintf(
            "%d created, %d updated, %d unchanged, %d failed%s.\n",
            $counts[FormFiles::CREATED],
            $counts[FormFiles::UPDATED],
            $counts[FormFiles::UNCHANGED],
            $failed,
            $this->dryRun ? ' (nothing was saved)' : '',
        ), $failed > 0 ? Console::FG_RED : Console::FG_GREEN);

        return $failed > 0 ? ExitCode::DATAERR : ExitCode::OK;
    }
}
