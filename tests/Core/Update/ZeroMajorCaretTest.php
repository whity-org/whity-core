<?php

declare(strict_types=1);

namespace Tests\Core\Update;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Update\ZeroMajorCaret;

/**
 * WHIT-587 item 6: a caret on a zero-major version loads today and is refused
 * by the next minor release. The host warns while the plugin still works.
 */
final class ZeroMajorCaretTest extends TestCase
{
    public function testWarnsForTheCaseThatBrokeARealUpdate(): void
    {
        // On 0.1.x, '^0.1' loads; 0.2.0 then quarantined the plugin.
        $warning = ZeroMajorCaret::warning('^0.1', '0.1.0', 'core');

        $this->assertNotNull($warning);
        $this->assertStringContainsString("requires core '^0.1'", $warning);
        $this->assertStringContainsString('>=0.1.0 <0.2.0', $warning);
        $this->assertStringContainsString('will refuse 0.2.0', $warning);
        $this->assertStringContainsString("'>=0.1 <1.0'", $warning);
    }

    public function testNamesWhatTheConstraintIsAgainst(): void
    {
        $warning = ZeroMajorCaret::warning('^0.4', '0.4.2', 'plugin SDK');

        $this->assertNotNull($warning);
        $this->assertStringContainsString("requires plugin SDK '^0.4'", $warning);
        $this->assertStringContainsString('will refuse 0.5.0', $warning);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function silentCases(): iterable
    {
        yield 'no caret at all' => ['>=0.2', '0.2.31'];
        yield 'tilde, not caret' => ['~0.2.0', '0.2.31'];
        yield 'caret on a major of 1 or more' => ['^1.21', '1.27.0'];
        yield 'already refused today (the gate says more)' => ['^0.1', '0.2.31'];
        yield 'next minor accepted by an alternative' => ['^0.2 || ^0.3', '0.2.31'];
        yield 'explicit range past the next minor' => ['^0.2 || >=0.3 <1.0', '0.2.31'];
        yield 'unparseable constraint' => ['^0.2 not a constraint!!', '0.2.31'];
        yield 'unparseable host version' => ['^0.2', 'dev-main'];
        yield 'empty constraint' => ['', '0.2.31'];
    }

    #[DataProvider('silentCases')]
    public function testSaysNothingWhenThereIsNothingToWarnAbout(string $constraint, string $host): void
    {
        $this->assertNull(ZeroMajorCaret::warning($constraint, $host, 'core'));
    }

    public function testCaretWithPatchStillWarns(): void
    {
        $this->assertNotNull(ZeroMajorCaret::warning('^0.2.5', '0.2.31', 'core'));
    }

    public function testCaretAlongsideALiveAlternativeThatStopsAtTheNextMinor(): void
    {
        // Both halves refuse 0.3.0, so the warning still applies.
        $this->assertNotNull(ZeroMajorCaret::warning('^0.1 || ^0.2', '0.2.31', 'core'));
    }
}
