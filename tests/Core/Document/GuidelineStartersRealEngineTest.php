<?php

declare(strict_types=1);

namespace Tests\Core\Document;

use Database\Migrations\RetitleGuidelineInvoiceStarters;
use Database\Migrations\SeedGuidelineDocumentStarters;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Document\DocumentSourceRepository;
use Whity\Core\Document\DocumentSourceStarterSeeder;
use Whity\Core\Document\Print\DocumentPublishCheck;
use Whity\Core\Document\Print\PrintLabels;
use Whity\Core\Document\Print\WhityDocumentPrinter;
use Whity\Core\Tenant\TenantProvisioner;
use Whity\Database\Database;

/**
 * The guideline's 13 document templates as starters (WHIT-843;
 * docs/design/16-documents.md). Runs on SQLite by default and on PostgreSQL
 * when PHPUNIT_PG_DSN is set.
 */
final class GuidelineStartersRealEngineTest extends TestCase
{
    private const DOCUMENTS = [
        'editor.quote', 'editor.invoice', 'editor.credit-note', 'editor.receipt', 'editor.receipt-80mm',
        'editor.statement', 'editor.payment-reminder', 'editor.delivery-note',
        'editor.payslip', 'editor.employment-letter', 'editor.leave-approval',
        'editor.report', 'editor.letter', 'editor.purchase-order',
    ];

    /** Company and Today fields; own fields are checked per starter. */
    private const SHARED_PATHS = ['company.name' => true, 'company.address' => true, 'company.tax_number' => true, 'today' => true];

    private PDO $pdo;
    private Database $db;
    private DocumentSourceStarterSeeder $seeder;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->db = Database::withFactory(fn (): PDO => $this->pdo);
        $this->db->setMaxLifetimeSeconds(86400);
        $this->db->setPingIntervalSeconds(86400);
        $this->db->forceConnect();
        $this->seeder = new DocumentSourceStarterSeeder(new DocumentSourceRepository($this->pdo));
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Clinic', 'clinic')");
    }

    public function testEveryDocumentIsAStarterInEnglishAndInArabic(): void
    {
        $starters = $this->seeder->starters();

        foreach (self::DOCUMENTS as $key) {
            self::assertArrayHasKey($key, $starters);
            self::assertArrayHasKey($key . '.ar', $starters);
            self::assertSame('en', $starters[$key]['lang'] ?? null);
            self::assertSame('ar', $starters[$key . '.ar']['lang'] ?? null);
            self::assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $starters[$key]['title']);
            self::assertMatchesRegularExpression('/\p{Arabic}/u', $starters[$key . '.ar']['title'], $key);
        }
        self::assertSame('Invoice', $starters['editor.invoice']['title'], 'the Tax invoice is what Front Office adds');
        self::assertSame('فاتورة', $starters['editor.invoice.ar']['title']);
        self::assertSame('A5', $starters['editor.receipt']['page']['size'], 'the receipt is A5 (section 16)');
    }

    public function testEveryStarterWouldPublish(): void
    {
        foreach ($this->seeder->starters() as $key => $starter) {
            $paths = self::SHARED_PATHS;
            foreach ($starter['own_fields'] as $field) {
                $paths['template.' . $field['key']] = true;
            }
            self::assertSame([], DocumentPublishCheck::blockers($starter['blocks'], $paths), $key);
            self::assertLessThanOrEqual(50, count($starter['own_fields']), "{$key} fits the draft API's limit");
        }
    }

    public function testAnArabicStarterIsWrittenInArabic(): void
    {
        foreach ($this->seeder->starters() as $key => $starter) {
            if (!str_ends_with($key, '.ar')) {
                continue;
            }
            foreach ($starter['own_fields'] as $field) {
                self::assertMatchesRegularExpression('/\p{Arabic}/u', $field['label'], "{$key}: {$field['key']}");
            }
        }
    }

    /**
     * WHIT-995: an Arabic starter's samples are Arabic too. Codes, numbers,
     * amounts and the [placeholders] stay as they are; no English word does.
     */
    public function testAnArabicStartersSamplesAreArabic(): void
    {
        $allowed = ['CliQ', 'IBAN', 'JOD', 'EXAMPLEBAKERY'];
        foreach ($this->seeder->starters() as $key => $starter) {
            if (!str_ends_with($key, '.ar')) {
                continue;
            }
            foreach ($starter['own_fields'] as $field) {
                $sample = (string) ($field['sample'] ?? '');
                // Drop placeholders and codes (INV-1042, PAY-2026-10-014), then look for English words.
                $rest = (string) preg_replace(['/\[[^\]]*\]/u', '/\b[A-Z]{2,}(-[A-Z0-9]+)+\b/u'], '', $sample);
                preg_match_all('/\b[A-Za-z][A-Za-z]+\b/u', $rest, $words);
                $english = array_values(array_diff($words[0], $allowed));
                self::assertSame([], $english, "{$key}: {$field['key']} sample '{$sample}' carries English");
            }
        }
    }

    /**
     * A published template mustn't print the example: Example Bakery's figures
     * are samples on fields, never typed into the document's text.
     */
    public function testExampleDataIsOnlyEverASample(): void
    {
        foreach (self::DOCUMENTS as $document) {
            foreach ([$document, $document . '.ar'] as $key) {
                $text = $this->plainText($this->seeder->starters()[$key]['blocks']);
                self::assertStringNotContainsString('Example', $text, $key);
                self::assertStringNotContainsString('INV-', $text, $key);
                self::assertDoesNotMatchRegularExpression('/\d+\.\d{3}/', $text, "{$key}: an amount is a field");
            }
        }
    }

    public function testNothingClaimsToBeJoFotara(): void
    {
        foreach ($this->seeder->starters() as $key => $starter) {
            self::assertStringNotContainsStringIgnoringCase('jofotara', (string) json_encode($starter, JSON_UNESCAPED_UNICODE), $key);
            self::assertStringNotContainsString('جوفوترا', (string) json_encode($starter, JSON_UNESCAPED_UNICODE), $key);
        }
    }

    public function testEveryStarterPrintsWithItsSamples(): void
    {
        foreach ($this->seeder->starters() as $key => $starter) {
            if ($starter['kind'] === 'label') {
                continue;
            }
            $values = ['today' => '27 Oct 2026', 'company.name' => 'Example Bakery', 'company.address' => '[Street], Amman', 'company.tax_number' => '[000000000]'];
            foreach ($starter['own_fields'] as $field) {
                $values['template.' . $field['key']] = $field['sample'] ?? '';
            }
            $printer = new WhityDocumentPrinter($values, [], static fn (): ?array => null, static fn (): ?array => null, static fn (): ?string => null, new PrintLabels());
            $payload = $printer->payload(
                ['title' => $starter['title'], 'lang' => $starter['lang'] ?? 'en', 'page' => $starter['page'], 'blocks' => $starter['blocks']],
                ['name' => 'Example Bakery', 'lines' => ['[Street], Amman']],
                null,
                '27 Oct 2026',
            );
            self::assertSame(($starter['lang'] ?? 'en') === 'ar' ? 'rtl' : 'ltr', $payload['direction'], $key);
            self::assertSame([], $printer->missingRequired($starter['blocks']), $key);
            self::assertGreaterThan(1, count($payload['content']), $key);
            if (($starter['page']['size'] ?? 'A4') === 'A5') {
                self::assertSame(148.0, $payload['page']['widthMm'], $key);
                self::assertSame(210.0, $payload['page']['heightMm'], $key);
            }
        }
    }

    public function testAmountsAreEndAlignedInPrint(): void
    {
        $starter = $this->seeder->starters()['editor.invoice'];
        $printer = new WhityDocumentPrinter([], [], static fn (): ?array => null, static fn (): ?array => null, static fn (): ?string => null, new PrintLabels());
        $payload = $printer->payload(['title' => $starter['title'], 'lang' => 'en', 'page' => $starter['page'], 'blocks' => $starter['blocks']], null, null, null);

        $tables = array_values(array_filter($payload['content'], static fn (array $b): bool => $b['type'] === 'table'));
        self::assertSame(['start', 'end', 'end', 'end'], $tables[1]['align']);
    }

    /** WHIT-2198: a list prints the numbers the editor shows, and formatting reaches paper everywhere. */
    public function testListsHeadingsCellsAndCodePrintAsWritten(): void
    {
        $text = static fn (string $t, bool $bold = false): array => [['type' => 'text', 'text' => $t] + ($bold ? ['marks' => [['type' => 'bold']]] : [])];
        $item = static fn (string $t, int $level = 0, string $kind = 'number', bool $bold = false): array => ['type' => $kind, 'level' => $level, 'content' => $text($t, $bold)];
        $blocks = [
            $item('One'), $item('Part', 1), $item('', 1), $item('Part', 1), $item('Two', 0, 'number', true),
            $item('Point', 1, 'bullet'),
            ...array_map(static fn (int $n): array => $item('Clause ' . $n), range(1, 31)),
            ['type' => 'heading', 'level' => 1, 'content' => [...$text('Our '), ...$text('terms', true)]],
            ['type' => 'code', 'text' => "if (a)\n  b"],
            ['type' => 'table', 'columns' => [], 'rows' => [[$text('Plain'), $text('Bold', true)]]],
        ];
        $printer = new WhityDocumentPrinter([], [], static fn (): ?array => null, static fn (): ?array => null, static fn (): ?string => null, new PrintLabels());
        $content = $printer->payload(['title' => 'Terms', 'lang' => 'en', 'blocks' => $blocks], null, null, null)['content'];

        $lists = array_values(array_filter($content, static fn (array $b): bool => $b['type'] === 'list'));
        self::assertSame(['One', 'Part', 'Part', 'Two'], $lists[0]['items']);
        self::assertSame([1, 1, 3, 2], $lists[0]['numbers']);
        self::assertSame([0, 1, 1, 0], $lists[0]['levels']);
        self::assertSame([['text' => 'Two', 'bold' => true]], $lists[0]['itemRuns'][3]);
        self::assertSame([1], $lists[1]['levels']);
        self::assertArrayNotHasKey('numbers', $lists[1]);
        self::assertSame([31], $lists[3]['numbers'], 'a list cut in two goes on counting');

        $of = static fn (string $type): array => array_values(array_filter($content, static fn (array $b): bool => $b['type'] === $type));
        $heading = array_values(array_filter($of('heading'), static fn (array $b): bool => $b['text'] === 'Our terms'))[0];
        self::assertSame([['text' => 'Our '], ['text' => 'terms', 'bold' => true]], $heading['runs']);
        self::assertSame("if (a)\n  b", $of('paragraph')[0]['text']);
        self::assertTrue($of('paragraph')[0]['code']);
        self::assertSame([[null, [['text' => 'Bold', 'bold' => true]]]], $of('table')[0]['cellRuns']);
    }

    public function testTheTitleFaceAndLargePrintReachWhityRender(): void
    {
        $printer = new WhityDocumentPrinter([], [], static fn (): ?array => null, static fn (): ?array => null, static fn (): ?string => null, new PrintLabels());
        $doc = ['title' => 'Terms', 'lang' => 'en', 'blocks' => [['id' => 'p1', 'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hi']]]]];

        $standard = $printer->payload($doc, null, null, null, ['accent' => '#1f5fbf', 'titleFace' => 'readex', 'largePrint' => false]);
        self::assertSame(['accent' => '#1f5fbf'], $standard['theme'], 'the defaults send nothing new');

        $options = $printer->payload($doc, null, null, null, ['accent' => '#1f5fbf', 'titleFace' => 'noto', 'largePrint' => true]);
        self::assertSame(['accent' => '#1f5fbf', 'titleFace' => 'noto', 'largePrint' => true], $options['theme']);
    }

    public function testSampleAmountsAreInTheWorkspacesCurrency(): void
    {
        // US dollars by default (CU.1): two decimals, the symbol, cents in words.
        $usd = $this->seeder->starters();
        $receipt = $this->samples($usd['editor.receipt']);
        self::assertSame('$203.00', $receipt['amount']);
        self::assertSame('Two hundred and three US dollars', $receipt['amount_in_words']);
        self::assertSame('301.60', $this->samples($usd['editor.invoice'])['total']);
        self::assertStringContainsString('Total USD', $this->plainText($usd['editor.invoice']['blocks']));

        // A workspace in dinars gets its samples in dinars, and the same totals.
        $jod = $this->seeder->starters('JOD');
        $receipt = $this->samples($jod['editor.receipt']);
        self::assertSame('JOD 203.000', $receipt['amount']);
        self::assertSame('Two hundred and three Jordanian dinars', $receipt['amount_in_words']);
        self::assertSame('301.600', $this->samples($jod['editor.invoice.ar'])['total']);
        self::assertStringContainsString('الإجمالي (دينار)', $this->plainText($jod['editor.invoice.ar']['blocks']));
    }

    public function testAWorkspaceIsSeededInItsOwnCurrency(): void
    {
        $this->pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('billing.default_currency', 'JOD')");
        TenantProvisioner::coreSteps($this->pdo)[0]->provisionTenant(1, 'Example Bakery');

        $stmt = $this->pdo->prepare("SELECT own_fields FROM document_sources WHERE tenant_id = 1 AND starter_key = 'editor.receipt'");
        $stmt->execute();
        self::assertStringContainsString('JOD 203.000', (string) $stmt->fetchColumn());
    }

    /** WHIT-1837: the samples show the month names the workspace's papers will. */
    public function testAWorkspaceIsSeededWithTheMonthNamesOfItsCountry(): void
    {
        $this->pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('timezone', 'Asia/Amman')");
        TenantProvisioner::coreSteps($this->pdo)[0]->provisionTenant(1, 'Example Bakery');

        $samples = '';
        $stmt = $this->pdo->query("SELECT own_fields FROM document_sources WHERE tenant_id = 1 AND lang = 'ar'");
        self::assertNotFalse($stmt);
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $fields) {
            foreach (json_decode((string) $fields, true) as $field) {
                $samples .= ($field['sample'] ?? '') . "\n";
            }
        }
        self::assertStringContainsString('طلبكم لشهر تشرين الثاني', $samples);
        self::assertStringNotContainsString('نوفمبر', $samples);
        self::assertContains('طلبكم لشهر نوفمبر', array_merge(...array_map(fn (array $s): array => array_values($this->samples($s)), array_values($this->seeder->starters()))), 'with no country known');
    }

    /**
     * @param array{own_fields: list<array<string, string>>} $starter
     * @return array<string, string> key => sample
     */
    private function samples(array $starter): array
    {
        $samples = [];
        foreach ($starter['own_fields'] as $field) {
            $samples[(string) $field['key']] = (string) ($field['sample'] ?? '');
        }

        return $samples;
    }

    public function testANewWorkspaceGetsEveryStarter(): void
    {
        $this->seeder->provisionTenant(1, 'Example Bakery');

        self::assertSame(count($this->seeder->starters()), $this->starterCount(1));
        self::assertSame(0, $this->seeder->seedForTenant(1), 'seeding twice adds nothing');
    }

    public function testTheUpgradeAddsTheNewStartersAndRespectsTheWorkspacesChoices(): void
    {
        $this->seedAsBefore(1);
        // Workspace 1 changed its Letter, published its Invoice and deleted its Exam sheet.
        $this->pdo->exec("UPDATE document_sources SET title = 'Our letter', draft_version = 2 WHERE tenant_id = 1 AND starter_key = 'editor.letter'");
        $this->pdo->exec("UPDATE document_sources SET published_version = 1 WHERE tenant_id = 1 AND starter_key = 'editor.invoice'");
        $this->pdo->exec("DELETE FROM document_sources WHERE tenant_id = 1 AND starter_key = 'editor.exam'");
        // Workspace 2 never touched anything.
        $this->seedAsBefore(2);

        SeedGuidelineDocumentStarters::up($this->db);

        self::assertSame('Our letter', $this->title(1, 'editor.letter'), "a changed copy is the workspace's");
        self::assertSame('Old invoice', $this->title(1, 'editor.invoice'), 'a published copy is left alone');
        self::assertNull($this->title(1, 'editor.exam'), 'a deleted starter stays deleted');
        self::assertNotNull($this->title(1, 'editor.quote'), 'the new starters arrive');
        self::assertSame('Invoice', $this->title(2, 'editor.invoice'), 'an untouched copy reaches the guideline');
        self::assertNotSame('[]', $this->blocksOf(2, 'editor.invoice'), 'with the guideline\'s content');
        self::assertSame('Letter', $this->title(2, 'editor.letter'));
                self::assertSame('فاتورة', $this->title(1, 'editor.invoice.ar'));
        self::assertSame('سند قبض', $this->title(2, 'editor.receipt.ar'));
        self::assertSame(count($this->seeder->starters()), $this->starterCount(2));

        $before = $this->starterCount(1);
        SeedGuidelineDocumentStarters::up($this->db);
        self::assertSame($before, $this->starterCount(1), 'running again adds nothing');
    }

    public function testDownRemovesOnlyUntouchedNewStarters(): void
    {
        $this->seedAsBefore(1);
        SeedGuidelineDocumentStarters::up($this->db);
        $this->pdo->exec("UPDATE document_sources SET draft_version = 2 WHERE tenant_id = 1 AND starter_key = 'editor.quote'");

        SeedGuidelineDocumentStarters::down($this->db);

        self::assertNotNull($this->title(1, 'editor.quote'), 'a changed starter stays');
        self::assertNull($this->title(1, 'editor.receipt'));
        self::assertNotNull($this->title(1, 'editor.invoice'));
    }

    /** Migration 189 titled these "Tax invoice"; an untouched copy takes the new name. */
    public function testTheInvoiceRetitleReachesOnlyUntouchedCopies(): void
    {
        $this->seeder->provisionTenant(1, 'Example Bakery');
        $this->seeder->provisionTenant(2, 'Example Clinic');
        $this->pdo->exec("UPDATE document_sources SET title = 'Tax invoice' WHERE starter_key = 'editor.invoice'");
        $this->pdo->exec("UPDATE document_sources SET title = 'فاتورة ضريبية' WHERE starter_key = 'editor.invoice.ar'");
        // Workspace 2 edited its English copy, published its Arabic one and has renamed nothing else.
        $this->pdo->exec("UPDATE document_sources SET draft_version = 2 WHERE tenant_id = 2 AND starter_key = 'editor.invoice'");
        $this->pdo->exec("UPDATE document_sources SET published_version = 1 WHERE tenant_id = 2 AND starter_key = 'editor.invoice.ar'");
        // Workspace 1 deleted its Arabic copy.
        $this->pdo->exec("DELETE FROM document_sources WHERE tenant_id = 1 AND starter_key = 'editor.invoice.ar'");

        RetitleGuidelineInvoiceStarters::up($this->db);

        self::assertSame('Invoice', $this->title(1, 'editor.invoice'));
        self::assertNull($this->title(1, 'editor.invoice.ar'), 'a deleted starter stays deleted');
        self::assertSame('Tax invoice', $this->title(2, 'editor.invoice'), "a changed copy is the workspace's");
        self::assertSame('فاتورة ضريبية', $this->title(2, 'editor.invoice.ar'), 'a published copy is left alone');

        RetitleGuidelineInvoiceStarters::up($this->db);
        self::assertSame('Invoice', $this->title(1, 'editor.invoice'), 'running again changes nothing');
    }

    public function testTheRetitleLeavesATitleTheWorkspaceChose(): void
    {
        $this->seeder->provisionTenant(1, 'Example Bakery');
        $this->pdo->exec("UPDATE document_sources SET title = 'Our bill' WHERE tenant_id = 1 AND starter_key = 'editor.invoice'");

        RetitleGuidelineInvoiceStarters::up($this->db);

        self::assertSame('Our bill', $this->title(1, 'editor.invoice'));
    }

    private function blocksOf(int $tenantId, string $key): string
    {
        $stmt = $this->pdo->prepare('SELECT blocks FROM document_sources WHERE tenant_id = :t AND starter_key = :k');
        $stmt->execute([':t' => $tenantId, ':k' => $key]);

        return (string) $stmt->fetchColumn();
    }

    /** A workspace as it was before this migration: the six older starters only. */
    private function seedAsBefore(int $tenantId): void
    {
        $this->pdo->exec("DELETE FROM document_sources WHERE tenant_id = {$tenantId}");
        $this->seeder->seedForTenant($tenantId, true, ['editor.exam', 'editor.production-note', 'editor.shipping-labels', 'editor.certificate']);
        $stmt = $this->pdo->prepare(
            "INSERT INTO document_sources (tenant_id, kind, title, lang, default_view, blocks, draft_version, scope, starter_key, created_at, updated_at)
             VALUES (:tenant_id, :kind, :title, 'en', 'page', '[]', 1, 'system', :key, NOW(), NOW())"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':kind' => 'letter', ':title' => 'Old letter', ':key' => 'editor.letter']);
        $stmt->execute([':tenant_id' => $tenantId, ':kind' => 'template', ':title' => 'Old invoice', ':key' => 'editor.invoice']);
    }

    private function title(int $tenantId, string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT title FROM document_sources WHERE tenant_id = :t AND starter_key = :k');
        $stmt->execute([':t' => $tenantId, ':k' => $key]);
        $title = $stmt->fetchColumn();

        return $title === false ? null : (string) $title;
    }

    private function starterCount(int $tenantId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM document_sources WHERE tenant_id = :t AND starter_key IS NOT NULL');
        $stmt->execute([':t' => $tenantId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Every typed text node in the blocks, never a field's sample.
     *
     * @param array<mixed> $node
     */
    private function plainText(array $node): string
    {
        $out = (($node['type'] ?? null) === 'text' && is_string($node['text'] ?? null)) ? $node['text'] . ' ' : '';
        foreach ($node as $value) {
            if (is_array($value)) {
                $out .= $this->plainText($value);
            }
        }

        return $out;
    }
}
