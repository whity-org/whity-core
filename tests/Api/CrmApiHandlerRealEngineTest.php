<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\CrmApiHandler;
use Whity\Core\Crm\Activities;
use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Leads;
use Whity\Core\Crm\PipelineReports;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\SequenceCounters;
use Whity\OpenAPI\CrmApiSchemas;
use Whity\Sdk\Hooks\Events;

/**
 * The sales pipeline's routes (WHIT-1451, design section 42 §10.1, CR.16-CR.17):
 * that each declares the permission the design says and is registered with
 * it, a deal from adding to winning through the handler, the plain refusals,
 * own-deals-only, the settings, and that another workspace's ids answer 404.
 */
final class CrmApiHandlerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private CrmApiHandler $handler;
    private int $actor = 11;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, {$role}, 'active'), (13, 1, {$role}, 'active')");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, kind, is_customer, is_supplier) VALUES (41, 1, 'Example Café', 'company', true, false)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new InventoryDb($this->pdo);
        $pipelines = new Pipelines($db);
        $deals = new Deals($db, $pipelines, new SequenceCounters($this->pdo), static fn (int $t): string => 'USD');
        $this->handler = new CrmApiHandler(
            $pipelines,
            $deals,
            new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
            null,
            new Activities($db, $deals),
            null,
            new Leads($db, $deals, static fn (int $t): string => 'USD'),
            new PipelineReports($db, $pipelines, static fn (int $t): \DateTimeZone => new \DateTimeZone('UTC')),
        );
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testEveryRouteDeclaresTheDesignsPermissionAndIsRegisteredWithIt(): void
    {
        $constants = [
            'deals:read' => 'DEALS_READ',
            'deals:write' => 'DEALS_WRITE',
            'deals:manage' => 'DEALS_MANAGE',
            'settings:write' => 'SETTINGS_WRITE',
            'leads:read' => 'LEADS_READ',
            'leads:write' => 'LEADS_WRITE',
        ];
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $routes = CrmApiSchemas::routes();
        self::assertCount(46, $routes);
        foreach ($routes as $route) {
            $key = $route['method'] . ' ' . $route['path'];
            // Design 42 §10.1: reading is deals:read; deals change with
            // deals:write; pipelines, stages and reasons with deals:manage;
            // the switch is a workspace setting; leads have their own (§5).
            $expected = match (true) {
                str_starts_with($route['path'], '/api/crm/leads') => $route['method'] === 'GET' ? 'leads:read' : 'leads:write',
                $route['method'] === 'GET' => 'deals:read',
                str_ends_with($route['path'], '/settings') => 'settings:write',
                str_starts_with($route['path'], '/api/crm/deals'), str_starts_with($route['path'], '/api/crm/activities') => 'deals:write',
                default => 'deals:manage',
            };
            self::assertSame($expected, $route['requiredPermission'], $key);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $route['method'] . '\',\s+\'' . preg_quote($route['path'], '#') . '\',\s+\[\$crmHandler, \'\w+\'\],\s+null, null, CorePermissions::' . $constants[$expected] . '\);#',
                $index,
                $key . ' is registered with its permission'
            );
        }
    }

    public function testADealFromAddingToWinning(): void
    {
        $pipelines = $this->call('pipelines', 'GET', '/api/crm/pipelines');
        self::assertSame(200, $pipelines['status']);
        $stages = $pipelines['body']['data'][0]['stages'];

        $created = $this->call('createDeal', 'POST', '/api/crm/deals', ['title' => 'Wedding catering', 'value_minor' => 480000, 'contact_id' => 41]);
        self::assertSame(201, $created['status']);
        $deal = $created['body']['data'];
        self::assertSame('DEAL-0001', $deal['number']);
        self::assertSame(41, $deal['company_id']);

        $moved = $this->call('moveDeal', 'POST', '/api/crm/deals/' . $deal['id'] . '/move', ['stage_id' => $stages[2]['id']], ['id' => (string) $deal['id']]);
        self::assertSame(200, $moved['status']);
        self::assertSame('Proposal sent', $moved['body']['data']['stage_name']);

        $summary = $this->call('summary', 'GET', '/api/crm/pipelines/' . $pipelines['body']['data'][0]['id'] . '/summary', null, ['id' => (string) $pipelines['body']['data'][0]['id']]);
        self::assertSame(1, $summary['body']['data']['stages'][2]['count']);

        $won = $this->call('winDeal', 'POST', '/api/crm/deals/' . $deal['id'] . '/win', [], ['id' => (string) $deal['id']]);
        self::assertSame('won', $won['body']['data']['status']);

        $list = $this->call('deals', 'GET', '/api/crm/deals?status=won');
        self::assertSame(1, $list['body']['total']);

        self::assertSame(['Ahmad Khalil', 'Amro Saleh'], array_column($this->call('people', 'GET', '/api/crm/people')['body']['data'], 'display_name'));
    }

    public function testRefusalsArePlain(): void
    {
        $noTitle = $this->call('createDeal', 'POST', '/api/crm/deals', ['value_minor' => 1]);
        self::assertSame(422, $noTitle['status']);
        self::assertSame('title', $noTitle['body']['details']['field'] ?? null);

        $deal = $this->call('createDeal', 'POST', '/api/crm/deals', ['title' => 'No reason'])['body']['data'];
        $lose = $this->call('loseDeal', 'POST', '/api/crm/deals/' . $deal['id'] . '/lose', [], ['id' => (string) $deal['id']]);
        self::assertSame(422, $lose['status']);

        $badSort = $this->call('deals', 'GET', '/api/crm/deals?sort=sideways');
        self::assertSame(422, $badSort['status']);
    }

    public function testOwnDealsOnlyLimitsSomeoneWhoDoesNotManageDeals(): void
    {
        $this->actor = 13;
        $this->call('createDeal', 'POST', '/api/crm/deals', ['title' => 'Ahmad\'s']);
        $this->actor = 11;
        $mine = $this->call('createDeal', 'POST', '/api/crm/deals', ['title' => 'Amro\'s'])['body']['data'];

        self::assertSame(2, $this->call('deals', 'GET', '/api/crm/deals')['body']['total'], 'off: everyone sees all');
        $on = $this->call('updateSettings', 'PATCH', '/api/crm/settings', ['own_deals_only' => true]);
        self::assertTrue($on['body']['data']['own_deals_only']);

        $this->actor = 13;
        $list = $this->call('deals', 'GET', '/api/crm/deals');
        self::assertSame(['Ahmad\'s'], array_column($list['body']['data'], 'title'));
        self::assertSame(404, $this->call('deal', 'GET', '/api/crm/deals/' . $mine['id'], null, ['id' => (string) $mine['id']])['status']);
        self::assertSame(422, $this->call('updateSettings', 'PATCH', '/api/crm/settings', ['own_deals_only' => 'yes'])['status']);
    }

    public function testAContactsTimelineAndARepeatedReferenceKeepToOwnDeals(): void
    {
        $this->actor = 11;
        $deal = $this->call('createDeal', 'POST', '/api/crm/deals', ['title' => 'Amro\'s', 'contact_id' => 41, 'external_ref' => 'deal-1'])['body']['data'];
        $lead = $this->call('createLead', 'POST', '/api/crm/leads', ['name' => 'Emad Nasser', 'external_ref' => 'lead-1'])['body']['data'];
        self::assertSame(201, $this->call('createActivity', 'POST', '/api/crm/activities', ['kind' => 'note', 'body' => 'Price talk', 'deal_id' => $deal['id']])['status']);
        self::assertSame(201, $this->call('createActivity', 'POST', '/api/crm/activities', ['kind' => 'note', 'body' => 'Opens at 7', 'contact_id' => 41])['status']);
        $this->call('updateSettings', 'PATCH', '/api/crm/settings', ['own_deals_only' => true]);
        $timeline = fn (): array => $this->call('contactTimeline', 'GET', '/api/crm/contacts/41/timeline', null, ['id' => '41'])['body']['data']['items'];
        $notes = static fn (array $items): array => array_values(array_filter(array_map(static fn (array $i): ?string => $i['activity']['body'] ?? null, $items)));

        $this->actor = 13;
        $mine = $this->call('createDeal', 'POST', '/api/crm/deals', ['title' => 'Ahmad\'s', 'contact_id' => 41])['body']['data'];
        $this->call('createActivity', 'POST', '/api/crm/activities', ['kind' => 'note', 'body' => 'My own', 'deal_id' => $mine['id']]);
        $seen = $timeline();
        self::assertEqualsCanonicalizing(['Opens at 7', 'My own'], $notes($seen), 'the note on a colleague\'s deal stays with that deal');
        self::assertStringNotContainsString('Amro\'s', (string) json_encode($seen, JSON_UNESCAPED_SLASHES));

        foreach (['createDeal' => ['deals', ['title' => 'Again', 'external_ref' => 'deal-1'], $deal['id']], 'createLead' => ['leads', ['name' => 'Again', 'external_ref' => 'lead-1'], $lead['id']]] as $method => [$path, $body, $id]) {
            $again = $this->call($method, 'POST', '/api/crm/' . $path, $body);
            self::assertSame(200, $again['status']);
            self::assertSame(['data' => ['id' => $id], 'repeated' => true], $again['body'], 'made before by someone else: only its id');
        }

        $this->actor = 11;
        self::assertSame('Amro\'s', $this->call('createDeal', 'POST', '/api/crm/deals', ['title' => 'Again', 'external_ref' => 'deal-1'])['body']['data']['title']);
        self::assertContains('Price talk', $notes($timeline()));
    }

    public function testALeadFromTheFormToAContact(): void
    {
        $created = $this->call('createLead', 'POST', '/api/crm/leads', ['name' => 'Emad Nasser', 'email' => 'emad@example.com', 'source' => 'form', 'external_ref' => 'form-1']);
        self::assertSame(201, $created['status']);
        $lead = $created['body']['data'];
        self::assertSame('form', $lead['source']);
        self::assertSame(200, $this->call('createLead', 'POST', '/api/crm/leads', ['name' => 'Again', 'external_ref' => 'form-1'])['status']);
        self::assertSame(422, $this->call('createLead', 'POST', '/api/crm/leads', ['email' => 'nobody@example.com'])['status']);

        $id = ['id' => (string) $lead['id']];
        $call = $this->call('createLeadActivity', 'POST', '/api/crm/leads/' . $lead['id'] . '/activities', ['kind' => 'call', 'subject' => 'Called back', 'deal_id' => 999], $id);
        self::assertSame(201, $call['status'], 'a deal_id in the body is ignored');
        self::assertSame($lead['id'], $call['body']['data']['lead_id']);
        self::assertSame('contacted', $this->call('lead', 'GET', '/api/crm/leads/' . $lead['id'], null, $id)['body']['data']['status']);
        self::assertCount(1, $this->call('leadTimeline', 'GET', '/api/crm/leads/' . $lead['id'] . '/timeline', null, $id)['body']['data']['items']);

        self::assertSame(403, $this->call('convertLead', 'POST', '/api/crm/leads/' . $lead['id'] . '/convert', [], $id)['status'], 'a deal needs deals:write');
        $converted = $this->call('convertLead', 'POST', '/api/crm/leads/' . $lead['id'] . '/convert', ['create_deal' => false], $id);
        self::assertSame(200, $converted['status']);
        self::assertSame('converted', $converted['body']['data']['lead']['status']);
        self::assertSame(1, $this->call('leadsList', 'GET', '/api/crm/leads?status=converted')['body']['total']);
        self::assertSame(409, $this->call('disqualifyLead', 'POST', '/api/crm/leads/' . $lead['id'] . '/disqualify', ['reason' => 'Late'], $id)['status']);
    }

    public function testALeadConvertsOnceWhenTwoPeopleDoItTogether(): void
    {
        $db = new InventoryDb($this->pdo);
        $deals = new Deals($db, new Pipelines($db), new SequenceCounters($this->pdo), static fn (int $t): string => 'USD');
        $hooks = new HookManager();
        $leads = new Leads($db, $deals, static fn (int $t): string => 'USD', $hooks);
        $id = $leads->capture(1, DealViewer::everyone(), 11, ['name' => 'Emad Nasser'])['lead']['id'];
        $first = null;
        // The other person's conversion lands between this one's check and its save.
        $hooks->listen(Events::CRM_LEAD_CONVERTING, static function (array $data) use ($leads, $id, &$first): array {
            if ($first === null) {
                $first = [];
                $first = $leads->convert(1, DealViewer::everyone(), $id, [], 13);
            }

            return $data;
        });

        try {
            $leads->convert(1, DealViewer::everyone(), $id, [], 11);
            self::fail('the lead was converted twice');
        } catch (CrmRejectedException $e) {
            self::assertSame([409, 'closed'], [$e->status, $e->extra['code'] ?? null]);
        }
        $made = $this->pdo->query('SELECT id FROM crm_deals');
        self::assertNotFalse($made);
        self::assertNotNull($first);
        self::assertSame([$first['deal_id']], array_map(intval(...), $made->fetchAll(PDO::FETCH_COLUMN)));
        self::assertSame($first['deal_id'], $leads->get(1, DealViewer::everyone(), $id)['deal_id']);
    }

    public function testReportsShowYourOwnFiguresWithoutDealsReports(): void
    {
        $this->call('createDeal', 'POST', '/api/crm/deals', ['title' => 'Amro\'s', 'value_minor' => 1000]);
        $this->actor = 13;
        $this->call('createDeal', 'POST', '/api/crm/deals', ['title' => 'Ahmad\'s', 'value_minor' => 2000]);

        $mine = $this->call('report', 'GET', '/api/crm/reports/by_stage', null, ['key' => 'by_stage']);
        self::assertSame(200, $mine['status']);
        self::assertTrue($mine['body']['data']['own']);
        self::assertSame(1, $mine['body']['data']['totals']['count'], 'only Ahmad\'s');
        self::assertSame(403, $this->call('report', 'GET', '/api/crm/reports/by_stage?owner=11', null, ['key' => 'by_stage'])['status']);
        self::assertSame(404, $this->call('report', 'GET', '/api/crm/reports/everything', null, ['key' => 'everything'])['status']);
        self::assertSame(422, $this->call('report', 'GET', '/api/crm/reports/win_rate?period=forever', null, ['key' => 'win_rate'])['status']);

        $_GET = [];
        $request = new Request('GET', '/api/crm/reports/forecast?format=csv&lang=ar', [], '');
        $request->user = (object) ['profile_id' => 13];
        $csv = $this->handler->report($request, ['key' => 'forecast']);
        self::assertSame(200, $csv->getStatusCode());
        self::assertStringContainsString('الشهر', $csv->getBody());

        $card = $this->call('dashboardCard', 'GET', '/api/crm/dashboard-card');
        self::assertSame(2, $card['body']['data']['open'][0]['count'], 'everyone\'s while the workspace shares deals');
        $this->call('updateSettings', 'PATCH', '/api/crm/settings', ['own_deals_only' => true, 'won_route_template_id' => 0]);
        $card = $this->call('dashboardCard', 'GET', '/api/crm/dashboard-card');
        self::assertSame(2000, $card['body']['data']['open'][0]['value_minor'], 'own figures once it doesn\'t');
        self::assertSame(0, $this->call('showSettings', 'GET', '/api/crm/settings')['body']['data']['won_route_template_id']);
    }

    public function testAnotherWorkspaceGets404(): void
    {
        $deal = $this->call('createDeal', 'POST', '/api/crm/deals', ['title' => 'Ours'])['body']['data'];
        TenantContext::reset();
        TenantContext::setTenantId(2);

        self::assertSame(404, $this->call('deal', 'GET', '/api/crm/deals/' . $deal['id'], null, ['id' => (string) $deal['id']])['status']);
        self::assertSame(404, $this->call('winDeal', 'POST', '/api/crm/deals/' . $deal['id'] . '/win', [], ['id' => (string) $deal['id']])['status']);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $params
     * @return array{status: int, body: array<string, mixed>}
     */
    private function call(string $method, string $http, string $path, ?array $body = null, array $params = []): array
    {
        $_GET = [];
        $request = new Request($http, $path, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $this->actor];
        $response = $params === [] ? $this->handler->{$method}($request) : $this->handler->{$method}($request, $params);
        $decoded = json_decode($response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
