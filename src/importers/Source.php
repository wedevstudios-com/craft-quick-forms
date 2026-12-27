<?php

namespace wedevstudios\quickforms\importers;

/**
 * Where an importer reads another plugin's forms from: the site's database ({@see DatabaseSource}), or captured rows
 * in the tests. Importers read tables, not the other plugin's classes, so they work with that plugin disabled, and
 * on Craft 6 sites whose tables came from Craft 5.
 */
interface Source
{
    /**
     * Whether a table exists, by its name without the table prefix.
     */
    public function hasTable(string $table): bool;

    /**
     * The names of the tables that start with a prefix, without the table prefix.
     *
     * @return list<string>
     */
    public function tables(string $prefix): array;

    /**
     * Rows of a table, as the database returns them: JSON as text, dates as `Y-m-d H:i:s` in UTC.
     *
     * @param array<string, scalar|list<scalar>|null> $where Columns that must equal a value, or be one of a list
     * @return list<array<string, mixed>>
     */
    public function rows(string $table, array $where = [], ?string $orderBy = 'id'): array;

    /**
     * Rows of a table a batch at a time, by ID, for tables that may be large.
     *
     * @param array<string, scalar|list<scalar>|null> $where
     * @return iterable<list<array<string, mixed>>>
     */
    public function batches(string $table, array $where = [], int $size = 500): iterable;

    /**
     * A file the other plugin kept as an asset: its name and contents, or null when it's gone.
     *
     * @return array{name: string, contents: string}|null
     */
    public function file(int $assetId): ?array;
}
