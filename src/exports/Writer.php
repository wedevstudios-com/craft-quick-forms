<?php

namespace wedevstudios\quickforms\exports;

/**
 * Writes an export a batch at a time to a part file, which {@see finish()} turns into the file people download.
 * Each batch appends to the part file, so an export that stopped carries on from the last batch it finished.
 *
 * A cell is `['text' => string, 'number' => float|null, 'value' => mixed]`: the text for spreadsheets, the
 * number when it is one, and the value for JSON.
 */
interface Writer
{
    /** The file's extension. */
    public function extension(): string;

    public function mimeType(): string;

    /**
     * What goes at the start of the part file.
     *
     * @param list<array{key: string, label: string}> $columns
     */
    public function start(array $columns): string;

    /**
     * One row.
     *
     * @param list<array{key: string, label: string}> $columns
     * @param list<array{text: string, number: float|null, value: mixed}> $cells
     */
    public function row(array $columns, array $cells, bool $first): string;

    /**
     * Turns the part file into the finished file.
     *
     * @param list<array{key: string, label: string}> $columns
     */
    public function finish(string $part, string $final, array $columns): void;
}
