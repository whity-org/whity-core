<?php

declare(strict_types=1);

namespace Tests\Unit\Contacts;

use PHPUnit\Framework\TestCase;
use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\Contacts\Import\ColumnMatcher;
use Whity\Core\Contacts\Import\SpreadsheetReader;
use Whity\Core\Contacts\PhoneNumber;
use ZipArchive;

/**
 * Reading a spreadsheet, finding its header and matching its columns
 * (WHIT-953, `TplImport` steps 1 and 2).
 */
final class ImportReadingTest extends TestCase
{
    public function testCsvWithSemicolonsAndATitleRowAbove(): void
    {
        $csv = "\u{FEFF}Example Bakery customers, 2026\n\nName;Mobile;Email\nAmro Saleh;079 123 4567;amro@example.com\n;;\nAwss Haddad;00962791112222;\n";
        $rows = SpreadsheetReader::read($csv, 'customers.csv');

        self::assertSame(['Example Bakery customers, 2026'], $rows[0]);
        self::assertSame(1, SpreadsheetReader::headerIndex($rows));
        self::assertSame(['Name', 'Mobile', 'Email'], $rows[1]);
        self::assertCount(4, $rows, 'blank rows are dropped');
    }

    public function testXlsxWithSharedAndInlineStringsAndLongNumbers(): void
    {
        $rows = SpreadsheetReader::read(self::xlsx(), 'suppliers.xlsx');

        self::assertSame(['Name', 'Tax number', 'Type'], $rows[0]);
        self::assertSame(['Ahmad Khalil Supplies', '12345678901', 'supplier'], $rows[1]);
        self::assertSame(['Emad Nasser', '', 'both'], $rows[2]);
    }

    public function testTheMemoryUsedDependsOnTheRowsNotOnTheFile(): void
    {
        $strings = self::xlsx([
            // Two million strings nobody's row shows, after the ones the rows do.
            'xl/sharedStrings.xml' => '<sst><si><t>Name</t></si><si><t>Tax number</t></si><si><t>supplier</t></si>' . str_repeat('<si/>', 2_000_000) . '</sst>',
        ]);
        $sheet = self::xlsx([
            'xl/worksheets/data.xml' => '<worksheet><sheetData><row><c t="str"><v>Name</v></c></row>' . str_repeat('<row/>', 2_000_000) . '</sheetData></worksheet>',
        ]);

        // Linux forgets the highest point so far, so that it is this test's own.
        @file_put_contents('/proc/self/clear_refs', '5');
        $before = self::peakKilobytes();
        self::assertSame(['Name', 'Tax number', 'Type'], SpreadsheetReader::read($strings, 'suppliers.xlsx')[0]);
        self::assertSame([['Name']], SpreadsheetReader::read($sheet, 'suppliers.xlsx'));
        if ($before === null) {
            self::markTestSkipped('The memory of the whole process is not shown here.');
        }
        // Read whole, either file took over 200 MB.
        self::assertLessThan(100_000, self::peakKilobytes() - $before);
    }

    public function testASheetWithManyNodesIsRefusedInPlainWords(): void
    {
        $this->expectException(ContactRejectedException::class);
        SpreadsheetReader::read(self::xlsx([
            'xl/worksheets/data.xml' => '<worksheet><sheetData>' . str_repeat('<row/>', 7_000_000) . '</sheetData></worksheet>',
        ]), 'suppliers.xlsx');
    }

    public function testASheetThatIsBrokenOrDeclaresItsOwnRulesIsRefused(): void
    {
        foreach (['<worksheet><sheetData><row>', '<!DOCTYPE worksheet [<!ENTITY a "b">]><worksheet><sheetData/></worksheet>'] as $sheet) {
            try {
                SpreadsheetReader::read(self::xlsx(['xl/worksheets/data.xml' => $sheet]), 'suppliers.xlsx');
                self::fail('it was read');
            } catch (ContactRejectedException $e) {
                self::assertSame('The Excel sheet could not be read', $e->clientMessage);
            }
        }
    }

    public function testColumnsPastTheLastOneAreLeftOut(): void
    {
        $rows = SpreadsheetReader::read(self::xlsx([
            'xl/worksheets/data.xml' => '<worksheet><sheetData><row r="1"><c r="A1" t="str"><v>Name</v></c><c r="ZZZZZZZZZZZZZZZZZZZZ1" t="str"><v>x</v></c></row></sheetData></worksheet>',
        ]), 'suppliers.xlsx');

        self::assertSame([['Name']], $rows);
    }

    /** The most memory the process has used, what XML libraries take included; PHP's own count leaves that out. */
    private static function peakKilobytes(): ?int
    {
        $status = @file_get_contents('/proc/self/status');

        return is_string($status) && preg_match('/^VmHWM:\s+(\d+) kB/m', $status, $m) === 1 ? (int) $m[1] : null;
    }

    public function testOldExcelAndEmptyFilesAreRefusedInPlainWords(): void
    {
        try {
            SpreadsheetReader::read('whatever', 'old.xls');
            self::fail('an .xls was read');
        } catch (ContactRejectedException $e) {
            self::assertStringContainsString('.xlsx or CSV', $e->clientMessage);
        }
        $this->expectException(ContactRejectedException::class);
        SpreadsheetReader::read('', 'empty.csv');
    }

    public function testMatcherSuggestsByNameThenContentAndSkipsEmptyColumns(): void
    {
        $columns = ColumnMatcher::suggest(
            ['الاسم', 'Customer phone', 'Blank', 'Contact', ''],
            [
                ['Example Bakery', '0791234567', '', 'Amro Saleh', 'ibrahim@example.com'],
                ['Corner Café', '0797654321', '', 'Ibrahim Mansour', 'emad@example.com'],
            ],
        );

        self::assertSame(['target' => 'name', 'confidence' => 'sure'], $columns[0]['suggestion']);
        self::assertSame(['target' => 'phone', 'confidence' => 'doubtful'], $columns[1]['suggestion']);
        self::assertTrue($columns[2]['empty']);
        self::assertNull($columns[2]['suggestion']);
        self::assertSame(['target' => 'contact_person', 'confidence' => 'sure'], $columns[3]['suggestion']);
        self::assertSame(['target' => 'email', 'confidence' => 'doubtful'], $columns[4]['suggestion']);
        self::assertSame(['0791234567', '0797654321'], $columns[1]['examples']);
    }

    public function testMatcherOffersTheWorkspacesOwnFields(): void
    {
        $columns = ColumnMatcher::suggest(['Name', 'Preferred branch'], [['A', 'Abdoun']], ['field:preferred_branch' => ['Preferred branch']]);

        self::assertSame('field:preferred_branch', $columns[1]['suggestion']['target'] ?? null);
    }

    public function testPhoneNumbersAreTidied(): void
    {
        self::assertSame(['value' => '+962791234567', 'fixed' => true], PhoneNumber::tidy('079 123 4567', '+962'));
        self::assertSame(['value' => '+962791234567', 'fixed' => false], PhoneNumber::tidy('00962-79-123-4567', '962'));
        self::assertSame(['value' => '0791234567', 'fixed' => false], PhoneNumber::tidy('٠٧٩١٢٣٤٥٦٧'));
        self::assertNull(PhoneNumber::tidy('call me'));
        self::assertNull(PhoneNumber::countryCode('+0'));
    }

    /** @param array<string, string> $parts parts to put in place of the usual ones */
    private static function xlsx(array $parts = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx-test-');
        self::assertIsString($path);
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
        $rel = 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $zip->addFromString('xl/workbook.xml', "<workbook {$ns} {$rel}><sheets><sheet name=\"Suppliers\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="worksheet" Target="worksheets/data.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', "<sst {$ns}><si><t>Name</t></si><si><r><t>Tax </t></r><r><t>number</t></r></si><si><t>supplier</t></si></sst>");
        $zip->addFromString('xl/worksheets/data.xml', "<worksheet {$ns}><sheetData>"
            . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="inlineStr"><is><t>Type</t></is></c></row>'
            . '<row r="2"><c r="A2" t="inlineStr"><is><t>Ahmad Khalil Supplies</t></is></c><c r="B2"><v>1.2345678901E10</v></c><c r="C2" t="s"><v>2</v></c></row>'
            . '<row r="3"><c r="A3" t="str"><v>Emad Nasser</v></c><c r="C3" t="inlineStr"><is><t>both</t></is></c></row>'
            . '</sheetData></worksheet>');
        foreach ($parts as $name => $xml) {
            $zip->addFromString($name, $xml);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
