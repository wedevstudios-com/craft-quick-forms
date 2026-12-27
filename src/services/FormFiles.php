<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * Forms as JSON files, for moving them between installs and keeping them in a repository. A file holds one form's
 * document, its status and group, and its translations by site handle or language. Importing matches forms by
 * UID: a form with the file's UID is updated, and one without is created.
 *
 * ```
 * {"quickForms": 1, "status": "enabled", "group": null, "form": {…document…}, "translations": [{"site": null, "language": "de", "key": "…", "text": "…"}]}
 * ```
 */
class FormFiles extends Component
{
    public const FORMAT_VERSION = 1;

    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';

    /** The most a file can be. */
    public const MAX_BYTES = 2 * 1024 * 1024;

    /**
     * A form as the text of its file. The same form gives the same bytes.
     */
    public function export(Form $form): string
    {
        return Plugin::getInstance()->getDocuments()->encode([
            'quickForms' => self::FORMAT_VERSION,
            'status' => $form->status,
            'group' => $form->groupName,
            'form' => $form->document,
            'translations' => $this->exported($form),
        ], true) . "\n";
    }

    /**
     * Saves the form in a file: a new form, or the next version of the one with its UID. A form in the trash is
     * restored, when `$mayRestore`. Nothing is saved when the file has a problem, or with `$dryRun`. Unless `$admin`, a
     * file may not add, change or remove integrations that create entries or users, nor give a notification's sender
     * an environment variable (the console counts as an admin).
     *
     * @return array{result: string, form: ?Form}
     * @throws InvalidFormException
     */
    public function import(string $json, bool $dryRun = false, ?int $authorId = null, bool $admin = true, bool $mayRestore = true): array
    {
        $file = $this->read($json);
        $plugin = Plugin::getInstance();
        $forms = $plugin->getForms();
        $documents = $plugin->getDocuments();
        $existing = $forms->getByUid($file['form']['uid'], true);
        $taken = $forms->getByHandle($file['form']['handle']);
        if ($taken !== null && $taken->uid !== $file['form']['uid']) {
            throw new InvalidFormException(['form.handle' => Craft::t('quick-forms', 'Another form has the handle “{handle}”.', ['handle' => $file['form']['handle']])]);
        }
        // Bringing a form back from the trash is for people who may delete forms, as the restore action is.
        if ($existing?->isTrashed() && !$mayRestore) {
            throw new InvalidFormException(['form.uid' => Craft::t('quick-forms', 'This form is in the trash. Only people who may delete forms can bring it back.')]);
        }
        $translations = $this->translationsByScope($file['translations']);
        $document = $documents->normalize($file['form']);
        if (!$admin && $documents->adminChanges($existing !== null ? $existing->document : ['pages' => []], $document) !== []) {
            throw new InvalidFormException(['form.integrations' => Craft::t('quick-forms', 'Only admins can add, change or remove integrations that create entries or users, or use environment variables in a notification’s sender.')]);
        }
        foreach ($translations as $scope) {
            $errors = $plugin->getTranslations()->check($document, $scope['siteId'], $scope['language'], $scope['texts']);
            if ($errors !== []) {
                throw new InvalidFormException($errors);
            }
        }

        $same = $existing !== null && !$existing->isTrashed()
            && $documents->encode($existing->document) === $documents->encode($document)
            && $existing->status === $file['status'] && $existing->groupName === $file['group']
            && $this->sameTranslations($existing, $translations);
        $result = $existing === null ? self::CREATED : ($same ? self::UNCHANGED : self::UPDATED);
        if ($dryRun || $result === self::UNCHANGED) {
            return ['result' => $result, 'form' => $existing];
        }

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            if ($existing?->isTrashed()) {
                $forms->restore($existing);
            }
            $form = $forms->save($document, Forms::SOURCE_IMPORT, Craft::t('quick-forms', 'Imported'), $authorId, [
                'status' => $file['status'],
                'groupName' => $file['group'],
            ]);
            $kept = [];
            foreach ($translations as $key => $scope) {
                $plugin->getTranslations()->set($form->id, $scope['siteId'], $scope['language'], $scope['texts']);
                $kept[$key] = true;
            }
            // Scopes that the file doesn't have lose their texts, so the form is as the file says.
            foreach ($this->translationsByScope($this->exported($form)) as $key => $scope) {
                if (!isset($kept[$key])) {
                    $plugin->getTranslations()->set($form->id, $scope['siteId'], $scope['language'], []);
                }
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return ['result' => $result, 'form' => $form];
    }

    /**
     * The parts of a file, checked.
     *
     * @return array{status: string, group: ?string, form: array<string, mixed>, translations: array<int, array{site: ?string, language: ?string, key: string, text: string}>}
     * @throws InvalidFormException
     */
    public function read(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new InvalidFormException(['' => Craft::t('quick-forms', 'The file is too large.')]);
        }
        $file = Plugin::getInstance()->getDocuments()->decode($json);
        if ($file === null || !array_key_exists('quickForms', $file)) {
            throw new InvalidFormException(['' => Craft::t('quick-forms', 'This isn’t a Quick Forms file.')]);
        }
        $errors = [];
        foreach (array_diff(array_keys($file), ['quickForms', 'status', 'group', 'form', 'translations']) as $key) {
            $errors[$key] = Craft::t('quick-forms', 'This setting doesn’t exist.');
        }
        if ($file['quickForms'] !== self::FORMAT_VERSION) {
            $errors['quickForms'] = Craft::t('quick-forms', 'This file was made by a version of Quick Forms that this one can’t read.');
        }
        $status = $file['status'] ?? 'enabled';
        if (!in_array($status, Forms::STATUSES, true)) {
            $errors['status'] = Craft::t('quick-forms', 'This must be one of: {values}.', ['values' => implode(', ', Forms::STATUSES)]);
        }
        $group = $file['group'] ?? null;
        if ($group !== null && (!is_string($group) || mb_strlen($group) > 255)) {
            $errors['group'] = Craft::t('quick-forms', 'This must be text, 255 characters at most.');
        }
        $form = $file['form'] ?? null;
        foreach (Plugin::getInstance()->getDocuments()->check($form) as $path => $error) {
            $errors[ltrim("form.$path", '.')] = $error;
        }
        if (is_array($form) && !isset($form['uid'])) {
            $errors['form.uid'] = Craft::t('quick-forms', 'A form in a file needs its UID.');
        }
        $translations = $file['translations'] ?? [];
        if (!is_array($translations) || ($translations !== [] && !array_is_list($translations))) {
            $errors['translations'] = Craft::t('quick-forms', 'This must be a list.');
            $translations = [];
        }
        $clean = [];
        foreach ($translations as $i => $row) {
            if (!is_array($row) || array_diff(array_keys($row), ['site', 'language', 'key', 'text']) !== []
                || !(is_string($row['site'] ?? null) || ($row['site'] ?? null) === null)
                || !(is_string($row['language'] ?? null) || ($row['language'] ?? null) === null)
                || !is_string($row['key'] ?? null) || !is_string($row['text'] ?? null)) {
                $errors["translations.$i"] = Craft::t('quick-forms', 'Each translation needs a site or a language, a key and a text.');
                continue;
            }
            if ($row['site'] !== null && Craft::$app->getSites()->getSiteByHandle($row['site'], true) === null) {
                $errors["translations.$i.site"] = Craft::t('quick-forms', 'There’s no site “{handle}”.', ['handle' => $row['site']]);
                continue;
            }
            $clean[] = ['site' => $row['site'], 'language' => $row['site'] !== null ? null : $row['language'], 'key' => $row['key'], 'text' => $row['text']];
        }
        if ($errors !== []) {
            throw new InvalidFormException($errors);
        }

        /** @var array<string, mixed> $form */
        return ['status' => $status, 'group' => $group, 'form' => $form, 'translations' => $clean];
    }

    /**
     * The name a form's file gets in a folder.
     */
    public function fileName(Form $form): string
    {
        return $form->handle . '.json';
    }

    /**
     * @param array<int, array{site: ?string, language: ?string, key: string, text: string}> $rows
     * @return array<string, array{siteId: ?int, language: ?string, texts: array<string, string>}>
     */
    private function translationsByScope(array $rows): array
    {
        $scopes = [];
        foreach ($rows as $row) {
            $siteId = $row['site'] !== null ? Craft::$app->getSites()->getSiteByHandle($row['site'], true)?->id : null;
            $key = $siteId !== null ? "site:$siteId" : 'language:' . $row['language'];
            $scopes[$key] ??= ['siteId' => $siteId, 'language' => $siteId !== null ? null : $row['language'], 'texts' => []];
            $scopes[$key]['texts'][$row['key']] = $row['text'];
        }
        ksort($scopes);
        foreach ($scopes as &$scope) {
            ksort($scope['texts']);
        }

        return $scopes;
    }

    /**
     * @return array<int, array{site: ?string, language: ?string, key: string, text: string}>
     */
    private function exported(Form $form): array
    {
        $sites = Craft::$app->getSites();

        return array_map(static fn(array $row): array => [
            'site' => $row['siteId'] !== null ? $sites->getSiteById($row['siteId'], true)?->handle : null,
            'language' => $row['language'],
            'key' => $row['key'],
            'text' => $row['text'],
        ], Plugin::getInstance()->getTranslations()->all($form->id));
    }

    /**
     * @param array<string, array{siteId: ?int, language: ?string, texts: array<string, string>}> $translations
     */
    private function sameTranslations(Form $form, array $translations): bool
    {
        $filled = static fn(array $scopes): array => array_filter(array_map(static function(array $scope): array {
            $scope['texts'] = array_filter($scope['texts'], static fn(string $text): bool => trim($text) !== '');

            return $scope;
        }, $scopes), static fn(array $scope): bool => $scope['texts'] !== []);

        return $filled($this->translationsByScope($this->exported($form))) === $filled($translations);
    }
}
