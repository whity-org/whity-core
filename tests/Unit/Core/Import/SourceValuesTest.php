<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Import;

use PHPUnit\Framework\TestCase;
use Whity\Core\Import\Sources\SourceValues;

/**
 * Reading the cells HubSpot, Odoo and QuickBooks write (WHIT-1585).
 */
final class SourceValuesTest extends TestCase
{
    public function testDatesInTheFormsTheToolsWriteThem(): void
    {
        self::assertSame('2026-12-31', SourceValues::date('2026-12-31'));
        self::assertSame('2026-03-01', SourceValues::date('2026-03-01 10:00'));
        self::assertSame('2026-12-31', SourceValues::date('12/31/2026'));
        self::assertSame('2026-12-31', SourceValues::date('31/12/2026', 'dmy'));
        self::assertSame('2026-02-03', SourceValues::date('02/03/26'));
        self::assertSame('2026-03-02', SourceValues::date('02/03/26', 'dmy'));
        self::assertSame('2026-12-10', SourceValues::date('Dec 10, 2026'));
        self::assertNull(SourceValues::date(' '));
    }

    public function testADateThatIsntRealIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SourceValues::date('31/12/2026'); // month first, there is no month 31
    }

    public function testAmountsWithSignsSeparatorsAndBrackets(): void
    {
        self::assertSame(125050, SourceValues::amount('$1,250.50', 'USD'));
        self::assertSame(12500, SourceValues::amount('JOD 12.5', 'JOD'));
        self::assertSame(-3000, SourceValues::amount('(30.00)', 'USD'));
        self::assertSame(-3000, SourceValues::amount('-30', 'USD'));
        self::assertSame(1250, SourceValues::amount('12.500', 'USD'), 'zeros past the currency’s decimals say nothing');
        self::assertNull(SourceValues::amount('', 'USD'));
    }

    public function testAnAmountWithTooManyDecimalsIsRefusedNotRounded(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SourceValues::amount('12.345', 'USD');
    }

    public function testYesAndNo(): void
    {
        self::assertTrue(SourceValues::yes('True'));
        self::assertTrue(SourceValues::yes('2'));
        self::assertFalse(SourceValues::yes('0'));
        self::assertFalse(SourceValues::yes('False'));
        self::assertNull(SourceValues::yes(''));
        self::assertNull(SourceValues::yes('maybe'));
    }
}
