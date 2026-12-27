<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use DateTime;
use DateTimeZone;
use Throwable;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\events\RegisterImportersEvent;
use wedevstudios\quickforms\importers\ContactForm;
use wedevstudios\quickforms\importers\Formie;
use wedevstudios\quickforms\importers\Freeform;
use wedevstudios\quickforms\importers\ImportedForm;
use wedevstudios\quickforms\importers\Importer;
use wedevstudios\quickforms\importers\Source;
use wedevstudios\quickforms\importers\WheelForm;
use wedevstudios\quickforms\models\IncomingFile;
use wedevstudios\quickforms\Plugin;

/**
 * Moves forms, notifications, submissions and files over from other form plugins. Each form and submission that
 * came over is remembered by where it came from, so running an import again only brings what's new.
 */
class Importers extends Component
{
    /**
     * Lets other plugins add importers of their own: `$event->importers[] = new MyImporter()`.
     */
    public const EVENT_REGISTER_IMPORTERS = 'registerImporters';

    private const STATE_PREFIX = 'import.';
    private const FORM = 'form';
    private const SUBMISSION = 'submission';

    /** @var array<string, Importer>|null */
    private ?array $importers = null;

    /**
     * Every importer, by its handle.
     *
     * @return array<string, Importer>
     */
    public function all(): array
    {
        if ($this->importers === null) {
            $event = new RegisterImportersEvent(['importers' => [new Formie(), new Freeform(), new WheelForm(), new ContactForm()]]);
            $this->trigger(self::EVENT_REGISTER_IMPORTERS, $event);
            $this->importers = [];
            foreach ($event->importers as $importer) {
                if ($importer instanceof Importer) {
                    $this->importers[$importer->handle()] = $importer;
                }
            }
        }

        return $this->importers;
    }

    public function get(string $handle): ?Importer
    {
        return $this->all()[$handle] ?? null;
    }

    /**
     * Imports from the site's own tables and keeps the report, for the queue: the control panel shows it.
     *
     * @param list<string>|null $keys
     */
    public function runAndKeep(string $handle, ?array $keys, ?int $userId): void
    {
        $importer = $this->get($handle) ?? throw new \InvalidArgumentException("No importer $handle.");
        $health = Plugin::getInstance()->getHealth();
        try {
            $reports = $this->run($importer, new \wedevstudios\quickforms\importers\DatabaseSource(), $keys, false, $userId);
            $health->setState(self::STATE_PREFIX . $handle, json_encode(['state' => 'done', 'date' => time(), 'reports' => $reports], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: null);
        } catch (Throwable $e) {
            $health->setState(self::STATE_PREFIX . $handle, json_encode(['state' => 'failed', 'date' => time(), 'error' => $e->getMessage()]) ?: null);

            throw $e;
        }
    }

    /**
     * The last import from a plugin, as {@see runAndKeep()} left it: `state` queued, done or failed, `date`, and
     * `reports` or `error`.
     *
     * @return array<string, mixed>|null
     */
    public function lastRun(string $handle): ?array
    {
        $value = Plugin::getInstance()->getHealth()->state(self::STATE_PREFIX . $handle);
        $decoded = $value !== null ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Puts an import on the queue.
     *
     * @param list<string>|null $keys
     */
    public function queue(Importer $importer, ?array $keys, ?int $userId): void
    {
        Plugin::getInstance()->getHealth()->setState(self::STATE_PREFIX . $importer->handle(), json_encode(['state' => 'queued', 'date' => time()]) ?: null);
        \wedevstudios\quickforms\helpers\Compat::queue('import', [
            'importer' => $importer->handle(),
            'keys' => $keys !== null ? implode(',', $keys) : null,
            'userId' => $userId,
        ], Craft::t('quick-forms', 'Importing forms from {name}', ['name' => $importer->name()]));
    }

    /**
     * Imports forms, or only says what an import would do when it's a dry run.
     *
     * @param list<string>|null $keys The forms to import, by the keys the importer lists them by; null for all
     * @param (\Closure(string): void)|null $progress Told of each form as it starts
     * @return list<array{key: string, name: string, sourceHandle: string, handle: string, action: string, formId: int|null, notifications: int, submissions: array{imported: int, already: int, failed: int, spam: int, incomplete: int, trashed: int}, files: array{copied: int, left: int}, notes: list<string>}>
     */
    public function run(Importer $importer, Source $source, ?array $keys = null, bool $dryRun = false, ?int $userId = null, ?\Closure $progress = null): array
    {
        $reports = [];
        foreach ($importer->forms($source) as $listed) {
            if ($keys !== null && !in_array($listed['key'], $keys, true) && !in_array($listed['handle'], $keys, true)) {
                continue;
            }
            if ($progress !== null) {
                $progress($listed['name']);
            }
            $report = [
                'key' => $listed['key'],
                'name' => $listed['name'],
                'sourceHandle' => $listed['handle'],
                'handle' => $listed['handle'],
                'action' => 'created',
                'formId' => null,
                'notifications' => 0,
                'submissions' => ['imported' => 0, 'already' => 0, 'failed' => 0, 'spam' => 0, 'incomplete' => 0, 'trashed' => 0],
                'files' => ['copied' => 0, 'left' => 0],
                'notes' => [],
            ];
            try {
                $imported = $importer->read($source, $listed['key']);
                $report = $this->importForm($importer, $source, $imported, $report, $dryRun, $userId);
            } catch (Throwable $e) {
                Craft::warning("Couldn’t import {$importer->name()} form {$listed['key']}: {$e->getMessage()}", 'quick-forms');
                $report['action'] = 'failed';
                $report['notes'][] = $e->getMessage();
            }
            $reports[] = $report;
        }

        return $reports;
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function importForm(Importer $importer, Source $source, ImportedForm $imported, array $report, bool $dryRun, ?int $userId): array
    {
        $plugin = Plugin::getInstance();
        $forms = $plugin->getForms();
        $document = $imported->document;
        $report['notes'] = $imported->notes;
        $report['notifications'] = count($document['notifications']);
        $report['submissions'] = array_merge($report['submissions'], $imported->left);

        // The form: the one an earlier import made, or a new one.
        $formId = $this->targetOf($importer, self::FORM, $imported->key);
        $form = $formId !== null ? $forms->getById($formId) : null;
        if ($form !== null) {
            $report['action'] = 'exists';
            $report['handle'] = $form->handle;
            $document = $form->document;
        } else {
            $handle = $document['handle'];
            for ($i = 2; $forms->getByHandle($document['handle']) !== null; $i++) {
                $document['handle'] = substr($handle, 0, 60) . $i;
            }
            if ($document['handle'] !== $handle) {
                $report['notes'][] = Craft::t('quick-forms', 'A form with the handle “{handle}” is there already, so this one is “{new}”.', ['handle' => $handle, 'new' => $document['handle']]);
            }
            $report['handle'] = $document['handle'];
            $problems = $plugin->getDocuments()->check($document);
            if ($problems !== []) {
                throw new InvalidFormException($problems);
            }
        }
        $report['formId'] = $form?->id;

        // Submissions, oldest first. A dry run reads them all, to count them, and keeps nothing.
        $already = $this->keysOf($importer, self::SUBMISSION);
        $sites = Craft::$app->getSites();
        $statusUids = [];
        foreach ($plugin->getStatuses()->all() as $uid => $status) {
            $statusUids[strtolower($status['handle'])] = $uid;
            $statusUids[strtolower($status['name'])] ??= $uid;
        }
        $missingStatuses = [];
        $added = [];
        $known = array_fill_keys(array_keys($plugin->getStatuses()->all()), true);
        $noVolume = false;
        $documents = $plugin->getDocuments();
        $transaction = null;
        foreach (($imported->submissions)() as $submission) {
            if (isset($already[$submission['key']])) {
                $report['submissions']['already']++;
                continue;
            }
            $fileCount = array_sum(array_map('count', $submission['files']));
            if ($dryRun) {
                $report['submissions']['imported']++;
                if ($fileCount > 0 && $plugin->getUploads()->volume() === null) {
                    $noVolume = true;
                    $report['files']['left'] += $fileCount;
                } else {
                    $report['files']['copied'] += $fileCount;
                }
                continue;
            }
            if ($form === null) {
                $form = $forms->save($document, Forms::SOURCE_IMPORT, Craft::t('quick-forms', 'Imported from {name}', ['name' => $importer->name()]), $userId, ['status' => $imported->enabled ? 'enabled' : 'disabled']);
                $this->remember($importer, self::FORM, $imported->key, $form->id);
                $document = $form->document;
                $report['formId'] = $form->id;
            }
            $temporary = [];
            try {
                $input = $submission['values'];
                foreach ($submission['files'] as $handle => $assetIds) {
                    $field = $documents->fieldByHandle($document, $handle);
                    if ($field === null || $assetIds === []) {
                        continue;
                    }
                    if ($plugin->getUploads()->volume() === null) {
                        $noVolume = true;
                        $report['files']['left'] += count($assetIds);
                        continue;
                    }
                    $input[$handle] = [];
                    foreach ($assetIds as $assetId) {
                        $file = $this->incomingFile($source, (int)$assetId, $temporary);
                        $checked = $file !== null ? $plugin->getUploads()->inspect($field, $file) : ['errors' => [Craft::t('quick-forms', 'The file is gone.')]];
                        if ($checked['errors'] !== []) {
                            $report['files']['left']++;
                            $report['notes'][] = Craft::t('quick-forms', 'A file of submission {key} isn’t copied: {reason}', ['key' => $submission['key'], 'reason' => implode(' ', $checked['errors'])]);
                            continue;
                        }
                        $input[$handle][] = $file;
                    }
                }
                $values = $plugin->getSubmit()->answersFrom($document, $input);
                $transaction = Craft::$app->getDb()->beginTransaction();
                [$values, $uploadUids] = $plugin->getUploads()->prepare($form, $document, $values);
                $site = ($submission['siteId'] !== null ? $sites->getSiteById((int)$submission['siteId']) : null) ?? $sites->getPrimarySite();
                $statusUid = null;
                if ($submission['status'] !== null) {
                    $statusUid = $statusUids[strtolower($submission['status'])] ??= $this->addStatus($submission['status'], $imported->statuses[$submission['status']] ?? null);
                    if ($statusUid === null) {
                        $missingStatuses[$submission['status']] = true;
                    } elseif (!isset($known[$statusUid])) {
                        $added[$submission['status']] = true;
                        $known[$statusUid] = true;
                    }
                }
                $userExists = $submission['userId'] !== null && User::find()->id($submission['userId'])->status(null)->exists();
                $meta = ['importedFrom' => $importer->handle()];
                if ($submission['ip'] !== null && ($document['settings']['storeIp'] ?? false)) {
                    $meta['ip'] = $submission['ip'];
                }
                $date = new DateTime($submission['date'], new DateTimeZone('UTC'));
                $saved = $plugin->getSubmit()->import($form, $values, $meta, $site, $statusUid, $userExists ? $submission['userId'] : null, $date);
                $plugin->getUploads()->attach($uploadUids, (int)$saved->id);
                $this->remember($importer, self::SUBMISSION, $submission['key'], (int)$saved->id);
                $transaction->commit();
                $transaction = null;
                $report['submissions']['imported']++;
                $report['files']['copied'] += count($uploadUids);
            } catch (Throwable $e) {
                $transaction?->rollBack();
                $transaction = null;
                Craft::warning("Couldn’t import submission {$submission['key']}: {$e->getMessage()}", 'quick-forms');
                $report['submissions']['failed']++;
                $report['notes'][] = Craft::t('quick-forms', 'Submission {key} isn’t imported: {reason}', ['key' => $submission['key'], 'reason' => $e->getMessage()]);
            } finally {
                foreach ($temporary as $path) {
                    if (is_file($path)) {
                        @unlink($path);
                    }
                }
            }
        }
        // A form with no submissions to bring is made all the same.
        if (!$dryRun && $form === null) {
            $form = $forms->save($document, Forms::SOURCE_IMPORT, Craft::t('quick-forms', 'Imported from {name}', ['name' => $importer->name()]), $userId, ['status' => $imported->enabled ? 'enabled' : 'disabled']);
            $this->remember($importer, self::FORM, $imported->key, $form->id);
            $report['formId'] = $form->id;
        }
        if ($added !== []) {
            $report['notes'][] = Craft::t('quick-forms', 'Added the statuses the submissions had: {names}.', ['names' => implode(', ', array_keys($added))]);
        }
        if ($missingStatuses !== []) {
            $report['notes'][] = Craft::t('quick-forms', 'Statuses can’t be added here, as admin changes are off, so submissions that had these have the default status: {names}.', ['names' => implode(', ', array_keys($missingStatuses))]);
        }
        if ($noVolume) {
            $report['notes'][] = Craft::t('quick-forms', 'No volume for uploads is chosen in the settings, so files aren’t copied.');
        }
        if ($report['action'] === 'exists') {
            // What the form said about itself was said the first time.
            $report['notes'] = array_values(array_filter($report['notes'], static fn(string $note): bool => !in_array($note, $imported->notes, true)));
        }

        return $report;
    }

    /**
     * Adds a status the other plugin's submissions had, with its name and the nearest colour. Null when statuses
     * can't be changed here.
     *
     * @param array{name: string, color: string}|null $described
     */
    private function addStatus(string $handle, ?array $described): ?string
    {
        if (Craft::$app->getProjectConfig()->readOnly || preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $handle) !== 1) {
            return null;
        }
        $color = strtolower($described['color'] ?? 'grey');
        $color = match ($color) {
            'teal', 'cyan' => 'turquoise',
            'amber' => 'yellow',
            'gray' => 'grey',
            'white' => 'light',
            default => in_array($color, Statuses::COLORS, true) ? $color : 'grey',
        };
        try {
            return Plugin::getInstance()->getStatuses()->save(['name' => mb_substr(trim($described['name'] ?? '') ?: ucfirst($handle), 0, 50), 'handle' => $handle, 'color' => $color]);
        } catch (Throwable $e) {
            Craft::warning("Couldn’t add the status $handle: {$e->getMessage()}", 'quick-forms');

            return null;
        }
    }

    /**
     * A file the other plugin kept, copied where the upload checks can read it.
     *
     * @param list<string> $temporary Paths to delete afterwards
     */
    private function incomingFile(Source $source, int $assetId, array &$temporary): ?IncomingFile
    {
        $file = $source->file($assetId);
        if ($file === null) {
            return null;
        }
        $directory = Craft::$app->getPath()->getTempPath() . '/quick-forms-import';
        FileHelper::createDirectory($directory);
        $path = $directory . '/' . bin2hex(random_bytes(12));
        file_put_contents($path, $file['contents']);
        $temporary[] = $path;
        $type = (string)(FileHelper::getMimeType($path, null, false) ?? 'application/octet-stream');

        return new IncomingFile($file['name'], $path, $type, strlen($file['contents']));
    }

    /** What an earlier import made of something, or null. */
    private function targetOf(Importer $importer, string $kind, string $key): ?int
    {
        $id = (new \craft\db\Query())->select('targetId')->from(Table::IMPORTS)->where(['source' => $importer->handle(), 'kind' => $kind, 'sourceKey' => $key])->scalar();
        if ($id === false || $id === null) {
            return null;
        }
        // A form deleted since is made again.
        if ($kind === self::FORM && Plugin::getInstance()->getForms()->getById((int)$id) === null) {
            Db::delete(Table::IMPORTS, ['source' => $importer->handle(), 'kind' => $kind, 'sourceKey' => $key]);

            return null;
        }

        return (int)$id;
    }

    /**
     * The keys of everything of a kind an importer has brought.
     *
     * @return array<string, true>
     */
    private function keysOf(Importer $importer, string $kind): array
    {
        // Only what's still there: submissions deleted since, with their form, come again.
        $keys = (new \craft\db\Query())
            ->select('i.sourceKey')
            ->from(['i' => Table::IMPORTS])
            ->innerJoin(['s' => Table::SUBMISSIONS], '[[s.id]] = [[i.targetId]]')
            ->where(['i.source' => $importer->handle(), 'i.kind' => $kind])
            ->column();

        return array_fill_keys(array_map('strval', $keys), true);
    }

    private function remember(Importer $importer, string $kind, string $key, int $targetId): void
    {
        Db::upsert(Table::IMPORTS, [
            'source' => $importer->handle(),
            'kind' => $kind,
            'sourceKey' => $key,
            'targetId' => $targetId,
            'dateCreated' => Db::prepareDateForDb(new DateTime()),
        ], ['targetId' => $targetId]);
    }
}
