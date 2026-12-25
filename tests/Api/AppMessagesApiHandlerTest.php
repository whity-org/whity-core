<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AppMessagesApiHandler;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\Middleware\EnforceTenantIsolation;

/**
 * WHIT-1605: in-app messages for whity-mobile and whity-desktop, on the schema
 * migration 443 really creates.
 */
final class AppMessagesApiHandlerTest extends TestCase
{
    private const BAKERY = 1;
    private const FLORIST = 2;
    private const APP = 'com.example.bakery';

    private PDO $pdo;

    /** The workspace a public request is about, as index.php resolves it. */
    private ?int $asked = self::BAKERY;

    private int $now;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->now = (int) strtotime('2026-12-12 10:00:00 UTC');
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'system')");
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'example-bakery'), (2, 'example-florist')");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES (7, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO plans (id, plan_key, name) VALUES (11, 'team', 'Team'), (12, 'business', 'Business')");
        $this->pdo->exec("INSERT INTO tenant_plan (tenant_id, plan_id, status) VALUES (1, 11, 'active'), (2, 12, 'active')");
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testReadingAndCountingArePublicButManagingIsNot(): void
    {
        $this->assertTrue(EnforceTenantIsolation::pathBypassesTenantResolution('/api/v1/app-messages'));
        $this->assertTrue(EnforceTenantIsolation::pathBypassesTenantResolution('/api/v1/app-messages/12/shown'));
        $this->assertTrue(EnforceTenantIsolation::pathBypassesTenantResolution('/api/v1/app-messages/12/tapped'));
        $this->assertFalse(EnforceTenantIsolation::pathBypassesTenantResolution('/api/v1/app-messages/manage'));
        $this->assertFalse(EnforceTenantIsolation::pathBypassesTenantResolution('/api/v1/app-messages/manage/12'));
        $this->assertFalse(EnforceTenantIsolation::pathBypassesTenantResolution('/api/v1/app-messages/12/deleted'));
    }

    public function testTheAppGetsTheOperatorsMessagesForItsPlanAndItsWorkspacesOwn(): void
    {
        $this->assertSame(201, $this->save(0, [
            'style' => 'card',
            'title' => ['en' => 'New: online payments', 'ar' => 'جديد: الدفع الإلكتروني'],
            'body' => ['en' => 'Customers can now pay invoices by card.'],
            'link' => ['url' => 'https://whity.dev/blog/payments', 'label' => ['en' => 'Read more']],
            'plans' => ['team'],
        ])->getStatusCode());
        $this->save(0, ['title' => ['en' => 'For Business only'], 'plans' => ['business']]);
        $this->save(self::BAKERY, ['title' => ['en' => 'Closed on Friday'], 'link' => ['url' => '/book']]);
        $this->save(self::FLORIST, ['title' => ['en' => 'The florist only']]);

        $response = $this->check('app_id=' . self::APP . '&platform=android&app_version=1.2.0');
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $this->assertSame('public, max-age=300', $response->getHeaders()['cache-control'] ?? null);
        $data = json_decode($response->getBody(), true)['data'];
        $this->assertSame(['New: online payments', 'Closed on Friday'], array_map(static fn (array $m): string => $m['title']['en'], $data));

        $card = $data[0];
        $this->assertSame('card', $card['style']);
        $this->assertSame('operator', $card['from']);
        $this->assertSame(['url' => 'https://whity.dev/blog/payments', 'label' => ['en' => 'Read more']], $card['link']);
        $this->assertTrue($card['dismissible']);
        $this->assertArrayNotHasKey('plans', $card, 'the app is not told who else gets it');
        $this->assertArrayNotHasKey('shown_count', $card);
        $this->assertSame('workspace', $data[1]['from']);

        $this->asked = self::FLORIST;
        $florist = json_decode($this->check('app_id=' . self::APP . '&platform=android')->getBody(), true)['data'];
        $this->assertSame(['For Business only', 'The florist only'], array_map(static fn (array $m): string => $m['title']['en'], $florist));

        $etag = $response->getHeaders()['etag'] ?? '';
        $this->asked = self::BAKERY;
        $this->assertSame(304, $this->check('app_id=' . self::APP . '&platform=android&app_version=1.2.0', $etag)->getStatusCode());
    }

    public function testTargetingByPlatformAppAndVersionRange(): void
    {
        $this->save(self::BAKERY, ['title' => ['en' => 'Android 1.x'], 'platforms' => ['android'], 'app_ids' => [self::APP], 'min_version' => '1.0.0', 'max_version' => '1.9.9']);

        $this->assertSame(1, $this->countFor('app_id=' . self::APP . '&platform=android&app_version=1.4.0'));
        $this->assertSame(0, $this->countFor('app_id=' . self::APP . '&platform=ios&app_version=1.4.0'));
        $this->assertSame(0, $this->countFor('app_id=com.other.app&platform=android&app_version=1.4.0'));
        $this->assertSame(0, $this->countFor('app_id=' . self::APP . '&platform=android&app_version=2.0.0'));
        $this->assertSame(0, $this->countFor('app_id=' . self::APP . '&platform=android'), 'a version range needs the version');
    }

    public function testDatesDecideWhenItShows(): void
    {
        $this->save(self::BAKERY, ['title' => ['en' => 'Later'], 'starts_at' => '2026-12-20T08:00:00Z']);
        $this->save(self::BAKERY, ['title' => ['en' => 'Over'], 'starts_at' => '2026-12-01T08:00:00Z', 'ends_at' => '2026-12-10T08:00:00Z']);
        $this->save(self::BAKERY, ['title' => ['en' => 'Now'], 'starts_at' => '2026-12-12T08:00:00+02:00', 'ends_at' => '2026-12-31T22:00:00Z']);

        $data = json_decode($this->check('')->getBody(), true)['data'];
        $this->assertSame(['Now'], array_map(static fn (array $m): string => $m['title']['en'], $data));
        $this->assertSame('2026-12-12T06:00:00Z', $data[0]['starts_at']);
    }

    public function testOneAddressCountsOnlySoManyTimesAnHour(): void
    {
        $id = (int) json_decode($this->save(self::BAKERY, ['title' => ['en' => 'Closed on Friday']])->getBody(), true)['data']['id'];
        $handler = new AppMessagesApiHandler($this->pdo, fn (Request $r): ?int => $this->asked, null, fn (): int => $this->now, new ArraySharedStore());
        $tap = static fn (string $address): int => $handler->tapped(
            new Request('POST', '/api/app-messages/' . $id . '/tapped', [ClientIp::HEADER => $address]),
            ['id' => (string) $id],
        )->getStatusCode();
        $limit = 300;

        for ($i = 0; $i < $limit; $i++) {
            $this->assertSame(204, $tap('192.0.2.1'));
        }
        $this->assertSame(429, $tap('192.0.2.1'));
        $this->assertSame($limit, $this->manage(self::BAKERY)[0]['tapped_count'], 'the refused one was not counted');
        $this->assertSame(204, $tap('192.0.2.2'), 'another address still counts');
    }

    public function testCountsAreAnonymousTotalsOfLiveMessages(): void
    {
        $id = json_decode($this->save(self::BAKERY, ['title' => ['en' => 'Hello']])->getBody(), true)['data']['id'];
        $later = json_decode($this->save(self::BAKERY, ['title' => ['en' => 'Later'], 'starts_at' => '2027-01-01T00:00:00Z'])->getBody(), true)['data']['id'];

        $this->assertSame(204, $this->handler()->shown(new Request('POST', '/api/app-messages/' . $id . '/shown'), ['id' => (string) $id])->getStatusCode());
        $this->handler()->shown(new Request('POST', '/api/app-messages/' . $id . '/shown'), ['id' => (string) $id]);
        $this->handler()->tapped(new Request('POST', '/api/app-messages/' . $id . '/tapped'), ['id' => (string) $id]);
        $this->assertSame(404, $this->handler()->shown(new Request('POST', '/'), ['id' => (string) $later])->getStatusCode());

        $listed = $this->manage(self::BAKERY);
        $hello = array_values(array_filter($listed, static fn (array $m): bool => $m['id'] === $id))[0];
        $this->assertSame(2, $hello['shown_count']);
        $this->assertSame(1, $hello['tapped_count']);
        $info = $this->pdo->prepare('PRAGMA table_info(app_messages)');
        $info->execute();
        $columns = array_column($info->fetchAll(PDO::FETCH_ASSOC), 'name');
        $this->assertSame([], array_values(array_filter($columns, static fn (string $c): bool => str_contains($c, 'device') || $c === 'profile_id' || str_contains($c, 'ip'))), 'no person or device is kept');
    }

    public function testAWorkspaceManagesOnlyItsOwnAndCannotTargetPlans(): void
    {
        $refused = $this->save(self::BAKERY, ['title' => ['en' => 'x'], 'plans' => ['team']]);
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertArrayHasKey('plans', json_decode($refused->getBody(), true)['fields']);

        $bad = $this->save(self::BAKERY, ['title' => [], 'link' => ['url' => 'http://insecure.example'], 'platforms' => ['symbian'], 'min_version' => '2.0.0', 'max_version' => '1.0.0']);
        $fields = json_decode($bad->getBody(), true)['fields'];
        ksort($fields);
        $this->assertSame(['link', 'max_version', 'platforms', 'title'], array_keys($fields));

        $id = json_decode($this->save(self::FLORIST, ['title' => ['en' => 'Florist']])->getBody(), true)['data']['id'];
        $this->assertSame(404, $this->update(self::BAKERY, $id, ['title' => ['en' => 'Taken']])->getStatusCode());
        $this->assertSame(404, $this->remove(self::BAKERY, $id)->getStatusCode());

        $changed = $this->update(self::FLORIST, $id, ['style' => 'card']);
        $this->assertSame(200, $changed->getStatusCode(), $changed->getBody());
        $this->assertSame(['en' => 'Florist'], json_decode($changed->getBody(), true)['data']['title'], 'what is not sent stays');
        $this->assertSame(204, $this->remove(self::FLORIST, $id)->getStatusCode());
        $this->assertSame([], $this->manage(self::FLORIST));
    }

    public function testAnUnknownHandleIsNotFound(): void
    {
        $this->asked = null;
        $this->assertSame(404, $this->check('')->getStatusCode());
    }

    private function countFor(string $query): int
    {
        $response = $this->check($query);
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());

        return count(json_decode($response->getBody(), true)['data']);
    }

    private function handler(): AppMessagesApiHandler
    {
        return new AppMessagesApiHandler($this->pdo, fn (Request $r): ?int => $this->asked, new AuditLogger($this->pdo), fn (): int => $this->now);
    }

    private function check(string $query, ?string $etag = null): Response
    {
        TenantContext::reset();
        $request = new Request('GET', '/api/app-messages' . ($query === '' ? '' : '?' . $query), $etag === null ? [] : ['If-None-Match' => $etag]);

        return $this->handler()->check($request);
    }

    /** @param array<string, mixed> $body */
    private function save(int $tenantId, array $body): Response
    {
        return $this->as($tenantId, fn (Request $r): Response => $this->handler()->create($r), 'POST', $body);
    }

    /** @param array<string, mixed> $body */
    private function update(int $tenantId, int $id, array $body): Response
    {
        return $this->as($tenantId, fn (Request $r): Response => $this->handler()->update($r, ['id' => (string) $id]), 'PATCH', $body);
    }

    private function remove(int $tenantId, int $id): Response
    {
        return $this->as($tenantId, fn (Request $r): Response => $this->handler()->delete($r, ['id' => (string) $id]), 'DELETE', []);
    }

    /** @return list<array<string, mixed>> */
    private function manage(int $tenantId): array
    {
        $response = $this->as($tenantId, fn (Request $r): Response => $this->handler()->manageList($r), 'GET', []);
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }

    /**
     * @param \Closure(Request): Response $call
     * @param array<string, mixed> $body
     */
    private function as(int $tenantId, \Closure $call, string $method, array $body): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
        $request = new Request($method, '/api/app-messages/manage', [], (string) json_encode($body));
        $request->user = (object) ['profile_id' => 7];
        $response = $call($request);
        TenantContext::reset();

        return $response;
    }
}
