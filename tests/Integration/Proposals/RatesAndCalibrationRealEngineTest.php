<?php

declare(strict_types=1);

namespace Tests\Integration\Proposals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ProposalRatesApiHandler;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\ChartOfAccounts;
use Whity\Core\Accounting\FinancialReports;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\ManualEntries;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Receivables;
use Whity\Core\Branch\BranchScope;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\Proposals\Calibration;
use Whity\Core\Proposals\Catalog;
use Whity\Core\Proposals\Host\HostCalibration;
use Whity\Core\Proposals\PriceBook;
use Whity\Core\Proposals\ProposalHoursReportSource;
use Whity\Core\Proposals\Proposals;
use Whity\Core\Proposals\ProposalsInboxSource;
use Whity\Core\Proposals\ProposalsMonthlyJob;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\ProposalsReportSource;
use Whity\Core\Proposals\Rates;
use Whity\Core\Proposals\RateWorking;
use Whity\Core\Report\DatedReportSource;
use Whity\Core\Report\InvalidReportQueryException;
use Whity\Core\Request;
use Whity\Core\Sales\QuoteConversions;
use Whity\Core\Sales\Quotes;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\TimeLog\TimeEntriesReportSource;
use Whity\Core\TimeLog\TimeLog;
use Whity\Core\TimeLog\TimeLogRejectedException;
use Whity\Database\SequenceCounters;
use Whity\OpenAPI\ProposalsApiSchemas;
use Whity\Sdk\Hooks\Events;

/**
 * The hourly rate from the books and the time log, and default hours that
 * learn from finished work, against the real schema and the real ledger
 * (WHIT-1484, design section 44 §7, §8, PQ.11-PQ.14). The figures are the
 * spec's own example: JOD 10,800.000 of costs over 540 billable hours.
 */
final class RatesAndCalibrationRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AWSS = 12;

    private PDO $pdo;
    private InventoryDb $db;
    private HookManager $hooks;
    private \DateTimeImmutable $now;
    private Catalog $catalog;
    private Rates $rates;
    private RateWorking $working;
    private TimeLog $time;
    private Calibration $calibration;
    private Proposals $proposals;
    private ManualEntries $manual;
    private ChartOfAccounts $chart;
    private int $catalogId;
    private int $android;
    /** @var list<array{string, array<string, mixed>}> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Whity team', 'whity-team'), (2, 'Other team', 'other-team')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP), (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, kind, is_customer, is_supplier) VALUES (41, 1, 'Example Bakery', 'company', true, false)");
        $role = $this->pdo->query('SELECT MIN(id) FROM roles');
        self::assertNotFalse($role);
        $roleId = (int) $role->fetchColumn();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, {$roleId}, 'active'), (12, 1, {$roleId}, 'active')");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->db = new InventoryDb($this->pdo);
        $this->now = new \DateTimeImmutable('2026-12-03 09:00:00', new \DateTimeZone('UTC'));
        $clock = fn (): \DateTimeImmutable => $this->now;
        $this->hooks = new HookManager();
        foreach ([Events::PROPOSALS_RATE_APPROVED, Events::PROPOSALS_RATE_PROPOSED] as $event) {
            $this->hooks->listen($event, function (array $data) use ($event): array {
                $this->events[] = [$event, $data];

                return $data;
            });
        }
        $jod = static fn (int $t): string => 'JOD';
        $books = new AccountingDb($this->pdo);
        $workspace = new AccountingWorkspace($books, $jod);
        $periods = new Periods($books, $workspace);
        $this->manual = new ManualEntries($books, $workspace, new Ledger($books, $workspace, $periods, new SequenceCounters($this->pdo)));
        $this->chart = new ChartOfAccounts($books, $workspace);
        $this->catalog = new Catalog($this->db, $jod, $this->hooks, $clock);
        $this->rates = new Rates($this->db, $this->hooks, $clock);
        $this->working = new RateWorking($this->db, static fn (int $tenantId, string $from, string $to): array => (new FinancialReports($books, $workspace, $periods, new Receivables($books, $workspace)))->profitAndLoss($tenantId, $from, $to, BranchScope::whole()), $clock);
        $this->time = new TimeLog($this->db, null, $clock);
        $this->calibration = new Calibration($this->db, $this->catalog, $this->time, $clock);

        $stock = new InventoryWorkspace($this->db);
        $units = new UnitCatalog($this->db, $stock);
        $quotes = new Quotes($this->db, $stock, new ItemService($this->db, $stock, $units, $jod), $units, new SequenceCounters($this->pdo), new QuoteConversions(), static fn (int $t): array => [], $jod, $this->hooks, null, $clock);
        $this->proposals = new Proposals(
            $this->db, $this->catalog, new PriceBook($this->db, null, $clock), $this->rates, $quotes, new Deals($this->db, new Pipelines($this->db), new SequenceCounters($this->pdo), $jod, null, $clock),
            new SequenceCounters($this->pdo), static fn (int $t, string $category, string $date): int => 1600, $this->hooks, $clock,
        );
        $this->catalogId = $this->catalog->createCatalog(1, ['name' => ['en' => 'Apps', 'ar' => 'التطبيقات'], 'round_to_minor' => 5000], self::AMRO)['id'];
        $phase = $this->catalog->createGroup(1, $this->catalogId, ['key' => 'launch', 'name' => ['en' => 'First launch', 'ar' => 'الإطلاق الأول'], 'is_phase' => true])['id'];
        $this->android = $this->catalog->createOption(1, $this->catalogId, ['key' => 'android', 'group_id' => $phase, 'name' => ['en' => 'Android app', 'ar' => 'تطبيق أندرويد'], 'default_minutes' => 1800], self::AMRO)['id'];
        $this->catalog->publish(1, $this->android, 'First version', self::AMRO);
    }

    public function testTheRateIsCostsOverBillableHoursWithTheMarginRoundedUp(): void
    {
        $this->books();
        self::assertSame(['no_hours', 'no_margin'], $this->working->work(1, $this->catalogId)['problems']);
        $this->log(self::AMRO, 30, 600);
        $this->log(self::AWSS, 24, 600);
        $this->log(self::AWSS, 5, 300, 'internal');
        $this->working->saveSetup(1, $this->catalogId, ['margin_bp' => 4000, 'step_minor' => 500]);

        $work = $this->working->work(1, $this->catalogId);
        self::assertSame(['2026-06-01', '2026-11-30'], [$work['period_from'], $work['period_to']], 'the last six months that have ended');
        self::assertSame([['6100', 9000000, true], ['6200', 1800000, true], ['5100', 500000, false]], self::accounts($work), 'cost of sales starts unticked');
        self::assertSame([['Amro Saleh', 18000], ['Awss Haddad', 14400]], array_map(static fn (array $p): array => [$p['name'], $p['billable_minutes']], $work['people']), 'billable time only');
        self::assertSame(
            [10800000, 32400, 20000, 6667, 33334, 33500, false, []],
            [$work['costs_minor'], $work['billable_minutes'], $work['cost_per_hour_minor'], $work['markup_bp'], $work['before_rounding_minor'], $work['rate_minor'], $work['few_hours'], $work['problems']]
        );

        // An account unticked stays unticked, and one ticked counts.
        $this->working->saveSetup(1, $this->catalogId, ['accounts' => [(string) $this->account('6200') => false, (string) $this->account('5100') => true]]);
        $changed = $this->working->work(1, $this->catalogId);
        self::assertSame(9500000, $changed['costs_minor']);
        self::assertSame(4000, $changed['margin_bp'], 'the margin was left alone');
        self::assertSame(9000000, $this->working->work(1, $this->catalogId, ['from' => '2026-07', 'to' => '2026-08'])['costs_minor'], 'only what was posted in those months');

        $this->assertField('accounts', fn () => $this->working->saveSetup(1, $this->catalogId, ['accounts' => [(string) $this->account('1110') => true]]));
        $this->assertField('margin_bp', fn () => $this->working->saveSetup(1, $this->catalogId, ['margin_bp' => 10000]));
        $this->assertField('to', fn () => $this->working->work(1, $this->catalogId, ['to' => '2026-12']));
        $this->assertField('from', fn () => $this->working->work(1, $this->catalogId, ['from' => '2026-11', 'to' => '2026-10']));
        $this->assertField('from', fn () => $this->working->work(1, $this->catalogId, ['from' => '2024-01']));
        $this->assertStatus(404, fn () => $this->working->work(2, $this->catalogId));
    }

    public function testAnEstimateStandsInWhileFewHoursAreLoggedAndIsNeverGuessed(): void
    {
        $this->books();
        $this->log(self::AMRO, 9, 600);
        $this->working->saveSetup(1, $this->catalogId, ['margin_bp' => 4000]);
        $few = $this->working->work(1, $this->catalogId);
        self::assertTrue($few['few_hours'], '90 hours is under 100');
        self::assertNull($few['estimate']);

        $typed = ['people' => 3, 'hours_a_week' => 40, 'weeks' => 25, 'billable_share_bp' => 1800];
        $work = $this->working->work(1, $this->catalogId, ['estimate' => $typed]);
        self::assertSame([32400, 5400, 33500, false], [$work['billable_minutes'], $work['logged_minutes'], $work['rate_minor'], $work['few_hours']]);
        $this->assertField('weeks', fn () => $this->working->work(1, $this->catalogId, ['estimate' => ['weeks' => null] + $typed]));

        $rate = $this->rates->approve(1, $this->catalogId, ['rate_minor' => $work['rate_minor']], self::AMRO, $work);
        self::assertTrue($rate['estimated']);
        $made = $this->rates->working(1, $rate['id']);
        self::assertNotNull($made);
        self::assertSame([$typed + ['minutes' => 32400], []], [$made['estimate'], $made['people']]);
        self::assertSame(0, $this->locked(), 'the logged hours were not part of it, so they stay open');
    }

    public function testApprovingKeepsHowItWasMadeAndLocksItsTime(): void
    {
        $this->readyRate();
        $work = $this->working->work(1, $this->catalogId);
        $rate = $this->rates->approve(1, $this->catalogId, ['rate_minor' => 33500, 'note' => 'For the new year'], self::AMRO, $work);
        self::assertSame([33500, 'approved', true, false, '2026-06-01', '2026-11-30'], [$rate['rate_minor'], $rate['status'], $rate['worked_out'], $rate['estimated'], $rate['period_from'], $rate['period_to']]);

        $entry = $this->time->entries(1, self::AMRO, false, ['from' => '2026-07-01', 'to' => '2026-07-31'])['data'][0] ?? null;
        self::assertNotNull($entry);
        try {
            $this->time->update(1, self::AMRO, $entry['id'], ['minutes' => 60]);
            self::fail('its time fed an approved rate');
        } catch (TimeLogRejectedException $e) {
            self::assertSame(409, $e->status);
        }

        // The books move on; how the rate was made does not.
        $this->post('2026-08-20', '6200', '999');
        $made = $this->rates->working(1, $rate['id']);
        self::assertNotNull($made);
        self::assertSame([10800000, 20000, 33334, 4000, 33500], [$made['costs_minor'], $made['cost_per_hour_minor'], $made['before_rounding_minor'], $made['margin_bp'], $made['rate_minor']]);
        self::assertSame(['6100', '6200'], array_column($made['accounts'], 'code'));

        $typed = $this->rates->approve(1, $this->catalogId, ['rate_minor' => 40000], self::AMRO);
        self::assertNull($this->rates->working(1, $typed['id']), 'a typed rate has no working');
        $this->assertStatus(404, fn () => $this->rates->working(2, $rate['id']));
    }

    public function testTheMonthlyLookProposesARateThatMovedAndAPersonDecides(): void
    {
        $this->readyRate();
        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 33000], self::AMRO);
        self::assertSame(0, $this->monthly()['rates'], '33.500 is within 5% of 33.000');
        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 30000], self::AMRO);
        $this->takeEvents();
        $where = [];
        $this->hooks->listen(Events::PROPOSALS_RATE_PROPOSED, static function (array $data, array $context) use (&$where): array {
            $where[] = $context['tenant_id'];

            return $data;
        });
        TenantContext::reset();
        TenantContext::setTenantId(0);
        try {
            self::assertSame(1, $this->monthly()['rates']);
            self::assertSame(0, TenantContext::getTenantId(), 'the sweep goes on where it was');
        } finally {
            TenantContext::reset();
        }
        self::assertSame([1], $where, 'announced in the workspace whose catalog it is');
        self::assertSame(0, $this->monthly()['rates'], 'once for the same months');
        $events = $this->takeEvents();
        self::assertSame([Events::PROPOSALS_RATE_PROPOSED], array_column($events, 0));
        self::assertSame([33500, 30000], [$events[0][1]['rate_minor'], $events[0][1]['current_rate_minor']]);
        self::assertArrayNotHasKey('costs_minor', $events[0][1], 'salary totals stay off the event');

        $waiting = $this->rates->proposed(1, $this->catalogId);
        self::assertNotNull($waiting);
        self::assertSame(30000, $this->rates->current(1, $this->catalogId)['rate_minor'] ?? null, 'nothing changes on its own');
        self::assertCount(2, $this->rates->history(1, $this->catalogId), 'one that waits was never in use');

        $may = ['proposals:rates', 'accounting:read'];
        $inbox = new ProposalsInboxSource($this->db, $this->calibration, static function (int $p, string $permission, int $t) use (&$may): bool {
            return in_array($permission, $may, true);
        });
        $items = $inbox->list(1, self::AMRO, true, 20, 0);
        self::assertSame(['New hourly rate for Apps?', 'Costs and hours moved: JOD 33.500 an hour instead of JOD 30.000'], [$items[0]->title, $items[0]->subtitle]);
        $may = ['proposals:rates'];
        self::assertSame(0, $inbox->count(1, self::AMRO, true), 'without the books nobody is asked to judge it');
        $may = ['proposals:rates', 'accounting:read'];
        self::assertSame(0, $inbox->count(2, self::AMRO, true));

        $this->assertStatus(404, fn () => $this->rates->approveProposed(2, $waiting['id'], self::AMRO));
        $approved = $this->rates->approveProposed(1, $waiting['id'], self::AWSS);
        self::assertSame([33500, 'approved', 'Awss Haddad'], [$approved['rate_minor'], $approved['status'], $approved['approved_by_name']]);
        self::assertGreaterThan(0, $this->locked());
        $this->assertCode('decided', fn () => $this->rates->dismiss(1, $waiting['id'], self::AMRO));

        // Turned down: the same months are not asked about again, the next are.
        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 20000], self::AMRO);
        $this->now = new \DateTimeImmutable('2027-01-05 05:00:00', new \DateTimeZone('UTC'));
        self::assertSame(1, $this->monthly()['rates']);
        $this->rates->dismiss(1, $this->rates->proposed(1, $this->catalogId)['id'] ?? 0, self::AMRO);
        self::assertSame(0, $this->monthly()['rates']);
        self::assertNull($this->rates->proposed(1, $this->catalogId));
        self::assertSame(20000, $this->rates->current(1, $this->catalogId)['rate_minor'] ?? null);
    }

    public function testFinishedProjectsSuggestBetterHoursAndAPersonPublishesThem(): void
    {
        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 33500], self::AMRO);
        $first = $this->project(2400);
        $hours = $this->calibration->project(1, $first);
        self::assertSame([1800, 2400, 600, true], [$hours['estimated_minutes'], $hours['logged_minutes'], $hours['items'][0]['difference_minutes'], $hours['finished']]);
        self::assertSame('prp-0001-android', $hours['items'][0]['code']);
        $code = $this->time->code(1, $hours['items'][0]['time_code_id']);
        self::assertSame(['Android app · Ordering app', true, 41], [$code['name'], $code['billable'], $code['contact_id']]);

        $this->project(2700);
        self::assertSame([], $this->calibration->options(1), 'two projects are not enough');
        $this->project(null);
        self::assertSame([], $this->calibration->options(1), 'nor is one nobody logged to');
        $this->project(3000);
        $row = $this->option();
        self::assertSame(
            [1800, 3, 2700, 2400, 3000, 5000, 2700],
            [$row['default_minutes'], $row['finished_count'], $row['median_minutes'], $row['lowest_minutes'], $row['highest_minutes'], $row['overrun_bp'], $row['suggested_minutes']]
        );
        self::assertSame([3000, 2700, 2400], array_column($row['items'], 'logged_minutes'));
        self::assertSame([], $this->calibration->options(2));
        self::assertSame([], $this->calibration->options(1, $this->catalogId + 1));

        self::assertSame(1, $this->monthly()['hours']);
        self::assertSame(0, $this->monthly()['hours'], 'asked once');
        $inbox = new ProposalsInboxSource($this->db, $this->calibration, static fn (int $p, string $permission, int $t): bool => true);
        self::assertSame([['New usual hours for Android app?', '3 finished projects took about 45 hours, not 30']], array_map(static fn ($i): array => [$i->title, $i->subtitle], $inbox->list(1, self::AMRO, true, 20, 0)));

        $this->calibration->dismiss(1, $this->android, self::AMRO);
        self::assertNull($this->option()['suggested_minutes'], 'not now');
        self::assertSame(0, $inbox->count(1, self::AMRO, true));
        self::assertSame(0, $this->monthly()['hours']);
        $this->project(2700);
        self::assertSame(2700, $this->option()['suggested_minutes'], 'back once another project finishes');
        self::assertSame(1, $this->monthly()['hours']);

        $this->assertCode('changed', fn () => $this->calibration->accept(1, $this->android, 2400, self::AMRO));
        $this->assertStatus(404, fn () => $this->calibration->accept(2, $this->android, 2700, self::AMRO));
        $this->catalog->saveDraft(1, $this->android, ['summary' => ['en' => 'For phones', 'ar' => 'للهواتف']], self::AMRO);
        $this->assertCode('has_draft', fn () => $this->calibration->accept(1, $this->android, 2700, self::AMRO));
        $this->catalog->discardDraft(1, $this->android);
        $option = $this->calibration->accept(1, $this->android, 2700, self::AMRO);
        self::assertSame([2700, 'Calibrated from 4 projects', 2], [$option['current']['default_minutes'], $option['current']['note'], $option['current']['version']]);
        self::assertNull($this->option()['suggested_minutes'], 'the new default holds');
        self::assertSame(1800, $this->calibration->project(1, $first)['estimated_minutes'], 'a proposal already made keeps its hours');
        $this->assertCode('nothing', fn () => $this->calibration->accept(1, $this->android, 2700, self::AMRO));
    }

    public function testAFinishedOptionTakesNoMoreTimeUntilItIsOpenedAgain(): void
    {
        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 33500], self::AMRO);
        $id = $this->project(600);
        $item = $this->calibration->project(1, $id)['items'][0];
        $log = fn () => $this->time->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 60, 'time_code_id' => $item['time_code_id']]);
        try {
            $log();
            self::fail('it is finished');
        } catch (TimeLogRejectedException $e) {
            self::assertContains($e->status, [409, 422]);
        }
        self::assertFalse($this->calibration->finish(1, $id, $item['item_id'], false)['finished']);
        $log();
        self::assertSame(660, $this->calibration->project(1, $id)['logged_minutes']);
        $this->assertStatus(404, fn () => $this->calibration->finish(2, $id, $item['item_id'], true));
        $this->assertStatus(404, fn () => $this->calibration->project(2, $id));
    }

    public function testTheReportsListTimeProposalsAndHours(): void
    {
        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 33500], self::AMRO);
        $this->project(600);
        $this->log(self::AWSS, 1, 90, 'internal');
        $labels = new ServerLabels(new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter()));
        $run = static function (DatedReportSource $source, array $may = [], int $tenant = 1, array $query = []): array {
            $bound = $source->withQuery($query, 'en');
            $has = static fn (string $permission, ?int $ou = null): bool => in_array($permission, $may, true);
            $rows = $bound->rows($tenant, self::AMRO, $has, static fn (int $ou): bool => true, 100);
            self::assertSame(count($rows), $bound->total($tenant, self::AMRO, $has, static fn (int $ou): bool => true));
            foreach ($rows as $row) {
                self::assertSame(array_map(static fn ($c): string => $c->key, $bound->columns('en')), array_keys($row));
            }

            return $rows;
        };
        $time = new TimeEntriesReportSource($this->db, $labels);
        self::assertSame(['Amro Saleh'], array_column($run($time), 'person'), 'their own');
        self::assertSame(['Amro Saleh', 'Awss Haddad'], array_values(array_unique(self::sorted(array_column($run($time, ['time:read:all']), 'person')))));
        self::assertSame([10.0], array_column($run($time), 'hours'));
        self::assertSame([], $run($time, [], 1, ['to' => '2020-01-01']));

        $sent = $run(new ProposalsReportSource($this->db, $labels));
        self::assertSame(['PRP-0001', '2026-12-03', 'Example Bakery', 'Accepted', 'JOD', 1, 1], [$sent[0]['number'], $sent[0]['sent'], $sent[0]['customer'], $sent[0]['status'], $sent[0]['currency'], $sent[0]['phases'], $sent[0]['accepted']]);
        self::assertMatchesRegularExpression('/^[0-9]+\.[0-9]{3}$/', $sent[0]['total']);
        self::assertCount(1, $run(new ProposalsReportSource($this->db, $labels), [], 1, ['from' => '2026-12-03', 'to' => '2026-12-03']), 'the whole of the last day');
        self::assertSame([30.0, 10.0, -20.0], array_values(array_intersect_key($run(new ProposalHoursReportSource($this->db, $labels))[0], ['estimated' => 1, 'logged' => 1, 'difference' => 1])));
        foreach ([$time, new ProposalsReportSource($this->db, $labels), new ProposalHoursReportSource($this->db, $labels)] as $source) {
            self::assertSame([], $run($source, ['time:read:all'], 2));
        }
        $this->expectException(InvalidReportQueryException::class);
        $time->withQuery(['from' => '3 December'], 'en');
    }

    public function testTheRoutesKeepTheWorkingForPeopleWithTheBooks(): void
    {
        $this->readyRate();
        $may = ['accounting:read'];
        $handler = new ProposalRatesApiHandler($this->rates, $this->working, $this->calibration, static function (int $p, string $permission, int $t) use (&$may): bool {
            return in_array($permission, $may, true);
        });
        $call = static function (string $method, ?array $body = null, array $params = [], string $query = '') use ($handler): array {
            $request = new Request('POST', '/api/proposals' . $query, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
            $request->user = (object) ['profile_id' => self::AMRO];
            $response = $params === [] ? $handler->{$method}($request) : $handler->{$method}($request, $params);

            return [$response->getStatusCode(), json_decode($response->getBody(), true)];
        };
        $catalog = ['id' => (string) $this->catalogId];
        TenantContext::setTenantId(1);
        try {
            [$status, $work] = $call('working', null, $catalog, '?from=2026-06&to=2026-11');
            self::assertSame([200, 33500], [$status, $work['data']['rate_minor']]);
            [$status, $estimated] = $call('working', null, $catalog, '?people=3&hours_a_week=40&weeks=25&billable_share_bp=1800');
            self::assertSame([200, 32400], [$status, $estimated['data']['billable_minutes']]);
            self::assertSame(422, $call('working', null, $catalog, '?people=three')[0]);
            self::assertSame([200, 3000], [$call('saveSetup', ['margin_bp' => 3000], $catalog)[0], $this->working->setup(1, $this->catalogId)['margin_bp']]);
            self::assertSame(409, $call('approveWorking', ['rate_minor' => 33500], $catalog)[0], 'the margin changed since they looked');
            $call('saveSetup', ['margin_bp' => 4000], $catalog);
            [$status, $rate] = $call('approveWorking', ['rate_minor' => 33500, 'note' => 'New year'], $catalog);
            self::assertSame([201, 'New year', true], [$status, $rate['data']['note'], $rate['data']['worked_out']]);
            [$status, $made] = $call('rateWorking', null, ['id' => (string) $rate['data']['id']]);
            self::assertSame([200, 10800000], [$status, $made['data']['costs_minor']]);

            $this->project(2400);
            $this->project(2700);
            $this->project(3000);
            [, $options] = $call('calibration');
            self::assertSame(422, $call('acceptHours', [], ['id' => (string) $this->android])[0]);
            $components = ProposalsApiSchemas::components();
            foreach ([
                'ProposalRateWorking' => $work['data'], 'ProposalCapacityEstimate' => $estimated['data']['estimate'], 'ProposalRate' => $rate['data'], 'ProposalRateMade' => $made['data'],
                'ProposalCalibratedOption' => $options['data'][0],
            ] as $name => $row) {
                self::assertSame(self::sorted(array_keys($components[$name]['properties'])), self::sorted(array_keys($row + array_fill_keys(array_diff(array_keys($components[$name]['properties']), $components[$name]['required']), null))), $name);
            }
            self::assertSame(self::sorted($components['ProposalRateWorking']['properties']['accounts']['items']['required']), self::sorted(array_keys($work['data']['accounts'][0])));
            self::assertSame(200, $call('acceptHours', ['minutes' => 2700], ['id' => (string) $this->android])[0]);

            $may = [];
            foreach (['working', 'saveSetup', 'approveWorking', 'rateWorking', 'approveProposed', 'dismissProposed'] as $method) {
                self::assertSame(403, $call($method, [], $catalog)[0], $method);
            }
            self::assertSame(200, $call('calibration')[0], 'hours show no salaries');
            TenantContext::reset();
            TenantContext::setTenantId(2);
            self::assertSame([], (new HostCalibration($this->calibration))->options());
        } finally {
            TenantContext::reset();
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> the only option with finished projects behind it */
    private function option(): array
    {
        $options = $this->calibration->options(1);
        self::assertCount(1, $options);

        return $options[0];
    }

    private function readyRate(): void
    {
        $this->books();
        $this->log(self::AMRO, 30, 600);
        $this->log(self::AWSS, 24, 600);
        $this->working->saveSetup(1, $this->catalogId, ['margin_bp' => 4000, 'step_minor' => 500]);
    }

    private function books(): void
    {
        $this->post('2026-07-31', '6100', '9000');
        $this->post('2026-09-01', '6200', '1800');
        $this->post('2026-09-01', '5100', '500');
        $this->post('2026-05-31', '6200', '777');
    }

    private function post(string $date, string $account, string $amount): void
    {
        $draft = $this->manual->create(1, self::AMRO, ['date' => $date, 'lines' => [['account_id' => $this->account($account), 'debit' => $amount], ['account_id' => $this->account('1110'), 'credit' => $amount]]]);
        $this->manual->post(1, $draft['id'], self::AMRO);
    }

    private function account(string $code): int
    {
        foreach ($this->chart->list(1) as $account) {
            if ($account['code'] === $code) {
                return $account['id'];
            }
        }
        self::fail('no account ' . $code);
    }

    /** One entry a day from 1 July. */
    private function log(int $person, int $days, int $minutes, string $code = 'client'): void
    {
        $id = 0;
        foreach ($this->time->codes(1) as $c) {
            $id = $c['code'] === $code ? $c['id'] : $id;
        }
        for ($i = 0; $i < $days; $i++) {
            $this->time->log(1, $person, ['work_date' => (new \DateTimeImmutable('2026-07-01'))->modify('+' . $i . ' days')->format('Y-m-d'), 'minutes' => $minutes, 'time_code_id' => $id]);
        }
    }

    /** A proposal sent, accepted, worked on for so long and finished. Null: finished with nothing logged. */
    private function project(?int $minutes): int
    {
        $id = $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'contact_id' => 41, 'title' => 'Ordering app'])['proposal']['id'];
        $this->proposals->addItem(1, $id, ['option_id' => $this->android]);
        $sent = $this->proposals->send(1, $id, self::AMRO)['proposal'];
        $this->proposals->decide(1, $id, $sent['contracts'][0]['phase_id'], true, 'Ibrahim Mansour', '', null, true);
        $item = $this->calibration->project(1, $id)['items'][0];
        for ($left = (int) $minutes, $day = 1; $left > 0; $left -= 600, $day++) {
            $date = (new \DateTimeImmutable('2026-10-01'))->modify('+' . ($id * 6 + $day) . ' days')->format('Y-m-d');
            $this->time->log(1, self::AMRO, ['work_date' => $date, 'minutes' => min(600, $left), 'time_code_id' => $item['time_code_id']]);
        }
        $this->now = $this->now->modify('+1 minute');
        $this->calibration->finish(1, $id, $item['item_id'], true);

        return $id;
    }

    /** @return list<array{string, array<string, mixed>}> */
    private function takeEvents(): array
    {
        [$events, $this->events] = [$this->events, []];

        return $events;
    }

    /** @return array{rates: int, hours: int} */
    private function monthly(): array
    {
        return ProposalsMonthlyJob::sweep($this->db, $this->rates, $this->working, $this->calibration);
    }

    private function locked(): int
    {
        return (int) ($this->db->one('SELECT COUNT(*) AS n FROM time_entries WHERE tenant_id = 1 AND locked_at IS NOT NULL')['n'] ?? 0);
    }

    /**
     * @param array<string, mixed> $work
     * @return list<array{string, int, bool}>
     */
    private static function accounts(array $work): array
    {
        $rows = array_map(static fn (array $a): array => [$a['code'], $a['amount_minor'], $a['included']], $work['accounts']);
        usort($rows, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        return $rows;
    }

    /**
     * @param array<int, int|string> $values
     * @return list<int|string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    private function assertCode(string $code, \Closure $work): void
    {
        try {
            $work();
            self::fail('refused: ' . $code);
        } catch (ProposalsRejectedException $e) {
            self::assertSame($code, $e->extra['code'] ?? null, $e->clientMessage);
        }
    }

    private function assertField(string $field, \Closure $work): void
    {
        try {
            $work();
            self::fail('refused: ' . $field);
        } catch (ProposalsRejectedException $e) {
            self::assertSame($field, $e->extra['field'] ?? null, $e->clientMessage);
        }
    }

    private function assertStatus(int $status, \Closure $work): void
    {
        try {
            $work();
            self::fail('refused: ' . $status);
        } catch (ProposalsRejectedException $e) {
            self::assertSame($status, $e->status, $e->clientMessage);
        }
    }
}
