<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Tenant\Export;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Tenant\Export\ExportPackage;
use Whity\Core\Tenant\Export\ExportReadme;
use Whity\Core\Tenant\Export\ExportResult;
use Whity\Core\Tenant\Export\PluginExportWriter;
use ZipArchive;

/** The ZIP of "Download everything", its README, and what a plugin may write in it (WHIT-1367). */
final class ExportPackageTest extends TestCase
{
    private string $root;
    private ExportPackage $package;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/export-package-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->package = new ExportPackage($this->root);
    }

    protected function tearDown(): void
    {
        $this->package->discard();
        rmdir($this->root);
    }

    public function testNothingStaysOnTheDiskAfterwards(): void
    {
        self::assertCount(1, glob($this->root . '/whity-export-*') ?: []);
        $this->package->text('a.txt', 'a');
        $this->package->text('b.txt', 'b');
        $this->package->pack();
        $this->package->discard();

        self::assertSame([], array_diff(scandir($this->root) ?: [], ['.', '..']));
    }

    /** WHIT-2076: a worker that was stopped never tidied up after itself. */
    public function testTheNextCopyClearsWhatAStoppedOneLeft(): void
    {
        $old = $this->root . '/whity-export-old';
        $other = $this->root . '/something-else';
        foreach ([$old, $other] as $directory) {
            mkdir($directory, 0700);
            file_put_contents($directory . '/0', 'records');
            touch($directory, time() - 90000);
        }

        ExportPackage::clearLeftBehind($this->root);

        self::assertDirectoryDoesNotExist($old);
        self::assertFileExists($other . '/0', 'only its own folders');
        self::assertCount(1, glob($this->root . '/whity-export-*') ?: [], 'the one being made stays');
        unlink($other . '/0');
        rmdir($other);
    }

    public function testOnlyWhatIsNotCompressedYetIsCompressed(): void
    {
        $long = str_repeat('the same words ', 500);
        $this->package->text('words.txt', $long);
        $this->package->add('picture.png', static fn ($stream) => ExportPackage::put($stream, $long), true);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->package->pack()));
        $words = $zip->statName('words.txt');
        $picture = $zip->statName('picture.png');
        $zip->close();

        self::assertIsArray($words);
        self::assertIsArray($picture);
        self::assertSame(ZipArchive::CM_DEFLATE, $words['comp_method']);
        self::assertSame(ZipArchive::CM_STORE, $picture['comp_method']);
    }

    #[DataProvider('names')]
    public function testANameEverySystemCanUnpack(string $name, string $safe): void
    {
        self::assertSame($safe, ExportPackage::safeName($name));
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'spaces and dots around it' => [' ..offer.pdf. ', 'offer.pdf'];
        yield 'no way out of the folder' => ['../../a/b:c.pdf', 'a b c.pdf'];
        yield 'Arabic counts letters, not bytes' => [str_repeat('ع', 116) . '.pdf', str_repeat('ع', 116) . '.pdf'];
        yield 'too long keeps its ending' => [str_repeat('ع', 130) . '.pdf', str_repeat('ع', 116) . '.pdf'];
    }

    #[DataProvider('namesOutside')]
    public function testAPluginCannotWriteOutsideItsFolder(string $name): void
    {
        $writer = new PluginExportWriter($this->package, 'shop');
        try {
            $writer->file($name, 'x');
            self::fail("{$name} was taken.");
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Not a name for a file in an export: ' . $name, $e->getMessage());
        }
        self::assertSame([], $this->package->files());
    }

    /** @return list<array{string}> */
    public static function namesOutside(): array
    {
        return [['../a.txt'], ['a..txt'], ['/a.txt'], ['a/b.txt'], ['a.txt/'], ['']];
    }

    public function testWhatAPluginWroteIsCounted(): void
    {
        $writer = new PluginExportWriter($this->package, 'shop');
        self::assertSame(2, $writer->records('orders', [['id' => 1], ['id' => 2]]));
        $writer->file('terms.txt', 'Terms');
        $writer->leftOut(" Card\n numbers ", str_repeat('ع', 400));

        self::assertSame(['plugins/shop/orders.jsonl' => 2], $writer->counts());
        self::assertSame(['plugins/shop/orders.jsonl', 'plugins/shop/terms.txt'], array_keys($this->package->files()));
        self::assertSame([['en' => 'Card numbers', 'ar' => str_repeat('ع', 300)]], $writer->leftOuts());
    }

    public function testTheReadmeSaysWhatIsHereAndWhatIsNot(): void
    {
        $text = ExportReadme::text(
            'Northwind',
            '2026-12-24 10:00 UTC',
            [['count' => 3, 'en' => 'Messages in private chats', 'ar' => 'رسائل في محادثات خاصة']],
            new ExportResult(10, 1, ['files/1 a.pdf'], ['Shop']),
            [['en' => 'Orders: Card numbers', 'ar' => 'Orders: أرقام البطاقات']],
        );
        [$english, $arabic] = explode("\r\n" . str_repeat('-', 60) . "\r\n\r\n", $text);

        self::assertSame(<<<'TEXT'
            Everything in Northwind
            Made on 2026-12-24 10:00 UTC.
            THIS COPY IS NOT COMPLETE. See "Missing" below.

            What is here

            - tables/: Contacts, bookings, quotes, invoices, items and the books, to open in a spreadsheet.
            - data/: Every record, one per line, in JSON. The ids link them to each other. people.jsonl says who is who.
            - files/: Files people added. list.csv says which record each belongs to.
            - documents/: Issued documents, exactly as they were issued.
            - plugins/: What each plugin keeps.
            - manifest.json: How many records of each kind there are, and the checksum of each file.

            Left out

            - Passwords, keys, tokens and other secrets.
            - Work in progress: unsent messages and forms, sign-ins, delivery attempts.
            - What people keep to themselves: notifications, saved signatures, their own display choices.
            - The payment provider's references.
            - Messages in private chats: 3.
            - Orders: Card numbers

            Missing

            - 1 files could not be read. They are marked "missing" in files/list.csv.
            - Shop: its data is not included.

            TEXT, str_replace("\r\n", "\n", $english));
        self::assertStringStartsWith("كل ما في Northwind\r\n", $arabic);
        self::assertStringEndsWith("- Shop: بياناتها غير مضمنة.\r\n", $arabic);
        self::assertSame(substr_count($english, "\r\n"), substr_count($arabic, "\r\n"), 'Both languages say the same things.');
    }
}
