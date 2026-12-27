<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\models\Site;
use DOMDocument;
use DOMElement;
use wedevstudios\quickforms\Plugin;

/**
 * A form's texts for translators: listed with what each one is, and as files to send out and read back, XLIFF 1.2
 * (which translation tools read) or CSV (for a spreadsheet). A file only ever fills in translations: keys the form
 * doesn't have are left out and reported, and nothing in it is run or rendered.
 */
final class TranslationFiles extends Component
{
    /** The largest file read, in bytes. */
    public const MAX_BYTES = 2 * 1024 * 1024;

    public const XLIFF = 'xliff';
    public const CSV = 'csv';

    /** The columns of a CSV file, in order. */
    private const CSV_COLUMNS = ['key', 'context', 'source', 'translation'];

    /**
     * The texts of a form in groups, as the translation screen shows them: the form's settings, each page, each
     * field and each notification, with what each text is.
     *
     * @param array<string, mixed> $document A normalised document
     * @return list<array{title: string, texts: list<array{key: string, label: string, source: string, long: bool}>}>
     */
    public function described(array $document): array
    {
        $t = static fn(string $message, array $params = []): string => Craft::t('quick-forms', $message, $params);
        $keys = Plugin::getInstance()->getTranslations()->keys($document);
        $groups = [];
        $titles = [];
        $add = static function(string $group, string $key, string $label, bool $long = false) use (&$groups, $keys): void {
            if (isset($keys[$key])) {
                $groups[$group]['texts'][] = ['key' => $key, 'label' => $label, 'source' => $keys[$key], 'long' => $long || str_contains($keys[$key], "\n")];
            }
        };
        $settingLabels = [
            'submitLabel' => $t('Send button'),
            'successMessage' => $t('Message after sending'),
            'errorMessage' => $t('Message when answers need fixing'),
            'spamMessage' => $t('Message when the spam checks catch a post'),
            'nextLabel' => $t('Next button'),
            'backLabel' => $t('Back button'),
            'saveLabel' => $t('Save button'),
            'description' => $t('Description'),
        ];
        $groups['form'] = ['title' => $t('The form'), 'texts' => []];
        foreach ($keys as $key => $source) {
            if (str_starts_with($key, "{$document['uid']}.settings.")) {
                $name = substr($key, strlen("{$document['uid']}.settings."));
                $add('form', $key, $settingLabels[$name] ?? $name, in_array($name, ['successMessage', 'errorMessage', 'spamMessage', 'description'], true));
            }
        }
        foreach ($document['pages'] as $p => $page) {
            $add('form', "{$page['uid']}.label", $t('Title of page {number}', ['number' => $p + 1]));
        }
        $types = Plugin::getInstance()->getFieldTypes();
        $fieldLabels = [
            'label' => $t('Label'),
            'instructions' => $t('Instructions'),
            'settings.placeholder' => $t('Placeholder'),
            'settings.text' => $t('Text'),
            'settings.prefix' => $t('Before the value'),
            'settings.suffix' => $t('After the value'),
            'settings.addLabel' => $t('Add button'),
            'settings.itemLabel' => $t('Name of one item'),
            'settings.statement' => $t('What people sign'),
            'settings.description' => $t('What the payment is for'),
            'settings.lowLabel' => $t('Word for the lowest'),
            'settings.highLabel' => $t('Word for the highest'),
        ];
        $fields = static function(array $field, ?string $parent = null) use (&$fields, &$titles, $add, $types, $fieldLabels, $t): void {
            $name = trim((string)$field['label']) !== '' ? (string)$field['label'] : (string)$field['handle'];
            $group = "field:{$field['uid']}";
            $add($group, "{$field['uid']}.label", $fieldLabels['label']);
            $add($group, "{$field['uid']}.instructions", $fieldLabels['instructions'], true);
            foreach (array_keys($field['settings']) as $setting) {
                $add($group, "{$field['uid']}.settings.$setting", $fieldLabels["settings.$setting"] ?? $setting, in_array($setting, ['text', 'statement'], true));
            }
            foreach ($field['settings']['options'] ?? [] as $option) {
                $add($group, "{$field['uid']}.options.{$option['value']}", $t('Choice “{value}”', ['value' => $option['value']]));
            }
            $type = $types->classOf((string)$field['type']);
            $kind = $type !== null ? $type::displayName() : (string)$field['type'];
            $titles[$group] = $parent !== null ? $t('{type} “{name}” in “{parent}”', ['type' => $kind, 'name' => $name, 'parent' => $parent]) : $t('{type} “{name}”', ['type' => $kind, 'name' => $name]);
            foreach ($field['settings']['fields'] ?? [] as $sub) {
                $fields($sub, $name);
            }
        };
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $field) {
            $fields($field);
        }
        foreach ($document['notifications'] ?? [] as $notification) {
            $group = "notification:{$notification['uid']}";
            $add($group, "{$notification['uid']}.subject", $t('Subject'));
            $add($group, "{$notification['uid']}.body", $t('Message'), true);
            $titles[$group] = $t('Notification “{name}”', ['name' => (string)$notification['name']]);
        }

        $titled = [];
        foreach ($groups as $id => $group) {
            if ($group['texts'] !== []) {
                $titled[] = ['title' => $group['title'] ?? $titles[$id] ?? $id, 'texts' => $group['texts']];
            }
        }

        return $titled;
    }

    /**
     * A file of a form's texts with their translations for a site or a language.
     *
     * @param array<string, string> $translations By key: what the site or language has now
     * @return array{name: string, mimeType: string, body: string}
     */
    public function export(array $document, string $format, string $target, string $targetLanguage, array $translations): array
    {
        $sourceLanguage = Craft::$app->getSites()->getPrimarySite()->language;
        $rows = [];
        foreach ($this->described($document) as $group) {
            foreach ($group['texts'] as $text) {
                $rows[] = $text + ['context' => "{$group['title']}: {$text['label']}", 'translation' => $translations[$text['key']] ?? ''];
            }
        }
        $base = 'translations-' . $document['handle'] . '-' . preg_replace('/[^A-Za-z0-9-]+/', '-', $target);

        if ($format === self::CSV) {
            $stream = fopen('php://temp', 'r+');
            // A byte-order mark, so spreadsheets read the file as UTF-8.
            fwrite($stream, "\u{FEFF}");
            fputcsv($stream, self::CSV_COLUMNS, escape: '');
            foreach ($rows as $row) {
                fputcsv($stream, [$row['key'], self::cell($row['context']), self::cell($row['source']), self::cell($row['translation'])], escape: '');
            }
            rewind($stream);
            $body = (string)stream_get_contents($stream);
            fclose($stream);

            return ['name' => "$base.csv", 'mimeType' => 'text/csv; charset=utf-8', 'body' => $body];
        }

        $xml = new DOMDocument('1.0', 'UTF-8');
        $xml->formatOutput = true;
        $root = $xml->createElementNS('urn:oasis:names:tc:xliff:document:1.2', 'xliff');
        $root->setAttribute('version', '1.2');
        $xml->appendChild($root);
        $file = $xml->createElement('file');
        $file->setAttribute('original', 'quick-forms/' . $document['handle']);
        $file->setAttribute('source-language', $sourceLanguage);
        $file->setAttribute('target-language', $targetLanguage);
        $file->setAttribute('datatype', 'plaintext');
        $root->appendChild($file);
        $body = $xml->createElement('body');
        $file->appendChild($body);
        foreach ($rows as $row) {
            $unit = $xml->createElement('trans-unit');
            $unit->setAttribute('id', $row['key']);
            $unit->setAttribute('resname', $row['key']);
            $unit->setAttribute('xml:space', 'preserve');
            $source = $xml->createElement('source');
            $source->appendChild($xml->createTextNode($row['source']));
            $unit->appendChild($source);
            $translated = $xml->createElement('target');
            $translated->appendChild($xml->createTextNode($row['translation']));
            if ($row['translation'] === '') {
                $translated->setAttribute('state', 'needs-translation');
            }
            $unit->appendChild($translated);
            $note = $xml->createElement('note');
            $note->appendChild($xml->createTextNode($row['context']));
            $unit->appendChild($note);
            $body->appendChild($unit);
        }

        return ['name' => "$base.xlf", 'mimeType' => 'application/x-xliff+xml', 'body' => (string)$xml->saveXML()];
    }

    /**
     * The translations a file holds, by key: only the form's keys, and only texts that aren't empty. `skipped`
     * counts the units the form has no text for.
     *
     * @return array{texts: array<string, string>, skipped: int}
     * @throws \InvalidArgumentException For a file that isn't XLIFF or CSV
     */
    public function read(array $document, string $contents): array
    {
        if (strlen($contents) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(Craft::t('quick-forms', 'Choose a file of 2 MB at most.'));
        }
        if (str_starts_with($contents, "\u{FEFF}")) {
            $contents = substr($contents, 3);
        }
        if (!mb_check_encoding($contents, 'UTF-8')) {
            throw new \InvalidArgumentException(Craft::t('quick-forms', 'The file must be in UTF-8.'));
        }
        $pairs = str_starts_with(ltrim($contents), '<') ? $this->readXliff($contents) : $this->readCsv($contents);
        $keys = Plugin::getInstance()->getTranslations()->keys($document);
        $texts = [];
        $skipped = 0;
        foreach ($pairs as [$key, $text]) {
            if (!isset($keys[$key])) {
                $skipped++;
            } elseif (trim($text) !== '') {
                $texts[$key] = mb_substr($text, 0, 10000);
            }
        }

        return ['texts' => $texts, 'skipped' => $skipped];
    }

    /**
     * @return list<array{string, string}>
     */
    private function readXliff(string $contents): array
    {
        $xml = new DOMDocument();
        // No network, no entities: a file is only ever read as data.
        $previous = libxml_use_internal_errors(true);
        $loaded = $xml->loadXML($contents, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || $xml->doctype !== null || $xml->documentElement?->localName !== 'xliff') {
            throw new \InvalidArgumentException(Craft::t('quick-forms', 'This isn’t an XLIFF file.'));
        }
        $pairs = [];
        foreach ($xml->getElementsByTagName('trans-unit') as $unit) {
            $target = null;
            foreach ($unit->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'target') {
                    $target = $child->textContent;
                }
            }
            if ($target !== null) {
                $pairs[] = [(string)($unit->getAttribute('resname') ?: $unit->getAttribute('id')), $target];
            }
        }

        return $pairs;
    }

    /**
     * @return list<array{string, string}>
     */
    private function readCsv(string $contents): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);
        $header = fgetcsv($stream, escape: '');
        $columns = is_array($header) ? array_flip(array_map(static fn($name) => strtolower(trim((string)$name)), $header)) : [];
        if (!isset($columns['key'], $columns['translation'])) {
            fclose($stream);
            throw new \InvalidArgumentException(Craft::t('quick-forms', 'The CSV file needs a “key” and a “translation” column.'));
        }
        $pairs = [];
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            $key = trim((string)($row[$columns['key']] ?? ''));
            if ($key !== '') {
                $pairs[] = [$key, self::uncell((string)($row[$columns['translation']] ?? ''))];
            }
        }
        fclose($stream);

        return $pairs;
    }

    /** A cell that a spreadsheet won't take for a formula. */
    private static function cell(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'$text" : $text;
    }

    /** A cell as it was before {@see cell()}. */
    private static function uncell(string $text): string
    {
        return preg_match('/^\'[=+\-@\t\r]/', $text) === 1 ? substr($text, 1) : $text;
    }

    /**
     * Where texts go, from `site:<id>` or `language:<code>`: the site or the language, and the language code. Null
     * for anything else.
     *
     * @return array{siteId: int|null, language: string|null, code: string, site: Site|null}|null
     */
    public static function target(mixed $target): ?array
    {
        if (!is_string($target)) {
            return null;
        }
        if (preg_match('/^site:(\d+)$/', $target, $match) === 1) {
            $site = Craft::$app->getSites()->getSiteById((int)$match[1], true);

            return $site !== null ? ['siteId' => $site->id, 'language' => null, 'code' => $site->language, 'site' => $site] : null;
        }
        if (preg_match('/^language:(.+)$/', $target, $match) === 1 && preg_match(Translations::LANGUAGE_PATTERN, $match[1]) === 1) {
            return ['siteId' => null, 'language' => $match[1], 'code' => $match[1], 'site' => null];
        }

        return null;
    }
}
