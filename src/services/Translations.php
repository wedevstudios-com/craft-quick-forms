<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\models\Site;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\fields\FieldType;
use wedevstudios\quickforms\helpers\Schema;
use wedevstudios\quickforms\Plugin;

/**
 * A form's text in other languages. Each text belongs to a language (every site in it) or to one site, which comes
 * first, and is found by a key: a UID in the form and a property, such as `…uid….label`, `…uid….settings.placeholder`
 * or `…uid….options.yes` for a choice's label. Text that isn't translated stays as the form has it.
 */
class Translations extends Component
{
    public const LANGUAGE_PATTERN = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/';

    /** The texts of a notification that can be translated. Recipients and senders stay as they are. */
    public const NOTIFICATION_TEXTS = ['subject', 'body'];

    /**
     * The texts of a document that can be translated, by key, with the form's own text.
     *
     * @param array<string, mixed> $document A normalised document
     * @return array<string, string>
     */
    public function keys(array $document): array
    {
        $keys = [];
        foreach (Schema::translatable(Documents::settingsSchema()) as $name) {
            $keys["{$document['uid']}.settings.$name"] = (string)$document['settings'][$name];
        }
        foreach ($document['pages'] as $page) {
            $keys["{$page['uid']}.label"] = (string)$page['label'];
        }
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $field) {
            $keys += $this->fieldKeys($field);
            foreach ($field['settings']['fields'] ?? [] as $sub) {
                $keys += $this->fieldKeys($sub);
            }
        }
        // Each notification's subject and message, so an email goes out in the language of the site it came from.
        foreach ($document['notifications'] ?? [] as $notification) {
            foreach (self::NOTIFICATION_TEXTS as $name) {
                $keys["{$notification['uid']}.$name"] = (string)($notification[$name] ?? '');
            }
        }

        return array_filter($keys, static fn(string $text): bool => $text !== '');
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, string>
     */
    private function fieldKeys(array $field): array
    {
        $uid = $field['uid'];
        $keys = [];
        foreach (Schema::translatable(FieldType::COMMON) as $name) {
            $keys["$uid.$name"] = (string)$field[$name];
        }
        $type = Plugin::getInstance()->getFieldTypes()->classOf($field['type']);
        if ($type === null) {
            return $keys;
        }
        foreach (Schema::translatable($type::settings()) as $name) {
            $keys["$uid.settings.$name"] = (string)$field['settings'][$name];
        }
        foreach ($field['settings']['options'] ?? [] as $option) {
            $keys["$uid.options.{$option['value']}"] = (string)$option['label'];
        }

        return $keys;
    }

    /**
     * A field with its texts in a site's language.
     *
     * @param array<string, mixed> $field
     * @param array<string, string> $texts
     * @return array<string, mixed>
     */
    private function applyToField(array $field, array $texts): array
    {
        $uid = $field['uid'];
        foreach (array_keys(FieldType::COMMON) as $name) {
            $field[$name] = $texts["$uid.$name"] ?? $field[$name];
        }
        foreach ($field['settings'] as $name => $value) {
            if (is_string($value)) {
                $field['settings'][$name] = $texts["$uid.settings.$name"] ?? $value;
            }
        }
        foreach ($field['settings']['options'] ?? [] as $i => $option) {
            $field['settings']['options'][$i]['label'] = $texts["$uid.options.{$option['value']}"] ?? $option['label'];
        }
        foreach ($field['settings']['fields'] ?? [] as $i => $sub) {
            $field['settings']['fields'][$i] = $this->applyToField($sub, $texts);
        }

        return $field;
    }

    /**
     * Every translation of a form.
     *
     * @return array<int, array{siteId: ?int, language: ?string, key: string, text: string}>
     */
    public function all(int $formId): array
    {
        $rows = (new Query())
            ->select(['siteId', 'language', 'textKey', 'text'])
            ->from(Table::TRANSLATIONS)
            ->where(['formId' => $formId])
            ->orderBy(['language' => SORT_ASC, 'siteId' => SORT_ASC, 'textKey' => SORT_ASC])
            ->all();

        return array_map(static fn(array $row): array => [
            'siteId' => $row['siteId'] !== null ? (int)$row['siteId'] : null,
            'language' => $row['language'],
            'key' => (string)$row['textKey'],
            'text' => (string)$row['text'],
        ], $rows);
    }

    /**
     * A form's texts for one site, or for one language, by key: only those stored for it, not what it falls back to.
     *
     * @return array<string, string>
     */
    public function stored(int $formId, ?int $siteId, ?string $language): array
    {
        $texts = [];
        foreach ($this->all($formId) as $row) {
            if ($siteId !== null ? $row['siteId'] === $siteId : ($row['siteId'] === null && $row['language'] === $language)) {
                $texts[$row['key']] = $row['text'];
            }
        }

        return $texts;
    }

    /**
     * Replaces a form's texts for a language or a site. Empty texts are removed.
     *
     * @param array<string, string> $texts By key
     * @throws InvalidFormException
     */
    public function set(int $formId, ?int $siteId, ?string $language, array $texts): void
    {
        $form = Plugin::getInstance()->getForms()->getById($formId, true) ?? throw new InvalidFormException(['' => 'There’s no such form.']);
        $errors = $this->check($form->document, $siteId, $language, $texts);
        if ($errors !== []) {
            throw new InvalidFormException($errors);
        }
        $scope = $siteId !== null ? ['siteId' => $siteId] : ['siteId' => null, 'language' => $language];
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            Db::delete(Table::TRANSLATIONS, ['formId' => $formId, ...$scope]);
            $rows = [];
            foreach ($texts as $key => $text) {
                if (trim($text) !== '') {
                    $rows[] = [$formId, $siteId, $siteId !== null ? null : $language, $key, $text];
                }
            }
            if ($rows !== []) {
                Db::batchInsert(Table::TRANSLATIONS, ['formId', 'siteId', 'language', 'textKey', 'text'], $rows);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        Plugin::getInstance()->getForms()->changed($formId);
    }

    /**
     * What's wrong with texts for a form.
     *
     * @param array<string, mixed> $document
     * @param array<mixed> $texts
     * @return array<string, string>
     */
    public function check(array $document, ?int $siteId, ?string $language, array $texts): array
    {
        $errors = [];
        if (($siteId === null) === ($language === null)) {
            $errors['scope'] = Craft::t('quick-forms', 'Choose a site or a language.');
        } elseif ($language !== null && preg_match(self::LANGUAGE_PATTERN, $language) !== 1) {
            $errors['language'] = Craft::t('quick-forms', '“{language}” isn’t a language code.', ['language' => $language]);
        } elseif ($siteId !== null && Craft::$app->getSites()->getSiteById($siteId, true) === null) {
            $errors['site'] = Craft::t('quick-forms', 'There’s no such site.');
        }
        $keys = $this->keys($document);
        foreach ($texts as $key => $text) {
            if (!isset($keys[$key])) {
                $errors["translations.$key"] = Craft::t('quick-forms', 'The form has no text “{key}”.', ['key' => (string)$key]);
            } elseif (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > 10000) {
                $errors["translations.$key"] = Craft::t('quick-forms', 'This must be text, 10,000 characters at most.');
            }
        }

        return $errors;
    }

    /**
     * Removes texts whose key is no longer in the form.
     *
     * @param array<string, mixed> $document
     */
    public function prune(int $formId, array $document): void
    {
        $keys = array_keys($this->keys($document));
        Db::delete(Table::TRANSLATIONS, ['and', ['formId' => $formId], ['not', ['textKey' => $keys]]]);
    }

    /**
     * Copies a form's texts to its copy, whose UIDs are new.
     *
     * @param array<string, string> $uids New UIDs by old
     */
    public function copy(int $fromId, int $toId, array $uids): void
    {
        $rows = array_map(static fn(array $row): array => [
            $toId,
            $row['siteId'],
            $row['language'],
            strtr($row['key'], $uids),
            $row['text'],
        ], $this->all($fromId));
        if ($rows !== []) {
            Db::batchInsert(Table::TRANSLATIONS, ['formId', 'siteId', 'language', 'textKey', 'text'], $rows);
        }
    }

    /**
     * The texts a site shows, by key: its own, then its language's, then its language without the region.
     *
     * @return array<string, string>
     */
    public function forSite(int $formId, Site $site): array
    {
        $language = $site->language;
        $languages = array_unique([$language, strtolower(explode('-', $language)[0])]);
        $rows = (new Query())
            ->select(['siteId', 'language', 'textKey', 'text'])
            ->from(Table::TRANSLATIONS)
            ->where(['formId' => $formId])
            ->andWhere(['or', ['siteId' => $site->id], ['language' => $languages]])
            ->all();
        $rank = static fn(array $row): int => match (true) {
            $row['siteId'] !== null => 3,
            $row['language'] === $language => 2,
            default => 1,
        };
        usort($rows, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));
        $texts = [];
        foreach ($rows as $row) {
            $texts[(string)$row['textKey']] = (string)$row['text'];
        }

        return $texts;
    }

    /**
     * A document with its texts in a site's language. Choice values stay as they are; only labels change.
     *
     * @param array<string, mixed> $document
     * @param array<string, string> $texts From {@see forSite()}
     * @return array<string, mixed>
     */
    public function apply(array $document, array $texts): array
    {
        if ($texts === []) {
            return $document;
        }
        foreach (array_keys($document['settings']) as $name) {
            $document['settings'][$name] = $texts["{$document['uid']}.settings.$name"] ?? $document['settings'][$name];
        }
        foreach ($document['pages'] as &$page) {
            $page['label'] = $texts["{$page['uid']}.label"] ?? $page['label'];
            foreach ($page['rows'] as &$row) {
                foreach ($row['fields'] as &$field) {
                    $field = $this->applyToField($field, $texts);
                }
                unset($field);
            }
            unset($row);
        }
        unset($page);
        foreach ($document['notifications'] ?? [] as $i => $notification) {
            foreach (self::NOTIFICATION_TEXTS as $name) {
                $document['notifications'][$i][$name] = $texts["{$notification['uid']}.$name"] ?? $notification[$name] ?? '';
            }
        }

        return $document;
    }

    /**
     * A document in a site's language, or as it is without a site.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public function forDocument(int $formId, array $document, ?Site $site): array
    {
        return $site !== null ? $this->apply($document, $this->forSite($formId, $site)) : $document;
    }
}
