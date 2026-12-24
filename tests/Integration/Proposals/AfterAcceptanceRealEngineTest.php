<?php

declare(strict_types=1);

namespace Tests\Integration\Proposals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ProposalWorkApiHandler;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\InvoiceQuoteConversion;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Crm\Activities;
use Whity\Core\Crm\CrmInboxSource;
use Whity\Core\Crm\DealLinks;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Proposals\Calibration;
use Whity\Core\Proposals\Catalog;
use Whity\Core\Proposals\PriceBook;
use Whity\Core\Proposals\Print\ProposalFacts;
use Whity\Core\Proposals\ProposalProjects;
use Whity\Core\Proposals\ProposalProjectsJob;
use Whity\Core\Proposals\Proposals;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\ProposalWork;
use Whity\Core\Proposals\Rates;
use Whity\Core\Request;
use Whity\Core\Sales\QuoteConversions;
use Whity\Core\Sales\Quotes;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Taskaat\TaskaatClient;
use Whity\Core\Taskaat\TaskaatConnection;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\TimeLog\TimeLog;
use Whity\Database\SequenceCounters;
use Whity\OpenAPI\ProposalsApiSchemas;
use Whity\Sdk\Hooks\Events;

/**
 * After a customer accepts (WHIT-1486, design section 44 §9.2, §11, PQ.17,
 * PQ.22), against the real schema and a fake Taskaat that keeps what it is
 * told: a draft invoice for each part, marking a phase as delivered, the
 * project and its tasks made once, finished tasks closing their time codes,
 * change requests, one question to the deal's owner, and the running costs of
 * the first two years.
 *
 * The Whity team builds an ordering app for Example Bakery.
 */
final class AfterAcceptanceRealEngineTest extends TestCase
{
    private const AMRO = 11;

    private PDO $pdo;
    private InventoryDb $db;
    private Catalog $catalog;
    private PriceBook $prices;
    private Quotes $quotes;
    private Deals $deals;
    private Proposals $proposals;
    private Invoices $invoices;
    private Calibration $calibration;
    private ProposalWork $work;
    private ProposalProjects $projects;
    private HookManager $hooks;
    private \DateTimeImmutable $now;
    private int $catalogId;
    /** @var array<string, int> option key => id */
    private array $options = [];
    /** @var list<array<string, mixed>> */
    private array $delivered = [];

    /** @var list<array{id: string, name: string}> */
    private array $boards = [['id' => 'b-other', 'name' => 'Marketing']];
    /** @var array<string, list<array{id: string, name: string}>> */
    private array $sections = [];
    /** @var array<string, list<array<string, mixed>>> */
    private array $tasks = [];
    /** @var list<string> the tools called */
    private array $calls = [];
    private ?string $refuse = null;
    private int $made = 0;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Whity team', 'whity-team'), (2, 'Other team', 'other-team')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, kind, company_id, is_customer, is_supplier) VALUES
             (41, 1, 'Example Bakery', 'company', NULL, true, false), (42, 1, 'Ibrahim Mansour', 'person', 41, true, false)"
        );
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, " . (int) $roles->fetchColumn() . ", 'active')");
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->db = new InventoryDb($this->pdo);
        $this->now = new \DateTimeImmutable('2026-12-03 09:00:00', new \DateTimeZone('UTC'));
        $clock = fn (): \DateTimeImmutable => $this->now;
        $jod = static fn (int $t): string => 'JOD';
        $this->hooks = new HookManager();
        $this->hooks->listen(Events::PROPOSALS_PHASE_DELIVERED, function (array $data): array {
            $this->delivered[] = $data;

            return $data;
        });
        $sequences = new SequenceCounters($this->pdo);
        $workspace = new InventoryWorkspace($this->db);
        $units = new UnitCatalog($this->db, $workspace);
        $items = new ItemService($this->db, $workspace, $units, $jod, null, $this->hooks);
        $accounting = new AccountingDb($this->pdo);
        $books = new AccountingWorkspace($accounting, $jod);
        $taxes = new Taxes($accounting, $books);
        $this->invoices = new Invoices(
            $accounting, $books, new Ledger($accounting, $books, new Periods($accounting, $books, $this->hooks), $sequences, $this->hooks), $taxes, $items, $units, $sequences,
            static fn (int $t): array => [], $this->hooks, null, $clock,
        );
        $conversions = new QuoteConversions();
        $conversions->register(new InvoiceQuoteConversion($this->invoices, $units, static fn (): int => 1, null, fn (int $t, int $quote): ?array => ProposalWork::parts($this->db, $t, $quote)));
        $this->quotes = new Quotes($this->db, $workspace, $items, $units, $sequences, $conversions, static fn (int $t): array => [], $jod, $this->hooks, null, $clock);
        $this->catalog = new Catalog($this->db, $jod, $this->hooks, $clock);
        $this->prices = new PriceBook($this->db, $this->hooks, $clock);
        $rates = new Rates($this->db, $this->hooks, $clock);
        $this->deals = new Deals($this->db, new Pipelines($this->db), $sequences, $jod, $this->hooks, $clock);
        $this->proposals = new Proposals($this->db, $this->catalog, $this->prices, $rates, $this->quotes, $this->deals, $sequences, static fn (int $t, string $category, string $date): int => 1600, $this->hooks, $clock);
        $this->hooks->listen(Events::SALES_QUOTE_ACCEPTED, function (array $data): array {
            $this->proposals->quoteChanged($data['tenant_id'], $data['quote_id']);

            return $data;
        });
        $this->calibration = new Calibration($this->db, $this->catalog, new TimeLog($this->db), $clock);
        $this->work = new ProposalWork($this->db, $this->proposals, $this->invoices, $this->hooks, $clock);
        $this->projects = new ProposalProjects($this->db, $this->taskaat(), 'https://app.example.com/', $clock);

        $this->catalogId = $this->catalog->createCatalog(1, ['name' => ['en' => 'Apps', 'ar' => 'التطبيقات'], 'round_to_minor' => 5000], self::AMRO)['id'];
        $launch = $this->catalog->createGroup(1, $this->catalogId, ['key' => 'launch', 'name' => ['en' => 'First launch', 'ar' => 'الإطلاق الأول'], 'is_phase' => true])['id'];
        $delivery = $this->catalog->createGroup(1, $this->catalogId, ['key' => 'delivery', 'name' => ['en' => 'Delivery', 'ar' => 'التوصيل'], 'is_phase' => true])['id'];
        $server = 0;
        foreach ([['Small', 100, 9000], ['Medium', 1000, 20000], ['Large', 5000, 60000]] as [$size, $holds, $price]) {
            $entry = $this->prices->create(1, [
                'provider' => 'Example Hosting', 'item' => ['en' => $size . ' server', 'ar' => 'خادم ' . $holds], 'unit' => 'month', 'price_minor' => $price, 'currency' => 'JOD', 'tier_group' => 'server',
                'capacity' => $holds, 'capacity_unit' => 'users', 'source_url' => 'https://example.com/prices', 'checked_on' => '2026-12-01',
            ], self::AMRO)['id'];
            $server = $server === 0 ? $entry : $server;
        }
        $domain = $this->prices->create(1, [
            'provider' => 'Example Domains', 'item' => ['en' => 'Web address', 'ar' => 'عنوان الموقع'], 'unit' => 'year', 'price_minor' => 10000, 'currency' => 'JOD', 'intro_months' => 12, 'renewal_price_minor' => 15000,
            'source_url' => 'https://example.com/domains', 'checked_on' => '2026-12-01',
        ], self::AMRO)['id'];
        $sms = $this->prices->create(1, [
            'provider' => 'Example SMS', 'item' => ['en' => 'Text messages', 'ar' => 'رسائل نصية'], 'unit' => 'per_1000', 'price_minor' => 5000, 'currency' => 'JOD', 'free_quantity' => 500, 'free_unit' => 'messages',
            'source_url' => 'https://example.com/sms', 'checked_on' => '2026-12-01',
        ], self::AMRO)['id'];
        foreach ([
            ['order', $launch, 'Online ordering', 'الطلب عبر الإنترنت', 960, [
                'includes' => ['en' => "Menu\nBasket", 'ar' => "القائمة\nالسلة"], 'excludes' => ['en' => 'Card payments', 'ar' => 'الدفع بالبطاقة'],
                'costs' => [['price_entry_id' => $server, 'quantity' => 1], ['price_entry_id' => $domain, 'quantity' => 1], ['price_entry_id' => $sms, 'quantity' => 2]],
            ]],
            ['android', $launch, 'Android app', 'تطبيق أندرويد', 1800, []],
            ['driver', $delivery, 'Driver app', 'تطبيق السائق', 1200, []],
            ['loyalty', $delivery, 'Loyalty cards', 'بطاقات الولاء', 240, []],
        ] as [$key, $group, $en, $ar, $minutes, $more]) {
            $option = $this->catalog->createOption(1, $this->catalogId, ['key' => $key, 'group_id' => $group, 'name' => ['en' => $en, 'ar' => $ar], 'default_minutes' => $minutes] + $more, self::AMRO);
            $this->options[$key] = $option['id'];
            $this->catalog->publish(1, $option['id'], 'First version', self::AMRO);
        }
        $rates->approve(1, $this->catalogId, ['rate_minor' => 33500], self::AMRO);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAPhaseIsInvoicedInTwoPartsAndTheSecondIsDatedWhenItIsDelivered(): void
    {
        $p = $this->accepted(['order', 'driver'], ['deposit_bp' => 4000]);
        $launch = $p['contracts'][0];
        $converted = $this->quotes->convert(1, $launch['quote_id'], 'invoice', self::AMRO);
        self::assertSame('2 draft invoices for Example Bakery', $converted['target']['label']);
        [$first, $second] = $this->ofQuote($launch['quote_id']);
        self::assertSame($converted['target']['id'], $first['id'], 'the first part is the target');
        self::assertSame($launch['totals']['net_minor'], $first['subtotal_minor'] + $second['subtotal_minor'], 'together they are the phase');
        self::assertSame((int) round($launch['totals']['net_minor'] * 0.4), $first['subtotal_minor']);
        self::assertStringContainsString('PRP-0001 · First launch · 40% on accepting', $first['notes']);
        self::assertStringContainsString('60% on delivery', $second['notes']);
        self::assertTrue($this->quotes->convert(1, $launch['quote_id'], 'invoice', self::AMRO)['repeated']);
        self::assertCount(2, $this->ofQuote($launch['quote_id']));

        $this->now = $this->now->modify('+40 days');
        $done = $this->work->deliver(1, $p['id'], $launch['phase_id'], true, self::AMRO);
        self::assertSame('2027-01-12 09:00:00', $done['contracts'][0]['delivered_at']);
        self::assertNull($done['contracts'][1]['delivered_at']);
        [$first, $second] = $this->ofQuote($launch['quote_id']);
        self::assertSame(['2026-12-03', '2027-01-12'], [$first['issue_date'], $second['issue_date']]);
        self::assertSame([$second['id'], self::AMRO], [$this->delivered[0]['invoice_id'], $this->delivered[0]['acting_profile_id']]);
        $this->work->deliver(1, $p['id'], $launch['phase_id'], true, self::AMRO);
        self::assertCount(1, $this->delivered, 'said once');

        // Taken back while the invoice is a draft, never after.
        self::assertNull($this->work->deliver(1, $p['id'], $launch['phase_id'], false, self::AMRO)['contracts'][0]['delivered_at']);
        $this->work->deliver(1, $p['id'], $launch['phase_id'], true, self::AMRO);
        $this->invoices->issue(1, $second['id'], self::AMRO);
        $this->assertCode('invoiced', fn () => $this->work->deliver(1, $p['id'], $launch['phase_id'], false, self::AMRO));
    }

    public function testOnePartWhenItIsAllPaidAtOnceAndTheTermsSayHow(): void
    {
        foreach ([10000 => ['Payment: in full when a phase is accepted.', null], 0 => ['Payment: in full when a phase is delivered.', ':delivery']] as $share => [$says, $ref]) {
            $p = $this->accepted(['order'], ['deposit_bp' => $share]);
            self::assertContains($says, array_column(ProposalFacts::terms($p, \Whity\Sdk\I18n\ArabicMonths::forCountry(null)), 'en'));
            $this->quotes->convert(1, $p['contracts'][0]['quote_id'], 'invoice', self::AMRO);
            $made = $this->ofQuote($p['contracts'][0]['quote_id']);
            self::assertSame([$p['contracts'][0]['totals']['net_minor']], array_column($made, 'subtotal_minor'));
            $row = $this->db->one('SELECT external_ref FROM acc_invoices WHERE tenant_id = 1 AND id = :id', [':id' => $made[0]['id']]);
            self::assertSame('quote:' . $p['contracts'][0]['quote_id'] . $ref, $row['external_ref'] ?? null);
        }
        self::assertSame('Payment: 50% when a phase is accepted and 50% when it is delivered.', ProposalFacts::payment(5000)['en'], 'as it always read: it is part of what was sealed');
        $draft = $this->draft(['order']);
        $this->assertCode('not_accepted', fn () => $this->work->deliver(1, $draft, $this->proposals->send(1, $draft, self::AMRO)['proposal']['contracts'][0]['phase_id'], true, self::AMRO));
    }

    public function testAnotherQuoteStillBecomesOneInvoice(): void
    {
        $quote = $this->quotes->create(1, self::AMRO, ['contact_id' => 41, 'valid_until' => '2026-12-31', 'lines' => [['description' => 'Catering', 'quantity' => '1', 'price_minor' => 9000]]])['quote'];
        self::assertNull(ProposalWork::parts($this->db, 1, $quote['id']));
        $this->quotes->send(1, $quote['id'], self::AMRO);
        $this->quotes->decide(1, $quote['id'], true, 'Ibrahim Mansour', '', self::AMRO, false);
        self::assertSame('Draft invoice for Example Bakery', $this->quotes->convert(1, $quote['id'], 'invoice', self::AMRO)['target']['label']);
        self::assertCount(1, $this->ofQuote($quote['id']));
    }

    public function testAcceptedOptionsBecomeTasksOnceAndFinishedTasksCloseTheirTimeCodes(): void
    {
        $id = $this->draft(['order', 'android', 'driver']);
        $sent = $this->proposals->send(1, $id, self::AMRO)['proposal'];
        $this->accept($sent, 0);
        $state = $this->projects->make(1, $id);
        self::assertSame(['connected' => true, 'project_id' => 'b-1', 'working' => false, 'problem' => null, 'missing' => 0], $state);
        self::assertSame('Ordering app (PRP-0001)', $this->boards[1]['name']);
        self::assertSame(['First launch'], array_column($this->sections['b-1'], 'name'));
        self::assertSame(['Online ordering', 'Android app'], array_column($this->tasks['b-1'], 'title'));
        $detail = (string) $this->tasks['b-1'][0]['detail'];
        foreach (["Includes:\nMenu\nBasket", "Not included:\nCard payments", 'Estimated hours: 16', 'Time code: prp-0001-order', 'PRP-0001 https://app.example.com/sales/proposals/' . $id] as $part) {
            self::assertStringContainsString($part, $detail);
        }
        $items = $this->calibration->project(1, $id)['items'];
        self::assertSame(array_column($this->tasks['b-1'], 'id'), array_column($items, 'taskaat_task_ref'));

        // Again: nothing new. The next phase adds its own section.
        $before = count($this->tasks['b-1']);
        $this->projects->make(1, $id);
        self::assertCount($before, $this->tasks['b-1']);
        $this->accept($sent, 1);
        $this->projects->make(1, $id);
        self::assertCount(2, $this->boards);
        self::assertSame(['First launch', 'Delivery'], array_column($this->sections['b-1'], 'name'));
        self::assertSame($this->sections['b-1'][1]['id'], $this->tasks['b-1'][2]['section_id']);

        // Done in Taskaat: closed here, and open again when a person says so.
        $this->tasks['b-1'][0]['completed_at'] = '2026-12-10T08:00:00Z';
        self::assertSame(1, $this->projects->closeFinished(1));
        $item = $this->calibration->project(1, $id)['items'][0];
        self::assertNotNull($item['finished_at']);
        $this->calibration->finish(1, $id, $item['item_id'], false);
        self::assertSame(0, $this->projects->closeFinished(1), 'the same news does not close it twice');
        $this->tasks['b-1'][0]['completed_at'] = '2026-12-12T08:00:00Z';
        self::assertSame(1, $this->projects->closeFinished(1));
        self::assertSame(0, $this->projects->closeFinished(2));
    }

    public function testARefusalIsKeptAndTheHourlyLookCarriesOnWhereItStopped(): void
    {
        $p = $this->accepted(['order', 'android']);
        $this->refuse = 'create_task';
        $state = $this->projects->make(1, $p['id']);
        self::assertSame(['b-1', 'Your plan has no room for more tasks.', 2], [$state['project_id'], $state['problem'], $state['missing']]);

        $this->refuse = null;
        self::assertSame(['made' => 1, 'closed' => 0], ProposalProjectsJob::sweep($this->db, $this->projects, $this->now));
        self::assertNull($this->projects->state(1, $p['id'])['problem']);
        self::assertCount(2, $this->boards, 'the project it had made is used');
        self::assertCount(1, $this->sections['b-1']);
        self::assertCount(2, $this->tasks['b-1']);

        // One run at a time, let go after ten minutes.
        $this->pdo->exec('UPDATE time_codes SET taskaat_task_ref = NULL');
        $this->pdo->exec("UPDATE prop_proposals SET taskaat_claimed_at = '2026-12-03 08:55:00'");
        $this->calls = [];
        self::assertTrue($this->projects->make(1, $p['id'])['working']);
        self::assertSame([], $this->calls);
        $this->now = $this->now->modify('+6 minutes');
        self::assertSame(0, $this->projects->make(1, $p['id'])['missing']);
        self::assertCount(2, $this->tasks['b-1'], 'tasks already there are linked again');

        // Deleted in Taskaat: a new one.
        $this->pdo->exec('UPDATE time_codes SET taskaat_task_ref = NULL');
        $this->boards = [];
        unset($this->sections['b-1'], $this->tasks['b-1']);
        $again = $this->projects->make(1, $p['id']);
        self::assertSame(0, $again['missing']);
        self::assertNotSame('b-1', $again['project_id']);

        // Older than three days waits for a person.
        $this->pdo->exec('UPDATE time_codes SET taskaat_task_ref = NULL');
        self::assertSame(['made' => 0, 'closed' => 0], ProposalProjectsJob::sweep($this->db, $this->projects, $this->now->modify('+4 days')));
    }

    public function testAChangeRequestSharesTheDealAndTheProject(): void
    {
        $deal = $this->deals->create(1, DealViewer::everyone(), self::AMRO, ['title' => 'Ordering app', 'contact_id' => 42])['deal'];
        $p = $this->accepted(['order'], ['deposit_bp' => 3000], $deal['id']);
        $this->projects->make(1, $p['id']);
        $other = $this->draft(['order']);
        try {
            $this->proposals->create(1, self::AMRO, ['from_proposal_id' => $other, 'change_request' => true, 'title' => 'More']);
            self::fail('not accepted yet');
        } catch (ProposalsRejectedException $e) {
            self::assertSame('from_proposal_id', $e->extra['field']);
        }
        $change = $this->proposals->create(1, self::AMRO, ['from_proposal_id' => $p['id'], 'change_request' => true, 'title' => 'Loyalty cards', 'contact_id' => 999])['proposal'];
        self::assertSame(
            [[], $deal['id'], 42, 3000, ['id' => $p['id'], 'number' => 'PRP-0001', 'title' => 'Ordering app']],
            [$change['items'], $change['deal_id'], $change['contact_id'], $change['deposit_bp'], $change['change_of']]
        );
        $this->proposals->addItem(1, $change['id'], ['option_id' => $this->options['loyalty']]);
        $this->accept($this->proposals->send(1, $change['id'], self::AMRO)['proposal'], 0);
        $state = $this->projects->make(1, $change['id']);
        self::assertSame(['b-1', 0], [$state['project_id'], $state['missing']]);
        self::assertSame(['First launch', 'Delivery (PRP-0002)'], array_column($this->sections['b-1'], 'name'));
        self::assertNull($this->proposals->create(1, self::AMRO, ['from_proposal_id' => $p['id'], 'title' => 'A copy', 'contact_id' => 41])['proposal']['change_of']);
    }

    public function testTheDealsOwnerIsAskedOnceAndSeesEachPhase(): void
    {
        $deal = $this->deals->create(1, DealViewer::everyone(), self::AMRO, ['title' => 'Ordering app', 'contact_id' => 42, 'owner_profile_id' => self::AMRO])['deal'];
        $p = $this->accepted(['order', 'driver'], [], $deal['id']);
        $links = new DealLinks($this->db, $this->deals);
        $activities = new Activities($this->db, $this->deals, $this->hooks, static function (): void {
        }, fn (): \DateTimeImmutable => $this->now);
        $inbox = new CrmInboxSource($activities, $links, static fn (): bool => true);
        self::assertSame([['Proposal accepted: mark Ordering app as won?', 'The customer accepted PRP-0001']], array_map(static fn ($i): array => [$i->title, $i->subtitle], $inbox->list(1, self::AMRO, true, 20, 0)));
        self::assertSame([$p['id'], 'PRP-0001'], [$links->acceptedQuote(1, $deal['id'])['proposal_id'] ?? null, $links->acceptedQuote(1, $deal['id'])['proposal_number'] ?? null]);
        $timeline = $activities->timeline(1, DealViewer::everyone(), 'deal', $deal['id'], static fn (string $permission): bool => true);
        $accepted = array_values(array_filter($timeline['items'], static fn (array $i): bool => $i['type'] === 'quote' && $i['event'] === 'accepted'));
        self::assertSame(['PRP-0001', 'PRP-0001'], array_column($accepted, 'proposal_number'));
        self::assertEqualsCanonicalizing(['First launch', 'Delivery'], array_map(static fn (array $i): string => ((array) $i['phase'])['en'], $accepted));

        // Both parts are on the deal.
        $this->quotes->convert(1, $p['contracts'][0]['quote_id'], 'invoice', self::AMRO);
        self::assertCount(2, $links->invoices(1, $deal['id']));
    }

    public function testTheRunningCostsFollowWhatIsExpectedForTwoYears(): void
    {
        $id = $this->draft(['order']);
        $p = $this->proposals->get(1, $id);
        [$server, $domain, $sms] = $p['running_costs'];
        self::assertSame(['Small server', 9000 * 24, 9000 * 12, []], [$server['items']['en'], $server['first_24_minor'], $server['yearly_after_minor'], $server['moves']], 'the size the option names');
        self::assertSame([10000, 15000, 25000, 15000], [$domain['months'][0], $domain['months'][12], $domain['first_24_minor'], $domain['yearly_after_minor']], 'dearer once it renews');
        self::assertSame([7500, 7500 * 24], [$sms['months'][0], $sms['first_24_minor']], '2,000 messages, 500 of them free');
        self::assertSame([['JOD', true, 9000 + 10000 + 7500]], array_map(static fn (array $t): array => [$t['currency'], $t['complete'], $t['months'][0]], $p['cost_plan']));

        $p = $this->proposals->update(1, $id, ['cost_inputs' => ['growth_bp' => 1000, 'sizes' => [['unit' => 'users', 'amount' => 500]]]]);
        $server = $p['running_costs'][0];
        self::assertSame(['Medium server', 20000], [$server['items']['en'], $server['price_minor']], 'the smallest that holds 500');
        self::assertSame([[9, 5000]], array_map(static fn (array $m): array => [$m['month'], $m['capacity']], $server['moves']), '500 growing 10% a month passes 1,000 in the ninth');
        self::assertSame([20000, 60000], [$server['months'][7], $server['months'][8]]);
        self::assertGreaterThan($p['running_costs'][2]['months'][0], $p['running_costs'][2]['months'][23], 'messages grow too');

        $p = $this->proposals->update(1, $id, ['cost_inputs' => ['growth_bp' => 0, 'sizes' => [['unit' => 'users', 'amount' => 9000]]]]);
        self::assertTrue($p['running_costs'][0]['too_small']);
        self::assertContains('no_size', array_column($p['problems'], 'code'));
        $p = $this->proposals->update(1, $id, ['provider_quoted' => [$p['running_costs'][0]['price_entry_id']]]);
        self::assertNotContains('no_size', array_column($p['problems'], 'code'));
        self::assertSame([null, false], [$p['running_costs'][0]['months'], $p['cost_plan'][0]['complete']], 'the provider says the price');
        foreach ([['growth_bp' => 3001], ['sizes' => [['unit' => 'users', 'amount' => 0]]], ['sizes' => 'many']] as $bad) {
            try {
                $this->proposals->update(1, $id, ['cost_inputs' => $bad]);
                self::fail('refused');
            } catch (ProposalsRejectedException $e) {
                self::assertSame('cost_inputs', $e->extra['field']);
            }
        }

        // Kept as it was sent, whatever the price book says later.
        $this->proposals->update(1, $id, ['provider_quoted' => [], 'cost_inputs' => ['growth_bp' => 0, 'sizes' => [['unit' => 'users', 'amount' => 500]]]]);
        $sent = $this->proposals->send(1, $id, self::AMRO)['proposal'];
        $this->prices->update(1, $sent['running_costs'][0]['price_entry_id'], ['price_minor' => 99000], self::AMRO);
        self::assertSame(20000 * 24, $this->proposals->get(1, $id)['running_costs'][0]['first_24_minor']);
        $this->pdo->exec('UPDATE prop_proposals SET running_costs = \'[{"price_entry_id":1,"provider":"Example Hosting","currency":"JOD"}]\'');
        self::assertSame([null, []], [$this->proposals->get(1, $id)['running_costs'][0]['months'], $this->proposals->get(1, $id)['cost_plan']], 'sent before there were plans');
    }

    public function testATemplateGivesTheShareAndWhatIsExpected(): void
    {
        $inputs = ['growth_bp' => 500, 'sizes' => [['unit' => 'users', 'amount' => 200]]];
        $template = $this->catalog->createTemplate(1, $this->catalogId, ['name' => 'Ordering app', 'picks' => [['key' => 'order']], 'deposit_bp' => 2500, 'cost_inputs' => $inputs], self::AMRO);
        self::assertSame([2500, $inputs], [$template['deposit_bp'], $template['cost_inputs']]);
        self::assertSame([2500, $inputs], array_values(array_intersect_key($this->catalog->updateTemplate(1, $template['id'], ['name' => 'Apps']), ['deposit_bp' => 1, 'cost_inputs' => 1])));
        $p = $this->proposals->create(1, self::AMRO, ['template_id' => $template['id'], 'contact_id' => 41, 'title' => 'Ordering app'])['proposal'];
        self::assertSame([2500, $inputs, 'Medium server'], [$p['deposit_bp'], $p['cost_inputs'], $p['running_costs'][0]['items']['en']]);
        foreach ([-1, 10001, '50'] as $bad) {
            try {
                $this->proposals->update(1, $p['id'], ['deposit_bp' => $bad]);
                self::fail('refused');
            } catch (ProposalsRejectedException $e) {
                self::assertSame('deposit_bp', $e->extra['field']);
            }
        }
    }

    public function testTheRoutesShowTheWorkAndAskForTheRightAccess(): void
    {
        $may = ['invoices:read', 'tasks:write'];
        $handler = new ProposalWorkApiHandler($this->db, $this->calibration, $this->work, $this->projects, static function (int $p, string $permission, int $t) use (&$may): bool {
            return in_array($permission, $may, true);
        });
        $call = static function (string $method, ?array $body, array $params) use ($handler): array {
            $request = new Request('POST', '/api/proposals', ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
            $request->user = (object) ['profile_id' => self::AMRO];
            $response = $handler->{$method}($request, array_map(strval(...), $params));

            return [$response->getStatusCode(), json_decode($response->getBody(), true)];
        };
        TenantContext::setTenantId(1);
        $p = $this->accepted(['order', 'driver']);
        $id = ['id' => $p['id']];
        $phase = $id + ['phaseId' => $p['contracts'][0]['phase_id']];
        $this->quotes->convert(1, $p['contracts'][0]['quote_id'], 'invoice', self::AMRO);
        [$status, $shown] = $call('show', null, $id);
        self::assertSame(200, $status);
        self::assertSame([false, true], array_column($shown['data']['phases'][0]['invoices'], 'on_delivery'));
        self::assertSame([[], 2], [$shown['data']['phases'][1]['invoices'], $shown['data']['taskaat']['missing']]);
        $component = ProposalsApiSchemas::components()['ProposalHours'];
        self::assertSame(self::sorted($component['required']), self::sorted(array_keys($shown['data'])));
        self::assertSame(self::sorted($component['properties']['items']['items']['required']), self::sorted(array_keys($shown['data']['items'][0])));
        self::assertSame(self::sorted($component['properties']['phases']['items']['required']), self::sorted(array_keys($shown['data']['phases'][0])));
        self::assertSame(self::sorted($component['properties']['phases']['items']['properties']['invoices']['items']['required']), self::sorted(array_keys($shown['data']['phases'][0]['invoices'][0])));
        self::assertSame(self::sorted($component['properties']['taskaat']['required']), self::sorted(array_keys($shown['data']['taskaat'])));

        [$status, $made] = $call('makeTasks', [], $id);
        self::assertSame([200, 0], [$status, $made['data']['taskaat']['missing']]);
        [$status, $done] = $call('deliver', ['delivered' => true], $phase);
        self::assertSame([200, 'Amro Saleh'], [$status, $done['data']['phases'][0]['delivered_by_name']]);
        self::assertSame(422, $call('deliver', [], $phase)[0]);
        self::assertSame(422, $call('finishItem', ['finished' => 'yes'], $id + ['itemId' => $shown['data']['items'][0]['item_id']])[0]);
        self::assertTrue($call('finishItem', ['finished' => true], $id + ['itemId' => $shown['data']['items'][0]['item_id']])[1]['data']['items'][0]['finished_at'] !== null);

        $may = [];
        self::assertSame(403, $call('makeTasks', [], $id)[0]);
        self::assertNull($call('show', null, $id)[1]['data']['phases'][0]['invoices']);
        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame(404, $call('show', null, $id)[0]);
        self::assertSame(404, $call('deliver', ['delivered' => true], $phase)[0]);
        $may = ['tasks:write'];
        self::assertSame(404, $call('makeTasks', [], $id)[0]);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @param list<string> $keys */
    private function draft(array $keys, ?int $dealId = null): int
    {
        $id = $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'title' => 'Ordering app'] + ($dealId === null ? ['contact_id' => 41] : ['deal_id' => $dealId]))['proposal']['id'];
        foreach ($keys as $key) {
            $this->proposals->addItem(1, $id, ['option_id' => $this->options[$key]]);
        }

        return $id;
    }

    /**
     * Sent, with every phase accepted.
     *
     * @param list<string> $keys
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function accepted(array $keys, array $changes = [], ?int $dealId = null): array
    {
        $id = $this->draft($keys, $dealId);
        $this->proposals->update(1, $id, $changes);
        $sent = $this->proposals->send(1, $id, self::AMRO)['proposal'];
        foreach (array_keys($sent['contracts']) as $phase) {
            $this->accept($sent, (int) $phase);
        }

        return $this->proposals->get(1, $id);
    }

    /** @param array<string, mixed> $sent */
    private function accept(array $sent, int $phase): void
    {
        $this->proposals->decide(1, $sent['id'], $sent['contracts'][$phase]['phase_id'], true, 'Ibrahim Mansour', '', null, true);
    }

    /** @return list<array<string, mixed>> */
    private function ofQuote(int $quoteId): array
    {
        return array_map(fn (array $r): array => $this->invoices->get(1, (int) $r['id']), $this->db->all('SELECT id FROM acc_invoices WHERE tenant_id = 1 AND quote_id = :id ORDER BY id', [':id' => $quoteId]));
    }

    private function taskaat(): TaskaatClient
    {
        $connection = new TaskaatConnection(
            new TenantSettingsRepository($this->pdo), new EncryptedSecretStore(['v1' => 'unit-test-encryption-key-please-ignore-0123456789'], 'v1'),
            'https://taskaat.test', 'https://app.example.com/tasks/connect', 'Whity',
            static fn (string $url, array $headers = []): array => [
                'authorization_endpoint' => 'https://taskaat.test/oauth/authorize', 'token_endpoint' => 'https://taskaat.test/api/oauth/token', 'registration_endpoint' => 'https://taskaat.test/api/oauth/register',
            ],
            static fn (string $url, array $params): array => ['access_token' => 'at_1', 'refresh_token' => 'rt_1', 'expires_in' => 30 * 86400],
            static fn (string $url, array $payload): array => ['client_id' => 'c1'],
            static fn (): int => 2_000_000_000,
        );
        parse_str((string) parse_url($connection->start(1, self::AMRO), PHP_URL_QUERY), $query);
        self::assertIsString($query['state'] ?? null);
        $connection->complete(1, 'code', $query['state'], self::AMRO);

        return new TaskaatClient($connection, function (string $url, array $payload, array $headers): array {
            $tool = (string) $payload['params']['name'];
            $this->calls[] = $tool;

            return ['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->answer($tool, (array) $payload['params']['arguments'])];
        });
    }

    /**
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    private function answer(string $tool, array $a): array
    {
        if ($tool === $this->refuse) {
            return ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Error: Your plan has no room for more tasks.']]];
        }
        $project = (string) ($a['project_id'] ?? '');
        if ($project !== '' && !in_array($project, array_column($this->boards, 'id'), true)) {
            return ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Error: No such project.']]];
        }
        $json = match ($tool) {
            'list_boards' => ['boards' => $this->boards],
            'get_board' => ['sections' => $this->sections[$project] ?? [], 'tasks' => $this->tasks[$project] ?? []],
            'list_task_records' => ['tasks' => array_values(array_filter($this->tasks[$project] ?? [], static fn (array $t): bool => $t['completed_at'] !== null)), 'next_cursor' => null],
            default => null,
        };
        if ($json !== null) {
            return ['content' => [], 'structuredContent' => $json];
        }
        $this->made++;
        match ($tool) {
            'create_project' => $this->boards[] = ['id' => 'b-' . $this->made, 'name' => (string) $a['name']],
            'create_section' => $this->sections[$project][] = ['id' => 's-' . $this->made, 'name' => (string) $a['name']],
            'create_task' => $this->tasks[$project][] = ['id' => 't-' . $this->made, 'title' => (string) $a['text'], 'section_id' => (string) $a['section_id'], 'detail' => (string) $a['detail'], 'completed_at' => null],
            default => self::fail('unexpected tool ' . $tool),
        };

        return ['content' => [['type' => 'text', 'text' => 'Created.']]];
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

    /**
     * @param array<array-key, mixed> $values
     * @return list<mixed>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
