<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Api\MeWaitingApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\ProposalSubjects;
use Whity\Core\Inbox\InboxSourceRegistry;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;

/**
 * WHIT-1641: an approval card says what it acts on. Two proposals that email
 * different invoices read "INV-2026-0002 · $522.00 · Example Bakery" and
 * "INV-2026-0003 · JOD 49.000 · Example Mill", not the same tool summary twice.
 *
 * Real engine: the invoices, bills, payments and contacts are rows in the
 * migrated schema, and the subject is read from them per workspace. The
 * expected lines are written out by hand, not built with the formatter.
 */
final class ProposalSubjectsRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const OTHER  = 2;
    private const AMRO   = 101;
    private const AWSS   = 202;

    /** Tool name => the route it runs, as the ToolDeriver would answer. */
    private const ROUTES = [
        'send_accounting_invoice'   => '/api/accounting/invoices/{id:\d+}/send',
        'issue_accounting_invoice'  => '/api/v1/accounting/invoices/{id:\d+}/issue',
        'post_accounting_bill'      => '/api/accounting/bills/{id:\d+}/post',
        'deposit_accounting_payment' => '/api/accounting/payments/{id:\d+}/deposit',
        'list_accounting_invoices'  => '/api/accounting/invoices',
        'post_api_forms'            => '/api/forms',
    ];

    private PDO $pdo;
    private AgentProposalRepository $proposals;
    private ProposalSubjects $subjects;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Mill', 'mill')");
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES
            (5, 1, 'Example Bakery'), (6, 1, 'Example Mill'), (7, 1, 'Example Farm'), (9, 2, 'Example Clinic')");
        $this->pdo->exec("INSERT INTO acc_invoices (id, tenant_id, kind, number, supplier_number, contact_id, issue_date, due_date, status, currency, total_minor) VALUES
            (12, 1, 'sale', 'INV-2026-0002', NULL, 5, '2026-11-01', '2026-11-30', 'issued', 'USD', 52200),
            (13, 1, 'sale', 'INV-2026-0003', NULL, 6, '2026-11-01', '2026-11-30', 'issued', 'JOD', 49000),
            (14, 1, 'sale', NULL, NULL, 5, '2026-12-01', NULL, 'draft', 'USD', 1000),
            (15, 1, 'purchase', NULL, 'SUP-88', 7, '2026-12-01', NULL, 'draft', 'JPY', 500),
            (21, 2, 'sale', 'INV-SECRET-9', NULL, 9, '2026-11-01', '2026-11-30', 'issued', 'USD', 999900)");
        $this->pdo->exec("INSERT INTO acc_accounts (id, tenant_id, code, name, type) VALUES (1, 1, '1100', 'Cash', 'asset'), (2, 2, '1100', 'Cash', 'asset')");
        $this->pdo->exec("INSERT INTO acc_payments (id, tenant_id, direction, number, contact_id, paid_on, amount_minor, currency, method, account_id) VALUES
            (31, 1, 'in', 'RCV-0007', 6, '2026-12-01', 31200, 'USD', 'cheque', 1),
            (32, 2, 'in', 'RCV-SECRET', 9, '2026-12-01', 100, 'USD', 'cheque', 2)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->proposals = new AgentProposalRepository($this->pdo);
        $this->subjects  = new ProposalSubjects($this->pdo, static fn (string $tool): ?string => self::ROUTES[$tool] ?? null);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** @param array<string, mixed> $arguments */
    private function propose(string $tool, array $arguments, int $tenantId = self::BAKERY, int $profileId = self::AMRO): int
    {
        return $this->proposals->create($tenantId, 'agent:1', $profileId, $tool, $arguments, ['tools:call'], ['invoices:write'], 'Email an issued invoice to its customer');
    }

    /** @return array<int, string> */
    private function subjectsOf(int $tenantId, int $profileId = self::AMRO): array
    {
        return $this->subjects->for($tenantId, $this->proposals->listFor($tenantId, $profileId, null));
    }

    public function testTwoInvoiceRemindersSayWhichInvoiceEachOneSends(): void
    {
        $first  = $this->propose('send_accounting_invoice', ['id' => 12, 'to' => 'billing@example.com', 'lang' => 'en']);
        $second = $this->propose('send_accounting_invoice', ['id' => 13, 'to' => 'mill@example.com', 'lang' => 'ar']);

        $subjects = $this->subjectsOf(self::BAKERY);

        self::assertSame('INV-2026-0002 · $522.00 · Example Bakery', $subjects[$first]);
        self::assertSame('INV-2026-0003 · JOD 49.000 · Example Mill', $subjects[$second], 'the row\'s own currency and its three decimals (CU.1–CU.4)');
    }

    public function testEveryRouteOnTheRecordNamesItAndAVersionedPathToo(): void
    {
        $issue   = $this->propose('issue_accounting_invoice', ['id' => '14']);
        $bill    = $this->propose('post_accounting_bill', ['id' => 15]);
        $payment = $this->propose('deposit_accounting_payment', ['id' => 31]);

        $subjects = $this->subjectsOf(self::BAKERY);

        self::assertSame('$10.00 · Example Bakery', $subjects[$issue], 'a draft has no number yet');
        self::assertSame('SUP-88 · JPY 500 · Example Farm', $subjects[$bill], 'a bill goes by the supplier\'s number; yen has no decimals');
        self::assertSame('RCV-0007 · $312.00 · Example Mill', $subjects[$payment]);
    }

    public function testAnIdFromAnotherWorkspaceNamesNothing(): void
    {
        // An agent in the bakery copies the mill's invoice and payment ids.
        $invoice = $this->propose('send_accounting_invoice', ['id' => 21]);
        $payment = $this->propose('deposit_accounting_payment', ['id' => 32]);

        $subjects = $this->subjectsOf(self::BAKERY);

        self::assertArrayNotHasKey($invoice, $subjects);
        self::assertArrayNotHasKey($payment, $subjects);
        self::assertStringNotContainsString('SECRET', implode("\n", $subjects));
        self::assertStringNotContainsString('Example Clinic', implode("\n", $subjects));

        // The same id, proposed in its own workspace, does name it.
        $own = $this->propose('send_accounting_invoice', ['id' => 21], self::OTHER, self::AWSS);
        self::assertSame('INV-SECRET-9 · $9,999.00 · Example Clinic', $this->subjectsOf(self::OTHER, self::AWSS)[$own]);
    }

    public function testProposalsWithNothingToNameHaveNoSubject(): void
    {
        $form    = $this->propose('post_api_forms', ['name' => 'Leave request']);
        $list    = $this->propose('list_accounting_invoices', ['id' => 12]);
        $missing = $this->propose('send_accounting_invoice', ['id' => 404]);
        $noId    = $this->propose('send_accounting_invoice', []);
        $unknown = $this->propose('a_plugin_tool', ['id' => 12]);

        $subjects = $this->subjectsOf(self::BAKERY);

        foreach ([$form, $list, $missing, $noId, $unknown] as $id) {
            self::assertArrayNotHasKey($id, $subjects);
        }
    }

    public function testTheInboxAndTheWaitingListCarryTheSubject(): void
    {
        $reminder = $this->propose('send_accounting_invoice', ['id' => 12, 'to' => 'billing@example.com', 'lang' => 'en']);
        $form     = $this->propose('post_api_forms', ['name' => 'Leave request']);
        TenantContext::setTenantId(self::BAKERY);

        $deriver   = new ToolDeriver([], [], new Router(''), static fn (string $m): null => null);
        $toolsCall = new ToolsCallHandler($deriver, new Router(''), $this->createStub(RoleChecker::class), $this->createStub(TokenValidator::class), proposals: $this->proposals);
        $inbox     = new AgentProposalsApiHandler($this->proposals, $toolsCall, subjects: $this->subjects);

        $listed = array_column(json_decode($inbox->list($this->as(self::AMRO))->getBody(), true)['data'], null, 'id');
        self::assertSame('INV-2026-0002 · $522.00 · Example Bakery', $listed[$reminder]['subject']);
        self::assertNull($listed[$form]['subject'], 'nothing to name: the card shows its summary as before');

        $declined = json_decode($inbox->decline($this->as(self::AMRO), ['id' => (string) $reminder])->getBody(), true)['data'];
        self::assertSame('INV-2026-0002 · $522.00 · Example Bakery', $declined['subject'], 'the decided card still says what it was');

        $waiting = new MeWaitingApiHandler(new InboxSourceRegistry(), $this->proposals, subjects: $this->subjects);
        $rows = json_decode($waiting->list($this->as(self::AMRO))->getBody(), true)['data'];
        self::assertSame([null], array_map(static fn (array $row): mixed => $row['proposal']['subject'], $rows), 'only the form is still waiting');
    }

    public function testAnotherPersonsListShowsNoneOfTheirSubjects(): void
    {
        $this->propose('send_accounting_invoice', ['id' => 12]);
        TenantContext::setTenantId(self::BAKERY);

        $waiting = new MeWaitingApiHandler(new InboxSourceRegistry(), $this->proposals, subjects: $this->subjects);
        $answer = json_decode($waiting->list($this->as(self::AWSS))->getBody(), true);

        self::assertSame([], $answer['data']);
    }

    private function as(int $profileId): Request
    {
        $request = new Request('GET', '/api/me/agent-proposals', [], '');
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }
}
