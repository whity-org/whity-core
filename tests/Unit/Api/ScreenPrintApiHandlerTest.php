<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRenderServiceClient;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ScreenPrintApiHandler;
use Whity\Core\Document\Print\ScreenSnapshotPrinter;
use Whity\Core\Document\Render\FlowDocumentRenderer;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;

/**
 * `POST /api/screens/{featureId}/print` (#2864).
 *
 * The screen is the gate: a screen the caller is not served is a 404 before
 * anything renders, an opted-out screen is refused, and who made the PDF and
 * when come from the session and the clock, never the request.
 */
final class ScreenPrintApiHandlerTest extends TestCase
{
    private const TENANT = 7;

    private SettingsService $settings;
    private FakeRenderServiceClient $client;

    /** @var list<array<string, mixed>> */
    private array $features;

    protected function setUp(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec('INSERT INTO tenants (id, name, slug) VALUES (' . self::TENANT . ", 'Example Bakery', 'example-bakery') ON CONFLICT DO NOTHING");
        $this->settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
        $this->client = new FakeRenderServiceClient();
        $this->features = [
            ['id' => 'orders-board', 'label' => 'Orders board', 'screen' => 'blocks', 'print' => ['printable' => true, 'orientation' => 'landscape']],
            ['id' => 'private-board', 'label' => 'Private', 'screen' => 'blocks', 'print' => ['printable' => false, 'orientation' => 'portrait']],
            ['id' => 'orders', 'label' => 'Orders', 'screen' => 'crud'],
        ];
        TenantContext::setTenantId(self::TENANT);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    private function handler(bool $withRenderer = true, ?\Closure $frame = null): ScreenPrintApiHandler
    {
        return new ScreenPrintApiHandler(
            fn (Request $request): array => $this->features,
            new ScreenSnapshotPrinter(),
            $withRenderer ? new FlowDocumentRenderer($this->settings, $this->client) : null,
            static fn (int $profileId, int $tenantId): string => $profileId === 42 ? 'Amro Saleh' : 'Someone',
            static fn (int $tenantId): string => 'Example Bakery',
            static fn (int $tenantId): \DateTimeZone => new \DateTimeZone('Asia/Amman'),
            null,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-18 07:05:00', new \DateTimeZone('UTC')),
            $frame,
        );
    }

    /** @param array<string, mixed> $body */
    private static function request(array $body, ?int $profileId = 42): Request
    {
        $request = new Request('POST', '/api/v1/screens/x/print', [], (string) json_encode($body));
        if ($profileId !== null) {
            $request->user = (object) ['profile_id' => $profileId, 'display_name' => 'Forged Name'];
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private static function body(): array
    {
        return [
            'lang' => 'en',
            'selections' => [],
            'content' => [['type' => 'facts', 'items' => [['label' => 'Orders', 'value' => '12']]]],
            'madeBy' => 'Forged Name',
        ];
    }

    public function testItPrintsTheScreenTheCallerCanSeeAsADatedPdf(): void
    {
        $response = $this->handler()->print(self::request(self::body()), ['featureId' => 'orders-board']);

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame('application/pdf', $response->getHeaders()['content-type']);
        self::assertSame('inline; filename="orders-board-2026-12-18.pdf"', $response->getHeaders()['content-disposition']);
        self::assertCount(1, $this->client->flowCalls);
        $payload = $this->client->flowCalls[0];
        self::assertSame('Orders board', $payload['title']);
        // The server's clock, in the workspace's time zone; the session's person.
        self::assertSame('Made by Amro Saleh on 2026-12-18 at 10:05 (Asia/Amman)', $payload['content'][1]['text']);
        self::assertStringNotContainsString('Forged Name', (string) json_encode($payload));
        // The plugin asked for landscape paper.
        self::assertSame(297.0, $payload['page']['widthMm']);
    }

    public function testItPrintsInTheWorkspacesOwnPageFrame(): void
    {
        $frame = static fn (int $tenantId, array $payload): array => ['header' => ['layout' => 'official', 'startName' => 'Tenant ' . $tenantId]] + $payload;
        $response = $this->handler(true, $frame)->print(self::request(self::body()), ['featureId' => 'orders-board']);

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame('Tenant 7', $this->client->flowCalls[0]['header']['startName']);
        self::assertSame('Orders board', $this->client->flowCalls[0]['title']);
    }

    public function testAScreenTheCallerIsNotServedIsNotFound(): void
    {
        foreach (['someone-elses-board', 'orders'] as $id) {
            $response = $this->handler()->print(self::request(self::body()), ['featureId' => $id]);

            self::assertSame(404, $response->getStatusCode(), $id);
        }
        self::assertSame([], $this->client->flowCalls);
    }

    public function testAScreenThatOptedOutIsRefused(): void
    {
        $response = $this->handler()->print(self::request(self::body()), ['featureId' => 'private-board']);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $this->client->flowCalls);
    }

    public function testAnInvalidSnapshotIsRefusedBeforeRendering(): void
    {
        $body = self::body();
        $body['content'] = [['type' => 'iframe']];
        $response = $this->handler()->print(self::request($body), ['featureId' => 'orders-board']);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('must be one of', $response->getBody());
        self::assertSame([], $this->client->flowCalls);
    }

    public function testNoSessionOrNoWorkspaceIsRefused(): void
    {
        self::assertSame(403, $this->handler()->print(self::request(self::body(), null), ['featureId' => 'orders-board'])->getStatusCode());
        TenantContext::reset();
        self::assertSame(403, $this->handler()->print(self::request(self::body()), ['featureId' => 'orders-board'])->getStatusCode());
    }

    public function testRenderingSwitchedOffSaysSo(): void
    {
        $this->settings->setGlobal(SettingsRegistry::DOCUMENTS_RENDER_ENABLED, 'false');
        $response = $this->handler()->print(self::request(self::body()), ['featureId' => 'orders-board']);

        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString(FlowDocumentRenderer::SWITCHED_OFF, $response->getBody());
        self::assertSame(503, $this->handler(false)->print(self::request(self::body()), ['featureId' => 'orders-board'])->getStatusCode());
    }
}
