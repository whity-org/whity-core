<?php

declare(strict_types=1);

namespace Tests\Integration\Crm;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsRecordedContent;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\DealWonRouteSubject;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteContentSheet;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Database\SequenceCounters;

/**
 * Wins that wait for a manager (WHIT-1459, design section 42 §10.1, route
 * subject `crm.deal_won`): with no route a win counts at once; with one the
 * deal stays open with the win pending, a second win is refused, approving
 * wins it at the value put forward, turning it down leaves it open, and a
 * deal lost meanwhile withdraws the route.
 */
final class DealWinRouteRealEngineTest extends TestCase
{
    use ReadsRecordedContent;

    private const AMRO = 11;

    private PDO $pdo;
    private Deals $deals;
    private DealWonRouteSubject $subject;
    private ?int $route = null;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);
        $db = new InventoryDb($this->pdo);
        $this->deals = new Deals($db, new Pipelines($db), new SequenceCounters($this->pdo), static fn (int $t): string => 'USD');
        $this->deals->useWinRoutes(fn (int $tenantId, ?int $actor, array $deal, int $value): ?int => $this->route);
        $this->subject = new DealWonRouteSubject($db, $this->deals);
    }

    public function testWithNoRouteAWinCountsAtOnce(): void
    {
        $deal = $this->deal();
        self::assertSame('won', $this->deals->win(1, DealViewer::everyone(), $deal, [], self::AMRO)['status']);
    }

    public function testAWinIsRefusedWhenItsChosenRouteNoLongerExists(): void
    {
        $this->deals->useWinRoutes(DealWonRouteSubject::routes(
            (new \ReflectionClass(DocumentRouter::class))->newInstanceWithoutConstructor(),
            new RouteTemplateRepository($this->pdo),
            static fn (int $t): array => [SettingsRegistry::CRM_WON_ROUTE_TEMPLATE_ID => '987654'],
        ));
        $deal = $this->deal();
        try {
            $this->deals->win(1, DealViewer::everyone(), $deal, [], self::AMRO);
            self::fail('the chosen route is gone');
        } catch (CrmRejectedException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertSame('open', $this->deals->get(1, DealViewer::everyone(), $deal)['status']);
    }

    public function testARoutedWinWaitsAndApprovalWinsItAtTheValuePutForward(): void
    {
        $this->route = 77;
        $deal = $this->deal();
        $pending = $this->deals->win(1, DealViewer::everyone(), $deal, ['value_minor' => 550000], self::AMRO);
        self::assertSame('open', $pending['status']);
        self::assertTrue($pending['win_pending']);
        self::assertSame(550000, $pending['win_value_minor']);
        self::assertFalse($this->subject->isWithdrawn(1, $deal));
        self::assertSame(550000, $this->subject->snapshot(1, $deal)['value_minor'] ?? null);
        // WHIT-2039: the person who approves the win reads its value.
        $sheet = new RouteContentSheet();
        $this->subject->describe(1, $this->subject->snapshot(1, $deal), $sheet);
        $read = array_column($sheet->present()['rows'] ?? [], 'value', 'label');
        self::assertSame(['Wedding catering', '$5,500.00'], [$read['Deal'] ?? null, $read['Value'] ?? null]);
        self::assertSame(['owner_profile_id'], self::leftOutOf($this->subject, 1, $deal));

        try {
            $this->deals->win(1, DealViewer::everyone(), $deal, [], self::AMRO);
            self::fail('already waiting');
        } catch (CrmRejectedException $e) {
            self::assertSame('waiting', $e->extra['code'] ?? null);
        }

        $this->subject->approved(1, $deal, 77);
        $won = $this->deals->get(1, DealViewer::everyone(), $deal);
        self::assertSame('won', $won['status']);
        self::assertSame(550000, $won['value_minor']);
        self::assertFalse($won['win_pending']);
        self::assertTrue($this->subject->isWithdrawn(1, $deal));
    }

    public function testTurnedDownTheDealIsOpenAgainAndLosingWithdrawsTheRoute(): void
    {
        $this->route = 78;
        $deal = $this->deal();
        $this->deals->win(1, DealViewer::everyone(), $deal, [], self::AMRO);
        $this->subject->rejected(1, $deal, 78);
        $open = $this->deals->get(1, DealViewer::everyone(), $deal);
        self::assertSame('open', $open['status']);
        self::assertFalse($open['win_pending']);

        $this->deals->win(1, DealViewer::everyone(), $deal, [], self::AMRO);
        $reasons = (new Pipelines(new InventoryDb($this->pdo)))->lostReasons(1);
        $this->deals->lose(1, DealViewer::everyone(), $deal, ['lost_reason_id' => $reasons[0]['id']], self::AMRO);
        self::assertTrue($this->subject->isWithdrawn(1, $deal), 'lost meanwhile');
        $this->subject->approved(1, $deal, 78);
        self::assertSame('lost', $this->deals->get(1, DealViewer::everyone(), $deal)['status'], 'a late approval changes nothing');
    }

    public function testTheValueStaysWhileAWinWaitsAndOnceItIsWon(): void
    {
        $everyone = DealViewer::everyone();
        $deal = $this->deal();
        $this->deals->update(1, $everyone, $deal, ['value_minor' => 490000], self::AMRO);
        $refused = function (array $changes) use ($deal, $everyone): int {
            try {
                $this->deals->update(1, $everyone, $deal, $changes, self::AMRO);
            } catch (\Whity\Core\Crm\CrmRejectedException $e) {
                return $e->status;
            }

            return 200;
        };
        $this->pdo->exec("UPDATE crm_deals SET win_route_id = 77, win_value_minor = 490000 WHERE id = {$deal}");
        self::assertSame(409, $refused(['currency' => 'JOD']));
        $this->pdo->exec("UPDATE crm_deals SET win_route_id = NULL, status = 'won' WHERE id = {$deal}");
        self::assertSame(409, $refused(['value_minor' => 9900000]));
        self::assertSame(200, $refused(['title' => 'Wedding catering, 80 guests', 'value_minor' => 490000]), 'the rest may still change');
    }

    private function deal(): int
    {
        return (int) $this->deals->create(1, DealViewer::everyone(), self::AMRO, ['title' => 'Wedding catering', 'value_minor' => 480000])['deal']['id'];
    }
}
