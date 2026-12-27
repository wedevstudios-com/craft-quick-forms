<?php

namespace wedevstudios\quickforms\importers;

use Craft;
use craft\db\Query;
use craft\elements\Asset;
use Throwable;

/**
 * The site's own database.
 */
final class DatabaseSource implements Source
{
    /** Rows read at a time. */
    private const BATCH = 500;

    /** @var array<string, true>|null */
    private ?array $tableNames = null;

    public function hasTable(string $table): bool
    {
        return isset($this->names()[$table]);
    }

    public function tables(string $prefix): array
    {
        return array_values(array_filter(array_keys($this->names()), static fn(string $name): bool => str_starts_with($name, $prefix)));
    }

    public function rows(string $table, array $where = [], ?string $orderBy = 'id'): array
    {
        if (!$this->hasTable($table)) {
            return [];
        }
        $query = (new Query())->from("{{%$table}}");
        foreach ($where as $column => $value) {
            $query->andWhere([$column => $value]);
        }
        if ($orderBy !== null) {
            $query->orderBy([$orderBy => SORT_ASC]);
        }
        $rows = [];
        foreach ($query->batch(self::BATCH) as $batch) {
            foreach ($batch as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function batches(string $table, array $where = [], int $size = self::BATCH): iterable
    {
        if (!$this->hasTable($table)) {
            return;
        }
        $query = (new Query())->from("{{%$table}}")->orderBy(['id' => SORT_ASC]);
        foreach ($where as $column => $value) {
            $query->andWhere([$column => $value]);
        }
        foreach ($query->batch($size) as $batch) {
            yield array_values($batch);
        }
    }

    public function file(int $assetId): ?array
    {
        $asset = Asset::find()->id($assetId)->status(null)->one();
        if (!$asset instanceof Asset) {
            return null;
        }
        try {
            return ['name' => (string)$asset->getFilename(), 'contents' => $asset->getContents()];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, true> The tables, without the prefix
     */
    private function names(): array
    {
        if ($this->tableNames === null) {
            $db = Craft::$app->getDb();
            $prefix = (string)$db->tablePrefix;
            $this->tableNames = [];
            foreach ($db->getSchema()->getTableNames('', true) as $name) {
                if ($prefix === '' || str_starts_with($name, $prefix)) {
                    $this->tableNames[substr($name, strlen($prefix))] = true;
                }
            }
        }

        return $this->tableNames;
    }
}
