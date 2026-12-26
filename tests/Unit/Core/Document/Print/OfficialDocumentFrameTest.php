<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\Print;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Document\Embed\DocumentEmbedRegistry;
use Whity\Core\Document\Fields\DocumentFieldRegistry;
use Whity\Core\Document\Print\SourceDocumentPrinter;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;

/** WHIT-1708: the editor's documents print on the workspace's official page. */
final class OfficialDocumentFrameTest extends TestCase
{
    private SourceDocumentPrinter $printer;

    protected function setUp(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
        $settings->setTenant(1, SettingsRegistry::COMPANY_NAME, 'Example Bakery');
        $settings->setTenant(1, SettingsRegistry::COMPANY_NAME_AR, 'مخبز المثال');
        $this->printer = new SourceDocumentPrinter(new DocumentFieldRegistry(), new DocumentEmbedRegistry(), $settings);
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private function payload(array $form, array $page = [], int $sourceId = 5): array
    {
        $blocks = [['id' => 'a', 'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]];

        return $this->printer->payload(
            $this->printer->printer(1, 1, static fn (): bool => true, $sourceId, [], null, 'en'),
            1,
            ['title' => 'Supplier letter', 'lang' => 'en', 'page' => $page, 'blocks' => $blocks],
            'LET-7',
            ['today' => '2 November 2026'],
            ['tokens' => ['form' => $form]],
            $sourceId,
        );
    }

    public function testADocumentTakesTheFrameWithItsOwnControlLinesOnly(): void
    {
        $form = ['header' => 'official', 'prints' => ['form:leave' => ['control' => ['HR-1']], 'template:5' => ['control' => ['LET-1, Rev. a']]]];
        $out = $this->payload($form);

        self::assertSame(['official', 'Example Bakery', 'مخبز المثال'], [$out['header']['layout'], $out['header']['startName'], $out['header']['endName']]);
        self::assertSame(['LET-1, Rev. a'], $out['footer']['lines']);
        self::assertNotContains('letterhead', array_column($out['content'], 'type'));
        self::assertSame([], $this->payload($form, [], 6)['footer']['lines']);
    }

    public function testOtherThemesAndPapersWithoutALetterheadPrintAsBefore(): void
    {
        self::assertContains('letterhead', array_column($this->payload([])['content'], 'type'));
        self::assertSame($this->payload([], ['letterhead' => false]), $this->payload(['header' => 'official'], ['letterhead' => false]));
    }
}
