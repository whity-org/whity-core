<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Import;

use PHPUnit\Framework\TestCase;
use Tests\Support\SkippedRowsInAnyLanguage;
use Whity\Core\Import\ImportKind;
use Whity\Core\Import\ImportKinds;
use Whity\Core\Import\ImportWhy;
use Whity\Core\Import\SkippedRowWords;

/** #3480: the file of skipped rows says why in the reader's language, from the committed Arabic. */
final class SkippedRowWordsTest extends TestCase
{
    use SkippedRowsInAnyLanguage;

    public function testAnArabicReaderGetsArabicReasonsWithTheScreensNames(): void
    {
        $words = $this->words('ar');

        self::assertSame(['الصف', 'السبب', 'SKU'], $words->header(['SKU']));
        $said = $words->reason('test.items', ImportWhy::skip('amount_wrong', ['field' => 'sale_price', 'currency' => 'JOD'], 'Sale price'));
        self::assertStringContainsString('سعر البيع', $said);
        self::assertStringContainsString('JOD', $said);
        // What somebody typed is never read as one of our own places.
        self::assertStringContainsString('{product}', $words->reason('test.items', ImportWhy::skip('place_unknown', ['place' => '{product}'])));
    }

    public function testAFieldOfTheWorkspacesOwnGoesByItsNameInTheReadersLanguage(): void
    {
        $said = $this->words('ar')->reason('test.items', ImportWhy::skip('own_not_number', ['name' => 'Shirt size', 'name_ar' => 'مقاس القميص']));
        self::assertStringContainsString('مقاس القميص', $said);
        self::assertStringNotContainsString('Shirt', $said);
    }

    public function testEveryReasonIsTheScreensOwnAndLeavesNoPlaceEmpty(): void
    {
        $screen = (string) file_get_contents(dirname(__DIR__, 4) . '/web/components/import/use-import-words.ts')
            . file_get_contents(dirname(__DIR__, 4) . '/web/components/contacts/use-own-field-words.ts');
        $words = $this->words('ar');
        foreach (ImportWhy::ROWS as $code => $english) {
            self::assertStringContainsString("        {$code}: t('" . SkippedRowWords::keyFor($code) . "'", $screen, $code);

            preg_match_all('/\{([a-z]+)\}/', $english, $places);
            $values = array_fill_keys(array_diff($places[1], ['label']), 'X');
            if (in_array('label', $places[1], true)) {
                $values += in_array($code, ['same_options', 'variants_plain', 'variants_other', 'variant_first'], true) ? ['options' => 'X'] : ['field' => 'sale_price'];
            }
            $said = $words->reason('test.items', ImportWhy::skip($code, $values, 'X'));
            self::assertMatchesRegularExpression('/\p{Arabic}/u', $said, $code);
            self::assertDoesNotMatchRegularExpression('/\{[a-z]+\}/', $said, $code);
        }
    }

    public function testAnEnglishReaderAndARowWithNoCodeKeepTheSentence(): void
    {
        $row = ImportWhy::skip('no_name');
        self::assertSame('No name', $this->words('en')->reason('test.items', $row));
        self::assertSame(['Row', 'Reason'], $this->words('en')->header([]));
        self::assertSame('From before', $this->words('ar')->reason('test.items', ['reason' => 'From before']));
    }

    private function words(string $language): SkippedRowWords
    {
        $none = ['en' => '', 'ar' => ''];
        $kinds = new ImportKinds();
        $kinds->register(new ImportKind(
            key: 'test.items',
            label: ['en' => 'Items', 'ar' => 'الأصناف'],
            description: ['en' => '', 'ar' => ''],
            permissions: [],
            path: '/api/v1/test',
            area: 'test',
            back: ['href' => '/', 'label' => ['en' => '', 'ar' => '']],
            targets: ['sale_price' => ['en' => 'Sale price', 'ar' => 'سعر البيع']],
            required: [],
            options: [],
            words: ['title' => $none, 'create' => $none, 'update' => $none, 'run' => $none],
        ));

        return self::skippedRowWords($language, $kinds);
    }
}
