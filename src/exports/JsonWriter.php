<?php

namespace wedevstudios\quickforms\exports;

/**
 * A JSON array with an object for each submission, keyed by column: the fields by handle.
 */
final class JsonWriter implements Writer
{
    public function extension(): string
    {
        return 'json';
    }

    public function mimeType(): string
    {
        return 'application/json';
    }

    public function start(array $columns): string
    {
        return "[\n";
    }

    public function row(array $columns, array $cells, bool $first): string
    {
        $object = [];
        foreach ($columns as $i => $column) {
            $object[$column['key']] = $cells[$i]['value'] ?? null;
        }

        return ($first ? '' : ",\n") . json_encode($object, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    public function finish(string $part, string $final, array $columns): void
    {
        if (file_put_contents($part, "\n]\n", FILE_APPEND) === false || !rename($part, $final)) {
            throw new \RuntimeException('The export file couldn’t be finished.');
        }
    }
}
