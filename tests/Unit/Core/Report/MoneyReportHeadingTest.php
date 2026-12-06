<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Report;

use PHPUnit\Framework\TestCase;
use Whity\Core\Accounting\MoneyReports;

/**
 * A money report's heading (WHIT-1537): in Arabic the date range is a
 * left-to-right run isolated from the right-to-left name, so the PDF does not
 * print the two dates in the wrong order; English is unchanged.
 */
final class MoneyReportHeadingTest extends TestCase
{
    public function testEnglishHeadingIsUnchanged(): void
    {
        self::assertSame(
            'Profit and loss, 2026-12-01 – 2026-12-06',
            MoneyReports::heading('Profit and loss', '2026-12-01 – 2026-12-06', 'en')
        );
    }

    public function testArabicHeadingIsolatesTheDates(): void
    {
        self::assertSame(
            "الأرباح والخسائر، \u{2066}2026-12-01 – 2026-12-06\u{2069}",
            MoneyReports::heading('الأرباح والخسائر', '2026-12-01 – 2026-12-06', 'ar')
        );
        self::assertStringContainsString("\u{2066}2026-12-06\u{2069}", MoneyReports::heading('الميزانية', '2026-12-06', 'ar-JO'));
    }
}
