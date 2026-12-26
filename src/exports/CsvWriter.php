<?php

namespace wedevstudios\quickforms\exports;

/**
 * CSV with a byte order mark, so spreadsheets read it as UTF-8. A cell that a spreadsheet would take for a formula
 * (starting with `=`, `+`, `-`, `@`, a tab or a carriage return) gets a `'` in front, unless it's a number.
 */
final class CsvWriter implements Writer
{
    public function extension(): string
    {
        return 'csv';
    }

    public function mimeType(): string
    {
        return 'text/csv';
    }

    public function start(array $columns): string
    {
        return "\u{FEFF}" . self::line(array_map(static fn(array $column): string => self::safe($column['label']), $columns));
    }

    public function row(array $columns, array $cells, bool $first): string
    {
        return self::line(array_map(static fn(array $cell): string => $cell['number'] !== null ? $cell['text'] : self::safe($cell['text']), $cells));
    }

    public function finish(string $part, string $final, array $columns): void
    {
        if (!rename($part, $final)) {
            throw new \RuntimeException('The export file couldn’t be moved.');
        }
    }

    /**
     * A value no spreadsheet runs as a formula.
     */
    public static function safe(string $text): string
    {
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($text)) {
            return "'" . $text;
        }

        return $text;
    }

    /**
     * @param list<string> $values
     */
    private static function line(array $values): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('No memory for the export.');
        }
        fputcsv($stream, $values, ',', '"', '');
        rewind($stream);
        $line = (string)stream_get_contents($stream);
        fclose($stream);

        return rtrim($line, "\n") . "\r\n";
    }
}
