<?php

declare(strict_types=1);

namespace Tests\Integration\Crm;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Crm\Activities;
use Whity\Core\Crm\CrmInboxSource;
use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\DealLinks;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Hooks\Events;

/**
 * Activities, the timeline and a deal's links against the real schema
 * (WHIT-1455, design section 42 §8, §6.4, CR.13-CR.14, CR.22-CR.23):
 * notes, calls and planned next steps, the deal's last and next activity,
 * mentions and assignments told, the timeline merging moves, quotes and
 * invoices, a company's timeline with its people, own-deals-only through an
 * assignment, quotes and invoices on a deal, the accepted quote asked about
 * in Waiting for you, and tenant isolation.
 *
 * Example Bakery (tenant 1) sells catering to Example Café, where Awss
 * Haddad works, on 3 December 2026.
 */
final class ActivitiesRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AHMAD = 13;

    private PDO $pdo;
    private Deals $deals;
    private Activities $activities;
    private DealLinks $links;
    private string $now = '2026-12-03 09:00:00';
    /** @var list<array{int, string, array<string, string>}> */
    private array $told = [];
    /** @var list<string> */
    private array $events = [];
    /** @var array<string, mixed> */
    private array $deal;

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
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, kind, is_customer, is_supplier) VALUES
             (41, 1, 'Example Café', 'company', true, false), (42, 1, 'Awss Haddad', 'person', true, false), (44, 1, 'Someone Else', 'person', true, false)"
        );
        $this->pdo->exec('UPDATE contacts SET company_id = 41 WHERE id = 42');
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new InventoryDb($this->pdo);
        $hooks = new HookManager();
        $hooks->listen(Events::CRM_ACTIVITY_LOGGED, function (array $data): array {
            $this->events[] = Events::CRM_ACTIVITY_LOGGED;

            return $data;
        });
        $clock = fn (): \DateTimeImmutable => new \DateTimeImmutable($this->now, new \DateTimeZone('UTC'));
        $pipelines = new Pipelines($db);
        $this->deals = new Deals($db, $pipelines, new SequenceCounters($this->pdo), static fn (int $t): string => 'USD', $hooks, $clock);
        $this->activities = new Activities(
            $db,
            $this->deals,
            $hooks,
            function (int $tenantId, int $profileId, string $type, array $message): void {
                $this->told[] = [$profileId, $type, $message];
            },
            $clock,
        );
        $this->links = new DealLinks($db, $this->deals);
        $this->deal = $this->deals->create(1, DealViewer::everyone(), self::AMRO, ['title' => 'Wedding catering', 'contact_id' => 42])['deal'];
    }

    public function testANoteACallAndANextStepKeepTheDealsTimes(): void
    {
        $note = $this->log(['kind' => 'note', 'body' => 'They want a tasting first.', 'mentions' => [self::AHMAD]]);
        self::assertSame(42, $note['contact_id'], 'a deal\'s activity names its customer');
        self::assertFalse($note['planned']);
        self::assertSame([[self::AHMAD, 'crm.mention', ['subject' => 'Amro Saleh mentioned you on Wedding catering']]], array_map(
            static fn (array $t): array => [$t[0], $t[1], ['subject' => $t[2]['subject']]],
            $this->told
        ));

        $this->now = '2026-12-03 11:00:00';
        $this->log(['kind' => 'call', 'subject' => 'Called Awss', 'outcome' => 'reached', 'direction' => 'out', 'duration_minutes' => 12]);
        $next = $this->log(['kind' => 'task', 'subject' => 'Book the tasting', 'due_at' => '2026-12-05T10:00:00+03:00', 'assignee_profile_id' => self::AHMAD]);
        self::assertTrue($next['planned']);
        self::assertSame('2026-12-05 07:00:00', $next['due_at'], 'stored in UTC');
        self::assertSame('crm.assigned', $this->told[1][1]);

        $deal = $this->deals->get(1, DealViewer::everyone(), $this->deal['id']);
        self::assertSame('2026-12-03 11:00:00', substr((string) $deal['last_activity_at'], 0, 19));
        self::assertSame('2026-12-05 07:00:00', substr((string) $deal['next_activity_at'], 0, 19));

        $this->now = '2026-12-05 08:00:00';
        $done = $this->activities->complete(1, DealViewer::everyone(), $next['id'], ['body' => 'Booked for Monday.'], self::AHMAD);
        self::assertFalse($done['planned']);
        self::assertStringContainsString('Booked for Monday.', $done['body']);
        $deal = $this->deals->get(1, DealViewer::everyone(), $this->deal['id']);
        self::assertNull($deal['next_activity_at'], 'no next step left');
        self::assertCount(4, $this->events);
    }

    public function testANoteNeedsText(): void
    {
        $this->expectException(CrmRejectedException::class);
        $this->log(['kind' => 'note', 'body' => '']);
    }

    public function testOnlyTheAuthorOrAManagerChangesOrDeletesAnActivity(): void
    {
        $note = $this->log(['kind' => 'note', 'body' => 'Mine']);
        try {
            $this->activities->update(1, DealViewer::person(self::AHMAD, false, false), $note['id'], ['body' => 'Not mine'], self::AHMAD);
            self::fail('not the author');
        } catch (CrmRejectedException $e) {
            self::assertSame(403, $e->status);
        }
        $edited = $this->activities->update(1, DealViewer::person(self::AMRO, false, false), $note['id'], ['body' => 'Mine, changed'], self::AMRO);
        self::assertSame('Mine, changed', $edited['body']);
        self::assertNotNull($edited['edited_at']);

        $this->activities->delete(1, DealViewer::person(self::AHMAD, false, true), $note['id'], self::AHMAD);
        $gone = $this->activities->get(1, $note['id']);
        self::assertNotNull($gone['deleted_at']);
        self::assertSame('', $gone['body'], 'a deleted note shows no text');
    }

    public function testTheTimelineMergesActivitiesMovesQuotesAndInvoices(): void
    {
        $this->log(['kind' => 'note', 'body' => 'First contact.']);
        $stages = array_column((new Pipelines(new InventoryDb($this->pdo)))->list(1)[0]['stages'], 'id');
        $this->now = '2026-12-04 09:00:00';
        $this->deals->move(1, DealViewer::everyone(), $this->deal['id'], ['stage_id' => $stages[2]], self::AMRO);
        $this->pdo->exec(
            "INSERT INTO sales_quotes (id, tenant_id, number, status, contact_id, valid_until, currency, total_minor, sent_at, decided_at, deal_id)
             VALUES (71, 1, 'QUO-0001', 'accepted', 42, '2026-12-31', 'USD', 480000, '2026-12-04 10:00:00', '2026-12-04 12:00:00', NULL)"
        );
        $this->links->setQuoteDeal(1, DealViewer::everyone(), 71, $this->deal['id']);
        $this->pdo->exec("INSERT INTO sales_quote_conversions (tenant_id, quote_id, target, target_id) VALUES (1, 71, 'invoice', 81)");
        $this->pdo->exec(
            "INSERT INTO acc_invoices (id, tenant_id, kind, number, contact_id, issue_date, status, currency, total_minor, paid_minor)
             VALUES (81, 1, 'sale', 'INV-0001', 42, '2026-12-04', 'issued', 'USD', 480000, 0)"
        );

        $all = static fn (string $permission): bool => true;
        $timeline = $this->activities->timeline(1, DealViewer::everyone(), 'deal', $this->deal['id'], $all);
        $types = array_column($timeline['items'], 'type');
        self::assertContains('note', $types);
        self::assertContains('stage', $types);
        // Who moved it, by id as well as by name: their picture is drawn from it.
        self::assertArrayHasKey('by_profile_id', $timeline['items'][(int) array_search('stage', $types, true)]);
        self::assertContains('quote', $types);

        // Without quotes:read or invoices:read, those lines are left out, not shown empty.
        $none = static fn (string $permission): bool => false;
        $limited = $this->activities->timeline(1, DealViewer::everyone(), 'deal', $this->deal['id'], $none);
        self::assertNotContains('quote', array_column($limited['items'], 'type'));

        // The company's timeline has its people's deal.
        $company = $this->activities->timeline(1, DealViewer::everyone(), 'contact', 41, $all);
        self::assertContains('note', array_column($company['items'], 'type'));

        // The invoice made from the deal's quote is the deal's.
        self::assertSame([81], array_column($this->links->invoices(1, $this->deal['id']), 'id'));
        self::assertSame(['QUO-0001'], array_column($this->links->quotes(1, $this->deal['id']), 'number'));
        self::assertSame(71, $this->links->acceptedQuote(1, $this->deal['id'])['id'] ?? null);
    }

    public function testAQuoteForAnotherCustomerStaysOffTheDeal(): void
    {
        $this->pdo->exec("INSERT INTO sales_quotes (id, tenant_id, status, contact_id, valid_until, currency) VALUES (72, 1, 'draft', 44, '2026-12-31', 'USD')");

        $this->expectException(CrmRejectedException::class);
        $this->links->setQuoteDeal(1, DealViewer::everyone(), 72, $this->deal['id']);
    }

    public function testWaitingForYouHasDueStepsAndAcceptedQuotes(): void
    {
        $this->log(['kind' => 'call', 'subject' => 'Call Awss', 'due_at' => '2026-12-03T08:00:00Z']);
        $this->log(['kind' => 'call', 'subject' => 'Later', 'due_at' => '2026-12-10T08:00:00Z']);
        $this->pdo->exec(
            "INSERT INTO sales_quotes (id, tenant_id, number, status, contact_id, valid_until, currency, decided_at)
             VALUES (73, 1, 'QUO-0002', 'accepted', 42, '2026-12-31', 'USD', '2026-12-03 07:30:00')"
        );
        $this->links->setQuoteDeal(1, DealViewer::everyone(), 73, $this->deal['id']);
        $source = new CrmInboxSource($this->activities, $this->links, static fn (int $p, string $perm, int $t): bool => true);

        $titles = array_map(static fn ($i): string => $i->title, $source->list(1, self::AMRO, true, 10, 0));
        self::assertSame(['Quote accepted: mark Wedding catering as won?', 'Call Awss'], $titles, 'oldest first; the later step is not due');

        $this->deals->win(1, DealViewer::everyone(), $this->deal['id'], [], self::AMRO);
        self::assertSame(1, $source->count(1, self::AMRO, true), 'a won deal asks no more');
    }

    public function testOwnDealsOnlyIncludesTheDealsYouHaveANextStepOn(): void
    {
        $ahmad = DealViewer::person(self::AHMAD, true, false);
        self::assertSame([], $this->deals->list(1, $ahmad)['data']);

        $this->log(['kind' => 'task', 'subject' => 'Send the menu', 'due_at' => '2026-12-04T09:00:00Z', 'assignee_profile_id' => self::AHMAD]);
        self::assertSame(['Wedding catering'], array_column($this->deals->list(1, $ahmad)['data'], 'title'));
    }

    public function testAnotherWorkspaceCannotReachAnActivity(): void
    {
        $note = $this->log(['kind' => 'note', 'body' => 'Ours']);

        $this->expectException(CrmRejectedException::class);
        $this->activities->get(2, $note['id']);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function log(array $data): array
    {
        return $this->activities->log(1, DealViewer::everyone(), self::AMRO, $data + ['deal_id' => $this->deal['id']]);
    }
}
