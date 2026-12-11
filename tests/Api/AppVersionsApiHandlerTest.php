<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AppVersionsApiHandler;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\Middleware\EnforceTenantIsolation;

/**
 * WHIT-1606: the newest and minimum version of each app build, per platform,
 * on the schema migration 440 really creates.
 */
final class AppVersionsApiHandlerTest extends TestCase
{
    private const APP = 'com.example.bakery';

    private PDO $pdo;

    private AppVersionsApiHandler $handler;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'system')");
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'example-bakery')");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES (7, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->handler = new AppVersionsApiHandler($this->pdo, new AuditLogger($this->pdo));
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheCheckIsPublic(): void
    {
        $this->assertTrue(EnforceTenantIsolation::pathBypassesTenantResolution('/api/v1/app-versions'));
        $this->assertFalse(EnforceTenantIsolation::pathBypassesTenantResolution('/api/v1/app-versions/catalog'));
        $this->assertFalse(EnforceTenantIsolation::pathBypassesTenantResolution('/api/v1/app-versions/' . self::APP . '/android'));
    }

    public function testTheOperatorSetsAVersionAndTheAppReadsItBeforeSignIn(): void
    {
        $saved = $this->put('android', [
            'latest_version' => '1.4.0',
            'minimum_version' => '1.2.0',
            'store_url' => 'https://play.google.com/store/apps/details?id=com.example.bakery',
            'release_notes' => ['en' => 'Faster sign-in.', 'ar' => 'دخول أسرع.'],
        ]);
        $this->assertSame(201, $saved->getStatusCode(), $saved->getBody());

        TenantContext::reset();
        $response = $this->check('app_id=' . self::APP . '&platform=android&current_version=1.3.2');
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $this->assertSame('public, max-age=300', $response->getHeaders()['cache-control'] ?? null);

        $data = json_decode($response->getBody(), true)['data'];
        $this->assertSame(self::APP, $data['app_id']);
        $this->assertSame('android', $data['platform']);
        $this->assertSame('1.4.0', $data['latest_version']);
        $this->assertSame('1.2.0', $data['minimum_version']);
        $this->assertSame('https://play.google.com/store/apps/details?id=com.example.bakery', $data['store_url']);
        $this->assertSame(['ar' => 'دخول أسرع.', 'en' => 'Faster sign-in.'], $data['release_notes']);
        $this->assertSame('available', $data['update']);

        $this->assertSame('required', $this->updateFor('1.1.9'));
        $this->assertSame('none', $this->updateFor('1.4.0'));
        $this->assertSame('none', $this->updateFor('2.0.0'));
        $this->assertSame('available', $this->updateFor('1.4.0-beta.1'));

        $plain = json_decode($this->check('app_id=' . self::APP . '&platform=android')->getBody(), true)['data'];
        $this->assertNull($plain['update'], 'Without current_version the app gets the versions only');
    }

    public function testSettingAgainUpdatesTheSameRowAndIsAudited(): void
    {
        $this->put('ios', ['latest_version' => '1.0.0', 'minimum_version' => '1.0.0']);
        $again = $this->put('ios', ['latest_version' => '1.1.0', 'minimum_version' => '1.0.0']);

        $this->assertSame(200, $again->getStatusCode(), $again->getBody());
        $this->assertSame(1, $this->countRows("SELECT COUNT(*) FROM app_versions WHERE platform = 'ios'"));
        $this->assertSame('1.1.0', json_decode($again->getBody(), true)['data']['latest_version']);
        $this->assertNull(json_decode($again->getBody(), true)['data']['store_url']);
        $this->assertSame(2, $this->countRows("SELECT COUNT(*) FROM audit_log WHERE action = 'app_version.set'"));
    }

    public function testNothingPublishedIsNotFoundAndABadAskIsRefused(): void
    {
        $this->assertSame(404, $this->check('app_id=' . self::APP . '&platform=android')->getStatusCode());
        $this->assertSame(400, $this->check('app_id=' . self::APP . '&platform=blackberry')->getStatusCode());
        $this->assertSame(400, $this->check('platform=android')->getStatusCode());
        $this->assertSame(400, $this->check('app_id=' . self::APP . '&platform=android&current_version=latest')->getStatusCode());
    }

    public function testTheOperatorsValuesAreChecked(): void
    {
        $response = $this->put('android', [
            'latest_version' => '1.0.0',
            'minimum_version' => '1.2.0',
            'store_url' => 'http://example.com/app',
            'release_notes' => ['English' => 'x'],
        ]);

        $this->assertSame(422, $response->getStatusCode());
        $fields = json_decode($response->getBody(), true)['fields'];
        $this->assertSame(['minimum_version', 'store_url', 'release_notes'], array_keys($fields));
        $this->assertSame(0, $this->countRows('SELECT COUNT(*) FROM app_versions'));

        $this->assertSame(400, $this->put('blackberry', ['latest_version' => '1.0.0', 'minimum_version' => '1.0.0'])->getStatusCode());
    }

    public function testOnlyTheSystemWorkspaceSetsVersions(): void
    {
        TenantContext::setTenantId(1);
        $request = new Request('PUT', '/api/app-versions/' . self::APP . '/android', [], (string) json_encode(['latest_version' => '1.0.0', 'minimum_version' => '1.0.0']));

        $this->assertSame(403, $this->handler->put($request, ['appId' => self::APP, 'platform' => 'android'])->getStatusCode());
        $this->assertSame(403, $this->handler->catalog(new Request('GET', '/api/app-versions/catalog'))->getStatusCode());
        $this->assertSame(403, $this->handler->delete(new Request('DELETE', '/x'), ['appId' => self::APP, 'platform' => 'android'])->getStatusCode());
    }

    public function testTheCatalogListsEveryBuildAndDeleteRemovesOne(): void
    {
        $this->put('android', ['latest_version' => '1.4.0', 'minimum_version' => '1.2.0']);
        $this->put('windows', ['latest_version' => '0.9.0', 'minimum_version' => '0.8.0']);

        $catalog = $this->handler->catalog(new Request('GET', '/api/app-versions/catalog'));
        $this->assertSame(200, $catalog->getStatusCode());
        $this->assertSame(['android', 'windows'], array_column(json_decode($catalog->getBody(), true)['data'], 'platform'));

        $deleted = $this->handler->delete(new Request('DELETE', '/x'), ['appId' => self::APP, 'platform' => 'windows']);
        $this->assertSame(204, $deleted->getStatusCode());
        $this->assertSame(404, $this->handler->delete(new Request('DELETE', '/x'), ['appId' => self::APP, 'platform' => 'windows'])->getStatusCode());
        $this->assertSame(1, $this->countRows('SELECT COUNT(*) FROM app_versions'));
    }

    // ==================== helpers ====================

    private function countRows(string $sql): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /** @param array<string, mixed> $body */
    private function put(string $platform, array $body): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId(0);
        $request = new Request('PUT', '/api/app-versions/' . self::APP . '/' . $platform, [], (string) json_encode($body));
        $request->user = (object) ['profile_id' => 7];

        $response = $this->handler->put($request, ['appId' => self::APP, 'platform' => $platform]);
        TenantContext::reset();
        TenantContext::setTenantId(0);

        return $response;
    }

    private function check(string $query): Response
    {
        return $this->handler->check(new Request('GET', '/api/app-versions?' . $query));
    }

    private function updateFor(string $current): ?string
    {
        $response = $this->check('app_id=' . self::APP . '&platform=android&current_version=' . $current);
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data']['update'];
    }
}
