<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Import;

use PHPUnit\Framework\TestCase;
use Whity\Core\Import\ImportWhy;

/** #3480: why a row stays out, as a sentence and as a code the screen words. */
final class ImportWhyTest extends TestCase
{
    public function testARowKeepsTheSentenceAndTheCodeWithItsValues(): void
    {
        self::assertSame(
            ['action' => 'skip', 'reason' => 'Sale price is not an amount in JOD', 'why' => ['code' => 'amount_wrong', 'field' => 'sale_price', 'currency' => 'JOD']],
            ImportWhy::skip('amount_wrong', ['field' => 'sale_price', 'currency' => 'JOD'], 'Sale price')
        );
        // What somebody typed is never read as one of our own places.
        self::assertSame('There is no place called "{max}"', ImportWhy::skip('place_unknown', ['place' => '{max}'])['reason']);
    }

    public function testTheScreenHasWordsForEveryCode(): void
    {
        $root = dirname(__DIR__, 4);
        [$refused, $rows] = explode('/** Why a row was left out. */', (string) file_get_contents($root . '/web/components/import/use-import-words.ts'));
        foreach (array_keys(ImportWhy::ROWS) as $code) {
            self::assertStringContainsString("          {$code}: t('import.why.", $rows, $code);
        }

        $codes = [];
        foreach (['Contacts/Import/SpreadsheetReader', 'Contacts/Import/ContactImportService', 'Inventory/Import/InventoryImports', 'Import/Sources/SourceImports', 'Proposals/OptionImports'] as $file) {
            preg_match_all("/(?:'code' => (?:[^\\]]*\\? '([a-z_0-9]+)' : )?|422, )'([a-z_0-9]+)'/", (string) file_get_contents("{$root}/src/Core/{$file}.php"), $found);
            array_push($codes, ...array_filter($found[1]), ...$found[2]);
        }
        $codes = array_unique($codes);
        self::assertGreaterThan(22, count($codes));
        foreach ($codes as $code) {
            self::assertStringContainsString("          {$code}: t('import.", $refused, $code);
        }
    }
}
