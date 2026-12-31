<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRenderServiceClient;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PdfResponse;
use Whity\Core\Document\Render\FlowDocumentRenderer;
use Whity\Core\Document\Render\PageImages;
use Whity\Core\Document\Render\PageImagesInterface;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;

/** A paper made on the spot: as a PDF, or as pictures nobody can print by mistake (WHIT-2257). */
final class PdfResponseTest extends TestCase
{
    private const TENANT = 7;
    private const PAYLOAD = ['title' => 'Certificate', 'content' => [['type' => 'paragraph', 'text' => 'Orbit study']]];

    public function testPicturesNeverCarryThePdf(): void
    {
        /** @var \ArrayObject<int, string> $asked */
        $asked = new \ArrayObject();
        $response = $this->papers($this->images(self::pack('first', 'second'), $asked))->pictures(self::TENANT, self::PAYLOAD);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['data' => ['pages' => [base64_encode('first'), base64_encode('second')]]], json_decode($response->getBody(), true));
        self::assertStringNotContainsString('%PDF', $response->getBody());
        self::assertSame('no-store', $response->getHeaders()['cache-control'] ?? null);
        self::assertCount(1, $asked);
        self::assertStringStartsWith('%PDF', $asked[0] ?? '', 'The pictures are of the document that was made.');
    }

    public function testWithoutPicturesThereIsNoPreviewRatherThanAPdf(): void
    {
        /** @var \ArrayObject<int, string> $asked */
        $asked = new \ArrayObject();
        foreach ([null, $this->images(null, $asked), $this->images(substr(self::pack('first', 'second'), 0, -8), $asked)] as $images) {
            self::assertSame(503, $this->papers($images)->pictures(self::TENANT, self::PAYLOAD)->getStatusCode());
        }
    }

    public function testAPaperToPrintIsStillAPdf(): void
    {
        $response = $this->papers(null)->of(self::TENANT, self::PAYLOAD, 'review.pdf');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/pdf', $response->getHeaders()['content-type'] ?? null);
        self::assertStringStartsWith('%PDF', $response->getBody());
    }

    private function papers(?PageImagesInterface $images): PdfResponse
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (7, 'tenant-7', 'tenant-7') ON CONFLICT DO NOTHING");
        $settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));

        return new PdfResponse(new FlowDocumentRenderer($settings, new FakeRenderServiceClient()), null, $images);
    }

    /** @param \ArrayObject<int, string> $asked the PDFs it was given */
    private function images(?string $bytes, \ArrayObject $asked): PageImagesInterface
    {
        return new class ($bytes, $asked) implements PageImagesInterface {
            /** @param \ArrayObject<int, string> $asked */
            public function __construct(private readonly ?string $bytes, private readonly \ArrayObject $asked)
            {
            }

            public function pageImages(string $pdf, int $dpi, bool $roll): ?PageImages
            {
                $this->asked[] = $pdf;

                return $this->bytes === null ? null : new PageImages($this->bytes, 2, 210);
            }
        };
    }

    private static function pack(string ...$pages): string
    {
        $file = 'WPG1' . pack('n', 144) . pack('n', count($pages));
        foreach ($pages as $page) {
            $file .= pack('N', strlen($page)) . $page;
        }

        return $file;
    }
}
