<?php

declare(strict_types=1);

namespace Whity\Core\Contacts\Import;

use Whity\Core\Contacts\ContactRejectedException;
use XMLReader;
use ZipArchive;

/**
 * Reads the first sheet of an Excel workbook (.xlsx) or a CSV file into rows
 * of text, and finds the header row (WHIT-953, design 3.3 A8, `TplImport`).
 *
 * CSV: UTF-8 (a byte-order mark is dropped), commas, semicolons or tabs,
 * recognised from the first lines, as the label-sheet reader does.
 *
 * Excel: read with ext-zip and the XML in the package, no library. Shared
 * strings, inline strings, numbers and booleans are read; formulas give their
 * cached value. Entries are size-checked as they unpack, so a small zip that
 * unpacks to gigabytes is refused. The sheet and its strings are read as a
 * stream and only what the first rows need is kept, so the memory used depends
 * on the rows that come in, not on the file. Older .xls files are not read; the
 * person is asked to save as .xlsx or CSV.
 *
 * Stateless.
 */
final class SpreadsheetReader
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_ROWS = 5000;
    public const MAX_COLUMNS = 60;
    private const MAX_CELL = 4000;
    private const MAX_UNPACKED = 64 * 1024 * 1024;
    /** The workbook's own list of sheets, which is always small. */
    private const MAX_INDEX = 1024 * 1024;
    /** Pieces of XML read from one part before it counts as too large. */
    private const MAX_NODES = 6_000_000;

    /**
     * @return list<list<string>> every row with at least one value, cells trimmed
     */
    public static function read(string $bytes, string $fileName): array
    {
        if ($bytes === '') {
            throw new ContactRejectedException('The file is empty', 422, ['code' => 'file_empty']);
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new ContactRejectedException('The file is too large; the limit is 5 MB', 422, ['code' => 'file_large', 'max' => 5]);
        }
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if ($extension === 'xls') {
            throw new ContactRejectedException('Older Excel files (.xls) can\'t be read. Save it as .xlsx or CSV and try again.', 422, ['code' => 'old_excel']);
        }
        $rows = str_starts_with($bytes, "PK\x03\x04") ? self::xlsx($bytes) : self::csv($bytes);

        $kept = [];
        foreach ($rows as $row) {
            $row = array_map(static fn (string $c): string => mb_substr(trim($c), 0, self::MAX_CELL), array_slice($row, 0, self::MAX_COLUMNS));
            if (implode('', $row) === '') {
                continue;
            }
            $kept[] = $row;
            if (count($kept) > self::MAX_ROWS + 10) {
                throw new ContactRejectedException('The file has more than ' . self::MAX_ROWS . ' rows; import it in parts', 422, ['code' => 'too_many_rows', 'max' => self::MAX_ROWS]);
            }
        }
        if ($kept === []) {
            throw new ContactRejectedException('The file has no rows', 422, ['code' => 'no_rows']);
        }

        return $kept;
    }

    /**
     * Where the header is: the first of the top ten rows with at least two
     * values that are mostly words, not numbers. Titles above a table ("Our
     * customers, 2026") are passed over.
     *
     * @param list<list<string>> $rows
     */
    public static function headerIndex(array $rows): int
    {
        foreach (array_slice($rows, 0, 10) as $i => $row) {
            $filled = array_values(array_filter($row, static fn (string $c): bool => $c !== ''));
            if (count($filled) < 2) {
                continue;
            }
            $words = count(array_filter($filled, static fn (string $c): bool => preg_match('/^[\d\s\.\,\+\-\/:]+$/u', $c) !== 1));
            if ($words >= count($filled) * 0.6) {
                return $i;
            }
        }

        return 0;
    }

    /** @return list<list<string>> */
    private static function csv(string $bytes): array
    {
        if (str_starts_with($bytes, "\u{FEFF}")) {
            $bytes = substr($bytes, 3);
        }
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            // Spreadsheets in some locales still save CSV as Windows-1256 or 1252.
            $converted = @mb_convert_encoding($bytes, 'UTF-8', 'Windows-1256');
            if (!mb_check_encoding($converted, 'UTF-8')) {
                throw new ContactRejectedException('The CSV must be saved as UTF-8', 422, ['code' => 'csv_utf8']);
            }
            $bytes = $converted;
        }
        $sample = implode("\n", array_slice(preg_split('/\r\n|\r|\n/', $bytes, 6) ?: [], 0, 5));
        $delimiter = ',';
        $most = substr_count($sample, ',');
        foreach ([';', "\t"] as $candidate) {
            if (substr_count($sample, $candidate) > $most) {
                $delimiter = $candidate;
                $most = substr_count($sample, $candidate);
            }
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('temp stream');
        }
        fwrite($stream, $bytes);
        rewind($stream);
        $rows = [];
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            if ($cells === [null]) {
                continue;
            }
            $rows[] = array_map(static fn (?string $c): string => (string) $c, array_slice($cells, 0, self::MAX_COLUMNS));
            if (count($rows) > self::MAX_ROWS + 50) {
                break;
            }
        }
        fclose($stream);

        return $rows;
    }

    /** @return list<list<string>> */
    private static function xlsx(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'whity-xlsx-');
        if ($path === false) {
            throw new \RuntimeException('temp file');
        }
        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new ContactRejectedException('The Excel file could not be opened', 422, ['code' => 'excel_unreadable']);
            }
            try {
                [$rows, $wanted] = self::sheetRows($zip, self::firstSheetPath($zip));
                $strings = $wanted === [] ? [] : self::sharedStrings($zip, $wanted);

                return array_map(
                    static fn (array $row): array => array_map(static fn (string|int $c): string => is_int($c) ? ($strings[$c] ?? '') : $c, $row),
                    $rows,
                );
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($path);
        }
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = self::entry($zip, 'xl/workbook.xml');
        $rels = self::entry($zip, 'xl/_rels/workbook.xml.rels');
        if ($workbook !== null && $rels !== null) {
            $wb = self::xml($workbook);
            $rel = self::xml($rels);
            $sheet = $wb?->sheets?->sheet[0] ?? null;
            if ($sheet !== null && $rel !== null) {
                $rid = (string) ($sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
                foreach ($rel->Relationship as $r) {
                    if ((string) $r['Id'] === $rid) {
                        $target = ltrim((string) $r['Target'], '/');

                        return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                    }
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /**
     * The shared strings the kept rows name, and no others.
     *
     * @param array<int, true> $wanted
     * @return array<int, string>
     */
    private static function sharedStrings(ZipArchive $zip, array $wanted): array
    {
        $out = [];
        $at = -1;
        $last = $wanted === [] ? -1 : max(array_keys($wanted));
        self::walk($zip, 'xl/sharedStrings.xml', static function (XMLReader $xml) use (&$out, &$at, $last, $wanted): bool {
            if ($xml->nodeType !== XMLReader::ELEMENT || $xml->localName !== 'si') {
                return true;
            }
            $at++;
            if (isset($wanted[$at])) {
                $out[$at] = self::text($xml);
            }

            return $at < $last;
        });

        return $out;
    }

    /**
     * The first rows with a value: a cell is its text, or the number of the
     * shared string it shows.
     *
     * @return array{0: list<list<string|int>>, 1: array<int, true>} the rows, and the shared strings they name
     */
    private static function sheetRows(ZipArchive $zip, string $path): array
    {
        $rows = [];
        $wanted = [];
        $cells = [];
        $next = 0;
        $keep = static function () use (&$rows, &$cells): void {
            /** @var array<int, string|int> $cells filled by the walk below */
            if ($cells !== []) {
                $line = array_fill(0, max(array_keys($cells)) + 1, '');
                foreach ($cells as $i => $v) {
                    $line[$i] = $v;
                }
                $rows[] = array_values($line);
                $cells = [];
            }
        };
        $read = self::walk($zip, $path, static function (XMLReader $xml) use (&$rows, &$wanted, &$cells, &$next, $keep): bool {
            /** @var list<list<string|int>> $rows filled by $keep */
            if ($xml->nodeType !== XMLReader::ELEMENT) {
                return true;
            }
            if ($xml->localName === 'row') {
                $keep();
                $next = 0;

                return count($rows) <= self::MAX_ROWS + 50;
            }
            if ($xml->localName !== 'c') {
                return true;
            }
            $ref = (string) $xml->getAttribute('r');
            $index = $ref !== '' ? self::columnIndex($ref) : $next;
            if ($index >= self::MAX_COLUMNS) {
                return true;
            }
            $next = $index + 1;
            $type = (string) $xml->getAttribute('t');
            if ($type === 'inlineStr') {
                $cells[$index] = self::text($xml);

                return true;
            }
            $value = self::value($xml);
            if ($type === 's') {
                $cells[$index] = (int) $value;
                $wanted[(int) $value] = true;

                return true;
            }
            if ($type === 'b') {
                $value = $value === '1' ? 'TRUE' : 'FALSE';
            } elseif ($type === '' && is_numeric($value) && str_contains($value, 'E')) {
                // Long numbers (phone numbers, tax numbers) come back in
                // scientific notation; write them out in full.
                $value = rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');
            }
            $cells[$index] = $value;

            return true;
        });
        if ($read === null) {
            throw new ContactRejectedException('The Excel file has no sheet', 422, ['code' => 'excel_unreadable']);
        }
        if (!$read) {
            throw new ContactRejectedException('The Excel sheet could not be read', 422, ['code' => 'excel_unreadable']);
        }
        $keep();

        return [$rows, $wanted];
    }

    private static function columnIndex(string $ref): int
    {
        $letters = (string) preg_replace('/[^A-Z]/', '', strtoupper($ref));
        if (strlen($letters) > 3) {
            return self::MAX_COLUMNS; // past the last column a sheet can have
        }
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return max(0, $n - 1);
    }

    /** The text in the element the reader is on, without the reading aids Excel keeps beside some Japanese text. */
    private static function text(XMLReader $xml): string
    {
        $out = '';
        self::inside($xml, static function (string $name, string $parent) use ($xml, &$out): void {
            if ($name === 't' && $parent !== 'rPh') {
                $out .= mb_substr($xml->readString(), 0, max(0, self::MAX_CELL - mb_strlen($out)));
            }
        });

        return $out;
    }

    /** The `v` in the cell the reader is on. */
    private static function value(XMLReader $xml): string
    {
        $out = '';
        self::inside($xml, static function (string $name) use ($xml, &$out): void {
            if ($name === 'v') {
                $out = mb_substr($xml->readString(), 0, self::MAX_CELL);
            }
        });

        return $out;
    }

    /**
     * Calls back for each element inside the one the reader is on, and leaves
     * the reader at its end.
     *
     * @param callable(string, string): void $each the element's name and its parent's
     */
    private static function inside(XMLReader $xml, callable $each): void
    {
        if ($xml->isEmptyElement) {
            return;
        }
        $depth = $xml->depth;
        $names = [$depth => $xml->localName];
        for ($seen = 0; $xml->read(); $seen++) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth <= $depth) {
                return;
            }
            if ($seen > self::MAX_CELL * 4) {
                throw new ContactRejectedException('The Excel file is too large to read', 422, ['code' => 'excel_large']);
            }
            if ($xml->nodeType === XMLReader::ELEMENT) {
                $names[$xml->depth] = $xml->localName;
                $each($xml->localName, $names[$xml->depth - 1] ?? '');
            }
        }
    }

    /**
     * Reads one part of the package node by node, until `$each` returns false.
     *
     * @param callable(XMLReader): bool $each
     * @return bool|null null when the part is not there, false when it can't be read
     */
    private static function walk(ZipArchive $zip, string $name, callable $each): ?bool
    {
        $path = tempnam(sys_get_temp_dir(), 'whity-part-');
        if ($path === false) {
            throw new \RuntimeException('temp file');
        }
        $previous = libxml_use_internal_errors(true);
        $xml = new XMLReader();
        try {
            if (!self::unpack($zip, $name, $path)) {
                return null;
            }
            if ($xml->open($path, null, LIBXML_NONET | LIBXML_COMPACT) !== true) {
                return false;
            }
            for ($nodes = 0; $xml->read(); $nodes++) {
                if ($xml->nodeType === XMLReader::DOC_TYPE) {
                    return false;
                }
                if ($nodes > self::MAX_NODES) {
                    throw new ContactRejectedException('The Excel file is too large to read', 422, ['code' => 'excel_large']);
                }
                if (!$each($xml)) {
                    return true;
                }
            }

            $last = libxml_get_last_error();

            return $last === false || $last->level !== LIBXML_ERR_FATAL;
        } finally {
            $xml->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            @unlink($path);
        }
    }

    /** Unpacks one part to a file, piece by piece; false when it is not there. */
    private static function unpack(ZipArchive $zip, string $name, string $path): bool
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            return false;
        }
        if ((int) $stat['size'] > self::MAX_UNPACKED) {
            throw new ContactRejectedException('The Excel file is too large to read', 422, ['code' => 'excel_large']);
        }
        $from = $zip->getStream($name);
        $to = fopen($path, 'wb');
        if (!is_resource($from) || $to === false) {
            return false;
        }
        try {
            if ((int) stream_copy_to_stream($from, $to, self::MAX_UNPACKED + 1) > self::MAX_UNPACKED) {
                throw new ContactRejectedException('The Excel file is too large to read', 422, ['code' => 'excel_large']);
            }

            return true;
        } finally {
            fclose($from);
            fclose($to);
        }
    }

    /** A small part, whole. */
    private static function entry(ZipArchive $zip, string $name): ?string
    {
        $data = $zip->getFromName($name, self::MAX_INDEX + 1);
        if ($data === false) {
            return null;
        }
        if (strlen($data) > self::MAX_INDEX) {
            throw new ContactRejectedException('The Excel file is too large to read', 422, ['code' => 'excel_large']);
        }

        return $data;
    }

    private static function xml(string $xml): ?\SimpleXMLElement
    {
        if (preg_match('/<!DOCTYPE/i', $xml) === 1) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);

            return $doc === false ? null : $doc;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
