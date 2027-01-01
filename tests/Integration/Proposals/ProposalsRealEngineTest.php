<?php

declare(strict_types=1);

namespace Tests\Integration\Proposals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ProposalsApiHandler;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Proposals\Catalog;
use Whity\Core\Proposals\Host\HostProposals;
use Whity\Core\Proposals\PriceBook;
use Whity\Core\Proposals\ProposalDelivery;
use Whity\Core\Proposals\Proposals;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\Rates;
use Whity\Core\Request;
use Whity\Core\Sales\QuoteApprovals;
use Whity\Core\Sales\QuoteConversions;
use Whity\Core\Sales\Quotes;
use Whity\Core\Sales\SalesRejectedException;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\SequenceCounters;
use Whity\OpenAPI\ProposalsApiSchemas;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\Proposals\ProposalsRejected;

/**
 * Proposals against the real schema (WHIT-1479, design section 44 §5, §10,
 * PQ.5-PQ.9, PQ.19-PQ.21): starting from a template, an earlier proposal or
 * blank, picking with needs and either-or, the price, credits from paid work,
 * one quote per phase, approval, accepting a phase at a time, giving credits
 * back, and tenant isolation.
 *
 * The Whity team proposes an ordering app to Example Bakery, the spec's own
 * example (§5.4).
 */
final class ProposalsRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const BAKERY = 41;
    private const OWNER = 42;

    private PDO $pdo;
    private InventoryDb $db;
    private Catalog $catalog;
    private PriceBook $prices;
    private Rates $rates;
    private Quotes $quotes;
    private Deals $deals;
    private Proposals $proposals;
    private HookManager $hooks;
    private \DateTimeImmutable $now;
    private int $routeTemplate = 0;
    /** @var list<array{string, array<string, mixed>}> */
    private array $events = [];
    private int $catalogId;
    /** @var array<string, int> option key => id */
    private array $options = [];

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
             (41, 1, 'Example Bakery', 'company', NULL, true, false), (42, 1, 'Ibrahim Mansour', 'person', 41, true, false),
             (43, 1, 'Example Café', 'company', NULL, true, false), (44, 1, 'New lead', 'person', NULL, false, false), (45, 2, 'Other Café', 'company', NULL, true, false)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->db = new InventoryDb($this->pdo);
        $this->now = new \DateTimeImmutable('2026-12-03 09:00:00', new \DateTimeZone('UTC'));
        $clock = fn (): \DateTimeImmutable => $this->now;
        $this->hooks = new HookManager();
        foreach ([Events::PROPOSALS_PROPOSAL_SENT, Events::PROPOSALS_PHASE_ACCEPTED, Events::PROPOSALS_PHASE_DECLINED, Events::PROPOSALS_RATE_APPROVED] as $event) {
            $this->hooks->listen($event, function (array $data) use ($event): array {
                $this->events[] = [$event, $data];

                return $data;
            });
        }
        $jod = static fn (int $t): string => 'JOD';
        $workspace = new InventoryWorkspace($this->db);
        $units = new UnitCatalog($this->db, $workspace);
        $this->quotes = new Quotes(
            $this->db, $workspace, new ItemService($this->db, $workspace, $units, $jod, null, $this->hooks), $units, new SequenceCounters($this->pdo), new QuoteConversions(),
            fn (int $t): array => [SettingsRegistry::SALES_QUOTE_ROUTE_TEMPLATE_ID => $this->routeTemplate], $jod, $this->hooks, null, $clock,
        );
        $this->catalog = new Catalog($this->db, $jod, $this->hooks, $clock);
        $this->prices = new PriceBook($this->db, $this->hooks, $clock);
        $this->rates = new Rates($this->db, $this->hooks, $clock);
        $this->deals = new Deals($this->db, new Pipelines($this->db), new SequenceCounters($this->pdo), $jod, $this->hooks, $clock);
        $this->proposals = new Proposals(
            $this->db, $this->catalog, $this->prices, $this->rates, $this->quotes, $this->deals, new SequenceCounters($this->pdo),
            static fn (int $t, string $category, string $date): int => $category === 'zero' ? 0 : 1600, $this->hooks, $clock,
        );
        foreach ([Events::SALES_QUOTE_ACCEPTED, Events::SALES_QUOTE_DECLINED, Events::SALES_QUOTE_CANCELLED, Events::SALES_QUOTE_EXPIRED] as $event) {
            $this->hooks->listen($event, function (array $data): array {
                $this->proposals->quoteChanged($data['tenant_id'], $data['quote_id']);

                return $data;
            });
        }
        $this->seedCatalog();
    }

    public function testADraftStartsBlankWithWhatIsAlwaysIncludedAndPicksWhatAnOptionNeeds(): void
    {
        $made = $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'contact_id' => self::OWNER, 'title' => 'Ordering app']);
        $p = $made['proposal'];
        self::assertSame('draft', $p['status']);
        self::assertNull($p['number'], 'no number until it goes out');
        self::assertSame('2026-12-13', $p['valid_until'], 'ten days by default');
        self::assertSame(self::BAKERY, $p['company_id'], 'the company Ibrahim works for');
        self::assertSame(['found'], array_column($p['items'], 'key'));
        self::assertSame('always', $p['items'][0]['added_by_rule']);

        $added = $this->proposals->addItem(1, $p['id'], ['option_id' => $this->options['driver']]);
        self::assertSame(['Driver app foundation', 'Online ordering'], $added['added'], 'the driver app needs ordering');
        self::assertSame(['found', 'order', 'driver'], array_column($added['proposal']['items'], 'key'), 'in catalog order');
        self::assertSame('requires', $added['proposal']['items'][1]['added_by_rule']);

        // Taking out what another needs asks first, then takes both.
        try {
            $this->proposals->removeItem(1, $p['id'], $this->options['order']);
            self::fail('the driver app needs it');
        } catch (ProposalsRejectedException $e) {
            self::assertSame('needed', $e->extra['code']);
            self::assertSame($this->options['driver'], $e->extra['needed_by'][0]['option_id']);
        }
        $removed = $this->proposals->removeItem(1, $p['id'], $this->options['order'], true);
        self::assertSame(['found'], array_column($removed['proposal']['items'], 'key'));

        // Taking out the one that brought it along takes it along again.
        $this->proposals->addItem(1, $p['id'], ['option_id' => $this->options['driver']]);
        $removed = $this->proposals->removeItem(1, $p['id'], $this->options['driver']);
        self::assertSame(['Driver app foundation', 'Online ordering'], $removed['removed']);

        // Picked by name, it stays.
        $this->proposals->addItem(1, $p['id'], ['option_id' => $this->options['driver']]);
        $this->proposals->addItem(1, $p['id'], ['option_id' => $this->options['order']]);
        $removed = $this->proposals->removeItem(1, $p['id'], $this->options['driver']);
        self::assertSame(['found', 'order'], array_column($removed['proposal']['items'], 'key'));

        $this->assertCode('always_included', fn () => $this->proposals->removeItem(1, $p['id'], $this->options['found'], true));
    }

    public function testAnOptionTakesThePlaceOfTheOneItReplaces(): void
    {
        $id = $this->draft(['order', 'android']);
        $swap = $this->proposals->addItem(1, $id, ['option_id' => $this->options['web']]);
        self::assertSame(['Android app'], $swap['removed']);
        self::assertSame(['found', 'order', 'web'], array_column($swap['proposal']['items'], 'key'));
        // The loyalty cards need the Android app; the web app stands in for it.
        $loyal = $this->proposals->addItem(1, $id, ['option_id' => $this->options['loyalty']]);
        self::assertSame(['Loyalty cards'], $loyal['added']);
        $this->assertCode('needed', fn () => $this->proposals->removeItem(1, $id, $this->options['web']));
    }

    public function testThePriceFollowsTheSpecsExampleWithACreditForPaidWork(): void
    {
        // An earlier proposal: the foundation, accepted and its invoice paid.
        $first = $this->draft([]);
        $sent = $this->proposals->send(1, $first, self::AMRO);
        self::assertTrue($sent['sent']);
        self::assertSame('PRP-0001', $sent['proposal']['number']);
        $phase = $sent['proposal']['contracts'][0];
        $this->proposals->decide(1, $first, $phase['phase_id'], true, 'Ibrahim Mansour', '', null, true);

        $second = $this->draft(['order', 'driver', 'android']);
        self::assertSame(0, $this->proposals->get(1, $second)['totals']['credit_minor'], 'accepted but not paid yet');
        $this->invoice($phase['quote_id'], 'partly_paid');
        self::assertSame(0, $this->proposals->get(1, $second)['totals']['credit_minor'], 'paid in full only');
        $this->pdo->exec("UPDATE acc_invoices SET status = 'paid'");

        $p = $this->proposals->get(1, $second);
        self::assertSame([1005000, 535000, 170000, 670000], array_column($p['items'], 'list_price_minor'));
        self::assertSame([402000, 535000, 170000, 268000], array_column($p['items'], 'price_minor'));
        self::assertSame('PRP-0001', $p['items'][0]['credit']['number']);
        self::assertSame(1375000, $p['totals']['net_minor']);
        self::assertSame(220000, $p['totals']['tax_minor']);
        self::assertSame(1595000, $p['totals']['total_minor']);

        // A person may leave the credit out, with a reason, never add one.
        $without = $this->proposals->changeItem(1, $second, $this->options['found'], ['credit_removed_reason' => 'A different brand']);
        self::assertSame(160800, $without['totals']['credit_minor'], 'the driver foundation takes it instead, 60% of its 268.000');
    }

    public function testACreditIsTakenOnceAndComesBackWhenThePhaseIsDeclined(): void
    {
        $first = $this->draft([]);
        $phase = $this->proposals->send(1, $first, self::AMRO)['proposal']['contracts'][0];
        $this->proposals->decide(1, $first, $phase['phase_id'], true, 'Ibrahim Mansour', '', self::AMRO, false);
        $this->invoice($phase['quote_id'], 'paid');

        $second = $this->draft(['order']);
        $third = $this->draft(['order']);
        $sent = $this->proposals->send(1, $second, self::AMRO)['proposal'];
        self::assertSame(603000, $sent['totals']['credit_minor']);
        self::assertSame('PRP-0001', $sent['items'][0]['credit']['number']);
        self::assertSame(0, $this->proposals->get(1, $third)['totals']['credit_minor'], 'already used');

        $declined = $this->proposals->decide(1, $second, $sent['contracts'][0]['phase_id'], false, '', 'Too late this year', null, true);
        self::assertSame('declined', $declined['status']);
        self::assertSame(603000, $this->proposals->get(1, $third)['totals']['credit_minor'], 'given back');
        $last = $this->events[count($this->events) - 1];
        self::assertSame(Events::PROPOSALS_PHASE_DECLINED, $last[0]);
        self::assertSame('Too late this year', $last[1]['reason']);

        // Another customer gets none of it.
        $cafe = $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'contact_id' => 43])['proposal'];
        self::assertSame(0, $cafe['totals']['credit_minor']);
    }

    /** #3481: the whole Arabic line, for each form Arabic has for a count. */
    public function testAnArabicQuoteCountsItsHoursRight(): void
    {
        foreach ([60 => 'ساعة واحدة', 120 => 'ساعتان', 300 => '5 ساعات', 660 => '11 ساعة', 6000 => '100 ساعة', 90 => '1.5 ساعة'] as $minutes => $words) {
            $id = $this->draft(['order']);
            $this->proposals->update(1, $id, ['language' => 'ar']);
            $this->pdo->exec("UPDATE prop_proposal_items SET minutes = {$minutes} WHERE proposal_id = {$id}");
            $sent = $this->proposals->send(1, $id, self::AMRO)['proposal'];
            $line = $this->quotes->get(1, $sent['contracts'][0]['quote_id'])['lines'][0]['description'];
            self::assertStringEndsWith(" ({$words})", $line);
        }
    }

    public function testSendingMakesAQuotePerPhaseWhichAreAcceptedOneAtATime(): void
    {
        $id = $this->draft(['order', 'android', 'driver']);
        $this->proposals->update(1, $id, ['payment_terms' => ['en' => 'Half now, half on delivery', 'ar' => 'النصف الآن والنصف عند التسليم']]);
        $sent = $this->proposals->send(1, $id, self::AMRO);
        $p = $sent['proposal'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $sent['token']);
        self::assertNotSame($sent['token'], $sent['scope_token']);
        self::assertSame(['First launch', 'Delivery'], array_map(static fn (array $c): string => $c['names']['en'], $p['contracts']));
        self::assertSame(['QUO-0001', 'QUO-0002'], array_column($p['contracts'], 'quote_number'));

        $quote = $this->quotes->get(1, $p['contracts'][0]['quote_id']);
        self::assertSame($id, $quote['proposal_id']);
        self::assertSame('Half now, half on delivery', $quote['terms']);
        self::assertSame('App foundation (30 hours)', $quote['lines'][0]['description']);
        $delivery = $this->quotes->get(1, $p['contracts'][1]['quote_id']);
        self::assertSame("Driver app foundation (20 hours, shared work \u{2212}JOD 402.000)", $delivery['lines'][0]['description']);
        self::assertSame(268000, $delivery['lines'][0]['price_minor']);
        self::assertSame($p['totals']['total_minor'], $quote['total_minor'] + $delivery['total_minor']);
        self::assertSame($p['totals']['total_minor'], $p['total_minor']);

        // Sent, it never changes, whatever the catalog does.
        $this->assertCode('not_draft', fn () => $this->proposals->addItem(1, $id, ['option_id' => $this->options['web']]));
        $this->assertCode('not_draft', fn () => $this->proposals->update(1, $id, ['title' => 'Another']));
        $this->catalog->updateCatalog(1, $this->catalogId, ['reuse_share_bp' => 10000]);
        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 50000], self::AMRO);
        self::assertSame($p['totals'], $this->proposals->get(1, $id)['totals']);
        try {
            $this->quotes->revise(1, $quote['id'], self::AMRO);
            self::fail('the quote changes with its proposal only');
        } catch (SalesRejectedException $e) {
            self::assertSame('proposal', $e->extra['code'] ?? null);
        }

        foreach ([
            'a new link' => fn () => $this->quotes->newLink(1, $delivery['id']),
            'an answer online' => fn () => $this->quotes->decide(1, $delivery['id'], true, 'Ibrahim Mansour', '', null, true),
            'withdrawing' => fn () => $this->quotes->cancel(1, $delivery['id'], self::AMRO),
        ] as $what => $change) {
            try {
                $change();
                self::fail($what . ' goes through the proposal');
            } catch (SalesRejectedException $e) {
                self::assertSame([409, 'proposal'], [$e->status, $e->extra['code'] ?? null], $what);
            }
        }

        // The first phase on the proposal, the second on its quote.
        $partly = $this->proposals->decide(1, $id, $p['contracts'][0]['phase_id'], true, 'Ibrahim Mansour', '', null, true);
        self::assertSame('partly_accepted', $partly['status']);
        self::assertSame(['accepted', 'sent'], array_column($partly['contracts'], 'status'));
        $this->quotes->decide(1, $delivery['id'], true, 'Ibrahim Mansour', '', self::AMRO, false);
        self::assertSame('accepted', $this->proposals->get(1, $id)['status']);
        $accepted = array_values(array_filter($this->events, static fn (array $e): bool => $e[0] === Events::PROPOSALS_PHASE_ACCEPTED));
        self::assertCount(2, $accepted, 'each phase once');
        self::assertSame('First launch', $accepted[0][1]['phase']['en']);
        $this->assertCode('accepted', fn () => $this->proposals->decide(1, $id, $p['contracts'][0]['phase_id'], false, '', '', null, true));
        self::assertSame([2, 2], [$this->proposals->list(1)['data'][0]['phase_count'], $this->proposals->list(1)['data'][0]['accepted_count']]);
    }

    public function testSendingSaysWhatIsMissingAndAsksOnceAboutOldPrices(): void
    {
        $made = $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'contact_id' => 44, 'language' => 'ar'])['proposal'];
        $this->proposals->update(1, $made['id'], ['terms' => ['en' => 'Only in English']]);
        $this->proposals->addItem(1, $made['id'], ['option_id' => $this->options['order']]);
        $p = $this->proposals->get(1, $made['id']);
        self::assertSame(['not_a_customer', 'price_missing', 'terms_language'], array_column($p['problems'], 'code'));
        $this->assertCode('not_a_customer', fn () => $this->proposals->send(1, $made['id'], self::AMRO));

        $sms = $p['running_costs'][1];
        self::assertTrue($sms['missing_price']);
        $this->proposals->update(1, $made['id'], [
            'contact_id' => self::BAKERY, 'terms' => null, 'provider_quoted' => [$sms['price_entry_id']], 'valid_until' => '2026-12-31',
        ]);
        try {
            $this->proposals->send(1, $made['id'], self::AMRO);
            self::fail('the server price is from July');
        } catch (ProposalsRejectedException $e) {
            self::assertSame('stale_prices', $e->extra['code']);
            self::assertSame(['Example Hosting'], array_column($e->extra['entries'], 'provider'));
        }
        $sent = $this->proposals->send(1, $made['id'], self::AMRO, true)['proposal'];
        self::assertSame('sent', $sent['status']);
        self::assertSame(9000, $sent['running_costs'][0]['price_minor']);
        self::assertStringContainsString('ساعة', $this->quotes->get(1, $sent['contracts'][0]['quote_id'])['lines'][0]['description']);
        $this->prices->update(1, $sent['running_costs'][0]['price_entry_id'], ['price_minor' => 11000], self::AMRO);
        self::assertSame(9000, $this->proposals->get(1, $made['id'])['running_costs'][0]['price_minor'], 'what it was priced on');
    }

    public function testNoHourlyRateStopsSendingAndADraftKeepsItsRateUntilMoved(): void
    {
        $this->pdo->exec('DELETE FROM prop_rates');
        $id = $this->draft([]);
        self::assertSame(['no_rate'], array_column($this->proposals->get(1, $id)['problems'], 'code'));
        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 33500, 'note' => 'Typed for now'], self::AMRO);
        $p = $this->proposals->get(1, $id);
        self::assertTrue($p['outdated']['rate']);
        self::assertNull($p['rate_minor']);
        self::assertSame(1005000, $this->proposals->refresh(1, $id)['totals']['net_minor']);

        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 40000], self::AMRO);
        self::assertSame(1005000, $this->proposals->get(1, $id)['totals']['net_minor'], 'the rate it started with');
        self::assertSame(['approved', 'replaced'], array_column($this->rates->history(1, $this->catalogId), 'status'));

        // A new version of an option too, with a person's own hours kept.
        $this->proposals->changeItem(1, $id, $this->options['found'], ['minutes' => 2000, 'adjust_reason' => 'Two brands']);
        $this->catalog->saveDraft(1, $this->options['found'], ['default_minutes' => 2400], self::AMRO);
        $this->catalog->publish(1, $this->options['found'], 'It takes longer', self::AMRO);
        self::assertSame(1, $this->proposals->get(1, $id)['outdated']['versions']);
        $moved = $this->proposals->refresh(1, $id, false, true);
        self::assertSame(2, $moved['items'][0]['version']['version']);
        self::assertSame(2000, $moved['items'][0]['minutes']);
        self::assertTrue($moved['outdated']['rate'], 'the rate was left alone');
        $this->assertField('adjust_reason', fn () => $this->proposals->changeItem(1, $id, $this->options['found'], ['minutes' => 60, 'adjust_reason' => '']));
        self::assertSame('', $this->proposals->changeItem(1, $id, $this->options['found'], ['minutes' => 2400])['items'][0]['adjust_reason'], 'back to the usual hours');
    }

    public function testATemplateAndAnEarlierProposalAreStartingPoints(): void
    {
        $template = $this->catalog->createTemplate(1, $this->catalogId, [
            'name' => ['en' => 'Ordering app', 'ar' => 'تطبيق طلبات'], 'valid_days' => 14, 'terms' => ['en' => 'As agreed', 'ar' => 'كما اتفقنا'],
            'picks' => [['key' => 'driver'], ['key' => 'android', 'minutes' => 420], ['key' => 'web']],
        ], self::AMRO);
        $this->catalog->updateOption(1, $this->options['web'], ['archived' => true]);
        $made = $this->proposals->create(1, self::AMRO, ['template_id' => $template['id'], 'contact_id' => self::BAKERY], ['idempotency_key' => 'k1']);
        $p = $made['proposal'];
        self::assertSame('Ordering app', $p['title']);
        self::assertSame('2026-12-17', $p['valid_until']);
        self::assertEquals(['en' => 'As agreed', 'ar' => 'كما اتفقنا'], $p['terms']);
        self::assertSame(['found', 'order', 'android', 'driver'], array_column($p['items'], 'key'));
        self::assertSame(420, $p['items'][2]['minutes']);
        self::assertSame(['Web app'], $made['skipped'], 'archived since');
        self::assertTrue($this->proposals->create(1, self::AMRO, ['template_id' => $template['id'], 'contact_id' => self::BAKERY], ['idempotency_key' => 'k1'])['repeated']);

        $this->pdo->exec('DELETE FROM prop_option_costs');
        $this->proposals->send(1, $p['id'], self::AMRO, true);
        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 40000], self::AMRO);
        $copy = $this->proposals->create(1, self::AMRO, ['from_proposal_id' => $p['id'], 'title' => 'Ordering app, again'])['proposal'];
        self::assertSame($p['id'], $copy['cloned_from_id']);
        self::assertSame(self::BAKERY, $copy['contact_id']);
        self::assertSame(array_column($p['items'], 'minutes'), array_column($copy['items'], 'minutes'));
        self::assertSame(40000, $copy['rate_minor'], 'today\'s rate');
        self::assertSame('draft', $copy['status']);
    }

    public function testWithAnApprovalRouteItWaitsAndCanGoBackToADraft(): void
    {
        $this->routeTemplate = 5;
        $this->quotes->useApprovals(new class ($this->pdo) implements QuoteApprovals {
            public function __construct(private readonly PDO $pdo)
            {
            }

            public function issue(int $tenantId, ?int $actor, array $quote): int
            {
                // Any route row: the route engine has its own tests.
                $this->pdo->exec("INSERT INTO documents (tenant_id, template_name, title, created_by, created_at) VALUES ({$tenantId}, 'x', 'x', 11, CURRENT_TIMESTAMP)");
                $this->pdo->exec("INSERT INTO document_routes (tenant_id, document_id, title) SELECT {$tenantId}, MAX(id), 'x' FROM documents");

                $route = $this->pdo->query('SELECT MAX(id) FROM document_routes');

                return $route === false ? 0 : (int) $route->fetchColumn();
            }
        });
        $id = $this->draft(['driver']);
        $waiting = $this->proposals->send(1, $id, self::AMRO, true);
        self::assertFalse($waiting['sent']);
        self::assertNull($waiting['token']);
        self::assertSame('waiting_approval', $waiting['proposal']['status']);
        $this->assertCode('waiting_approval', fn () => $this->proposals->send(1, $id, self::AMRO));
        $quotes = array_column($waiting['proposal']['contracts'], 'quote_id');
        try {
            $this->quotes->send(1, $quotes[0], self::AMRO);
            self::fail('only with its proposal');
        } catch (SalesRejectedException $e) {
            self::assertSame('proposal', $e->extra['code'] ?? null);
        }

        // Sent back by an approver: back to the draft, changed and sent again.
        $this->quotes->approve(1, $quotes[0], self::AMRO);
        $this->quotes->rejected(1, $quotes[1]);
        self::assertTrue($this->proposals->get(1, $id)['sent_back']);
        $this->assertCode('sent_back', fn () => $this->proposals->send(1, $id, self::AMRO));
        $draft = $this->proposals->reopen(1, $id, self::AMRO);
        self::assertSame('draft', $draft['status']);
        self::assertSame('cancelled', $this->quotes->get(1, $quotes[0])['status']);

        $again = $this->proposals->send(1, $id, self::AMRO, true)['proposal'];
        self::assertSame($waiting['proposal']['number'], $again['number'], 'it keeps its number');
        foreach (array_column($again['contracts'], 'quote_id') as $quoteId) {
            $this->quotes->approve(1, $quoteId, self::AMRO);
        }
        self::assertTrue($this->proposals->get(1, $id)['ready_to_send']);
        $sent = $this->proposals->send(1, $id, self::AMRO);
        self::assertTrue($sent['sent']);
        self::assertSame('sent', $sent['proposal']['status']);
    }

    public function testItExpiresIsWithdrawnAndCanBeVetoed(): void
    {
        $late = $this->draft([]);
        $this->proposals->send(1, $late, self::AMRO);
        $withdrawn = $this->draft([]);
        $this->proposals->send(1, $withdrawn, self::AMRO);
        self::assertSame('cancelled', $this->proposals->cancel(1, $withdrawn, self::AMRO)['status']);
        self::assertSame('cancelled', $this->proposals->cancel(1, $this->draft([]), self::AMRO)['status'], 'a draft too');
        $this->assertCode('cancelled', fn () => $this->proposals->cancel(1, $withdrawn, self::AMRO));

        $this->now = $this->now->modify('+30 days');
        $row = array_values(array_filter($this->proposals->list(1)['data'], static fn (array $p): bool => $p['id'] === $late))[0];
        self::assertSame('expired', $row['status']);

        $this->hooks->listen(Events::PROPOSALS_PROPOSAL_SENDING, static function (array $data): array {
            throw new HookVetoException('Not during the holidays');
        });
        $vetoed = $this->draft([]);
        $this->assertCode('vetoed', fn () => $this->proposals->send(1, $vetoed, self::AMRO));
        self::assertSame('draft', $this->proposals->get(1, $vetoed)['status']);
    }

    public function testADealGivesItsCustomerAndAnotherWorkspaceSeesNothing(): void
    {
        $pipeline = (new Pipelines($this->db))->list(1)[0];
        $deal = $this->deals->create(1, DealViewer::everyone(self::AMRO), self::AMRO, ['title' => 'Bakery app', 'contact_id' => self::BAKERY, 'pipeline_id' => $pipeline['id']])['deal'];
        $p = $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'deal_id' => $deal['id']])['proposal'];
        self::assertSame(['Bakery app', self::BAKERY, 'Bakery app'], [$p['title'], $p['contact_id'], $p['deal_title']]);
        $this->assertField('contact_id', fn () => $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'deal_id' => $deal['id'], 'contact_id' => 43]));
        $sent = $this->proposals->send(1, $p['id'], self::AMRO)['proposal'];
        self::assertSame($deal['id'], (int) ($this->db->one('SELECT deal_id FROM sales_quotes WHERE id = :id', [':id' => (int) $sent['contracts'][0]['quote_id']])['deal_id'] ?? 0));
        self::assertSame([$p['id']], array_column($this->proposals->list(1, ['deal_id' => $deal['id']])['data'], 'id'));
        self::assertSame(1, $this->proposals->list(1, ['q' => 'prp-0001'])['total']);

        self::assertSame(0, $this->proposals->list(2)['total']);
        foreach ([
            fn () => $this->proposals->get(2, $p['id']),
            fn () => $this->proposals->cancel(2, $p['id'], self::AMRO),
            fn () => $this->proposals->newLink(2, $p['id']),
            fn () => $this->proposals->decide(2, $p['id'], $sent['contracts'][0]['phase_id'], true, 'X', '', null, true),
            fn () => $this->rates->history(2, $this->catalogId),
        ] as $work) {
            try {
                $work();
                self::fail('another workspace\'s proposal');
            } catch (ProposalsRejectedException $e) {
                self::assertSame(404, $e->status);
            }
        }
        $this->assertField('contact_id', fn () => $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'contact_id' => 45]));
    }

    /** @param list<string> $keys */
    private function draft(array $keys): int
    {
        $id = $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'contact_id' => self::BAKERY, 'title' => 'Ordering app'])['proposal']['id'];
        foreach ($keys as $key) {
            $this->proposals->addItem(1, $id, ['option_id' => $this->options[$key]]);
        }
        // The hosting and SMS costs have their own test.
        $this->pdo->exec('DELETE FROM prop_option_costs');

        return $id;
    }

    private function invoice(int $quoteId, string $status): void
    {
        $this->pdo->exec("INSERT INTO acc_invoices (tenant_id, kind, contact_id, issue_date, status, currency, quote_id) VALUES (1, 'sale', 41, '2026-12-03', '{$status}', 'JOD', {$quoteId})");
        $this->pdo->exec("INSERT INTO sales_quote_conversions (tenant_id, quote_id, target, target_id) SELECT 1, {$quoteId}, 'invoice', MAX(id) FROM acc_invoices");
    }

    public function testAProposalsDealTitleIsShownToWhoSeesTheDeal(): void
    {
        TenantContext::setTenantId(1);
        $handler = new ProposalsApiHandler($this->proposals, $this->rates, static fn (int $t, ?int $actor): DealViewer => DealViewer::person((int) $actor, true, false), new ProposalDelivery($this->proposals, 'https://app.example.com/'));
        $title = static function (int $person, int $id) use ($handler): ?string {
            $request = new Request('GET', '/api/proposals/' . $id, [], '');
            $request->user = (object) ['profile_id' => $person];

            return json_decode($handler->show($request, ['id' => (string) $id])->getBody(), true)['data']['deal_title'];
        };
        try {
            $deal = $this->deals->create(1, DealViewer::everyone(), self::AMRO, ['title' => 'Bakery rollout', 'contact_id' => self::OWNER])['deal']['id'];
            $id = $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'deal_id' => $deal, 'title' => 'Ordering app'])['proposal']['id'];
            self::assertSame('Bakery rollout', $title(self::AMRO, $id));
            self::assertNull($title(12, $id));
        } finally {
            TenantContext::reset();
        }
    }

    public function testTheRoutesFromDraftingToAnAcceptedPhase(): void
    {
        TenantContext::setTenantId(1);
        $handler = new ProposalsApiHandler($this->proposals, $this->rates, static fn (int $t, ?int $actor): DealViewer => DealViewer::everyone(), new ProposalDelivery($this->proposals, 'https://app.example.com/'));
        $call = static function (string $method, ?array $body = null, array $params = [], string $query = '') use ($handler): array {
            $request = new Request('POST', '/api/proposals' . $query, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
            $request->user = (object) ['profile_id' => self::AMRO];
            $response = $params === [] ? $handler->{$method}($request) : $handler->{$method}($request, $params);

            return [$response->getStatusCode(), json_decode($response->getBody(), true)];
        };
        try {
            $start = ['catalog_id' => $this->catalogId, 'contact_id' => self::OWNER, 'title' => 'Ordering app', 'idempotency_key' => 'k1'];
            [$status, $made] = $call('create', $start);
            self::assertSame([201, []], [$status, $made['skipped']]);
            [$status, $again] = $call('create', $start);
            self::assertSame([200, $made['data']['id']], [$status, $again['data']['id']], 'the same key answers the same draft');
            $id = ['id' => (string) $made['data']['id']];

            [$status, $added] = $call('addItem', ['option_id' => $this->options['loyalty']], $id);
            self::assertSame([200, ['Loyalty cards', 'Android app']], [$status, $added['added']]);
            $loyalty = $id + ['optionId' => (string) $this->options['loyalty']];
            [$status, $refused] = $call('changeItem', ['minutes' => 300], $loyalty);
            self::assertSame([422, 'adjust_reason'], [$status, $refused['details']['field'] ?? null]);
            self::assertSame(200, $call('changeItem', ['minutes' => 300, 'adjust_reason' => 'Two card designs'], $loyalty)[0]);
            self::assertSame(409, $call('removeItem', null, $id + ['optionId' => (string) $this->options['android']])[0]);
            [$status, $removed] = $call('removeItem', null, $id + ['optionId' => (string) $this->options['android']], '?with_dependents=true');
            self::assertSame([200, ['found']], [$status, array_column($removed['data']['items'], 'key')]);
            self::assertSame(422, $call('refresh', ['rate' => 'yes'], $id)[0]);
            self::assertSame(200, $call('refresh', null, $id)[0]);
            self::assertSame('Bakery app', $call('update', ['title' => 'Bakery app'], $id)[1]['data']['title']);

            [$status, $sent] = $call('send', null, $id);
            self::assertSame([200, true], [$status, $sent['sent']]);
            self::assertStringStartsWith('https://app.example.com/proposal/', $sent['link']);
            [, $link] = $call('newLink', null, $id);
            self::assertNotSame($sent['link'], $link['data']['link']);

            $phase = $id + ['phaseId' => (string) $sent['data']['contracts'][0]['phase_id']];
            self::assertSame(422, $call('decide', ['name' => 'Ibrahim Mansour'], $phase)[0]);
            [$status, $accepted] = $call('decide', ['accepted' => true, 'name' => 'Ibrahim Mansour'], $phase);
            self::assertSame([200, 'accepted'], [$status, $accepted['data']['status']]);
            self::assertSame(409, $call('cancel', null, $id)[0], 'an accepted phase stays');

            [, $list] = $call('list', null, [], '?status=accepted&q=bakery');
            self::assertSame([1, 1], [$list['total'], $list['data'][0]['accepted_count']]);
            [, $rate] = $call('rate', null, ['id' => (string) $this->catalogId]);
            self::assertSame([33500, 1], [$rate['data']['current']['rate_minor'], count($rate['data']['history'])]);
            self::assertSame(201, $call('approveRate', ['rate_minor' => 35000, 'note' => 'From the new year'], ['id' => (string) $this->catalogId])[0]);

            // What the routes answer is what their schemas say.
            $components = ProposalsApiSchemas::components();
            [, $shown] = $call('show', null, $id);
            foreach ([
                'Proposal' => $shown['data'], 'ProposalItem' => $shown['data']['items'][0], 'ProposalContract' => $shown['data']['contracts'][0],
                'ProposalSummary' => $list['data'][0], 'ProposalRate' => $rate['data']['current'],
            ] as $name => $row) {
                self::assertSame([], array_diff(array_keys($row), array_keys($components[$name]['properties'])), $name . ' says every field it answers');
                self::assertSame([], array_diff($components[$name]['required'] ?? [], array_keys($row)), $name . ' answers every field it promises');
            }

            TenantContext::reset();
            TenantContext::setTenantId(2);
            self::assertSame(404, $call('show', null, $id)[0]);
            self::assertSame(404, $call('send', null, $id)[0]);
            self::assertSame(404, $call('rate', null, ['id' => (string) $this->catalogId])[0]);
        } finally {
            TenantContext::reset();
        }
    }

    public function testAPluginDraftsPricesAndSendsAsAPersonWhoMay(): void
    {
        $roles = $this->pdo->query('SELECT MIN(id) FROM roles');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, {$role}, 'active')");
        $granted = ['proposals:write'];
        $host = new HostProposals(
            $this->proposals, $this->db,
            static function (int $profileId, string $permission, int $tenantId) use (&$granted): bool {
                return in_array($permission, $granted, true);
            },
            static fn (int $t, ?int $actor): DealViewer => DealViewer::everyone(), new ProposalDelivery($this->proposals, 'https://app.example.com'), static fn (): int => 1,
        );
        $start = ['catalog_id' => $this->catalogId, 'contact_id' => self::OWNER, 'title' => 'Ordering app'];
        $draft = $host->createDraft(self::AMRO, $start, 'crm:7');
        self::assertSame($draft['id'], $host->createDraft(self::AMRO, $start, 'crm:7')['id']);
        $picked = $host->addItems(self::AMRO, $draft['id'], [['option_id' => $this->options['android']], ['option_id' => $this->options['loyalty']]]);
        self::assertSame(['found', 'android', 'loyalty'], array_column($picked['items'], 'key'));
        self::assertSame('JOD', $host->price($draft['id'])['currency']);
        self::assertSame($picked['totals']['total_minor'], $host->price($draft['id'])['total_minor']);
        self::assertSame(1, $host->list(['contact_id' => self::OWNER])['total']);

        // One that can't be picked leaves the others out too.
        $blank = $host->createDraft(self::AMRO, $start);
        try {
            $host->addItems(self::AMRO, $blank['id'], [['option_id' => $this->options['android']], ['option_id' => 999999]]);
            self::fail('no such option');
        } catch (ProposalsRejected $e) {
            self::assertContains($e->reason, [ProposalsRejected::INVALID, ProposalsRejected::NOT_FOUND]);
        }
        self::assertSame(['found'], array_column($host->get($blank['id'])['items'], 'key'));

        $sent = $host->send(self::AMRO, $draft['id']);
        self::assertTrue($sent['sent']);
        self::assertStringStartsWith('https://app.example.com/proposal/', (string) $sent['link']);

        $granted = [];
        foreach ([self::AMRO, 999] as $person) {
            try {
                $host->createDraft($person, $start);
                self::fail('not allowed');
            } catch (ProposalsRejected $e) {
                self::assertSame(ProposalsRejected::FORBIDDEN, $e->reason);
            }
        }
    }

    private function seedCatalog(): void
    {
        $this->catalogId = $this->catalog->createCatalog(1, ['name' => ['en' => 'Apps', 'ar' => 'التطبيقات'], 'round_to_minor' => 5000], self::AMRO)['id'];
        $launch = $this->catalog->createGroup(1, $this->catalogId, ['key' => 'launch', 'name' => ['en' => 'First launch', 'ar' => 'الإطلاق الأول'], 'is_phase' => true])['id'];
        $extras = $this->catalog->createGroup(1, $this->catalogId, ['key' => 'extras', 'name' => ['en' => 'Extras', 'ar' => 'إضافات']])['id'];
        $delivery = $this->catalog->createGroup(1, $this->catalogId, ['key' => 'delivery', 'name' => ['en' => 'Delivery', 'ar' => 'التوصيل'], 'is_phase' => true])['id'];
        $server = $this->prices->create(1, ['provider' => 'Example Hosting', 'item' => ['en' => 'Server', 'ar' => 'خادم'], 'unit' => 'month', 'price_minor' => 9000, 'currency' => 'JOD', 'source_url' => 'https://example.com/prices', 'checked_on' => '2026-07-01'], self::AMRO)['id'];
        $sms = $this->prices->create(1, ['provider' => 'Example SMS', 'item' => ['en' => 'Text messages', 'ar' => 'رسائل نصية'], 'unit' => 'per_1000', 'currency' => 'JOD'], self::AMRO)['id'];
        foreach ([
            ['found', $launch, 'App foundation', 'أساس التطبيق', 1800, ['feature_key' => 'found', 'always_included' => true]],
            ['order', $launch, 'Online ordering', 'الطلب عبر الإنترنت', 960, ['costs' => [['price_entry_id' => $server, 'quantity' => 1], ['price_entry_id' => $sms, 'quantity' => 2]]]],
            ['android', $launch, 'Android app', 'تطبيق أندرويد', 300, []],
            ['web', $extras, 'Web app', 'تطبيق الويب', 240, ['replaces' => ['android']]],
            ['loyalty', $extras, 'Loyalty cards', 'بطاقات الولاء', 240, ['requires' => ['android']]],
            ['driver', $delivery, 'Driver app foundation', 'أساس تطبيق السائق', 1200, ['feature_key' => 'found', 'requires' => ['order']]],
        ] as [$key, $group, $en, $ar, $minutes, $more]) {
            foreach (['requires', 'replaces'] as $link) {
                $more[$link] = array_map(fn (string|int $k): int => $this->options[$k] ?? 0, $more[$link] ?? []);
            }
            $option = $this->catalog->createOption(1, $this->catalogId, ['key' => $key, 'group_id' => $group, 'name' => ['en' => $en, 'ar' => $ar], 'default_minutes' => $minutes] + $more, self::AMRO);
            $this->options[$key] = $option['id'];
            $this->catalog->publish(1, $option['id'], 'First version', self::AMRO);
        }
        $this->rates->approve(1, $this->catalogId, ['rate_minor' => 33500], self::AMRO);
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
}
