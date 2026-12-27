<?php

namespace wedevstudios\quickforms\ai;

use Craft;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\errors\AiException;
use wedevstudios\quickforms\Plugin;

/**
 * A form as AI reads and writes it: pages of fields with their labels, instructions and choices. The plugin turns
 * an outline into a form document itself, so what comes back can only be a form that the plugin would make: AI
 * never writes settings, rules, notifications or integrations, which stay as they are.
 */
final class Outline
{
    /** The field types an outline describes. */
    public const TYPES = [
        'text', 'textarea', 'email', 'number', 'phone', 'website', 'date',
        'dropdown', 'radios', 'checkboxes', 'scale', 'consent', 'heading', 'paragraph',
    ];

    /** A field an outline doesn't describe, which stays as it is. */
    public const OTHER = 'other';

    private const CHOICES = ['dropdown', 'radios', 'checkboxes'];
    private const TEXTS = ['consent', 'paragraph'];
    private const MAX_PAGES = 20;
    private const MAX_FIELDS = 200;
    private const MAX_OPTIONS = 100;

    /**
     * The shape of an outline, as a JSON Schema whose properties are all required.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $object = static fn(array $properties): array => [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
        $field = $object([
            'type' => ['type' => 'string', 'enum' => [...self::TYPES, self::OTHER]],
            'handle' => ['type' => 'string'],
            'label' => ['type' => 'string'],
            'required' => ['type' => 'boolean'],
            'instructions' => ['type' => 'string'],
            'options' => ['type' => 'array', 'items' => ['type' => 'string']],
            'text' => ['type' => 'string'],
        ]);

        return $object([
            'name' => ['type' => 'string'],
            'pages' => ['type' => 'array', 'items' => $object([
                'label' => ['type' => 'string'],
                'fields' => ['type' => 'array', 'items' => $field],
            ])],
            'note' => ['type' => 'string'],
        ]);
    }

    /**
     * What the instructions say about outlines, for every question that answers with one.
     */
    public static function rules(): string
    {
        return implode("\n", [
            'Answer with an outline of the form: its name, and its pages with their fields in order.',
            'Field types: text (one line), textarea (several lines), email, number, phone, website, date, dropdown, radios (one choice), checkboxes (several choices), scale (a rating from 1 to 5), consent (a box to tick, with its text in "text"), heading (a title between fields, its words in "label"), paragraph (words between fields, in "text").',
            'Fields of type "other" are fields the outline can’t describe. Keep each of them, with the same handle, unless asked to remove it.',
            'Handles are camelCase, start with a letter, and use only letters and digits. Keep the handle of every field you keep.',
            '"options" lists the choices of dropdown, radios and checkboxes fields; leave it empty for the others. "text" is only for consent and paragraph fields.',
            'Ask for what the form needs and nothing more. Use one page unless the form is long.',
            'Write the labels, instructions and choices in the language of the request.',
            '"note" says in one or two plain sentences what you did, or why you couldn’t.',
        ]);
    }

    /**
     * A document's outline, for a question about changing it.
     *
     * @param array<string, mixed> $document A normalised document
     * @return array{name: string, pages: list<array{label: string, fields: list<array<string, mixed>>}>}
     */
    public static function of(array $document): array
    {
        $pages = [];
        foreach ($document['pages'] as $page) {
            $fields = [];
            foreach ($page['rows'] as $row) {
                foreach ($row['fields'] as $field) {
                    $known = in_array($field['type'], self::TYPES, true);
                    $fields[] = [
                        'type' => $known ? $field['type'] : self::OTHER,
                        'handle' => $field['handle'],
                        'label' => (string)$field['label'],
                        'required' => (bool)$field['required'],
                        'instructions' => $known ? (string)$field['instructions'] : '',
                        'options' => $known && in_array($field['type'], self::CHOICES, true)
                            ? array_map(static fn(array $option): string => (string)$option['label'], $field['settings']['options'] ?? [])
                            : [],
                        'text' => $known && in_array($field['type'], self::TEXTS, true) ? (string)($field['settings']['text'] ?? '') : '',
                    ];
                }
            }
            $pages[] = ['label' => (string)$page['label'], 'fields' => $fields];
        }

        return ['name' => (string)$document['name'], 'pages' => $pages];
    }

    /**
     * A document from an outline: a new form's, or the form given with the outline's changes. Fields kept by handle
     * and type keep their UIDs, settings and answers; fields of other types the outline only names stay as they are.
     *
     * @param array<string, mixed> $outline What came back, unchecked
     * @param array<string, mixed> $base A normalised document: the form to change, or a blank one
     * @return array<string, mixed> A normalised document that {@see \wedevstudios\quickforms\services\Documents::check()} accepts
     * @throws AiException when nothing usable came back, or the result isn't a form that can be saved
     */
    public static function apply(array $outline, array $base): array
    {
        $plugin = Plugin::getInstance();
        $documents = $plugin->getDocuments();
        $types = $plugin->getFieldTypes();
        $pages = is_array($outline['pages'] ?? null) ? array_slice(array_values(array_filter($outline['pages'], 'is_array')), 0, self::MAX_PAGES) : [];
        if ($pages === []) {
            throw new AiException(AiException::UNUSABLE, self::note($outline));
        }

        // The fields there are now, by handle, with the row each is in.
        $existing = [];
        foreach ($base['pages'] as $page) {
            foreach ($page['rows'] as $row) {
                foreach ($row['fields'] as $field) {
                    $existing[strtolower($field['handle'])] = ['field' => $field, 'row' => $row['uid']];
                }
            }
        }

        $handles = [];
        $usedRows = [];
        $count = 0;
        $newPages = [];
        foreach ($pages as $p => $page) {
            $rows = [];
            $lastRow = null;
            foreach (is_array($page['fields'] ?? null) ? $page['fields'] : [] as $item) {
                if (!is_array($item) || ++$count > self::MAX_FIELDS) {
                    continue;
                }
                $type = is_string($item['type'] ?? null) ? $item['type'] : '';
                $handle = is_string($item['handle'] ?? null) ? $item['handle'] : '';
                $kept = $existing[strtolower($handle)] ?? null;
                if ($type === self::OTHER || !in_array($type, self::TYPES, true)) {
                    // Only a field that's there already, of a type the outline doesn't describe, stays.
                    if ($kept === null || in_array($kept['field']['type'], self::TYPES, true) || isset($handles[strtolower($kept['field']['handle'])])) {
                        continue;
                    }
                    $field = $kept['field'];
                } else {
                    $class = $types->classOf($type);
                    if ($class === null) {
                        continue;
                    }
                    $same = $kept !== null && $kept['field']['type'] === $type && !isset($handles[strtolower($kept['field']['handle'])]);
                    $field = $same ? $kept['field'] : [
                        'uid' => StringHelper::UUID(),
                        'type' => $type,
                        'handle' => self::handle($handle !== '' ? $handle : (string)($item['label'] ?? ''), $handles, $documents),
                        'settings' => [],
                    ];
                    if (!$same) {
                        $kept = null;
                    }
                    $label = self::text($item['label'] ?? '', 255);
                    $field['label'] = $label !== '' ? $label : $class::displayName();
                    $field['instructions'] = self::text($item['instructions'] ?? '', 1000);
                    $field['required'] = $class::canBeRequired() && ($item['required'] ?? false) === true;
                    if (in_array($type, self::CHOICES, true)) {
                        $field['settings']['options'] = self::options($item['options'] ?? [], $field['settings']['options'] ?? []);
                        if ($field['settings']['options'] === []) {
                            // A new field with no choices gets the ones every new choice field starts with.
                            unset($field['settings']['options']);
                        }
                    }
                    $text = self::text($item['text'] ?? '', $type === 'paragraph' ? 10000 : 2000);
                    if (in_array($type, self::TEXTS, true) && $text !== '') {
                        $field['settings']['text'] = $text;
                    }
                }
                $handles[strtolower($field['handle'])] = true;

                // Fields that shared a row still do, while they come one after the other.
                $rowUid = $kept['row'] ?? null;
                if ($rowUid !== null && $rowUid === $lastRow && count($rows[count($rows) - 1]['fields']) < 4) {
                    $rows[count($rows) - 1]['fields'][] = $field;
                    continue;
                }
                $uid = $rowUid !== null && !isset($usedRows[$rowUid]) ? $rowUid : StringHelper::UUID();
                $usedRows[$uid] = true;
                $rows[] = ['uid' => $uid, 'fields' => [$field]];
                $lastRow = $rowUid;
            }
            $label = self::text($page['label'] ?? '', 255);
            $newPages[] = [
                'uid' => $base['pages'][$p]['uid'] ?? StringHelper::UUID(),
                'label' => $label !== '' ? $label : ($base['pages'][$p]['label'] ?? Craft::t('quick-forms', 'Page {number}', ['number' => $p + 1])),
                'rows' => $rows,
            ];
        }
        if ($count === 0) {
            throw new AiException(AiException::UNUSABLE, self::note($outline));
        }

        $name = self::text($outline['name'] ?? '', 255);
        $document = ['name' => $name !== '' ? $name : $base['name'], 'pages' => $newPages] + $base;
        $errors = $documents->check($document);
        if ($errors !== []) {
            throw new AiException(AiException::UNUSABLE, Craft::t('quick-forms', 'The form AI suggested can’t be used: {error}', ['error' => reset($errors)]));
        }

        return $documents->normalize($document);
    }

    /**
     * What changes from one document to the other, in words, for people to read before they accept it.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return string[]
     */
    public static function changes(array $old, array $new): array
    {
        $documents = Plugin::getInstance()->getDocuments();
        $before = $documents->fieldsOf($old);
        $after = $documents->fieldsOf($new);
        $changes = [];
        if ($old['name'] !== $new['name']) {
            $changes[] = Craft::t('quick-forms', 'Renames the form “{name}”', ['name' => $new['name']]);
        }
        foreach ($after as $uid => $field) {
            $was = $before[$uid] ?? null;
            if ($was === null) {
                $changes[] = Craft::t('quick-forms', 'Adds “{label}”', ['label' => $field['label']]);
            } elseif (json_encode($was) !== json_encode($field)) {
                $changes[] = Craft::t('quick-forms', 'Changes “{label}”', ['label' => $field['label']]);
            }
        }
        foreach (array_diff_key($before, $after) as $field) {
            $changes[] = Craft::t('quick-forms', 'Removes “{label}”, and the answers people gave to it stop showing', ['label' => $field['label']]);
        }
        $order = static fn(array $document): array => array_map(
            static fn(array $page): array => array_merge(...array_map(static fn(array $row): array => array_column($row['fields'], 'uid'), $page['rows']) ?: [[]]),
            $document['pages'],
        );
        $kept = array_intersect_key($after, $before);
        $filter = static fn(array $pages): array => array_map(static fn(array $uids): array => array_values(array_filter($uids, static fn(string $uid): bool => isset($kept[$uid]))), $pages);
        if ($filter($order($old)) !== $filter($order($new))) {
            $changes[] = Craft::t('quick-forms', 'Puts fields in another order');
        }
        if (count($old['pages']) !== count($new['pages'])) {
            $changes[] = Craft::t('quick-forms', '{num, plural, =1{One page} other{# pages}} instead of {was}', ['num' => count($new['pages']), 'was' => count($old['pages'])]);
        }

        return $changes;
    }

    /**
     * What AI said about the outline, if anything.
     *
     * @param array<string, mixed> $outline
     */
    public static function note(array $outline): string
    {
        return self::text($outline['note'] ?? '', 500);
    }

    private static function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    /**
     * A handle for a new field: the one AI gave if it's usable, else one from the label, unique in the form.
     *
     * @param array<string, true> $taken Handles in lower case
     */
    private static function handle(string $wanted, array $taken, \wedevstudios\quickforms\services\Documents $documents): string
    {
        $handle = preg_replace('/[^A-Za-z0-9]/', '', StringHelper::toCamelCase(StringHelper::toAscii($wanted))) ?? '';
        $handle = preg_replace('/^[^A-Za-z]+/', '', $handle) ?? '';
        $handle = substr($handle !== '' ? $handle : 'field', 0, 60);
        $candidate = $handle;
        for ($i = 2; isset($taken[strtolower($candidate)]) || $documents->isReserved($candidate); $i++) {
            $candidate = $handle . $i;
        }

        return $candidate;
    }

    /**
     * Choices from their labels. Choices that were there keep their values, so answers given before still match.
     *
     * @param array<int, array<string, mixed>> $before
     * @return list<array{label: string, value: string, selected: bool}>
     */
    private static function options(mixed $labels, array $before): array
    {
        $byLabel = [];
        foreach ($before as $option) {
            $byLabel[mb_strtolower((string)$option['label'])] = $option;
        }
        $options = [];
        $values = [];
        foreach (is_array($labels) ? array_slice($labels, 0, self::MAX_OPTIONS) : [] as $label) {
            $label = self::text($label, 255);
            if ($label === '' || isset($options[mb_strtolower($label)])) {
                continue;
            }
            $value = (string)($byLabel[mb_strtolower($label)]['value'] ?? '');
            if ($value === '' || isset($values[$value])) {
                $value = preg_replace('/[^A-Za-z0-9]/', '', StringHelper::toCamelCase(StringHelper::toAscii($label))) ?: 'option';
                $base = $value;
                for ($i = 2; isset($values[$value]); $i++) {
                    $value = $base . $i;
                }
            }
            $values[$value] = true;
            $options[mb_strtolower($label)] = ['label' => $label, 'value' => $value, 'selected' => (bool)($byLabel[mb_strtolower($label)]['selected'] ?? false)];
        }

        return array_values($options) ?: $before;
    }
}
