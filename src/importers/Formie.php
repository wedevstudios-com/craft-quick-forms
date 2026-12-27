<?php

namespace wedevstudios\quickforms\importers;

use Craft;

/**
 * Formie 3 and 4 (verbb/formie), on Craft 5: forms with their pages and rows, notifications, and submissions with
 * their files. Answers are in each submission's `content` column, by the UID of the field's place in the form.
 */
final class Formie extends Importer
{
    /** Fields that hold nothing to keep, or that Quick Forms does in its own way. */
    private const SKIP = ['Section', 'Summary', 'Captcha', 'Password', 'Payment', 'Signature', 'Recaptcha', 'Hcaptcha', 'Turnstile', 'FriendlyCaptcha', 'Javascript', 'Honeypot', 'Duplicate', 'Snaptcha'];

    /** Fields of several values kept as text, one line each. */
    private const AS_TEXT = ['Group', 'Repeater', 'Table', 'Categories', 'Entries', 'Tags', 'Users', 'Products', 'Variants', 'Calculations', 'Address'];

    public function handle(): string
    {
        return 'formie';
    }

    public function name(): string
    {
        return 'Formie';
    }

    public function isPresent(Source $source): bool
    {
        return $source->hasTable('formie_forms') && $source->hasTable('formie_submissions');
    }

    public function forms(Source $source): array
    {
        $forms = [];
        foreach ($this->formRows($source) as $row) {
            $forms[] = [
                'key' => (string)$row['uid'],
                'name' => $row['title'],
                'handle' => (string)$row['handle'],
                'submissions' => count($source->rows('formie_submissions', ['formId' => $row['id']], null)),
            ];
        }

        return $forms;
    }

    public function read(Source $source, string $key): ImportedForm
    {
        $this->startForm();
        $form = null;
        foreach ($this->formRows($source) as $row) {
            if ($row['uid'] === $key) {
                $form = $row;
            }
        }
        if ($form === null) {
            throw new \InvalidArgumentException("Formie has no form $key.");
        }
        $settings = self::json($form['settings']);
        $notes = [];

        // Pages, rows and fields, in their order.
        $fieldRows = [];
        foreach ($source->rows('formie_fields', [], 'id') as $field) {
            $fieldRows[(int)$field['id']] = $field;
        }
        $places = $source->rows('formie_form_fields', ['layoutId' => $form['layoutId']], 'sortOrder');
        $byRow = [];
        foreach ($places as $place) {
            $byRow[(int)$place['rowId']][] = $place;
        }
        $readers = [];
        $pages = [];
        $submitLabel = '';
        $conditional = false;
        foreach ($source->rows('formie_fieldlayout_pages', ['layoutId' => $form['layoutId']], 'sortOrder') as $page) {
            $pageSettings = self::json($page['settings']);
            $conditional = $conditional || !empty($pageSettings['enablePageConditions']) || !empty($pageSettings['enableNextButtonConditions']);
            $rows = [];
            foreach ($source->rows('formie_fieldlayout_rows', ['pageId' => $page['id']], 'sortOrder') as $row) {
                $fields = [];
                foreach ($byRow[(int)$row['id']] ?? [] as $place) {
                    $field = $fieldRows[(int)$place['fieldId']] ?? null;
                    if ($field === null) {
                        continue;
                    }
                    $fieldSettings = self::json($field['settings']) + self::json($place['settings']);
                    $conditional = $conditional || !empty($fieldSettings['enableConditions']);
                    foreach ($this->convert($field, $fieldSettings, $notes) as [$new, $reader]) {
                        $fields[] = $new;
                        if ($reader !== null) {
                            $readers[] = [(string)$place['uid'], $new, $reader];
                        }
                    }
                }
                if ($fields !== []) {
                    $rows[] = $fields;
                }
            }
            $pages[] = self::page((string)$page['label'], $rows);
            $submitLabel = (string)(self::json($page['settings'])['submitButtonLabel'] ?? $submitLabel);
        }

        $formSettings = [
            'submitLabel' => self::line($submitLabel, 100) ?: Craft::t('quick-forms', 'Send'),
            'retentionDays' => self::retention((string)$form['dataRetention'], (int)($form['dataRetentionValue'] ?? 0)),
        ];
        if ($form['dataRetention'] === 'forever') {
            $notes[] = Craft::t('quick-forms', 'Formie kept submissions for ever; Quick Forms keeps them for 10 years at most. Check “Keep answers for” in the form’s settings.');
        }
        $message = $this->references(self::richText($settings['successMessage'] ?? ''), $notes, Craft::t('quick-forms', 'The message after sending'));
        if ($message !== '') {
            $formSettings['successMessage'] = mb_substr($message, 0, 2000);
        }
        if (($settings['completionBehavior'] ?? '') === 'url' && is_string($settings['redirectUrl'] ?? null) && $settings['redirectUrl'] !== '') {
            $formSettings['afterSubmit'] = 'url';
            $formSettings['redirectUrl'] = $this->references($settings['redirectUrl'], $notes, Craft::t('quick-forms', 'The address after sending'));
        } elseif (($settings['completionBehavior'] ?? '') === 'url' && $form['redirectEntryId'] !== null) {
            $entry = $source->rows('elements', ['id' => $form['redirectEntryId']], null)[0] ?? null;
            if ($entry !== null) {
                $formSettings['afterSubmit'] = 'entry';
                $formSettings['redirectEntry'] = (string)$entry['uid'];
            }
        }
        if ($settings['collectIp'] ?? false) {
            $formSettings['storeIp'] = true;
            $notes[] = Craft::t('quick-forms', 'It keeps IP addresses, as Formie did. Turn that off in the form’s data and privacy settings if you don’t need them.');
        }

        $document = self::document($form['title'], (string)$form['handle'], $pages, $formSettings, []);
        foreach ($source->rows('formie_notifications', ['formId' => $form['id']]) as $row) {
            $where = Craft::t('quick-forms', 'Notification “{name}”', ['name' => $row['name']]);
            $conditional = $conditional || !empty($row['enableConditions']);
            if (($row['recipients'] ?? 'email') === 'conditions') {
                $notes[] = $where . ': ' . Craft::t('quick-forms', 'it chose its addresses by conditions; give it its addresses, or choose them by an answer.');
            }
            $notification = $this->notification([
                'name' => $row['name'],
                'enabled' => (bool)$row['enabled'],
                'to' => $this->references((string)$row['to'], $notes, $where),
                'replyTo' => $this->references((string)($row['replyTo'] ?? ''), $notes, $where),
                'fromName' => $this->references((string)($row['fromName'] ?? ''), $notes, $where),
                'fromEmail' => $this->references((string)($row['from'] ?? ''), $notes, $where),
                'subject' => $this->references((string)$row['subject'], $notes, $where),
                'body' => $this->references(self::richText($row['content']), $notes, $where),
                'attachFiles' => (bool)$row['attachFiles'],
            ], $document, $notes);
            if ($notification !== null) {
                $document['notifications'][] = $notification;
            }
        }
        if ($conditional) {
            $notes[] = Craft::t('quick-forms', 'It showed fields, pages or buttons, or sent notifications, only under conditions. Conditions aren’t imported: add them as rules in the builder.');
        }

        // Submissions: the trash, spam and unfinished ones are left out.
        $statuses = [];
        $described = [];
        foreach ($source->rows('formie_submission_statuses') as $status) {
            $statuses[(int)$status['id']] = (string)$status['handle'];
            $described[(string)$status['handle']] = ['name' => (string)$status['name'], 'color' => (string)$status['color']];
        }
        $left = ['spam' => 0, 'incomplete' => 0, 'trashed' => 0];
        $trashed = [];
        foreach ($source->batches('formie_submissions', ['formId' => $form['id']]) as $batch) {
            $ids = array_map(static fn(array $row): int => (int)$row['id'], $batch);
            foreach ($source->rows('elements', ['id' => $ids], null) as $element) {
                if ($element['dateDeleted'] !== null) {
                    $trashed[(int)$element['id']] = true;
                }
            }
            foreach ($batch as $row) {
                match (true) {
                    isset($trashed[(int)$row['id']]) => $left['trashed']++,
                    (bool)$row['isSpam'] => $left['spam']++,
                    (bool)$row['isIncomplete'] => $left['incomplete']++,
                    default => null,
                };
            }
        }
        $submissions = function() use ($source, $form, $readers, $statuses, $trashed): \Generator {
            foreach ($source->batches('formie_submissions', ['formId' => $form['id']]) as $batch) {
                $ids = array_map(static fn(array $row): int => (int)$row['id'], $batch);
                $sites = [];
                foreach ($source->rows('elements_sites', ['elementId' => $ids], 'id') as $site) {
                    $sites[(int)$site['elementId']] ??= (int)$site['siteId'];
                }
                foreach ($batch as $row) {
                    if (isset($trashed[(int)$row['id']]) || $row['isSpam'] || $row['isIncomplete']) {
                        continue;
                    }
                    $content = self::json($row['content']);
                    $values = [];
                    $files = [];
                    foreach ($readers as [$placeUid, $field, $reader]) {
                        $read = $reader($content[$placeUid] ?? null);
                        if ($field['type'] === 'file') {
                            $files[$field['handle']] = $read;
                        } elseif ($read !== null) {
                            $values[$field['handle']] = $read;
                        }
                    }
                    yield [
                        'key' => (string)$row['uid'],
                        'date' => (string)$row['dateCreated'],
                        'siteId' => $sites[(int)$row['id']] ?? null,
                        'status' => $statuses[(int)$row['statusId']] ?? null,
                        'ip' => $row['ipAddress'] ?: null,
                        'userId' => $row['userId'] !== null ? (int)$row['userId'] : null,
                        'values' => $values,
                        'files' => $files,
                    ];
                }
            }
        };

        return new ImportedForm($key, $document, $form['enabled'], $notes, $submissions(...), $left, $described);
    }

    /**
     * The forms, with their titles and whether they're on, leaving out the trash.
     *
     * @return list<array<string, mixed>>
     */
    private function formRows(Source $source): array
    {
        $forms = $source->rows('formie_forms');
        $ids = array_map(static fn(array $row): int => (int)$row['id'], $forms);
        $elements = [];
        foreach ($source->rows('elements', ['id' => $ids], null) as $element) {
            $elements[(int)$element['id']] = $element;
        }
        $titles = [];
        foreach ($source->rows('elements_sites', ['elementId' => $ids], 'id') as $site) {
            $titles[(int)$site['elementId']] ??= (string)$site['title'];
        }
        $kept = [];
        foreach ($forms as $row) {
            $element = $elements[(int)$row['id']] ?? null;
            if ($element === null || $element['dateDeleted'] !== null) {
                continue;
            }
            $row['title'] = $titles[(int)$row['id']] ?? (string)$row['handle'];
            $row['enabled'] = (bool)$element['enabled'];
            $kept[] = $row;
        }

        return $kept;
    }

    /**
     * A field as Quick Forms fields, each with what reads its answer from Formie's.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $settings
     * @param list<string> $notes
     * @return list<array{0: array<string, mixed>, 1: (\Closure(mixed): mixed)|null}>
     */
    private function convert(array $field, array $settings, array &$notes): array
    {
        $type = substr((string)$field['type'], (int)strrpos((string)$field['type'], '\\') + 1);
        $handle = (string)$field['handle'];
        $label = (string)$field['label'];
        $required = (bool)($settings['required'] ?? false);
        $instructions = self::richText($settings['instructions'] ?? '');
        $placeholder = self::line((string)($settings['placeholder'] ?? ''), 255);
        $string = static fn(mixed $value): ?string => is_scalar($value) && (string)$value !== '' ? (string)$value : null;
        $options = static fn(): array => self::options(array_map(static fn(array $option): array => [
            'label' => $option['label'] ?? '',
            'value' => $option['value'] ?? '',
            'selected' => (bool)($option['isDefault'] ?? $option['default'] ?? false),
        ], array_filter(is_array($settings['options'] ?? null) ? $settings['options'] : [], static fn($option): bool => is_array($option) && !($option['isOptgroup'] ?? false))));

        if (in_array($type, self::SKIP, true)) {
            if (!in_array($type, ['Section', 'Summary'], true)) {
                $notes[] = Craft::t('quick-forms', '“{label}” ({type}) isn’t imported; Quick Forms has its own.', ['label' => $label, 'type' => $type]);
            }

            return [];
        }
        $one = fn(string $newType, array $newSettings = [], ?\Closure $reader = null): array => [[
            $this->field($newType, $handle, $label, $newSettings, $required, $instructions),
            $reader ?? $string,
        ]];

        switch ($type) {
            case 'SingleLineText':
            case 'Email':
            case 'Number':
                $kind = ['SingleLineText' => 'text', 'Email' => 'email', 'Number' => 'number'][$type];
                $extra = $kind === 'number' ? array_filter(['min' => $settings['min'] ?? null, 'max' => $settings['max'] ?? null], static fn($value): bool => is_numeric($value)) : [];
                return $one($kind, ['placeholder' => $placeholder] + array_map('floatval', $extra));
            case 'MultiLineText':
                return $one('textarea', ['placeholder' => $placeholder]);
            case 'Phone':
                return $one('phone', ['placeholder' => $placeholder], static fn(mixed $value): ?string => is_array($value) ? ($string($value['number'] ?? null)) : $string($value));
            case 'Hidden':
                return $one('hidden');
            case 'Dropdown':
            case 'Radio':
            case 'Checkboxes':
                $many = $type === 'Checkboxes' || ($type === 'Dropdown' && ($settings['multi'] ?? false));
                $choices = $options();
                if ($choices === []) {
                    $notes[] = Craft::t('quick-forms', '“{label}” took its choices from elsewhere, so it’s a text field now.', ['label' => $label]);
                    return $one('text');
                }
                return $one($many ? 'checkboxes' : ($type === 'Radio' ? 'radios' : 'dropdown'), ['options' => $choices], $many
                    ? static fn(mixed $value): ?array => is_array($value) ? array_values(array_map('strval', array_filter($value, 'is_scalar'))) : ($string($value) !== null ? [(string)$value] : null)
                    : null);
            case 'Agree':
                $text = self::richText($settings['description'] ?? '') ?: $label;
                return $one('consent', ['text' => mb_substr($text, 0, 2000)], static fn(mixed $value): bool => in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true) || ($value !== null && $value === ($settings['checkedValue'] ?? null)));
            case 'Date':
                if (($settings['includeTime'] ?? false) || ($settings['collectMode'] ?? '') === 'time') {
                    $notes[] = Craft::t('quick-forms', '“{label}” took a time too; Quick Forms keeps the date.', ['label' => $label]);
                }
                return $one('date', [], static function(mixed $value): ?string {
                    if (is_array($value) && isset($value['year'], $value['month'], $value['day'])) {
                        return checkdate((int)$value['month'], (int)$value['day'], (int)$value['year']) ? sprintf('%04d-%02d-%02d', $value['year'], $value['month'], $value['day']) : null;
                    }
                    if (is_array($value) && isset($value['date'])) {
                        $value = $value['date'];
                    }
                    return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value, $match) ? $match[0] : null;
                });
            case 'FileUpload':
                $kinds = ($settings['restrictFiles'] ?? false) && is_array($settings['allowedKinds'] ?? null) ? $settings['allowedKinds'] : [];
                $fileSettings = ['maxFiles' => max(1, min(20, (int)($settings['maxFiles'] ?? 1) ?: 1))];
                if (is_numeric($settings['maxFileSize'] ?? null) && (float)$settings['maxFileSize'] > 0) {
                    $fileSettings['maxSize'] = min(2048.0, (float)$settings['maxFileSize']);
                }
                if ($kinds !== [] && ($extensions = self::extensionsOf($kinds)) !== '') {
                    $fileSettings['extensions'] = $extensions;
                }
                return $one('file', $fileSettings, static fn(mixed $value): array => array_values(array_map('intval', array_filter(is_array($value) ? $value : [], 'is_numeric'))));
            case 'Name':
                if (!($settings['useMultipleFields'] ?? false)) {
                    return $one('text', ['placeholder' => $placeholder, 'autocomplete' => 'name']);
                }
                $parts = [];
                foreach (['prefix' => 'Prefix', 'firstName' => 'First name', 'middleName' => 'Middle name', 'lastName' => 'Last name'] as $part => $partLabel) {
                    if (!($settings[$part . 'Enabled'] ?? in_array($part, ['firstName', 'lastName'], true))) {
                        continue;
                    }
                    $new = $this->field('text', $handle . ucfirst($part), (string)($settings[$part . 'Label'] ?? $partLabel), [], (bool)($settings[$part . 'Required'] ?? $required));
                    $parts[] = [$new, static fn(mixed $value): ?string => is_array($value) ? $string($value[$part] ?? null) : null];
                }
                return $parts;
            case 'Heading':
                return [[$this->field('heading', $handle, $label, ['level' => max(2, min(4, (int)substr((string)($settings['headingSize'] ?? 'h2'), 1)))]), null]];
            case 'Html':
                $notes[] = Craft::t('quick-forms', '“{label}” had HTML; it’s plain text now.', ['label' => $label]);
                return [[$this->field('paragraph', $handle, $label, ['text' => mb_substr(self::htmlText((string)($settings['htmlContent'] ?? '')), 0, 10000)]), null]];
        }

        // Anything else keeps its answers as text.
        $notes[] = in_array($type, self::AS_TEXT, true)
            ? Craft::t('quick-forms', '“{label}” ({type}) is a text field now, with its answers as text.', ['label' => $label, 'type' => $type])
            : Craft::t('quick-forms', '“{label}” is a field Quick Forms doesn’t know ({type}); it’s a text field now.', ['label' => $label, 'type' => $type]);

        return $one('textarea', [], static fn(mixed $value): ?string => self::flatten($value));
    }

    /**
     * Formie's references in a text, as Quick Forms placeholders. Twig goes into the notes.
     *
     * @param list<string> $notes
     */
    private function references(string $text, array &$notes, string $where): string
    {
        $map = [
            'form:name' => '{form.name}', 'formName' => '{form.name}', 'form:handle' => '{form.handle}',
            'allFields' => '{allAnswers}', 'allContentFields' => '{allAnswers}', 'allVisibleFields' => '{allAnswers}',
            'submission:id' => '{submission.id}', 'submission:uid' => '{submission.uid}',
            'submission:date' => '{submission.date}', 'submission:dateCreated' => '{submission.date}',
            'submission:cpEditUrl' => '{submission.url}', 'submission:url' => '{submission.url}',
            'site:name' => '{site.name}', 'siteName' => '{site.name}', 'systemName' => '{site.name}',
            'site:url' => '{site.url}', 'siteUrl' => '{site.url}',
            'systemEmail' => '', 'system:email' => '', 'site:email' => '',
        ];
        $text = preg_replace_callback('/\{(field[:.]([A-Za-z0-9_]+)(?:[.:][A-Za-z0-9_]+)*|[A-Za-z][A-Za-z0-9_]*(?::[A-Za-z0-9_]+)?)\}/', function(array $match) use ($map): string {
            if (isset($match[2], $this->handles[$match[2]])) {
                return '{field:' . $this->handles[$match[2]] . '}';
            }

            return $map[$match[1]] ?? $match[0];
        }, $text) ?? $text;

        return str_contains($text, '{{') || str_contains($text, '{%') ? $this->twig($text, $where, $notes) : $text;
    }

    /** Days to keep submissions, from Formie's setting. */
    private static function retention(string $unit, int $value): int
    {
        $days = match ($unit) {
            'days' => $value,
            'weeks' => $value * 7,
            'months' => $value * 31,
            'years' => $value * 366,
            'minutes', 'hours' => 1,
            default => 3650,
        };

        return max(1, min(3650, $days));
    }

    /** An answer of several values as text, one value a line. */
    private static function flatten(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (is_scalar($value)) {
            return (string)$value;
        }
        $lines = [];
        array_walk_recursive($value, static function($item, $key) use (&$lines): void {
            if ($item !== null && $item !== '' && is_scalar($item)) {
                $lines[] = is_string($key) ? "$key: $item" : (string)$item;
            }
        });

        return $lines !== [] ? implode("\n", $lines) : null;
    }
}
