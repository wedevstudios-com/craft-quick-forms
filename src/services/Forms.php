<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use DateTime;
use wedevstudios\quickforms\cache\Blitz;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\events\FormEvent;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * Saves, finds, copies, trashes and restores forms. Each save that changes a form's document keeps the document
 * as a new version, so any earlier one can be restored; restoring copies it into a new version.
 */
class Forms extends Component
{
    /** Cache tag of everything made from forms. */
    public const CACHE_TAG = 'quick-forms:forms';

    public const SOURCE_CP = 'cp';
    public const SOURCE_CONSOLE = 'console';
    public const SOURCE_IMPORT = 'import';
    public const SOURCE_RESTORE = 'restore';
    public const SOURCE_DUPLICATE = 'duplicate';
    public const SOURCE_MCP = 'mcp';
    public const SOURCE_AI = 'ai';

    public const STATUSES = ['enabled', 'disabled'];

    /**
     * A form that was saved, from any source: the builder, the command line, an import, a restore.
     *
     * @see FormEvent
     */
    public const EVENT_AFTER_SAVE_FORM = 'afterSaveForm';

    /**
     * A form moved to the trash.
     *
     * @see FormEvent
     */
    public const EVENT_AFTER_DELETE_FORM = 'afterDeleteForm';

    /** @var array<int, Form|null> */
    private array $byId = [];

    /**
     * Live forms, or the ones in the trash, by name.
     *
     * @return Form[]
     */
    public function all(bool $trashed = false): array
    {
        $rows = $this->query()
            ->where([$trashed ? 'not' : 'and', ['dateDeleted' => null]])
            ->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        return array_map($this->fromRow(...), $rows);
    }

    public function getById(int $id, bool $withTrashed = false): ?Form
    {
        if (!array_key_exists($id, $this->byId)) {
            $row = $this->query()->where(['id' => $id])->one();
            $this->byId[$id] = $row !== null ? $this->fromRow($row) : null;
        }
        $form = $this->byId[$id];

        return $form !== null && ($withTrashed || !$form->isTrashed()) ? $form : null;
    }

    public function getByHandle(string $handle): ?Form
    {
        $row = $this->query()->where(['handle' => $handle, 'dateDeleted' => null])->one();

        return $row !== null ? $this->fromRow($row) : null;
    }

    public function getByUid(string $uid, bool $withTrashed = false): ?Form
    {
        $query = $this->query()->where(['uid' => strtolower($uid)]);
        if (!$withTrashed) {
            $query->andWhere(['dateDeleted' => null]);
        }
        $row = $query->one();

        return $row !== null ? $this->fromRow($row) : null;
    }

    /**
     * Saves a document as a new form, or as the next version of the form with its UID. A document that's the same
     * as the form's current one saves nothing.
     *
     * @param array<string, mixed> $document
     * @param array{status?: string, groupName?: ?string} $attributes
     * @throws InvalidFormException
     */
    public function save(array $document, string $source, ?string $note = null, ?int $authorId = null, array $attributes = []): Form
    {
        $documents = Plugin::getInstance()->getDocuments();
        $errors = $documents->check($document);
        $status = $attributes['status'] ?? null;
        if ($status !== null && !in_array($status, self::STATUSES, true)) {
            $errors['status'] = Craft::t('quick-forms', 'This must be one of: {values}.', ['values' => implode(', ', self::STATUSES)]);
        }
        $groupName = array_key_exists('groupName', $attributes) ? $this->groupName($attributes['groupName']) : false;
        if (is_string($groupName) && mb_strlen($groupName) > 255) {
            $errors['group'] = Craft::t('quick-forms', 'This can be {max} characters at most.', ['max' => 255]);
        }
        if ($errors !== []) {
            throw new InvalidFormException($errors);
        }
        $document = $documents->normalize($document);
        $existing = $this->getByUid($document['uid'], true);
        if ($existing?->isTrashed()) {
            throw new InvalidFormException(['' => Craft::t('quick-forms', 'This form is in the trash. Restore it first.')]);
        }
        $taken = $this->getByHandle($document['handle']);
        if ($taken !== null && $taken->uid !== $document['uid']) {
            throw new InvalidFormException(['handle' => Craft::t('quick-forms', 'Another form has the handle “{handle}”.', ['handle' => $document['handle']])]);
        }

        $columns = [
            'handle' => $document['handle'],
            'name' => $document['name'],
            'document' => Compat::json($document),
            'schemaVersion' => $document['schema'],
        ];
        if ($status !== null) {
            $columns['status'] = $status;
        }
        if ($groupName !== false) {
            $columns['groupName'] = $groupName;
        }

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();
        try {
            if ($existing === null) {
                $num = 1;
                Db::insert(Table::FORMS, [...$columns, 'uid' => $document['uid'], 'version' => $num]);
                $formId = (int)$db->getLastInsertID();
            } else {
                $formId = $existing->id;
                $changed = $documents->encode($existing->document) !== $documents->encode($document);
                $num = $changed ? $existing->version + 1 : $existing->version;
                Db::update(Table::FORMS, [...$columns, 'version' => $num], ['id' => $formId]);
                if ($changed) {
                    Plugin::getInstance()->getTranslations()->prune($formId, $document);
                }
            }
            if ($existing === null || $num !== $existing->version) {
                Db::insert(Table::FORM_VERSIONS, [
                    'formId' => $formId,
                    'num' => $num,
                    'document' => Compat::json($document),
                    'authorId' => $authorId,
                    'source' => $source,
                    'note' => $note !== null ? mb_substr($note, 0, 255) : null,
                ]);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $this->changed($formId);
        $form = $this->getById($formId) ?? throw new \RuntimeException('The form wasn’t saved.');
        if ($this->hasEventHandlers(self::EVENT_AFTER_SAVE_FORM)) {
            $this->trigger(self::EVENT_AFTER_SAVE_FORM, new FormEvent(['form' => $form, 'isNew' => $existing === null]));
        }

        return $form;
    }

    /**
     * Changes what isn't part of the document: whether it's on, and its group.
     *
     * @throws InvalidFormException
     */
    public function setStatus(Form $form, string $status): Form
    {
        return $this->save($form->document, self::SOURCE_CP, null, null, ['status' => $status]);
    }

    /**
     * A copy of a form, with new UIDs, its own handle and name, and its translations. The copy is off.
     */
    public function duplicate(Form $form, ?int $authorId = null): Form
    {
        $documents = Plugin::getInstance()->getDocuments();
        $document = $documents->withNewUids($form->document, $map);
        $document['name'] = mb_substr(Craft::t('quick-forms', '{name} (copy)', ['name' => $form->name]), 0, 255);
        $base = substr($form->handle, 0, 58) . 'Copy';
        $handle = $base;
        for ($i = 2; $this->getByHandle($handle) !== null; $i++) {
            $handle = $base . $i;
        }
        $document['handle'] = $handle;

        $copy = $this->save($document, self::SOURCE_DUPLICATE, Craft::t('quick-forms', 'Copied from “{name}”', ['name' => $form->name]), $authorId, [
            'status' => 'disabled',
            'groupName' => $form->groupName,
        ]);
        Plugin::getInstance()->getTranslations()->copy($form->id, $copy->id, $map);

        return $copy;
    }

    /**
     * Moves a form to the trash. Craft's garbage collection removes it, with its versions and translations, once
     * it has been there longer than the `softDeleteDuration` setting.
     */
    public function delete(Form $form): void
    {
        Db::update(Table::FORMS, ['dateDeleted' => Db::prepareDateForDb(new DateTime())], ['id' => $form->id], [], false);
        $this->changed($form->id);
        if ($this->hasEventHandlers(self::EVENT_AFTER_DELETE_FORM)) {
            $this->trigger(self::EVENT_AFTER_DELETE_FORM, new FormEvent(['form' => $form]));
        }
    }

    /**
     * Takes a form out of the trash, unless another form has its handle now.
     *
     * @throws InvalidFormException
     */
    public function restore(Form $form): Form
    {
        $taken = $this->getByHandle($form->handle);
        if ($taken !== null && $taken->id !== $form->id) {
            throw new InvalidFormException(['handle' => Craft::t('quick-forms', 'Another form has the handle “{handle}”. Change its handle first.', ['handle' => $form->handle])]);
        }
        Db::update(Table::FORMS, ['dateDeleted' => null], ['id' => $form->id], [], false);
        $this->changed($form->id);

        return $this->getById($form->id) ?? throw new \RuntimeException('The form wasn’t restored.');
    }

    /**
     * Removes trashed forms for good, now. Craft's garbage collection does this after `softDeleteDuration`.
     */
    public function purgeTrashed(): int
    {
        $ids = $this->query()->select(['id'])->where(['not', ['dateDeleted' => null]])->column();
        $deleted = (int)Db::delete(Table::FORMS, ['id' => $ids]);
        foreach ($ids as $id) {
            $this->changed((int)$id);
        }

        return $deleted;
    }

    /**
     * The versions of a form, newest first, without their documents.
     *
     * @return array<int, array{num: int, source: string, note: ?string, authorId: ?int, author: ?string, dateCreated: DateTime}>
     */
    public function versions(Form $form): array
    {
        $rows = (new Query())
            ->select(['num', 'source', 'note', 'authorId', 'dateCreated'])
            ->from(Table::FORM_VERSIONS)
            ->where(['formId' => $form->id])
            ->orderBy(['num' => SORT_DESC])
            ->all();
        $authors = [];

        return array_map(static function(array $row) use (&$authors): array {
            $authorId = $row['authorId'] !== null ? (int)$row['authorId'] : null;
            if ($authorId !== null && !array_key_exists($authorId, $authors)) {
                $authors[$authorId] = Craft::$app->getUsers()->getUserById($authorId)?->getName();
            }

            return [
                'num' => (int)$row['num'],
                'source' => (string)$row['source'],
                'note' => $row['note'],
                'authorId' => $authorId,
                'author' => $authorId !== null ? $authors[$authorId] : null,
                'dateCreated' => DateTimeHelper::toDateTime($row['dateCreated']) ?: new DateTime(),
            ];
        }, $rows);
    }

    /**
     * The document of one of a form's versions.
     *
     * @return array<string, mixed>|null
     */
    public function versionDocument(Form $form, int $num): ?array
    {
        $json = (new Query())
            ->select(['document'])
            ->from(Table::FORM_VERSIONS)
            ->where(['formId' => $form->id, 'num' => $num])
            ->scalar();
        if ($json === false || $json === null) {
            return null;
        }

        $document = is_array($json) ? $json : Plugin::getInstance()->getDocuments()->decode((string)$json);

        return $document !== null ? Plugin::getInstance()->getDocuments()->normalize($document) : null;
    }

    /**
     * Makes an earlier version the current one, by saving a copy of it as a new version. The form keeps its handle
     * if another form has taken the old one since.
     *
     * @throws InvalidFormException
     */
    public function restoreVersion(Form $form, int $num, ?int $authorId = null): Form
    {
        $document = $this->versionDocument($form, $num);
        if ($document === null) {
            throw new InvalidFormException(['' => Craft::t('quick-forms', 'There’s no version {num}.', ['num' => $num])]);
        }
        $document['uid'] = $form->uid;
        $taken = $this->getByHandle($document['handle']);
        if ($taken !== null && $taken->id !== $form->id) {
            $document['handle'] = $form->handle;
        }

        return $this->save($document, self::SOURCE_RESTORE, Craft::t('quick-forms', 'Restored version {num}', ['num' => $num]), $authorId);
    }

    /**
     * The groups that forms are in, for filtering and choosing.
     *
     * @return string[]
     */
    public function groups(): array
    {
        return array_map('strval', $this->query()
            ->select(['groupName'])
            ->distinct()
            ->where(['dateDeleted' => null])
            ->andWhere(['not', ['groupName' => null]])
            ->orderBy(['groupName' => SORT_ASC])
            ->column());
    }

    /**
     * @return Query<array-key, array<string, mixed>>
     */
    private function query(): Query
    {
        return (new Query())
            ->select(['id', 'uid', 'handle', 'name', 'groupName', 'status', 'document', 'version', 'dateCreated', 'dateUpdated', 'dateDeleted'])
            ->from(Table::FORMS);
    }

    /**
     * A form from its row. PostgreSQL's `jsonb` and MySQL's `json` keep keys in their own order, so the document is
     * put back in the plugin's.
     *
     * @param array<string, mixed> $row
     */
    private function fromRow(array $row): Form
    {
        $document = is_string($row['document']) ? json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR) : $row['document'];

        return Form::fromRow($row, Plugin::getInstance()->getDocuments()->normalize((array)$document));
    }

    private function groupName(?string $name): ?string
    {
        $name = $name !== null ? trim((string)preg_replace('/\s+/u', ' ', $name)) : '';

        return $name !== '' ? $name : null;
    }

    /**
     * Forgets what's cached about a form: pages that show it and GraphQL's answers, which describe it. For a
     * change to the form or its translations.
     */
    public function changed(int $formId): void
    {
        unset($this->byId[$formId]);
        Compat::invalidateTags([self::CACHE_TAG, self::CACHE_TAG . ':' . $formId]);
        Craft::$app->getGql()->invalidateCaches();
        Blitz::refreshForm($formId);
    }
}
