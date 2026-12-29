<?php

declare(strict_types=1);

namespace Tests\Integration\Crm;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;

/**
 * The sales pipeline against the real schema (WHIT-1451, design section 42,
 * register CR.7-CR.17): the Sales pipeline seeded once, deals with numbers,
 * values and the stage's chance, moves recorded append-only, winning, losing
 * with a reason and reopening, the veto hooks, owners and own-deals-only,
 * companies inside contacts, stages archived with their deals moved, and
 * tenant isolation.
 *
 * Example Bakery (tenant 1) sells catering to Example Café, where Awss
 * Haddad works, on 1 December 2026.
 */
final class DealsRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AWSS = 12;
    private const AHMAD = 13;

    private PDO $pdo;
    private Pipelines $pipelines;
    private Deals $deals;
    private HookManager $hooks;
    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, {$role}, 'active'), (13, 1, {$role}, 'active'), (12, 2, {$role}, 'active')");
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, kind, is_customer, is_supplier) VALUES
             (41, 1, 'Example Café', 'company', true, false), (42, 1, 'Awss Haddad', 'person', true, false), (43, 2, 'Other Café', 'company', true, false)"
        );
        $this->pdo->exec('UPDATE contacts SET company_id = 41 WHERE id = 42');
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new InventoryDb($this->pdo);
        $this->hooks = new HookManager();
        foreach ([Events::CRM_DEAL_CREATED, Events::CRM_DEAL_UPDATED, Events::CRM_DEAL_STAGE_CHANGED, Events::CRM_DEAL_WON, Events::CRM_DEAL_LOST, Events::CRM_DEAL_REOPENED, Events::CRM_DEAL_OWNER_CHANGED] as $event) {
            $this->hooks->listen($event, function (array $data) use ($event): array {
                $this->events[] = $event;

                return $data;
            });
        }
        $this->pipelines = new Pipelines($db);
        $this->deals = new Deals(
            $db,
            $this->pipelines,
            new SequenceCounters($this->pdo),
            static fn (int $t): string => 'USD',
            $this->hooks,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-01 09:00:00', new \DateTimeZone('UTC')),
        );
    }

    public function testEveryWorkspaceGetsTheSalesPipelineOnce(): void
    {
        $first = $this->pipelines->list(1);
        $again = $this->pipelines->list(1);

        self::assertCount(1, $first);
        self::assertSame($first, $again, 'seeded once');
        self::assertTrue($first[0]['is_default']);
        self::assertSame(['en' => 'Sales', 'ar' => 'المبيعات'], $first[0]['names']);
        self::assertSame(['New', 'Qualified', 'Proposal sent', 'Negotiation'], array_column($first[0]['stages'], 'name'));
        self::assertSame([10, 25, 50, 75], array_column($first[0]['stages'], 'probability'));
        self::assertCount(6, $this->pipelines->lostReasons(1));
        $others = $this->pdo->query('SELECT id FROM crm_pipelines WHERE tenant_id = 2');
        self::assertNotFalse($others);
        self::assertSame([], $others->fetchAll(), 'other workspaces get theirs when they read');
    }

    public function testADealTakesANumberTheFirstStageAndTheStagesChance(): void
    {
        $deal = $this->create(['title' => 'Wedding catering', 'value_minor' => 480000, 'contact_id' => 42]);

        self::assertSame('DEAL-0001', $deal['number']);
        self::assertSame('open', $deal['status']);
        self::assertSame('New', $deal['stage_name']);
        self::assertSame('USD', $deal['currency']);
        self::assertSame(10, $deal['probability']);
        self::assertFalse($deal['probability_set']);
        self::assertSame(48000, $deal['weighted_minor'], '$4,800.00 at 10%');
        self::assertSame(self::AMRO, $deal['owner_profile_id'], 'its creator owns it');
        self::assertSame('Amro Saleh', $deal['owner_name']);
        self::assertSame(41, $deal['company_id'], 'a person\'s company is where they work');
        self::assertSame('Example Café', $deal['company_name']);
        self::assertCount(1, $deal['moves']);
        self::assertSame([null, 'open'], [$deal['moves'][0]['from_status'], $deal['moves'][0]['to_status']]);
        self::assertSame('DEAL-0002', $this->create(['title' => 'Office breakfasts'])['number']);
        self::assertSame([Events::CRM_DEAL_CREATED, Events::CRM_DEAL_CREATED], $this->events);
    }

    public function testAnExternalRefMakesTheDealOnce(): void
    {
        $first = $this->deals->create(1, DealViewer::everyone(), self::AMRO, ['title' => 'From the form'], ['external_ref' => 'form:7', 'source' => 'form']);
        $again = $this->deals->create(1, DealViewer::everyone(), self::AMRO, ['title' => 'From the form'], ['external_ref' => 'form:7', 'source' => 'form']);

        self::assertFalse($first['repeated']);
        self::assertTrue($again['repeated']);
        self::assertSame($first['deal']['id'], $again['deal']['id']);
        self::assertSame('form', $first['deal']['source']);
    }

    public function testMovingRecordsEachStageChangeAndOrdersTheColumn(): void
    {
        $a = $this->create(['title' => 'A']);
        $b = $this->create(['title' => 'B']);
        $stages = $this->stageIds();

        $moved = $this->deals->move(1, DealViewer::everyone(), $a['id'], ['stage_id' => $stages[2]], self::AMRO);
        self::assertSame('Proposal sent', $moved['stage_name']);
        self::assertSame(50, $moved['probability']);
        self::assertCount(2, $moved['moves']);
        self::assertSame($stages[2], $moved['moves'][0]['to_stage_id']);

        // B lands before A in the same column, without a new move for A.
        $this->deals->move(1, DealViewer::everyone(), $b['id'], ['stage_id' => $stages[2], 'after_id' => $a['id']], self::AMRO);
        $column = $this->deals->list(1, DealViewer::everyone(), ['stage_id' => $stages[2], 'sort' => 'board'])['data'];
        self::assertSame(['B', 'A'], array_column($column, 'title'));

        // Reordering inside a column writes no move.
        $this->deals->move(1, DealViewer::everyone(), $a['id'], ['stage_id' => $stages[2], 'after_id' => $b['id']], self::AMRO);
        self::assertSame(['A', 'B'], array_column($this->deals->list(1, DealViewer::everyone(), ['stage_id' => $stages[2], 'sort' => 'board'])['data'], 'title'));
        self::assertCount(2, $this->deals->get(1, DealViewer::everyone(), $a['id'])['moves']);
    }

    public function testManyDropsInOnePlaceKeepTheOrder(): void
    {
        $stages = $this->stageIds();
        $top = $this->create(['title' => 'top']);
        $bottom = $this->create(['title' => 'bottom']);
        $expected = ['top'];
        for ($i = 0; $i < 40; $i++) {
            $deal = $this->create(['title' => "n{$i}"]);
            $this->deals->move(1, DealViewer::everyone(), $deal['id'], ['stage_id' => $stages[0], 'before_id' => $top['id'], 'after_id' => $bottom['id']], self::AMRO);
        }
        $titles = array_column($this->deals->list(1, DealViewer::everyone(), ['stage_id' => $stages[0], 'sort' => 'board', 'status' => 'open'], 100)['data'], 'title');

        self::assertSame('top', $titles[0]);
        self::assertSame('bottom', $titles[41]);
        self::assertCount(42, $titles);
        unset($expected);
    }

    public function testTheMovesCannotBeChanged(): void
    {
        $deal = $this->create(['title' => 'Kept']);

        $this->expectException(\PDOException::class);
        $this->pdo->exec('UPDATE crm_deal_moves SET value_minor = 1 WHERE deal_id = ' . $deal['id']);
    }

    public function testWinningLosingAndReopening(): void
    {
        $won = $this->create(['title' => 'Won one', 'value_minor' => 10000]);
        $won = $this->deals->win(1, DealViewer::everyone(), $won['id'], ['value_minor' => 12000], self::AMRO);
        self::assertSame('won', $won['status']);
        self::assertSame(12000, $won['value_minor'], 'the final value');
        self::assertNotNull($won['closed_at']);

        $lost = $this->create(['title' => 'Lost one']);
        $reason = $this->pipelines->lostReasons(1)[0];
        $lost = $this->deals->lose(1, DealViewer::everyone(), $lost['id'], ['lost_reason_id' => $reason['id'], 'note' => 'Too dear'], self::AMRO);
        self::assertSame('lost', $lost['status']);
        self::assertSame($reason['id'], $lost['lost_reason_id']);
        self::assertSame('Too dear', $lost['lost_note']);

        try {
            $this->deals->move(1, DealViewer::everyone(), $lost['id'], ['stage_id' => $this->stageIds()[1]], self::AMRO);
            self::fail('a closed deal does not move');
        } catch (CrmRejectedException $e) {
            self::assertSame(409, $e->status);
        }

        $reopened = $this->deals->reopen(1, DealViewer::everyone(), $lost['id'], self::AMRO);
        self::assertSame('open', $reopened['status']);
        self::assertNull($reopened['lost_reason_id']);
        self::assertSame(['open', 'lost', 'open'], array_reverse(array_column($reopened['moves'], 'to_status')));
        self::assertContains(Events::CRM_DEAL_WON, $this->events);
        self::assertContains(Events::CRM_DEAL_LOST, $this->events);
        self::assertContains(Events::CRM_DEAL_REOPENED, $this->events);
    }

    /** #3469: the second of two people who win it at once is told so; it is announced once. */
    public function testADealWonTwiceAtTheSameMomentIsWonOnce(): void
    {
        $deal = $this->create(['title' => 'Two at once', 'value_minor' => 10000]);
        $first = true;
        $this->hooks->listen(Events::CRM_DEAL_CLOSING, function (array $data) use (&$first, $deal): array {
            if ($first) {
                $first = false;
                $this->deals->win(1, DealViewer::everyone(), $deal['id'], [], self::AMRO);
            }

            return $data;
        });
        try {
            $this->deals->win(1, DealViewer::everyone(), $deal['id'], [], self::AMRO);
            self::fail('won a second time');
        } catch (CrmRejectedException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertCount(1, array_keys($this->events, Events::CRM_DEAL_WON, true));
        self::assertSame(['open', 'won'], array_reverse(array_column($this->deals->get(1, DealViewer::everyone(), $deal['id'])['moves'], 'to_status')));
    }

    public function testLosingNeedsAReason(): void
    {
        $deal = $this->create(['title' => 'No reason']);

        $this->expectException(CrmRejectedException::class);
        $this->deals->lose(1, DealViewer::everyone(), $deal['id'], [], self::AMRO);
    }

    public function testAPluginCanRefuseAMoveOrAClose(): void
    {
        $deal = $this->create(['title' => 'Vetoed']);
        $this->hooks->listen(Events::CRM_DEAL_STAGE_CHANGING, static function (array $data): array {
            throw new HookVetoException('Proposal sent needs a sent quote');
        });
        $this->hooks->listen(Events::CRM_DEAL_CLOSING, static function (array $data): array {
            throw new HookVetoException('Ask a manager first');
        });

        foreach ([
            fn () => $this->deals->move(1, DealViewer::everyone(), $deal['id'], ['stage_id' => $this->stageIds()[2]], self::AMRO),
            fn () => $this->deals->win(1, DealViewer::everyone(), $deal['id'], [], self::AMRO),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('refused');
            } catch (CrmRejectedException $e) {
                self::assertSame(409, $e->status);
                self::assertSame('vetoed', $e->extra['code']);
            }
        }
        self::assertSame('New', $this->deals->get(1, DealViewer::everyone(), $deal['id'])['stage_name']);
    }

    public function testOwnDealsOnlyHidesOtherPeoplesDeals(): void
    {
        $amros = $this->create(['title' => 'Amro\'s']);
        $ahmads = $this->deals->create(1, DealViewer::everyone(), self::AHMAD, ['title' => 'Ahmad\'s'])['deal'];
        $ahmad = DealViewer::person(self::AHMAD, true, false);
        $manager = DealViewer::person(self::AMRO, true, true);

        self::assertSame(['Ahmad\'s'], array_column($this->deals->list(1, $ahmad)['data'], 'title'));
        self::assertCount(2, $this->deals->list(1, $manager)['data']);
        self::assertCount(2, $this->deals->list(1, DealViewer::person(self::AHMAD, false, false))['data'], 'off: everyone sees all');
        try {
            $this->deals->get(1, $ahmad, $amros['id']);
            self::fail('hidden');
        } catch (CrmRejectedException $e) {
            self::assertSame(404, $e->status, 'the same as a deal that does not exist');
        }
        // Ahmad hands his deal to Amro and no longer sees it.
        $this->deals->update(1, $ahmad, $ahmads['id'], ['owner_profile_id' => self::AMRO], self::AHMAD);
        self::assertSame([], $this->deals->list(1, $ahmad)['data']);
        self::assertContains(Events::CRM_DEAL_OWNER_CHANGED, $this->events);
    }

    public function testOnlyTheOwnerOrAManagerHandsADealOn(): void
    {
        $deal = $this->create(['title' => 'Amro\'s']);

        $this->expectException(CrmRejectedException::class);
        $this->deals->update(1, DealViewer::person(self::AHMAD, false, false), $deal['id'], ['owner_profile_id' => self::AHMAD], self::AHMAD);
    }

    public function testTheOwnerMustBeInTheWorkspace(): void
    {
        $this->expectException(CrmRejectedException::class);
        $this->create(['title' => 'Nobody', 'owner_profile_id' => self::AWSS]);
    }

    public function testThePipelineSummaryCountsOpenDealsPerStageAndCurrency(): void
    {
        $stages = $this->stageIds();
        $this->create(['title' => 'One', 'value_minor' => 100000]);
        $this->create(['title' => 'Two', 'value_minor' => 50000, 'probability' => 40]);
        $this->create(['title' => 'Dinars', 'value_minor' => 200000, 'currency' => 'JOD']);
        $closed = $this->create(['title' => 'Won', 'value_minor' => 999]);
        $this->deals->win(1, DealViewer::everyone(), $closed['id'], [], self::AMRO);

        $summary = $this->deals->summary(1, DealViewer::everyone(), $this->pipelines->defaultId(1));
        $new = $summary['stages'][0];

        self::assertSame($stages[0], $new['stage_id']);
        self::assertSame(3, $new['count']);
        self::assertSame([
            ['currency' => 'JOD', 'count' => 1, 'value_minor' => 200000, 'weighted_minor' => 20000],
            ['currency' => 'USD', 'count' => 2, 'value_minor' => 150000, 'weighted_minor' => 30000],
        ], $new['totals'], '$1,000 at 10% plus $500 at 40%');
        self::assertSame(0, $summary['stages'][1]['count']);
    }

    public function testListFiltersSearchAndCompanies(): void
    {
        $this->create(['title' => 'Wedding catering', 'contact_id' => 42]);
        $this->create(['title' => 'Breakfasts', 'contact_id' => 41]);
        $this->create(['title' => 'Unrelated']);

        self::assertSame(['Wedding catering'], array_column($this->deals->list(1, DealViewer::everyone(), ['q' => 'wedd'])['data'], 'title'));
        self::assertCount(2, $this->deals->list(1, DealViewer::everyone(), ['company_id' => 41])['data'], 'the company sees its people\'s deals');
        self::assertCount(2, $this->deals->list(1, DealViewer::everyone(), ['q' => 'example café'])['data']);
        self::assertSame(3, $this->deals->list(1, DealViewer::everyone(), [], 1)['total']);
    }

    public function testACompanyMustBeACompany(): void
    {
        $this->expectException(CrmRejectedException::class);
        $this->create(['title' => 'Wrong', 'company_id' => 42]);
    }

    public function testArchivingAStageMovesItsOpenDeals(): void
    {
        $stages = $this->stageIds();
        $deal = $this->create(['title' => 'In New']);
        try {
            $this->pipelines->archiveStage(1, $stages[0], null, self::AMRO);
            self::fail('needs somewhere to move them');
        } catch (CrmRejectedException $e) {
            self::assertSame('stage_has_deals', $e->extra['code']);
        }
        $pipeline = $this->pipelines->archiveStage(1, $stages[0], $stages[1], self::AMRO);

        self::assertSame(['Qualified', 'Proposal sent', 'Negotiation'], array_column($pipeline['stages'], 'name'));
        $after = $this->deals->get(1, DealViewer::everyone(), $deal['id']);
        self::assertSame($stages[1], $after['stage_id']);
        self::assertSame($stages[1], $after['moves'][0]['to_stage_id']);
    }

    public function testPipelinesCanBeAddedRenamedInBothLanguagesAndMadeDefault(): void
    {
        $renewals = $this->pipelines->create(1, ['name' => ['en' => 'Renewals', 'ar' => 'التجديدات'], 'currency' => 'JOD', 'stages' => [
            ['name' => 'Due', 'probability' => 60], ['name' => 'Talking', 'probability' => 80, 'stale_after_days' => null],
        ]]);
        self::assertSame(['Due', 'Talking'], array_column($renewals['stages'], 'name'));
        self::assertNull($renewals['stages'][1]['stale_after_days']);

        $renamed = $this->pipelines->update(1, $renewals['id'], ['name' => 'Renewals 2027', 'is_default' => true]);
        self::assertSame(['en' => 'Renewals 2027', 'ar' => 'التجديدات'], $renamed['names'], 'English alone keeps the Arabic');
        self::assertTrue($renamed['is_default']);
        self::assertSame($renewals['id'], $this->pipelines->defaultId(1));

        $deal = $this->create(['title' => 'Renewal']);
        self::assertSame('JOD', $deal['currency'], 'the pipeline\'s currency');
        self::assertSame('Due', $deal['stage_name']);
    }

    /**
     * Design section 42 §4.2: the board reads a pipeline's open deals one
     * column at a time and the totals in one grouped query. With 2,000 open
     * deals it stays well inside the time a person waits for a board.
     */
    public function testTheBoardStaysQuickWithTwoThousandOpenDeals(): void
    {
        $stages = $this->stageIds();
        $pipelineId = $this->pipelines->defaultId(1);
        $insert = $this->pdo->prepare(
            "INSERT INTO crm_deals (tenant_id, number, title, pipeline_id, stage_id, status, value_minor, currency, owner_profile_id, rank)
             VALUES (1, :number, :title, :pipeline_id, :stage_id, 'open', :value, :currency, 11, :rank)"
        );
        $this->pdo->beginTransaction();
        for ($i = 0; $i < 2000; $i++) {
            $insert->execute([
                ':number' => sprintf('DEAL-L%04d', $i), ':title' => "Deal {$i}", ':pipeline_id' => $pipelineId,
                ':stage_id' => $stages[$i % 4], ':value' => 1000 + $i, ':currency' => $i % 5 === 0 ? 'JOD' : 'USD',
                ':rank' => sprintf('%04d', $i),
            ]);
        }
        $this->pdo->commit();

        $started = microtime(true);
        $summary = $this->deals->summary(1, DealViewer::everyone(), $pipelineId);
        foreach ($stages as $stageId) {
            $column = $this->deals->list(1, DealViewer::everyone(), ['pipeline_id' => $pipelineId, 'stage_id' => $stageId, 'status' => 'open', 'sort' => 'board'], 50);
            self::assertCount(50, $column['data']);
            self::assertSame(500, $column['total']);
        }
        $elapsed = microtime(true) - $started;

        self::assertSame(2000, array_sum(array_column($summary['stages'], 'count')));
        self::assertLessThan(2.0, $elapsed, 'the board (four columns and the totals) for 2,000 deals');
    }

    public function testAnotherWorkspaceCannotReachADeal(): void
    {
        $deal = $this->create(['title' => 'Ours']);

        $this->expectException(CrmRejectedException::class);
        $this->deals->get(2, DealViewer::everyone(), $deal['id']);
    }

    public function testAContactFromAnotherWorkspaceIsRefused(): void
    {
        $this->expectException(CrmRejectedException::class);
        $this->create(['title' => 'Theirs', 'contact_id' => 43]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function create(array $data): array
    {
        return $this->deals->create(1, DealViewer::everyone(), self::AMRO, $data)['deal'];
    }

    /** @return list<int> */
    private function stageIds(): array
    {
        return array_column($this->pipelines->list(1)[0]['stages'], 'id');
    }
}
