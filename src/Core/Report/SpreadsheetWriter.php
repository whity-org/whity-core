<?php

declare(strict_types=1);

namespace Whity\Core\Report;

use ZipArchive;

/**
 * A report as an Excel workbook (.xlsx), one sheet (WHIT-1461).
 *
 * The counterpart of {@see \Whity\Core\Contacts\Import\SpreadsheetReader}:
 * core had a reader and no writer, and a report is the first thing that
 * needs one. It takes the same columns and rows a report document takes, so
 * a source written once prints and exports the same table.
 *
 * Kept deliberately small, and with no library: shared strings are not used
 * (inline strings read in every spreadsheet app), one bold style for the
 * heading row, and one number format per decimal count so money keeps its
 * currency's decimals (3 for JOD) and stays a NUMBER the reader can sum.
 *
 * A cell that starts with = + - or @ is still written as text, never as a
 * formula: inline strings are not evaluated, so an amount or a name from the
 * books cannot become a formula in the accountant's copy.
 */
final class SpreadsheetWriter
{
    /** Style index: 0 plain, 1 bold heading, 2.. a number with 0..4 decimals. */
    private const STYLE_HEADING = 1;
    private const STYLE_NUMBER_BASE = 2;
    private const MAX_DECIMALS = 4;

    /**
     * @param list<ReportColumn>         $columns
     * @param list<array<string, mixed>> $rows    values by column key
     * @return string the .xlsx bytes
     */
    public static function xlsx(string $title, array $columns, array $rows, bool $rightToLeft = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'wxl');
        if ($path === false) {
            throw new \RuntimeException('No temporary file for the workbook');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('The workbook could not be written');
            }
            $zip->addFromString('[Content_Types].xml', self::contentTypes());
            $zip->addFromString('_rels/.rels', self::rootRels());
            $zip->addFromString('xl/workbook.xml', self::workbook($title));
            $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRels());
            $zip->addFromString('xl/styles.xml', self::styles());
            $zip->addFromString('xl/worksheets/sheet1.xml', self::sheet($columns, $rows, $rightToLeft));
            $zip->close();
            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new \RuntimeException('The workbook could not be read back');
            }

            return $bytes;
        } finally {
            @unlink($path);
        }
    }

    /** A sheet name Excel accepts: at most 31 characters, none of []:*?/\ . */
    public static function sheetName(string $title): string
    {
        $name = trim((string) preg_replace('/[\[\]:*?\/\\\\]+/u', ' ', $title));

        return $name === '' ? 'Report' : mb_substr($name, 0, 31);
    }

    /**
     * @param list<ReportColumn>         $columns
     * @param list<array<string, mixed>> $rows
     */
    private static function sheet(array $columns, array $rows, bool $rightToLeft): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"' . ($rightToLeft ? ' rightToLeft="1"' : '') . '>'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>';
        foreach ($columns as $i => $column) {
            $width = $column->isTrailingAligned() ? 16 : 32;
            $xml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $width . '" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData>';

        $xml .= '<row r="1">';
        foreach ($columns as $i => $column) {
            $xml .= self::textCell(self::ref($i, 1), $column->label, self::STYLE_HEADING);
        }
        $xml .= '</row>';

        foreach ($rows as $r => $row) {
            $line = $r + 2;
            $xml .= '<row r="' . $line . '">';
            foreach ($columns as $i => $column) {
                $xml .= self::cell(self::ref($i, $line), $row[$column->key] ?? null, $column);
            }
            $xml .= '</row>';
        }

        return $xml . '</sheetData></worksheet>';
    }

    private static function cell(string $ref, mixed $value, ReportColumn $column): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if ($column->isTrailingAligned() && (is_int($value) || is_float($value) || (is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value) === 1))) {
            $text = is_float($value) ? rtrim(rtrim(sprintf('%.6F', $value), '0'), '.') : (string) $value;
            $dot = strpos($text, '.');
            $decimals = $dot === false ? 0 : min(self::MAX_DECIMALS, strlen($text) - $dot - 1);

            return '<c r="' . $ref . '" s="' . (self::STYLE_NUMBER_BASE + $decimals) . '"><v>' . $text . '</v></c>';
        }
        if (is_bool($value)) {
            $value = $value ? 'Yes' : 'No';
        }

        return self::textCell($ref, is_scalar($value) ? (string) $value : '', 0);
    }

    private static function textCell(string $ref, string $text, int $style): string
    {
        // XML 1.0 refuses most control characters outright; a name pasted with
        // one would otherwise make the whole workbook unreadable.
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);

        return '<c r="' . $ref . '" t="inlineStr"' . ($style > 0 ? ' s="' . $style . '"' : '') . '><is><t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>';
    }

    /** A1-style reference: column 0 row 1 is A1, column 26 is AA. */
    private static function ref(int $column, int $row): string
    {
        $letters = '';
        for ($n = $column + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + ($n - 1) % 26) . $letters;
        }

        return $letters . $row;
    }

    private static function styles(): string
    {
        $formats = '';
        $xfs = '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>';
        for ($d = 0; $d <= self::MAX_DECIMALS; $d++) {
            $id = 164 + $d;
            $formats .= '<numFmt numFmtId="' . $id . '" formatCode="#,##0' . ($d > 0 ? '.' . str_repeat('0', $d) : '') . '"/>';
            $xfs .= '<xf numFmtId="' . $id . '" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="' . (self::MAX_DECIMALS + 1) . '">' . $formats . '</numFmts>'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . (self::MAX_DECIMALS + 3) . '">' . $xfs . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private static function workbook(string $title): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . htmlspecialchars(self::sheetName($title), ENT_XML1 | ENT_QUOTES, 'UTF-8') . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private static function workbookRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    private static function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private static function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }
}
