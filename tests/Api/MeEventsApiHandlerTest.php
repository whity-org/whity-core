<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\MeEventsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Events\DeviceEvents;
use Whity\Core\Events\PublicEvents;
use Whity\Core\Notification\Push\PushPayload;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Hooks\Events;

/**
 * WHIT-1600: GET /api/v1/me/events, the public events the phone and desktop
 * apps pull, on the schema migration 442 really creates.
 */
final class MeEventsApiHandlerTest extends TestCase
{
    private const BAKERY = 1;
    private const OTHER = 2;

    private PDO $pdo;

    private DeviceEvents $events;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'example-bakery'), (2, 'example-florist')");
        $this->events = new DeviceEvents($this->pdo);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testANewDeviceGetsOnlyTheCursorThenWhatHappensAfterIt(): void
    {
        $this->events->happened('deal.won', ['tenant_id' => self::BAKERY, 'deal_id' => 3], 'e1');

        $first = $this->ask('');
        $this->assertSame([], $first['data'], 'nothing from before the device asked');
        $this->assertSame(7, $first['keptDays']);

        $this->events->happened('deal.won', ['tenant_id' => self::BAKERY, 'deal_id' => 42], 'e2');
        $this->events->happened('deal.won', ['tenant_id' => self::BAKERY, 'deal_id' => 42], 'e2');
        $this->events->happened('invoice.paid', ['tenant_id' => self::BAKERY, 'invoice_id' => 9, 'kind' => 'sale'], 'e3');
        $this->events->happened('invoice.paid', ['tenant_id' => self::BAKERY, 'invoice_id' => 10, 'kind' => 'credit_note'], 'e4');
        $this->events->happened('deal.won', ['tenant_id' => self::OTHER, 'deal_id' => 5], 'e5');

        $next = $this->ask('since=' . $first['cursor'] . '&events=deal.won,invoice.paid');
        $this->assertSame(['deal.won', 'invoice.paid'], array_column($next['data'], 'name'), 'once each; a credit note is not an invoice; another workspace stays out');
        $won = $next['data'][0];
        $this->assertIsString($won['id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $won['occurredAt']);
        $this->assertSame(['workspace_id' => self::BAKERY, 'record' => 'deal', 'id' => 42, 'path' => '/api/v1/crm/deals/42'], $won['payload']);
        $this->assertFalse($next['more']);

        $again = $this->ask('after=' . $next['cursor'] . '&events=deal.won,invoice.paid');
        $this->assertSame([], $again['data'], "desktop's `after` reads the same cursor");
        $this->assertSame($next['cursor'], $again['cursor']);
    }

    public function testOnlyTheEventsAskedForAndThePersonMaySee(): void
    {
        $start = $this->ask('')['cursor'];
        $this->events->happened('deal.won', ['tenant_id' => self::BAKERY, 'deal_id' => 1], 'a');
        $this->events->happened('contact.created', ['tenant_id' => self::BAKERY, 'contact_id' => 2], 'b');
        $this->events->happened('invoice.paid', ['tenant_id' => self::BAKERY, 'invoice_id' => 3, 'kind' => 'sale'], 'c');

        $asked = $this->ask('since=' . $start . '&events=invoice.paid,deal.won,no.such');
        $this->assertSame(['deal.won', 'invoice.paid'], array_column($asked['data'], 'name'));
        $this->assertSame(['deal.won', 'invoice.paid'], $asked['events']);

        $salesOnly = $this->ask('since=' . $start . '&events=invoice.paid,deal.won', [CorePermissions::DEALS_READ]);
        $this->assertSame(['deal.won'], array_column($salesOnly['data'], 'name'), 'no invoices for someone who cannot see invoices');

        $plugins = $this->ask('since=' . $start, null, ['contact.created']);
        $this->assertSame(['contact.created'], array_column($plugins['data'], 'name'), "without `events`, what the workspace's plugins listen to");
    }

    public function testPagesFollowTheCursor(): void
    {
        $start = $this->ask('')['cursor'];
        for ($i = 1; $i <= 5; $i++) {
            $this->events->happened('deal.won', ['tenant_id' => self::BAKERY, 'deal_id' => $i], 'k' . $i);
        }
        $page = $this->ask('since=' . $start . '&events=deal.won&limit=2');
        $this->assertSame([1, 2], array_column(array_column($page['data'], 'payload'), 'id'));
        $this->assertTrue($page['more']);
        $page = $this->ask('since=' . $page['cursor'] . '&events=deal.won&limit=2');
        $this->assertSame([3, 4], array_column(array_column($page['data'], 'payload'), 'id'));
        $page = $this->ask('since=' . $page['cursor'] . '&events=deal.won&limit=2');
        $this->assertSame([5], array_column(array_column($page['data'], 'payload'), 'id'));
        $this->assertFalse($page['more']);
    }

    public function testRefusals(): void
    {
        $this->assertSame(400, $this->call('since=abc')->getStatusCode());
        $this->assertSame(400, $this->call('limit=500')->getStatusCode());

        TenantContext::reset();
        TenantContext::setTenantId(self::BAKERY);
        $anonymous = $this->handler(null, [])->list(new Request('GET', '/api/me/events'));
        $this->assertSame(403, $anonymous->getStatusCode());
    }

    public function testEventsOlderThanAWeekGo(): void
    {
        $this->events->happened('deal.won', ['tenant_id' => self::BAKERY, 'deal_id' => 1], 'old');
        $this->pdo->exec("UPDATE device_events SET happened_at = '2020-01-01 00:00:00'");
        $this->events->happened('deal.won', ['tenant_id' => self::BAKERY, 'deal_id' => 2], 'new');

        $this->assertSame(1, $this->events->prune(time()));
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM device_events');
        $count->execute();
        $this->assertSame(1, (int) $count->fetchColumn());
    }

    public function testPluginsListenByNameOrByHook(): void
    {
        $this->assertSame(
            ['contact.created', 'deal.won', 'invoice.paid'],
            PublicEvents::listenedBy([
                'deal.won' => 'x',
                Events::CONTACTS_CONTACT_CREATED_ASYNC => 'x',
                substr(Events::ACCOUNTING_INVOICE_PAID_ASYNC, 0, -6) => 'x',
                'not.an.event' => 'x',
            ]),
        );
    }

    public function testAPushNamesOnlyPublicEvents(): void
    {
        $this->assertSame('deal.won', PushPayload::event(['event' => 'deal.won']));
        $this->assertNull(PushPayload::event(['event' => 'something.private']));
        $this->assertNull(PushPayload::event([]));
    }

    /**
     * @param list<string>|null $granted null: every event's permission
     * @param list<string> $pluginEvents
     * @return array<string, mixed>
     */
    private function ask(string $query, ?array $granted = null, array $pluginEvents = []): array
    {
        $response = $this->call($query, $granted, $pluginEvents);
        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $this->assertSame('private, no-store', $response->getHeaders()['cache-control'] ?? null);

        return json_decode($response->getBody(), true);
    }

    /**
     * @param list<string>|null $granted
     * @param list<string> $pluginEvents
     */
    private function call(string $query, ?array $granted = null, array $pluginEvents = []): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::BAKERY);
        $request = new Request('GET', '/api/me/events' . ($query === '' ? '' : '?' . $query));
        $request->user = (object) ['profile_id' => 7];

        return $this->handler($granted, $pluginEvents)->list($request);
    }

    /**
     * @param list<string>|null $granted
     * @param list<string> $pluginEvents
     */
    private function handler(?array $granted, array $pluginEvents): MeEventsApiHandler
    {
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(
            static fn (int $userId, string $permission, int $tenantId): bool => $tenantId === self::BAKERY
                && ($granted === null || in_array($permission, $granted, true))
        );

        return new MeEventsApiHandler($this->events, $roles, static fn (int $tenantId): array => $pluginEvents);
    }
}
