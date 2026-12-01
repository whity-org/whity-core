<?php

declare(strict_types=1);

namespace Tests\Integration\Crm;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Crm\Deals as CoreDeals;
use Whity\Core\Crm\Host\HostCrmGuard;
use Whity\Core\Crm\Host\HostDeals;
use Whity\Core\Crm\Host\HostLeads;
use Whity\Core\Crm\Host\HostPipelineReports;
use Whity\Core\Crm\PipelineReports as CoreReports;
use Whity\Core\Crm\Leads as CoreLeads;
use Whity\Core\Crm\Host\HostPipelines;
use Whity\Core\Crm\Pipelines as CorePipelines;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Crm\CrmRejected;

/**
 * The pipeline's SDK host services (SDK 1.179, WHIT-1451): the workspace comes
 * from the call, writes act as a person in it with `deals:write`, and core's
 * refusals arrive as `CrmRejected` with a stable reason.
 */
final class HostCrmRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const GUEST = 12;

    private PDO $pdo;
    private ?int $workspace = 1;
    /** @var list<string> */
    private array $granted = [CorePermissions::DEALS_WRITE];
    private HostDeals $deals;
    private HostPipelines $pipelines;
    private HostLeads $leads;
    private HostPipelineReports $reports;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Emad Nasser', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, {$role}, 'active')");
        $db = new InventoryDb($this->pdo);
        $pipelines = new CorePipelines($db);
        $guard = new HostCrmGuard(
            $db,
            fn (int $profileId, string $permission, int $tenantId): bool => in_array($permission, $this->granted, true),
            static fn (int $tenantId): bool => false,
            fn (): ?int => $this->workspace,
        );
        $this->pipelines = new HostPipelines($pipelines, $guard);
        $coreDeals = new CoreDeals($db, $pipelines, new SequenceCounters($this->pdo), static fn (int $t): string => 'USD');
        $this->deals = new HostDeals($coreDeals, $guard);
        $this->leads = new HostLeads(new CoreLeads($db, $coreDeals, static fn (int $t): string => 'USD'), $guard);
        $this->reports = new HostPipelineReports(new CoreReports($db, $pipelines, static fn (int $t): \DateTimeZone => new \DateTimeZone('UTC')), $guard);
    }

    public function testAPluginAddsMovesAndWinsADealAsAPerson(): void
    {
        $sales = $this->pipelines->defaultPipeline();
        self::assertSame('Sales', $sales->name);
        self::assertCount(4, $sales->stages);

        $deal = $this->deals->create(self::AMRO, ['title' => 'From the plugin', 'value_minor' => 1000, 'external_ref' => 'shop:7', 'source' => 'shop']);
        self::assertSame('shop', $deal->source);
        self::assertSame($deal->id, $this->deals->create(self::AMRO, ['title' => 'Again', 'external_ref' => 'shop:7'])->id, 'the ref makes it once');

        $moved = $this->deals->move(self::AMRO, $deal->id, $sales->stages[3]->id);
        self::assertSame(75, $moved->probability);
        self::assertSame('won', $this->deals->win(self::AMRO, $deal->id, 1500)->status);
        self::assertSame(1500, $this->deals->get($deal->id)->valueMinor);
        self::assertCount(1, $this->deals->list(['status' => 'won']));
    }

    public function testAPluginCapturesAndConvertsALead(): void
    {
        $this->granted = [CorePermissions::LEADS_WRITE];
        $lead = $this->leads->capture(self::AMRO, ['name' => 'Ibrahim Mansour', 'interest' => 'Office breakfasts'], 'chat-plugin', 'chat:812', 'chat:812');
        self::assertSame('chat-plugin', $lead->source);
        self::assertSame('chat:812', $lead->sourceRef);
        self::assertSame($lead->id, $this->leads->capture(self::AMRO, ['name' => 'Again'], 'chat-plugin', null, 'chat:812')->id, 'the ref makes it once');
        self::assertCount(1, $this->leads->list());

        try {
            $this->leads->convert(self::AMRO, $lead->id);
            self::fail('a deal needs deals:write');
        } catch (CrmRejected $e) {
            self::assertSame(CrmRejected::FORBIDDEN, $e->reason);
        }
        $result = $this->leads->convert(self::AMRO, $lead->id, ['create_deal' => false]);
        self::assertSame('converted', $result['lead']->status);
        self::assertNull($result['deal_id']);
        self::assertSame($result['contact_id'], $this->leads->get($lead->id)->contactId);

        try {
            $this->leads->disqualify(self::AMRO, $lead->id, 'Too late');
            self::fail('closed');
        } catch (CrmRejected $e) {
            self::assertSame(CrmRejected::CONFLICT, $e->reason);
        }
    }

    public function testAPluginReadsThePipelinesFigures(): void
    {
        $this->deals->create(self::AMRO, ['title' => 'Counted', 'value_minor' => 2000]);
        $byStage = $this->reports->byStage();
        self::assertSame(1, $byStage['totals']['count']);
        self::assertSame([['currency' => 'USD', 'count' => 1, 'value_minor' => 2000, 'weighted_minor' => 200]], $byStage['rows'][0]['money']);
        self::assertCount(6, $this->reports->forecast()['rows']);
        self::assertSame(0, $this->reports->winRate('last_3_months', 'source')['totals']['won']);
        try {
            $this->reports->winRate('forever');
            self::fail('not a period');
        } catch (CrmRejected $e) {
            self::assertSame(CrmRejected::INVALID, $e->reason);
        }
    }

    public function testRefusalsCarryAStableReason(): void
    {
        $cases = [
            'not in the workspace' => [fn () => $this->deals->create(self::GUEST, ['title' => 'x']), CrmRejected::FORBIDDEN],
            'no title' => [fn () => $this->deals->create(self::AMRO, []), CrmRejected::INVALID],
            'no such deal' => [fn () => $this->deals->get(999), CrmRejected::NOT_FOUND],
            'unknown filter' => [fn () => $this->deals->list(['colour' => 'red']), CrmRejected::INVALID],
        ];
        foreach ($cases as $name => [$attempt, $reason]) {
            try {
                $attempt();
                self::fail($name);
            } catch (CrmRejected $e) {
                self::assertSame($reason, $e->reason, $name);
            }
        }

        $this->granted = [];
        try {
            $this->deals->create(self::AMRO, ['title' => 'No permission']);
            self::fail('needs deals:write');
        } catch (CrmRejected $e) {
            self::assertSame(CrmRejected::FORBIDDEN, $e->reason);
        }

        $this->workspace = null;
        $this->expectException(CrmRejected::class);
        $this->pipelines->list();
    }
}
