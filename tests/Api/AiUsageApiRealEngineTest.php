<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AiUsageApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Ai\AiUsageLedger;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * GET /api/ai/usage (WHIT-1642): the workspace's AI usage from `ai_usage`,
 * grouped by provider, model, purpose and day, read through the real ledger,
 * the real roles and the real permission check. Nothing of another workspace
 * shows, and without settings:read nothing shows at all.
 */
final class AiUsageApiRealEngineTest extends TestCase
{
    private const BAKERY = 4;
    private const CAFE = 5;
    private const AMRO = 41;   // Example Bakery, a role with settings:read
    private const AWSS = 42;   // Example Bakery, a role without it
    private const EMAD = 43;   // Example Cafe, settings:read there
    /** 2026-12-18 12:00:00 UTC */
    private const NOW = 1_797_595_200;

    private PDO $pdo;
    private AiUsageApiHandler $api;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (4, 'Example Bakery', 'example-bakery'), (5, 'Example Cafe', 'example-cafe')");
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad', self::EMAD => 'Emad Nasser'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES
            (901, 'usage-viewer', '', NULL, CURRENT_TIMESTAMP),
            (902, 'usage-blind', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->prepare("INSERT INTO permissions (name, description, created_at) VALUES (?, '', CURRENT_TIMESTAMP) ON CONFLICT (name) DO NOTHING")
            ->execute([CorePermissions::SETTINGS_READ]);
        $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT 901, id, CURRENT_TIMESTAMP FROM permissions WHERE name = ?')
            ->execute([CorePermissions::SETTINGS_READ]);
        foreach ([[self::AMRO, self::BAKERY, 901], [self::AWSS, self::BAKERY, 902], [self::EMAD, self::CAFE, 901]] as [$profile, $tenant, $role]) {
            $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (?, ?, ?, 'active', CURRENT_TIMESTAMP)")
                ->execute([$profile, $tenant, $role]);
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        // Example Bakery: two days of calls, one before the default window.
        $this->usage(self::BAKERY, 'anthropic', 'claude-sonnet-5-5', 'chat', 100, 20, 5, 1, '2026-12-17 09:00:00');
        $this->usage(self::BAKERY, 'anthropic', 'claude-sonnet-5-5', 'chat', 200, 40, 0, 0, '2026-12-17 15:30:00');
        $this->usage(self::BAKERY, 'anthropic', 'claude-haiku-5-5', 'summary', 50, 10, 0, 0, '2026-12-18 08:00:00');
        $this->usage(self::BAKERY, 'google', 'gemini-3-pro', 'chat', 300, 60, 0, 2, '2026-12-18 10:00:00');
        $this->usage(self::BAKERY, 'google', 'gemini-3-pro', 'chat', 7000, 7000, 0, 0, '2026-10-01 10:00:00');
        // Example Cafe: never in the Bakery's numbers.
        $this->usage(self::CAFE, 'anthropic', 'claude-sonnet-5-5', 'chat', 99999, 99999, 0, 0, '2026-12-18 09:00:00');

        $database = Database::withFactory(fn (): PDO => $this->pdo);
        $database->setMaxLifetimeSeconds(86400);
        $database->setPingIntervalSeconds(86400);
        $database->forceConnect();
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();

        $this->api = new AiUsageApiHandler(new AiUsageLedger($this->pdo), new RoleChecker($database, $registry), static fn (): int => self::NOW);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
        $_GET = [];
    }

    public function testTheDefaultWindowIsTheLastThirtyDaysGroupedEveryWay(): void
    {
        TenantContext::setTenantId(self::BAKERY);

        $response = $this->api->usage($this->request(self::AMRO));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->data($response);
        self::assertSame('2026-11-18', $data['since']);
        self::assertSame(['calls' => 4, 'input_tokens' => 650, 'output_tokens' => 130, 'cache_read_tokens' => 5, 'cache_write_tokens' => 3], $data['totals']);
        self::assertSame([
            ['provider' => 'anthropic', 'calls' => 3, 'input_tokens' => 350, 'output_tokens' => 70, 'cache_read_tokens' => 5, 'cache_write_tokens' => 1],
            ['provider' => 'google', 'calls' => 1, 'input_tokens' => 300, 'output_tokens' => 60, 'cache_read_tokens' => 0, 'cache_write_tokens' => 2],
        ], $data['by_provider']);
        self::assertSame([
            ['anthropic', 'claude-haiku-5-5', 1, 50],
            ['anthropic', 'claude-sonnet-5-5', 2, 300],
            ['google', 'gemini-3-pro', 1, 300],
        ], array_map(static fn (array $row): array => [$row['provider'], $row['model'], $row['calls'], $row['input_tokens']], $data['by_model']));
        self::assertSame([['chat', 3, 600], ['summary', 1, 50]], array_map(static fn (array $row): array => [$row['purpose'], $row['calls'], $row['input_tokens']], $data['by_purpose']));
        self::assertSame([['2026-12-17', 2, 300, 60], ['2026-12-18', 2, 350, 70]], array_map(static fn (array $row): array => [$row['day'], $row['calls'], $row['input_tokens'], $row['output_tokens']], $data['by_day']));
    }

    public function testSinceNarrowsAndWidensTheWindow(): void
    {
        TenantContext::setTenantId(self::BAKERY);

        $today = $this->data($this->api->usage($this->request(self::AMRO, '2026-12-18')));
        self::assertSame('2026-12-18', $today['since']);
        self::assertSame(2, $today['totals']['calls']);
        self::assertSame(['2026-12-18'], array_column($today['by_day'], 'day'));

        $older = $this->data($this->api->usage($this->request(self::AMRO, '2026-09-30')));
        self::assertSame(5, $older['totals']['calls']);
        self::assertSame(7650, $older['totals']['input_tokens']);
        self::assertSame(['2026-10-01', '2026-12-17', '2026-12-18'], array_column($older['by_day'], 'day'));
    }

    public function testAnEmptyWindowAnswersZerosAndEmptyLists(): void
    {
        TenantContext::setTenantId(self::BAKERY);
        $this->pdo->exec('DELETE FROM ai_usage WHERE tenant_id = 4');

        $data = $this->data($this->api->usage($this->request(self::AMRO)));

        self::assertSame(['calls' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0], $data['totals']);
        self::assertSame([[], [], [], []], [$data['by_provider'], $data['by_model'], $data['by_purpose'], $data['by_day']]);
    }

    public function testAnotherWorkspacesUsageNeverShows(): void
    {
        TenantContext::setTenantId(self::BAKERY);
        $bakery = $this->api->usage($this->request(self::AMRO, '2026-01-01'));
        self::assertStringNotContainsString('99999', $bakery->getBody());

        TenantContext::reset();
        TenantContext::setTenantId(self::CAFE);
        $cafe = $this->data($this->api->usage($this->request(self::EMAD)));
        self::assertSame(['calls' => 1, 'input_tokens' => 99999, 'output_tokens' => 99999, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0], $cafe['totals']);
        self::assertSame(['claude-sonnet-5-5'], array_column($cafe['by_model'], 'model'));

        // The Cafe's person holds settings:read only in the Cafe: asking from
        // the Bakery's context is refused, not answered with the Bakery's rows.
        TenantContext::reset();
        TenantContext::setTenantId(self::BAKERY);
        self::assertSame(403, $this->api->usage($this->request(self::EMAD))->getStatusCode());
    }

    public function testWithoutSettingsReadNothingIsShown(): void
    {
        TenantContext::setTenantId(self::BAKERY);

        $response = $this->api->usage($this->request(self::AWSS));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('input_tokens', $response->getBody());
        self::assertStringContainsString(CorePermissions::SETTINGS_READ, $response->getBody());
    }

    public function testWithoutAWorkspaceOrASignedInPersonNothingIsShown(): void
    {
        self::assertSame(403, $this->api->usage($this->request(self::AMRO))->getStatusCode());

        TenantContext::setTenantId(self::BAKERY);
        $anonymous = new Request('GET', '/api/ai/usage');
        self::assertSame(403, $this->api->usage($anonymous)->getStatusCode());
    }

    public function testABadSinceIsRefused(): void
    {
        TenantContext::setTenantId(self::BAKERY);

        foreach (['yesterday', '2026-02-30', '2026-12-1', '18-12-2026', '2026-12-19', '2025-12-01'] as $since) {
            $response = $this->api->usage($this->request(self::AMRO, $since));
            self::assertSame(422, $response->getStatusCode(), $since);
            self::assertStringContainsString('since', $response->getBody(), $since);
        }
        self::assertSame(200, $this->api->usage($this->request(self::AMRO, '2025-12-17'))->getStatusCode(), '366 days back is the limit.');
    }

    private function usage(int $tenant, string $provider, string $model, string $purpose, int $in, int $out, int $cacheRead, int $cacheWrite, string $at): void
    {
        $this->pdo->prepare("INSERT INTO ai_usage (tenant_id, provider, model, key_source, purpose, input_tokens, output_tokens, cache_read_tokens, cache_write_tokens, created_at)
                             VALUES (?, ?, ?, 'workspace', ?, ?, ?, ?, ?, ?)")
            ->execute([$tenant, $provider, $model, $purpose, $in, $out, $cacheRead, $cacheWrite, $at]);
    }

    private function request(int $profileId, ?string $since = null): Request
    {
        $request = new Request('GET', '/api/ai/usage' . ($since === null ? '' : '?since=' . rawurlencode($since)));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    /** @return array<string, mixed> */
    private function data(\Whity\Core\Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['data']);

        return $decoded['data'];
    }
}
