<?php

declare(strict_types=1);

namespace Tests\Integration\Crm;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Crm\Activities;
use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\DealsQuietJob;
use Whity\Core\Crm\Leads;
use Whity\Core\Crm\PipelineReportCsv;
use Whity\Core\Crm\PipelineReports;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Inventory\InventoryDb;
use Whity\Database\SequenceCounters;

/**
 * Sales › Reports against the real schema (WHIT-1459, design section 42 §9):
 * every report runs on both engines, money stays per currency, periods follow
 * the workspace's months in its zone, one person's figures are only theirs,
 * the CSV writes normal units with the currency's decimals, and another
 * workspace sees nothing.
 *
 * Example Bakery (tenant 1, Asia/Amman) on 15 December 2026.
 */
final class PipelineReportsRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AHMAD = 13;

    private PDO $pdo;
    private Deals $deals;
    private Activities $activities;
    private Leads $leads;
    private PipelineReports $reports;
    private InventoryDb $db;
    private Pipelines $pipelines;
    /** @var list<array<string, mixed>> */
    private array $stages;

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
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->db = new InventoryDb($this->pdo);
        $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-15 09:00:00', new DateTimeZone('UTC'));
        $pipelines = new Pipelines($this->db);
        $this->pipelines = $pipelines;
        $this->deals = new Deals($this->db, $pipelines, new SequenceCounters($this->pdo), static fn (int $t): string => 'USD', null, $clock);
        $this->activities = new Activities($this->db, $this->deals, null, null, $clock);
        $this->leads = new Leads($this->db, $this->deals, static fn (int $t): string => 'USD');
        $this->reports = new PipelineReports($this->db, $pipelines, static fn (int $t): DateTimeZone => new DateTimeZone('Asia/Amman'), $clock);
        $this->stages = $pipelines->get(1, $pipelines->defaultId(1))['stages'];
    }

    public function testPipelineByStageAndForecastKeepEachCurrency(): void
    {
        $this->deal('Wedding catering', 480000, 'USD', 1, self::AMRO, '2026-12-20');
        $this->deal('Office breakfasts', 120500, 'JOD', 1, self::AHMAD, '2027-02-10');
        $this->deal('Old promise', 10000, 'USD', 0, self::AMRO, '2026-11-30');
        $won = $this->deal('Birthday cakes', 65000, 'USD', 2, self::AMRO, '2026-12-05');
        $this->deals->win(1, DealViewer::everyone(), $won, [], self::AMRO);
        $this->closedAt($won, '2026-12-05 10:00:00');

        $byStage = $this->report('by_stage');
        $qualified = $byStage['rows'][1];
        self::assertSame(2, $qualified['count']);
        self::assertSame(['JOD', 'USD'], array_column($qualified['money'], 'currency'), 'never added across currencies');
        self::assertSame(480000, $qualified['money'][1]['value_minor']);
        self::assertSame(120000, $qualified['money'][1]['weighted_minor'], 'Qualified is 25%');
        self::assertSame(3, $byStage['totals']['count']);

        $forecast = $this->report('forecast');
        self::assertSame(['2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05'], array_column($forecast['rows'], 'key'));
        $december = $forecast['rows'][0]['money'];
        self::assertSame([['currency' => 'USD', 'count' => 1, 'value_minor' => 480000, 'weighted_minor' => 120000, 'won_minor' => 65000]], $december);
        self::assertSame('JOD', $forecast['rows'][2]['money'][0]['currency']);
        self::assertSame(1, $forecast['overdue']['count'], 'a close date already past is listed apart');
    }

    public function testWinRateLostReasonsAndTheSalesCycle(): void
    {
        $reasons = $this->pipelines->lostReasons(1);
        foreach ([['A', 'USD', 1000, 'won', '2026-12-02'], ['B', 'USD', 3000, 'lost', '2026-12-03'], ['C', 'JOD', 5000, 'won', '2026-12-04'], ['D', 'USD', 7000, 'won', '2026-11-10']] as [$title, $currency, $value, $status, $closed]) {
            $id = $this->deal($title, $value, $currency, 0, self::AMRO, null);
            $this->pdo->exec("UPDATE crm_deals SET created_at = '2026-11-01 09:00:00' WHERE id = {$id}");
            if ($status === 'won') {
                $this->deals->win(1, DealViewer::everyone(), $id, [], self::AMRO);
            } else {
                $this->deals->lose(1, DealViewer::everyone(), $id, ['lost_reason_id' => $reasons[0]['id']], self::AMRO);
            }
            $this->closedAt($id, $closed . ' 09:00:00');
        }

        $rate = $this->report('win_rate');
        self::assertSame(2, $rate['totals']['won']);
        self::assertSame(1, $rate['totals']['lost']);
        self::assertEqualsWithDelta(0.6667, $rate['totals']['rate'], 0.0001);
        self::assertSame(['JOD', 'USD'], array_column($rate['totals']['money'], 'currency'));
        self::assertSame(0.25, $rate['totals']['money'][1]['rate'], 'USD: 1000 won of 4000');
        self::assertSame(1, $rate['previous']['won'], 'November, the period before');
        self::assertSame('Amro Saleh', $rate['rows'][0]['label']);

        self::assertSame('source', $this->report('win_rate', ['by' => 'source'])['by']);
        $this->expectRejected(fn () => $this->report('win_rate', ['by' => 'colour']));

        $lost = $this->report('lost_reasons');
        self::assertSame(1, $lost['totals']['count']);
        self::assertSame($reasons[0]['names'], $lost['rows'][0]['label']);

        $cycle = $this->report('sales_cycle');
        self::assertSame(2, $cycle['totals']['count']);
        self::assertSame(32.0, $cycle['totals']['median_days'], '31 and 33 days from added to won');
    }

    public function testStageConversionActivityAndLeads(): void
    {
        $a = $this->deal('A', 1000, 'USD', 0, self::AMRO, null);
        $b = $this->deal('B', 1000, 'USD', 0, self::AMRO, null);
        $this->deals->move(1, DealViewer::everyone(), $a, ['stage_id' => $this->stages[1]['id']], self::AMRO);
        $this->deals->win(1, DealViewer::everyone(), $a, [], self::AMRO);

        // A move is kept with the database's own time and is never changed, so this report looks at the days around now.
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        [$from, $to, $previous] = $this->reports->range(1, $now->modify('-2 days')->format('Y-m-d'), $now->modify('+2 days')->format('Y-m-d'));
        $conversion = $this->reports->build(1, 'stage_conversion', $from, $to, $previous);
        self::assertSame(2, $conversion['rows'][0]['entered']);
        self::assertSame(1, $conversion['rows'][0]['moved_on']);
        self::assertSame(0.5, $conversion['rows'][0]['won_rate']);
        self::assertSame(1, $conversion['rows'][1]['entered']);

        $this->activities->log(1, DealViewer::everyone(), self::AMRO, ['deal_id' => $b, 'kind' => 'call', 'subject' => 'Called']);
        $this->activities->log(1, DealViewer::everyone(), self::AHMAD, ['deal_id' => $b, 'kind' => 'note', 'body' => 'Noted']);
        $activity = $this->report('activity');
        self::assertSame(2, $activity['totals']['total']);
        self::assertSame(1, $activity['totals']['call']);
        self::assertSame(1, $activity['totals']['no_next_step'], 'B is open with nothing planned');
        self::assertCount(2, $activity['rows']);

        $l1 = $this->leads->capture(1, DealViewer::everyone(), self::AMRO, ['name' => 'Emad'], ['source' => 'form'])['lead'];
        $this->leads->capture(1, DealViewer::everyone(), self::AMRO, ['name' => 'Ibrahim'], ['source' => 'form']);
        $this->leads->convert(1, DealViewer::everyone(), $l1['id'], ['create_deal' => false], self::AMRO);
        $this->pdo->exec("UPDATE crm_leads SET created_at = '2026-12-01 09:00:00'");
        $this->pdo->exec("UPDATE crm_leads SET converted_at = '2026-12-04 09:00:00' WHERE status = 'converted'");
        $leads = $this->report('leads');
        self::assertSame(2, $leads['totals']['new']);
        self::assertSame(0.5, $leads['totals']['conversion_rate']);
        self::assertSame(3.0, $leads['totals']['average_days_to_convert']);
        self::assertSame('form', $leads['rows'][0]['key']);
    }

    public function testOnePersonsFiguresAndTheCardAndTenantIsolation(): void
    {
        $this->deal('Mine', 1000, 'USD', 0, self::AMRO, null);
        $this->deal('Ahmad\'s', 2000, 'USD', 0, self::AHMAD, null);
        self::assertSame(1, $this->report('by_stage', ['owner_profile_id' => self::AHMAD])['totals']['count']);

        $card = $this->reports->card(1, self::AMRO);
        self::assertSame([['currency' => 'USD', 'count' => 1, 'value_minor' => 1000, 'weighted_minor' => 100]], $card['open']);
        self::assertSame(2, $this->reports->card(1, null)['open'][0]['count']);
        self::assertSame([], $this->reports->card(2, null)['open']);
        self::assertSame(0, $this->report('by_stage', [], 2)['totals']['count'], 'another workspace');
    }

    public function testDealsGoQuietByTheirStagesDays(): void
    {
        $id = $this->deal('Waiting', 1000, 'USD', 0, self::AMRO, null);
        self::assertSame(0, $this->reports->quietCount(1, null));
        $this->pdo->exec("UPDATE crm_deals SET stage_entered_at = '2026-11-20 09:00:00' WHERE id = {$id}");
        self::assertSame([$id], array_column($this->reports->quietDeals(1), 'id'), '25 days in New, which allows 14');
        $this->activities->log(1, DealViewer::everyone(), self::AMRO, ['deal_id' => $id, 'kind' => 'note', 'body' => 'Still there']);
        self::assertSame(0, $this->reports->quietCount(1, null), 'an activity starts the count again');
    }

    public function testTheOwnerIsToldOncePerQuietSpell(): void
    {
        $id = $this->deal('Waiting', 1000, 'USD', 0, self::AHMAD, null);
        $this->pdo->exec("UPDATE crm_deals SET stage_entered_at = '2026-11-20 09:00:00' WHERE id = {$id}");
        $told = [];
        $notify = function (int $tenantId, int $profileId, string $kind, array $message) use (&$told): void {
            $told[] = [$tenantId, $profileId, $kind, $message['url']];
        };
        $now = new DateTimeImmutable('2026-12-15 09:00:00', new DateTimeZone('UTC'));
        self::assertSame(1, DealsQuietJob::sweep($this->db, $this->reports, $notify, $now));
        self::assertSame([[1, self::AHMAD, 'crm.deal_quiet', '/sales/deals/' . $id]], $told);
        self::assertSame(0, DealsQuietJob::sweep($this->db, $this->reports, $notify, $now), 'once per quiet spell');
    }

    /** #3481: the whole Arabic sentence, for each form Arabic has for a count. */
    public function testTheArabicNoticeCountsItsDaysRight(): void
    {
        $id = $this->deal('Waiting', 1000, 'USD', 0, self::AHMAD, null);
        $this->pdo->exec('UPDATE crm_stages SET stale_after_days = 0');
        $now = new DateTimeImmutable('2026-12-15 09:00:00', new DateTimeZone('UTC'));
        foreach ([1 => 'يوم واحد', 2 => 'يومين', 5 => '5 أيام', 11 => '11 يومًا', 100 => '100 يوم'] as $days => $words) {
            $this->pdo->exec("UPDATE crm_deals SET quiet_told_at = NULL, stage_entered_at = '" . $now->modify("-{$days} days")->format('Y-m-d H:i:s') . "' WHERE id = {$id}");
            $told = [];
            DealsQuietJob::sweep($this->db, $this->reports, static function (int $tenantId, int $profileId, string $kind, array $message) use (&$told): void {
                $told[] = [$message['body'], $message['bodyAr']];
            }, $now);
            self::assertSame([[
                "Nothing has happened for {$days} days. Plan a next step, or mark it won or lost.",
                "لم يحدث شيء منذ {$words}. خطّط لخطوة تالية، أو سجّلها كصفقة تمت أو خسرت.",
            ]], $told);
        }
    }

    public function testPeriodsFollowTheWorkspacesMonthsAndTheCsvUsesNormalUnits(): void
    {
        [$from, $to, $previous] = $this->reports->period(1, 'this_month');
        self::assertSame('2026-11-30 21:00:00', $from->format('Y-m-d H:i:s'), 'midnight on 1 December in Amman (UTC+3 all year)');
        self::assertSame('2026-12-31 21:00:00', $to->format('Y-m-d H:i:s'));
        self::assertSame('2026-10-31 21:00:00', $previous->format('Y-m-d H:i:s'));
        [$from] = $this->reports->period(1, 'last_3_months');
        self::assertSame('2026-09-30 21:00:00', $from->format('Y-m-d H:i:s'));
        $this->expectRejected(fn () => $this->reports->period(1, 'forever'));
        $this->expectRejected(fn () => $this->reports->range(1, '2026-12-10', '2026-12-01'));

        $this->deal('Office breakfasts', 120500, 'JOD', 1, self::AMRO, null);
        $csv = PipelineReportCsv::write($this->report('by_stage'), 'ar');
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        self::assertStringContainsString('المرحلة', $csv);
        self::assertStringContainsString('120.500', $csv, 'JOD has three decimals');
        self::assertStringContainsString('مؤهلة', $csv);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function report(string $key, array $filters = [], int $tenantId = 1): array
    {
        [$from, $to, $previous] = $this->reports->period($tenantId, 'this_month');

        return $this->reports->build($tenantId, $key, $from, $to, $previous, $filters);
    }

    private function deal(string $title, int $value, string $currency, int $stage, int $owner, ?string $close): int
    {
        return (int) $this->deals->create(1, DealViewer::everyone(), $owner, [
            'title' => $title, 'value_minor' => $value, 'currency' => $currency, 'stage_id' => $this->stages[$stage]['id'],
            'owner_profile_id' => $owner, 'expected_close_on' => $close,
        ])['deal']['id'];
    }

    private function closedAt(int $id, string $at): void
    {
        $this->pdo->exec("UPDATE crm_deals SET closed_at = '{$at}' WHERE id = {$id}");
    }

    private function expectRejected(\Closure $call): void
    {
        try {
            $call();
            self::fail('expected a refusal');
        } catch (CrmRejectedException $e) {
            self::assertSame(422, $e->status);
        }
    }
}
