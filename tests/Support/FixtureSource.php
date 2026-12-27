<?php

namespace wedevstudios\quickforms\tests\Support;

use wedevstudios\quickforms\importers\Source;

/**
 * Another plugin's tables as captured from a site, for the importer tests: `tests/fixtures/importers/<name>.json`,
 * made by `capture.php` there.
 */
final class FixtureSource implements Source
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $tables;

    /** @var array<int, array{name: string, contents: string}> */
    private array $files;

    /**
     * @param array<string, list<array<string, mixed>>> $tables
     * @param array<int|string, array{name: string, contents: string}> $files Contents in base64
     */
    public function __construct(array $tables, array $files = [])
    {
        $this->tables = $tables;
        $this->files = [];
        foreach ($files as $id => $file) {
            $this->files[(int)$id] = ['name' => $file['name'], 'contents' => (string)base64_decode($file['contents'])];
        }
    }

    public static function load(string $name): self
    {
        $data = json_decode((string)file_get_contents(dirname(__DIR__) . "/fixtures/importers/$name.json"), true, 512, JSON_THROW_ON_ERROR);

        return new self($data['tables'], $data['files'] ?? []);
    }

    /**
     * The same tables with changes, for tests of what another site might hold.
     *
     * @param \Closure(array<string, list<array<string, mixed>>>): array<string, list<array<string, mixed>>> $change
     */
    public function with(\Closure $change): self
    {
        $copy = clone $this;
        $copy->tables = $change($this->tables);

        return $copy;
    }

    public function hasTable(string $table): bool
    {
        return isset($this->tables[$table]);
    }

    public function tables(string $prefix): array
    {
        return array_values(array_filter(array_keys($this->tables), static fn(string $table): bool => str_starts_with($table, $prefix)));
    }

    public function rows(string $table, array $where = [], ?string $orderBy = 'id'): array
    {
        $rows = array_values(array_filter($this->tables[$table] ?? [], static function(array $row) use ($where): bool {
            foreach ($where as $column => $value) {
                $have = $row[$column] ?? null;
                if (is_array($value) ? !in_array($have, $value, false) : ($value === null ? $have !== null : $have != $value)) {
                    return false;
                }
            }

            return true;
        }));
        if ($orderBy !== null) {
            usort($rows, static fn(array $a, array $b): int => ($a[$orderBy] ?? 0) <=> ($b[$orderBy] ?? 0));
        }

        return $rows;
    }

    public function batches(string $table, array $where = [], int $size = 500): iterable
    {
        foreach (array_chunk($this->rows($table, $where), max(1, $size)) as $batch) {
            yield $batch;
        }
    }

    public function file(int $assetId): ?array
    {
        return $this->files[$assetId] ?? null;
    }
}
