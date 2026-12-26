<?php

namespace wedevstudios\quickforms\exports;

use ZipArchive;

/**
 * An Excel workbook with one sheet, written as it goes: the part file holds the sheet's rows, and {@see finish()}
 * puts them in a workbook. Text goes in each cell as it is, so nothing in it is taken for a formula.
 */
final class XlsxWriter implements Writer
{
    public function extension(): string
    {
        return 'xlsx';
    }

    public function mimeType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    public static function available(): bool
    {
        return class_exists(ZipArchive::class);
    }

    public function start(array $columns): string
    {
        return '<row>' . implode('', array_map(static fn(array $column): string => self::text($column['label'], true), $columns)) . '</row>';
    }

    public function row(array $columns, array $cells, bool $first): string
    {
        $xml = '<row>';
        foreach ($cells as $cell) {
            $xml .= $cell['number'] !== null && is_finite($cell['number'])
                ? '<c><v>' . self::number($cell['number']) . '</v></c>'
                : self::text($cell['text']);
        }

        return $xml . '</row>';
    }

    public function finish(string $part, string $final, array $columns): void
    {
        $sheet = $part . '.sheet';
        $out = fopen($sheet, 'wb');
        $in = fopen($part, 'rb');
        if ($out === false || $in === false) {
            throw new \RuntimeException('The export file couldn’t be finished.');
        }
        fwrite($out, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<sheetData>');
        stream_copy_to_stream($in, $out);
        fwrite($out, '</sheetData></worksheet>');
        fclose($in);
        fclose($out);

        $zip = new ZipArchive();
        if ($zip->open($final, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The workbook couldn’t be written.');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Submissions" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        // Two styles: the default, and bold for the first row.
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '</styleSheet>');
        $zip->addFile($sheet, 'xl/worksheets/sheet1.xml');
        if (!$zip->close()) {
            throw new \RuntimeException('The workbook couldn’t be written.');
        }
        @unlink($sheet);
        @unlink($part);
    }

    private static function text(string $text, bool $bold = false): string
    {
        // Characters XML can't hold go; a cell holds 32,767 characters at most.
        $text = (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_substr(mb_scrub($text, 'UTF-8'), 0, 32767));

        return '<c t="inlineStr"' . ($bold ? ' s="1"' : '') . '><is><t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>';
    }

    private static function number(float $number): string
    {
        return floor($number) === $number && abs($number) < 1e15 ? (string)(int)$number : rtrim(rtrim(sprintf('%.10F', $number), '0'), '.');
    }
}
