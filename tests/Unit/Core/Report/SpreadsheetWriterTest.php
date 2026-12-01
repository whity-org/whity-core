<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Report;

use PHPUnit\Framework\TestCase;
use Whity\Core\Contacts\Import\SpreadsheetReader;
use Whity\Core\Report\ReportAssembler;
use Whity\Core\Report\ReportColumn;
use Whity\Core\Report\SpreadsheetWriter;

/**
 * A report as an Excel workbook (WHIT-1461): one sheet, a heading row,
 * amounts as numbers that keep their decimals, text that never becomes a
 * formula, right to left in Arabic, and readable by core's own reader.
 */
final class SpreadsheetWriterTest extends TestCase
{
    public function testAWorkbookCoreCanReadBack(): void
    {
        $bytes = SpreadsheetWriter::xlsx('Profit and loss, 2025-01-01 – 2025-12-31', $this->columns(), [
            ['code' => '4100', 'account' => 'Sales', 'amount' => '1000.000'],
            ['account' => 'Net profit', 'amount' => '-12.500'],
        ]);

        self::assertStringStartsWith("PK\x03\x04", $bytes);
        self::assertSame([
            ['Code', 'Account', 'Amount'],
            ['4100', 'Sales', '1000.000'],
            ['', 'Net profit', '-12.500'],
        ], SpreadsheetReader::read($bytes, 'report.xlsx'));
    }

    public function testAmountsAreNumbersWithTheirDecimalsAndTextIsNeverAFormula(): void
    {
        $sheet = $this->part(SpreadsheetWriter::xlsx('T', $this->columns(), [
            ['code' => '=HYPERLINK("http://x")', 'account' => '<b>&', 'amount' => '116.500'],
            ['account' => 'Whole', 'amount' => 42],
        ]), 'xl/worksheets/sheet1.xml');

        self::assertStringContainsString('<c r="C2" s="5"><v>116.500</v></c>', $sheet, 'three decimals: style 2 + 3');
        self::assertStringContainsString('<c r="C3" s="2"><v>42</v></c>', $sheet);
        self::assertStringContainsString('t="inlineStr"><is><t xml:space="preserve">=HYPERLINK(&quot;http://x&quot;)</t>', $sheet);
        self::assertStringNotContainsString('<f>', $sheet);
        self::assertStringContainsString('&lt;b&gt;&amp;', $sheet);
    }

    public function testArabicIsRightToLeftAndTheSheetNameIsOneExcelAccepts(): void
    {
        $bytes = SpreadsheetWriter::xlsx('الأرباح/والخسائر: [2025] ومن بعدها الكثير من الكلام', $this->columns(), [], true);

        self::assertStringContainsString('rightToLeft="1"', $this->part($bytes, 'xl/worksheets/sheet1.xml'));
        $name = SpreadsheetWriter::sheetName('الأرباح/والخسائر: [2025] ومن بعدها الكثير من الكلام');
        self::assertLessThanOrEqual(31, mb_strlen($name));
        self::assertDoesNotMatchRegularExpression('/[\[\]:*?\/\\\\]/u', $name);
        self::assertSame('Report', SpreadsheetWriter::sheetName('[]'));
    }

    public function testAColumnPastZIsLetteredAsExcelDoes(): void
    {
        $columns = [];
        $row = [];
        for ($i = 0; $i < 28; $i++) {
            $columns[] = ReportColumn::text('c' . $i, 'C' . $i);
            $row['c' . $i] = 'v' . $i;
        }
        $sheet = $this->part(SpreadsheetWriter::xlsx('Wide', $columns, [$row]), 'xl/worksheets/sheet1.xml');

        self::assertStringContainsString('<c r="Z2"', $sheet);
        self::assertStringContainsString('<c r="AA2"', $sheet);
        self::assertStringContainsString('<c r="AB2"', $sheet);
    }

    public function testAPrintedAmountIsGroupedAndNeverRounded(): void
    {
        self::assertSame('1,234,567.125', ReportAssembler::amount('1234567.125'));
        self::assertSame('-0.125', ReportAssembler::amount('-0.125'));
        self::assertSame('999', ReportAssembler::amount(999));
        self::assertSame('n/a', ReportAssembler::amount('n/a'));
        self::assertTrue(ReportColumn::amount('a', 'A')->isTrailingAligned());
    }

    /** @return list<ReportColumn> */
    private function columns(): array
    {
        return [ReportColumn::text('code', 'Code'), ReportColumn::text('account', 'Account'), ReportColumn::amount('amount', 'Amount')];
    }

    private function part(string $bytes, string $name): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'wxt');
        file_put_contents($path, $bytes);
        try {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path) === true);
            $part = $zip->getFromName($name);
            $zip->close();
            self::assertIsString($part);

            return $part;
        } finally {
            @unlink($path);
        }
    }
}
