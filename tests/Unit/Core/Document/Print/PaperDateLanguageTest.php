<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\Print;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Document\Embed\DocumentEmbedRegistry;
use Whity\Core\Document\Fields\DocumentFieldRegistry;
use Whity\Core\Document\Fields\FieldLabels;
use Whity\Core\Document\Fields\TodayFieldProvider;
use Whity\Core\Document\Issuing\WorkerDocumentParts;
use Whity\Core\Document\Print\PrintLabels;
use Whity\Core\Document\Print\SourceDocumentPrinter;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;

/** The dates and the words Whity adds to a paper are in the paper's language, whoever prints it (WHIT-1854, WHIT-1855). */
final class PaperDateLanguageTest extends TestCase
{
    private PDO $pdo;
    private SettingsService $settings;
    private DocumentFieldRegistry $fields;
    private SourceDocumentPrinter $printer;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (81, 'Example Bakery', 'example-bakery')");
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->settings->setTenant(81, SettingsRegistry::COMPANY_NAME, 'Example Bakery');
        $this->fields = new DocumentFieldRegistry();
        $this->shipTheArabicWords();
        $this->printedBy(null);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** @return iterable<string, array{?string, string, string, string}> */
    public static function papers(): iterable
    {
        yield 'an Arabic paper, printed by somebody reading English' => ['en', 'ar', 'Asia/Amman', '6 كانون الأول 2026'];
        yield 'the same where the country says ديسمبر' => ['en', 'ar', 'Africa/Cairo', '6 ديسمبر 2026'];
        yield 'an English paper, printed by somebody reading Arabic' => ['ar', 'en', 'Asia/Amman', '6 December 2026'];
        yield 'an Arabic paper, printed by a background job' => [null, 'ar', 'Asia/Amman', '6 كانون الأول 2026'];
        yield 'an English paper, printed by a background job' => [null, 'en', 'Asia/Amman', '6 December 2026'];
        yield 'reader and paper in Arabic' => ['ar', 'ar', 'Asia/Amman', '6 كانون الأول 2026'];
    }

    #[DataProvider('papers')]
    public function testTheDateAtTheTopIsInThePapersLanguage(?string $reader, string $paper, string $zone, string $date): void
    {
        $this->settings->setTenant(81, SettingsRegistry::TIMEZONE, $zone);
        $values = $this->valuesFor($reader);

        self::assertContains($date, $this->letterheadLines($paper, $values));
        self::assertStringContainsString($date, $this->frame($paper, $values));
        self::assertSame('Dated ' . $date, $this->payload($paper, $values, [])['content'][1]['text'], 'the Today field in the text');
    }

    #[DataProvider('papers')]
    public function testTheWordsWhityAddsAreInThePapersLanguage(?string $reader, string $paper, string $zone, string $date): void
    {
        $this->settings->setTenant(81, SettingsRegistry::TIMEZONE, $zone);
        $values = $this->valuesFor($reader);
        $this->printedBy($reader);

        self::assertSame(
            $paper === 'ar'
                ? ['المرجع LET-7', 'صفحة {{page}} من {{pages}} · LET-7', 'Supplier letter · تتمة']
                : ['Ref LET-7', 'Page {{page}} of {{pages}} · LET-7', 'Supplier letter · continued'],
            $this->words($paper, $values),
        );
    }

    /** Printing it again, whoever does, gives the words and the dates it was issued with. */
    public function testAPaperAlreadyIssuedKeepsItsWordsAndTheDateInItsText(): void
    {
        $this->settings->setTenant(81, SettingsRegistry::TIMEZONE, 'Asia/Amman');
        $issued = ['today' => '29 October 2026'];
        $this->printedBy('en');

        self::assertSame(['Ref LET-7', 'Page {{page}} of {{pages}} · LET-7', 'Supplier letter · continued'], $this->words('ar', $issued));
        self::assertSame('Dated 29 October 2026', $this->payload('ar', $issued, [])['content'][1]['text']);
    }

    /** One issued from now on reads the same when somebody else prints it again. */
    public function testAPaperPrintedAgainByAnotherReaderIsTheSame(): void
    {
        $this->settings->setTenant(81, SettingsRegistry::TIMEZONE, 'Asia/Amman');
        $values = $this->valuesFor('en');
        $this->printedBy('en');
        $first = $this->payload('ar', $values, []);
        $this->printedBy('ar');

        self::assertSame($first, $this->payload('ar', $values, []));
    }

    /** A document issued before keeps only `today`, so printing it again changes nothing. */
    public function testAPaperAlreadyIssuedKeepsItsDate(): void
    {
        $this->settings->setTenant(81, SettingsRegistry::TIMEZONE, 'Asia/Amman');

        self::assertContains('29 October 2026', $this->letterheadLines('ar', ['today' => '29 October 2026']));
        self::assertStringContainsString('29 October 2026', $this->frame('ar', ['today' => '29 October 2026']));
    }

    public function testATemplateStillOffersOneTodayInTheReadersLanguage(): void
    {
        $this->settings->setTenant(81, SettingsRegistry::TIMEZONE, 'Asia/Amman');

        self::assertSame('6 كانون الأول 2026', $this->valuesFor('ar')['today']);
        $offered = array_merge(...array_map(static fn (array $g): array => array_column($g['items'], 'path'), $this->fields->groups(81, null)));
        self::assertSame(['today'], $offered);
    }

    /** @return array<string, ?string> */
    private function valuesFor(?string $reader): array
    {
        $this->fields->add(new TodayFieldProvider(
            new FieldLabels($this->labelsFor($reader), new WorkspaceCountry($this->settings)),
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-06 10:00:00'),
        ));
        $resolved = $this->fields->resolve(81, 1, static fn (string $permission): bool => true, null, null);
        self::assertNotNull($resolved);

        return $resolved['values'];
    }

    private function labelsFor(?string $reader): ?ServerLabels
    {
        if ($reader === null) {
            return null;
        }
        $languages = new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter());
        $languages->setCurrentLanguage($reader);
        self::assertSame($reader, $languages->getCurrentLanguageCode());

        return new ServerLabels($languages);
    }

    /** The printer as a request by this reader has it, or as a background job does. */
    private function printedBy(?string $reader): void
    {
        $embeds = new DocumentEmbedRegistry();
        $labels = $reader !== null
            ? new PrintLabels($this->labelsFor($reader))
            : (new WorkerDocumentParts($this->pdo, $this->settings, new HookManager(), $this->fields, $embeds, [], sys_get_temp_dir()))->printLabels();
        $this->printer = new SourceDocumentPrinter($this->fields, $embeds, $this->settings, printLabels: $labels);
    }

    /** The Arabic of the words on a page, as Whity ships it. */
    private function shipTheArabicWords(): void
    {
        $arabic = (new LanguageRepository($this->pdo))->findByCode('ar');
        self::assertNotNull($arabic);
        $file = json_decode((string) file_get_contents(dirname(__DIR__, 5) . '/database/i18n/ar/documents.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($file);
        $words = $file['keys'] ?? null;
        self::assertIsArray($words);
        $translations = new TranslationRepository($this->pdo);
        foreach (['print.reference', 'print.pageOf', 'print.continued'] as $key) {
            self::assertIsString($words[$key] ?? null);
            $translations->create($arabic->id, 'documents', $key, $words[$key], null);
        }
    }

    /**
     * The reference at the top, the foot of the page and the head of the pages after the first.
     *
     * @param array<string, ?string> $values
     * @return list<string>
     */
    private function words(string $paper, array $values): array
    {
        $payload = $this->payload($paper, $values, []);

        return [$payload['content'][0]['end']['lines'][0], $payload['footer']['start'], $payload['header']['end']];
    }

    /**
     * @param array<string, ?string> $values
     * @return list<string>
     */
    private function letterheadLines(string $paper, array $values): array
    {
        $top = $this->payload($paper, $values, [])['content'][0];
        self::assertSame('letterhead', $top['type']);

        return $top['end']['lines'];
    }

    /** @param array<string, ?string> $values */
    private function frame(string $paper, array $values): string
    {
        $payload = $this->payload($paper, $values, ['form' => ['header' => 'official']]);
        self::assertSame('official', $payload['header']['layout']);

        return json_encode($payload['content'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, ?string> $values
     * @param array<string, mixed>   $tokens
     * @return array<string, mixed>
     */
    private function payload(string $paper, array $values, array $tokens): array
    {
        return $this->printer->payload(
            $this->printer->printer(81, 1, static fn (string $permission): bool => true, 5, $values, null, $paper),
            81,
            ['title' => 'Supplier letter', 'lang' => $paper, 'page' => [], 'blocks' => [['id' => 'a', 'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Dated '], ['type' => 'field', 'path' => 'today', 'label' => 'Today']]]]],
            'LET-7',
            $values,
            ['tokens' => $tokens],
            5,
        );
    }
}
