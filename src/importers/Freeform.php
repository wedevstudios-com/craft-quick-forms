<?php

namespace wedevstudios\quickforms\importers;

use Craft;

/**
 * Freeform 5 (solspace/craft-freeform): forms with their pages and rows, email notifications with templates kept in
 * the database, and submissions with their files. Answers are in a table of each form's own,
 * `freeform_submissions_<handle>_<form ID>`, a column per field named `<handle>_<field ID>`.
 */
final class Freeform extends Importer
{
    /** Fields that hold nothing to keep, or that Quick Forms does in its own way. */
    private const SKIP = ['ConfirmationField', 'PasswordField', 'SignatureField', 'StripeField', 'CreditCardDetailsField', 'RecaptchaField', 'CaptchaField', 'SubmitField', 'PageBreakField'];

    public function handle(): string
    {
        return 'freeform';
    }

    public function name(): string
    {
        return 'Freeform';
    }

    public function isPresent(Source $source): bool
    {
        return $source->hasTable('freeform_forms') && $source->hasTable('freeform_submissions');
    }

    public function forms(Source $source): array
    {
        $forms = [];
        foreach ($source->rows('freeform_forms') as $row) {
            if ($row['dateTrashed'] ?? null) {
                continue;
            }
            $forms[] = [
                'key' => (string)$row['uid'],
                'name' => (string)$row['name'],
                'handle' => (string)$row['handle'],
                'submissions' => count($source->rows('freeform_submissions', ['formId' => $row['id']], null)),
            ];
        }

        return $forms;
    }

    public function read(Source $source, string $key): ImportedForm
    {
        $this->startForm();
        $form = $source->rows('freeform_forms', ['uid' => $key], null)[0] ?? throw new \InvalidArgumentException("Freeform has no form $key.");
        $metadata = self::json($form['metadata']);
        $general = is_array($metadata['general'] ?? null) ? $metadata['general'] : [];
        $behavior = is_array($metadata['behavior'] ?? null) ? $metadata['behavior'] : [];
        $notes = [];

        $fieldsByRow = [];
        foreach ($source->rows('freeform_forms_fields', ['formId' => $form['id']], 'order') as $field) {
            $fieldsByRow[(int)$field['rowId']][] = $field;
        }
        $columns = [];
        $pages = [];
        $submitLabel = '';
        foreach ($source->rows('freeform_forms_pages', ['formId' => $form['id']], 'order') as $page) {
            $rows = [];
            foreach ($source->rows('freeform_forms_rows', ['layoutId' => $page['layoutId']], 'order') as $row) {
                $fields = [];
                foreach ($fieldsByRow[(int)$row['id']] ?? [] as $field) {
                    $converted = $this->convert($field, self::json($field['metadata']), $notes);
                    if ($converted !== null) {
                        $fields[] = $converted[0];
                        if ($converted[1] !== null) {
                            $columns[(int)$field['id']] = [$converted[0], $converted[1]];
                        }
                    }
                }
                if ($fields !== []) {
                    $rows[] = $fields;
                }
            }
            $pages[] = self::page((string)$page['label'], $rows);
            $submitLabel = (string)(self::json($page['metadata'])['buttons']['submitLabel'] ?? $submitLabel);
        }

        $settings = ['submitLabel' => self::line($submitLabel, 100) ?: Craft::t('quick-forms', 'Send'), 'retentionDays' => 3650];
        $notes[] = Craft::t('quick-forms', 'Quick Forms keeps submissions for 10 years at most. Check “Keep answers for” in the form’s settings.');
        $message = trim((string)($behavior['successMessage'] ?? ''));
        if ($message !== '') {
            $settings['successMessage'] = mb_substr($this->twig($message, Craft::t('quick-forms', 'The message after sending'), $notes), 0, 2000);
        }
        if (($behavior['successBehavior'] ?? '') === 'redirect-return-url' && trim((string)($behavior['returnUrl'] ?? '')) !== '') {
            $url = (string)$behavior['returnUrl'];
            if (str_contains($url, '{{') || str_contains($url, '{%')) {
                $notes[] = Craft::t('quick-forms', 'The address after sending was Twig, so the form shows its message instead: {code}', ['code' => mb_substr($url, 0, 200)]);
            } else {
                $settings['afterSubmit'] = 'url';
                $settings['redirectUrl'] = mb_substr($url, 0, 2000);
            }
        } elseif (($behavior['successBehavior'] ?? '') === 'load-success-template') {
            $notes[] = Craft::t('quick-forms', 'It showed a success template; the form shows its message instead.');
        }
        if (!($general['storeData'] ?? true)) {
            $settings['storeData'] = false;
        }
        if ($general['collectIpAddresses'] ?? false) {
            $settings['storeIp'] = true;
            $notes[] = Craft::t('quick-forms', 'It keeps IP addresses, as Freeform did. Turn that off in the form’s data and privacy settings if you don’t need them.');
        }

        $document = self::document((string)$form['name'], (string)$form['handle'], $pages, $settings, []);
        $fieldHandles = [];
        foreach ($source->rows('freeform_forms_fields', ['formId' => $form['id']]) as $field) {
            $fieldHandles[(string)$field['uid']] = (string)(self::json($field['metadata'])['handle'] ?? '');
        }
        foreach ($source->rows('freeform_forms_notifications', ['formId' => $form['id']]) as $row) {
            $notification = $this->notificationFrom($source, $row, $fieldHandles, $document, $notes);
            if ($notification !== null) {
                $document['notifications'][] = $notification;
            }
        }
        if ($this->hasRules($source, (int)$form['id'])) {
            $notes[] = Craft::t('quick-forms', 'It showed fields, pages or buttons, or sent notifications, only under conditions. Conditions aren’t imported: add them as rules in the builder.');
        }

        // Submissions: the trash and spam are left out.
        $table = null;
        foreach ($source->tables('freeform_submissions_') as $name) {
            if (preg_match('/_' . (int)$form['id'] . '$/', $name) === 1) {
                $table = $name;
            }
        }
        $statuses = [];
        $described = [];
        foreach ($source->rows('freeform_statuses') as $status) {
            $statuses[(int)$status['id']] = (string)$status['handle'];
            $described[(string)$status['handle']] = ['name' => (string)$status['name'], 'color' => (string)$status['color']];
        }
        $left = ['spam' => 0, 'incomplete' => 0, 'trashed' => 0];
        $trashed = [];
        foreach ($source->batches('freeform_submissions', ['formId' => $form['id']]) as $batch) {
            $ids = array_map(static fn(array $row): int => (int)$row['id'], $batch);
            foreach ($source->rows('elements', ['id' => $ids], null) as $element) {
                if ($element['dateDeleted'] !== null) {
                    $trashed[(int)$element['id']] = true;
                }
            }
            foreach ($batch as $row) {
                if (isset($trashed[(int)$row['id']])) {
                    $left['trashed']++;
                } elseif ($row['isSpam']) {
                    $left['spam']++;
                }
            }
        }
        if ($table === null) {
            $notes[] = Craft::t('quick-forms', 'Its table of answers is missing, so no submissions are imported.');
        }
        $submissions = function() use ($source, $form, $table, $columns, $statuses, $trashed): \Generator {
            if ($table === null) {
                return;
            }
            foreach ($source->batches('freeform_submissions', ['formId' => $form['id']]) as $batch) {
                $ids = array_map(static fn(array $row): int => (int)$row['id'], $batch);
                $answers = [];
                foreach ($source->rows($table, ['id' => $ids], null) as $row) {
                    $answers[(int)$row['id']] = $row;
                }
                $sites = [];
                foreach ($source->rows('elements_sites', ['elementId' => $ids], 'id') as $site) {
                    $sites[(int)$site['elementId']] ??= (int)$site['siteId'];
                }
                foreach ($batch as $row) {
                    if (isset($trashed[(int)$row['id']]) || $row['isSpam']) {
                        continue;
                    }
                    $values = [];
                    $files = [];
                    foreach ($answers[(int)$row['id']] ?? [] as $column => $value) {
                        if (!preg_match('/_(\d+)$/', (string)$column, $match) || !isset($columns[(int)$match[1]])) {
                            continue;
                        }
                        [$field, $reader] = $columns[(int)$match[1]];
                        $read = $reader($value);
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
                        'ip' => $row['ip'] ?: null,
                        'userId' => $row['userId'] !== null ? (int)$row['userId'] : null,
                        'values' => $values,
                        'files' => $files,
                    ];
                }
            }
        };

        return new ImportedForm($key, $document, !($form['dateArchived'] ?? null), $notes, $submissions(...), $left, $described);
    }

    /**
     * A field, with what reads its answer from Freeform's column, or null for a field that isn't imported.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $meta
     * @param list<string> $notes
     * @return array{0: array<string, mixed>, 1: (\Closure(mixed): mixed)|null}|null
     */
    private function convert(array $field, array $meta, array &$notes): ?array
    {
        $type = substr((string)$field['type'], (int)strrpos((string)$field['type'], '\\') + 1);
        $handle = (string)($meta['handle'] ?? '');
        $label = (string)($meta['label'] ?? $handle);
        $required = (bool)($meta['required'] ?? false);
        $instructions = (string)($meta['instructions'] ?? '');
        $placeholder = self::line((string)($meta['placeholder'] ?? ''), 255);
        $string = static fn(mixed $value): ?string => is_scalar($value) && (string)$value !== '' ? (string)$value : null;
        $list = static function(mixed $value) use ($string): ?array {
            $decoded = is_string($value) ? json_decode($value, true) : $value;
            if (is_array($decoded)) {
                return array_values(array_map('strval', array_filter($decoded, 'is_scalar')));
            }

            return $string($value) !== null ? [(string)$value] : null;
        };
        $make = fn(string $newType, array $settings = []): array => $this->field($newType, $handle, $label, $settings, $required, $instructions);
        if (in_array($type, self::SKIP, true)) {
            $notes[] = Craft::t('quick-forms', '“{label}” ({type}) isn’t imported; Quick Forms has its own.', ['label' => $label, 'type' => $type]);

            return null;
        }
        if ($meta['encrypted'] ?? false) {
            $notes[] = Craft::t('quick-forms', 'Freeform encrypted “{label}”; its answers stay encrypted text. Turn on encryption for it in Quick Forms if it needs it.', ['label' => $label]);
        }
        $options = static fn(): array => self::options(array_map(static fn(array $option): array => [
            'label' => $option['label'] ?? '',
            'value' => $option['value'] ?? '',
        ], array_filter(is_array($meta['optionConfiguration']['options'] ?? null) ? $meta['optionConfiguration']['options'] : [], static fn($option): bool => is_array($option) && !($option['optgroup'] ?? false))));

        switch ($type) {
            case 'TextField':
            case 'RegexField':
                return [$make('text', ['placeholder' => $placeholder]), $string];
            case 'TextareaField':
                return [$make('textarea', ['placeholder' => $placeholder]), $string];
            case 'EmailField':
                return [$make('email', ['placeholder' => $placeholder]), static fn(mixed $value): ?string => is_string($value) && str_starts_with($value, '[') ? ($list($value)[0] ?? null) : $string($value)];
            case 'PhoneField':
                return [$make('phone', ['placeholder' => $placeholder]), $string];
            case 'WebsiteField':
                return [$make('website', ['placeholder' => $placeholder]), $string];
            case 'NumberField':
                [$min, $max] = is_array($meta['minMaxValues'] ?? null) ? $meta['minMaxValues'] + [null, null] : [null, null];
                return [$make('number', array_map('floatval', array_filter(['min' => $min, 'max' => $max], 'is_numeric')) + ['placeholder' => $placeholder]), $string];
            case 'HiddenField':
            case 'InvisibleField':
                return [$make('hidden'), $string];
            case 'DropdownField':
            case 'RadiosField':
            case 'CheckboxesField':
            case 'MultipleSelectField':
                $many = in_array($type, ['CheckboxesField', 'MultipleSelectField'], true);
                $choices = $options();
                if ($choices === []) {
                    $notes[] = Craft::t('quick-forms', '“{label}” took its choices from elsewhere, so it’s a text field now.', ['label' => $label]);
                    return [$make('text'), static fn(mixed $value): ?string => $many ? (($items = $list($value)) ? implode(', ', $items) : null) : $string($value)];
                }
                return [$make($many ? 'checkboxes' : ($type === 'RadiosField' ? 'radios' : 'dropdown'), ['options' => $choices]), $many ? $list : $string];
            case 'CheckboxField':
                return [$make('consent', ['text' => mb_substr($label, 0, 2000)]), static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== '0'];
            case 'DatetimeField':
                if (($meta['dateTimeType'] ?? 'date') === 'time') {
                    return [$make('text'), $string];
                }
                if (($meta['dateTimeType'] ?? 'date') === 'both') {
                    $notes[] = Craft::t('quick-forms', '“{label}” took a time too; Quick Forms keeps the date.', ['label' => $label]);
                }
                return [$make('date'), static fn(mixed $value): ?string => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value, $match) ? $match[0] : null];
            case 'RatingField':
            case 'OpinionScaleField':
                $to = max(2, min(10, (int)($meta['maxValue'] ?? 5)));
                return [$make('scale', ['from' => 1, 'to' => $to, 'style' => $type === 'RatingField' ? 'stars' : 'numbers']), $string];
            case 'FileUploadField':
            case 'FileDragAndDropField':
                $settings = ['maxFiles' => max(1, min(20, (int)($meta['fileCount'] ?? 1) ?: 1))];
                if (is_numeric($meta['maxFileSizeKB'] ?? null) && (float)$meta['maxFileSizeKB'] > 0) {
                    $settings['maxSize'] = max(0.1, min(2048.0, round((float)$meta['maxFileSizeKB'] / 1024, 1)));
                }
                if (is_array($meta['fileKinds'] ?? null) && ($extensions = self::extensionsOf($meta['fileKinds'])) !== '') {
                    $settings['extensions'] = $extensions;
                }
                return [$make('file', $settings), static fn(mixed $value): array => array_values(array_map('intval', array_filter($list($value) ?? [], 'is_numeric')))];
            case 'HtmlField':
            case 'RichTextField':
                $notes[] = Craft::t('quick-forms', '“{label}” had HTML; it’s plain text now.', ['label' => $label]);
                return [$this->field('paragraph', $handle, $label, ['text' => mb_substr(self::htmlText((string)($meta['content'] ?? $meta['value'] ?? '')), 0, 10000)]), null];
        }
        $notes[] = Craft::t('quick-forms', '“{label}” is a field Quick Forms doesn’t know ({type}); it’s a text field now.', ['label' => $label, 'type' => $type]);

        return [$make('textarea'), static function(mixed $value) use ($list, $string): ?string {
            $items = is_string($value) && str_starts_with($value, '[') ? $list($value) : null;

            return $items !== null ? implode("\n", $items) : $string($value);
        }];
    }

    /**
     * A notification from Freeform's, with its template's texts.
     *
     * @param array<string, mixed> $row
     * @param array<string, string> $fieldHandles Freeform's field handles by their UIDs
     * @param array<string, mixed> $document
     * @param list<string> $notes
     * @return array<string, mixed>|null
     */
    private function notificationFrom(Source $source, array $row, array $fieldHandles, array $document, array &$notes): ?array
    {
        $meta = self::json($row['metadata']);
        $type = substr((string)$row['class'], (int)strrpos((string)$row['class'], '\\') + 1);
        $name = (string)($meta['name'] ?? $type);
        $where = Craft::t('quick-forms', 'Notification “{name}”', ['name' => $name]);
        $to = '';
        if ($type === 'Admin') {
            $to = implode(', ', array_filter(array_map(static fn($recipient): string => is_array($recipient) ? (string)($recipient['email'] ?? '') : (string)$recipient, is_array($meta['recipients'] ?? null) ? $meta['recipients'] : [])));
        } elseif ($type === 'EmailField') {
            $handle = $fieldHandles[(string)($meta['field'] ?? '')] ?? '';
            $to = isset($this->handles[$handle]) ? '{field:' . $this->handles[$handle] . '}' : '';
        } else {
            $notes[] = $where . ': ' . Craft::t('quick-forms', 'it chose its addresses by conditions or by an answer; give it its addresses, or choose them by an answer.');
            $to = implode(', ', array_filter(array_map(static fn($recipient): string => is_array($recipient) ? (string)($recipient['email'] ?? '') : '', is_array($meta['recipients'] ?? null) ? $meta['recipients'] : [])));
        }
        $template = $meta['template'] ?? null;
        $texts = ['subject' => '', 'body' => '', 'fromName' => '', 'fromEmail' => '', 'replyTo' => '', 'attachFiles' => false];
        if (is_numeric($template)) {
            $record = $source->rows('freeform_notification_templates', ['id' => (int)$template], null)[0] ?? null;
            if ($record !== null) {
                $body = !($record['autoText'] ?? true) && trim((string)$record['bodyText']) !== '' ? (string)$record['bodyText'] : self::htmlText((string)$record['bodyHtml']);
                $texts = [
                    'subject' => (string)$record['subject'],
                    'body' => $body,
                    'fromName' => (string)$record['fromName'],
                    'fromEmail' => (string)$record['fromEmail'],
                    'replyTo' => (string)($record['replyToEmail'] ?? ''),
                    'attachFiles' => (bool)($record['includeAttachments'] ?? false),
                ];
            }
        } elseif (is_string($template) && $template !== '') {
            $notes[] = $where . ': ' . Craft::t('quick-forms', 'its template was the file {file}, which isn’t imported; the email lists all the answers. Write its message in the notification.', ['file' => $template]);
        }
        foreach (['subject', 'body', 'fromName', 'fromEmail', 'replyTo'] as $key) {
            $texts[$key] = $this->twig($texts[$key], $where, $notes, ['general.systemEmail' => '', 'craft.app.systemEmail' => '']);
        }

        return $this->notification([
            'name' => $name,
            'enabled' => (bool)($meta['enabled'] ?? $row['enabled'] ?? true),
            'to' => $to,
        ] + $texts, $document, $notes);
    }
    /**
     * Whether Freeform 5 had rules for the form: fields or pages shown, buttons, sending the form, or notifications.
     */
    private function hasRules(Source $source, int $formId): bool
    {
        if (!$source->hasTable('freeform_rules')) {
            return false;
        }
        $fields = array_map(static fn(array $row): int => (int)$row['id'], $source->rows('freeform_forms_fields', ['formId' => $formId], null));
        $pages = array_map(static fn(array $row): int => (int)$row['id'], $source->rows('freeform_forms_pages', ['formId' => $formId], null));
        $notifications = array_map(static fn(array $row): int => (int)$row['id'], $source->rows('freeform_forms_notifications', ['formId' => $formId], null));
        $checks = [
            ['freeform_rules_fields', 'fieldId', $fields],
            ['freeform_rules_pages', 'pageId', $pages],
            ['freeform_rules_buttons', 'pageId', $pages],
            ['freeform_rules_notifications', 'notificationId', $notifications],
            ['freeform_rules_submit_form', 'formId', [$formId]],
        ];
        foreach ($checks as [$table, $column, $ids]) {
            if ($ids !== [] && $source->hasTable($table) && $source->rows($table, [$column => $ids], null) !== []) {
                return true;
            }
        }

        return false;
    }
}
