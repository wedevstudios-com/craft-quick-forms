<?php

namespace wedevstudios\quickforms\importers;

use Craft;

/**
 * Wheel Form (xpertbot/craft-wheelform): forms with their fields, the email each form sends, and entries with their
 * files. Each form is one page; its email goes to the form's address.
 */
final class WheelForm extends Importer
{
    public function handle(): string
    {
        return 'wheelform';
    }

    public function name(): string
    {
        return 'Wheel Form';
    }

    public function isPresent(Source $source): bool
    {
        return $source->hasTable('wheelform_forms') && $source->hasTable('wheelform_messages');
    }

    public function forms(Source $source): array
    {
        $forms = [];
        foreach ($source->rows('wheelform_forms') as $row) {
            $forms[] = [
                'key' => (string)$row['uid'],
                'name' => (string)$row['name'],
                'handle' => $this->newHandle((string)$row['name']),
                'submissions' => count($source->rows('wheelform_messages', ['form_id' => $row['id']], null)),
            ];
        }
        $this->startForm();

        return $forms;
    }

    public function read(Source $source, string $key): ImportedForm
    {
        $form = $source->rows('wheelform_forms', ['uid' => $key], null)[0] ?? throw new \InvalidArgumentException("Wheel Form has no form $key.");
        $this->startForm();
        $handle = $this->newHandle((string)$form['name']);
        $this->startForm();
        $notes = [];
        $fields = [];
        $readers = [];
        foreach ($source->rows('wheelform_form_fields', ['form_id' => $form['id']], 'order') as $row) {
            if (!(int)$row['active']) {
                $notes[] = Craft::t('quick-forms', '“{label}” was turned off, so it isn’t imported.', ['label' => $row['name']]);
                continue;
            }
            $converted = $this->convert($row, self::json($row['options']), $notes);
            $fields[] = [$converted[0]];
            if ($converted[1] !== null) {
                $readers[(int)$row['id']] = $converted;
            }
        }
        $document = self::document((string)$form['name'], $handle, [self::page('', $fields)], ['retentionDays' => 3650], []);
        $notes[] = Craft::t('quick-forms', 'Quick Forms keeps submissions for 10 years at most. Check “Keep answers for” in the form’s settings.');
        if (!(int)$form['save_entry']) {
            $document['settings']['storeData'] = false;
        }
        if (trim((string)$form['to_email']) !== '') {
            if ((int)$form['send_email']) {
                $notes[] = Craft::t('quick-forms', 'Its email lists all the answers; Wheel Form’s email template isn’t imported.');
            }
            $notification = $this->notification([
                'name' => Craft::t('quick-forms', 'Email to the team'),
                'enabled' => (bool)(int)$form['send_email'],
                'to' => (string)$form['to_email'],
                'subject' => Craft::t('quick-forms', 'New answers to {name}', ['name' => '{form.name}']),
                'body' => '{allAnswers}',
            ], $document, $notes);
            if ($notification !== null) {
                $document['notifications'][] = $notification;
            }
        }

        $submissions = function() use ($source, $form, $readers): \Generator {
            foreach ($source->batches('wheelform_messages', ['form_id' => $form['id']]) as $batch) {
                $ids = array_map(static fn(array $row): int => (int)$row['id'], $batch);
                $byMessage = [];
                foreach ($source->rows('wheelform_message_values', ['message_id' => $ids]) as $value) {
                    $byMessage[(int)$value['message_id']][(int)$value['field_id']] = $value['value'];
                }
                foreach ($batch as $row) {
                    $values = [];
                    $files = [];
                    foreach ($readers as $fieldId => [$field, $reader]) {
                        $read = $reader($byMessage[(int)$row['id']][$fieldId] ?? null);
                        if ($field['type'] === 'file') {
                            $files[$field['handle']] = $read;
                        } elseif ($read !== null) {
                            $values[$field['handle']] = $read;
                        }
                    }
                    yield [
                        'key' => (string)$row['uid'],
                        'date' => (string)$row['dateCreated'],
                        'siteId' => $form['site_id'] !== null ? (int)$form['site_id'] : null,
                        'status' => null,
                        'ip' => null,
                        'userId' => null,
                        'values' => $values,
                        'files' => $files,
                    ];
                }
            }
        };

        return new ImportedForm($key, $document, (bool)(int)$form['active'], $notes, $submissions(...));
    }

    /**
     * A field, with what reads its answer, or null for a field that isn't imported.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $options
     * @param list<string> $notes
     * @return array{0: array<string, mixed>, 1: (\Closure(mixed): mixed)|null}
     */
    private function convert(array $row, array $options, array &$notes): array
    {
        $handle = (string)$row['name'];
        $label = trim((string)($options['label'] ?? '')) ?: ucfirst(str_replace('_', ' ', $handle));
        $required = (bool)(int)$row['required'];
        $string = static fn(mixed $value): ?string => is_scalar($value) && (string)$value !== '' ? (string)$value : null;
        $make = fn(string $type, array $settings = []): array => $this->field($type, $handle, $label, $settings, $required);
        $items = is_array($options['items'] ?? null) ? $options['items'] : [];
        $choices = self::options(array_map(static fn($item): array => ['label' => (string)$item, 'value' => (string)$item], array_filter($items, 'is_scalar')));
        $list = static function(mixed $value): ?array {
            if (!is_string($value) || trim($value) === '') {
                return null;
            }
            $decoded = json_decode($value, true);

            return is_array($decoded) ? array_values(array_map('strval', $decoded)) : array_values(array_filter(array_map('trim', explode(',', $value)), static fn(string $part): bool => $part !== ''));
        };

        switch ((string)$row['type']) {
            case 'text':
                return [$make('text'), $string];
            case 'textarea':
                return [$make('textarea'), $string];
            case 'email':
                return [$make('email'), $string];
            case 'number':
                return [$make('number'), $string];
            case 'tel':
                return [$make('phone'), $string];
            case 'hidden':
                return [$make('hidden'), $string];
            case 'date':
                return [$make('date'), static fn(mixed $value): ?string => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value, $match) ? $match[0] : null];
            case 'time':
                return [$make('text'), $string];
            case 'select':
            case 'radio':
            case 'checkbox':
                $many = $row['type'] === 'checkbox' || ($options['multiple'] ?? false);
                if ($choices === []) {
                    return [$make('text'), $string];
                }
                return [$make($many ? 'checkboxes' : ($row['type'] === 'radio' ? 'radios' : 'dropdown'), ['options' => $choices]), $many ? $list : $string];
            case 'consent':
                return [$make('consent', ['text' => mb_substr(trim((string)($options['consent_message'] ?? '')) ?: $label, 0, 2000)]), static fn(mixed $value): bool => in_array($value, ['on', '1', 'yes', 'true'], true)];
            case 'file':
                return [$make('file'), static function(mixed $value): array {
                    $decoded = is_string($value) ? json_decode($value, true) : null;

                    return is_array($decoded) && is_numeric($decoded['assetId'] ?? null) ? [(int)$decoded['assetId']] : [];
                }];
            case 'html':
                return [$this->field('paragraph', $handle, $label, ['text' => mb_substr(self::htmlText((string)($options['content'] ?? '')), 0, 10000)]), null];
        }
        $notes[] = Craft::t('quick-forms', '“{label}” is a field Quick Forms doesn’t know ({type}); it’s a text field now.', ['label' => $label, 'type' => $row['type']]);

        return [$make('textarea'), $string];
    }
}
