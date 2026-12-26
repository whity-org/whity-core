<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\HeldRun;
use Whity\Core\Agent\ProposalAmounts;
use Whity\Core\Agent\ProposalChecks;
use Whity\Core\Agent\ProposalKind;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Sdk\Http\Response;

/**
 * WHIT-2154: what leaves waits half an hour after its approval when the app asks
 * for that, the person can take it back until then, it goes once at most, and an
 * amount that is unlike the others or doesn't add up is said before the yes.
 */
final class HeldProposalsRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const AMRO   = 101;
    private const EMAD   = 202;

    private PDO $pdo;
    private AgentProposalRepository $proposals;
    private AgentProposalsApiHandler $inbox;
    private bool $mayRun = true;
    private bool $queueWorks = true;
    private ?\Closure $duringSend = null;

    /** @var list<array{id: int, heldRun: bool}> */
    private array $sent = [];
    /** @var list<array{int, int, string}> */
    private array $queued = [];
    /** @var list<string> */
    private array $audited = [];
    /** @var list<int> */
    private array $told = [];

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Clinic', 'clinic')");
        foreach ([self::AMRO => 'Amro Saleh', self::EMAD => 'Emad Nasser'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (5, 1, 'Example Mills'), (6, 1, 'Example Cooling'), (9, 2, 'Example Farm')");
        $this->pdo->exec("INSERT INTO acc_accounts (id, tenant_id, code, name, type) VALUES (1, 1, '4000', 'Sales', 'income')");
        $this->pdo->exec("INSERT INTO acc_tax_codes (id, tenant_id, code, name, direction) VALUES (1, 1, 'S0', 'None', 'sale')");
        $this->invoice(12, 5, 52200);
        SchemaFromMigrations::syncSequences($this->pdo);

        $router = new Router('');
        $routes = [];
        foreach ([
            'invoices:write' => '/api/accounting/invoices/{id:\d+}/send',
            'forms:manage'   => '/api/forms/{id:\d+}',
        ] as $permission => $path) {
            $router->registerUnversioned('POST', $path, function (Request $request, array $params): Response {
                $this->sent[] = ['id' => (int) $params['id'], 'heldRun' => HeldRun::active()];
                if ($this->duringSend !== null) {
                    ($this->duringSend)();
                }

                return Response::json(['data' => ['id' => (int) $params['id']]], 200);
            }, null, null, $permission);
            $routes[] = ['method' => 'POST', 'path' => $path, 'requiredPermission' => $permission, 'schema' => [
                'summary' => 'Send it', 'tags' => ['x'],
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                'request' => ['type' => 'object', 'properties' => ['to' => ['type' => 'string']]],
            ]];
        }
        $deriver = new ToolDeriver($routes, [], $router, static fn (string $m): null => null);

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(fn (): bool => $this->mayRun);
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturn(new McpPrincipal(self::AMRO, self::AMRO, self::TENANT, AgentScopeGrant::AGENT_KIND, ['tools:call'], 'jti-assistant'));
        $audit = $this->createStub(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(function (string $event): void {
            $this->audited[] = $event;
        });

        $this->proposals = new AgentProposalRepository($this->pdo);
        $this->inbox = new AgentProposalsApiHandler(
            $this->proposals,
            new ToolsCallHandler($deriver, $router, $roles, $tokens, proposals: $this->proposals),
            $audit,
            checks: new ProposalChecks(static fn (string $tool): ?string => $deriver->findDeclarationByName($tool)['path'] ?? null, new ProposalAmounts($this->pdo)),
            queueHeld: function (int $tenantId, int $id, string $until): void {
                if (!$this->queueWorks) {
                    throw new \RuntimeException('no queue');
                }
                $this->queued[] = [$tenantId, $id, $until];
            },
            tellNotSent: function (int $tenantId, int $profileId, array $proposal): void {
                $this->told[] = (int) $proposal['id'];
            },
        );
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testAnApprovedLetterWaitsHalfAnHourAndThenGoesOnce(): void
    {
        $id   = $this->propose();
        $card = $this->approve($id, ['hold' => true]);

        self::assertSame([], $this->sent, 'nothing goes at the yes');
        self::assertSame('approved', $card['status']);
        self::assertNull($card['result']);
        self::assertEqualsWithDelta(time() + 1800, strtotime($card['goesAt'] . ' UTC'), 5);
        self::assertSame([[self::TENANT, $id, $card['goesAt']]], $this->queued);
        self::assertSame(['agent.proposal.held'], $this->audited);

        self::assertSame('skipped', $this->inbox->runHeld(self::TENANT, $id, $card['goesAt']), 'a job that comes early sends nothing');
        self::assertSame([], $this->sent);

        $until = $this->timePasses($id);
        self::assertSame('ran', $this->inbox->runHeld(self::TENANT, $id, $until));
        self::assertSame('skipped', $this->inbox->runHeld(self::TENANT, $id, $until), 'the same job again sends nothing');
        self::assertSame([['id' => 12, 'heldRun' => true]], $this->sent);
        self::assertSame(['agent.proposal.held', 'agent.proposal.approved'], $this->audited);
        self::assertNull($this->listed($id)['goesAt']);
        self::assertSame([], $this->told);
        self::assertFalse(HeldRun::active());
    }

    public function testWithoutAskingItGoesAtOnceAsBefore(): void
    {
        $card = $this->approve($this->propose());

        self::assertCount(1, $this->sent);
        self::assertNull($card['goesAt']);
        self::assertSame([], $this->queued);
    }

    public function testAChangeThatStaysInsideNeverWaits(): void
    {
        $id = $this->proposals->create(self::TENANT, 'jti-assistant', self::AMRO, 'post_api_forms_id', ['id' => 3], ['tools:call'], ['forms:manage'], 'Change a form', 300);

        self::assertNull($this->listed($id)['holdSeconds']);
        self::assertSame('change', $this->listed($id)['kind']);
        $this->approve($id, ['hold' => true]);
        self::assertCount(1, $this->sent);
    }

    public function testTakenBackItWaitsForThePersonAgainAndTheOldJobSendsNothing(): void
    {
        $id    = $this->propose();
        $first = $this->approve($id, ['hold' => true, 'arguments' => ['id' => 12, 'to' => 'other@example.com']])['goesAt'];

        self::assertSame(404, $this->inbox->takeBackHeld($this->as(self::EMAD), ['id' => (string) $id])->getStatusCode(), 'only the person who approved it');
        $back = $this->inbox->takeBackHeld($this->as(self::AMRO), ['id' => (string) $id]);
        self::assertSame(200, $back->getStatusCode(), $back->getBody());
        $card = json_decode($back->getBody(), true)['data'];
        self::assertSame(['waiting', null, 'mills@example.com'], [$card['status'], $card['goesAt'], $card['arguments']['to']], 'as the agent asked, not as it was edited');
        self::assertSame(409, $this->inbox->takeBackHeld($this->as(self::AMRO), ['id' => (string) $id])->getStatusCode());

        self::assertSame('skipped', $this->inbox->runHeld(self::TENANT, $id, $first));
        $this->approve($id, ['hold' => true]);
        $this->pdo->exec("UPDATE agent_proposals SET run_after = '2026-01-02 00:00:00' WHERE id = {$id}");
        self::assertSame('skipped', $this->inbox->runHeld(self::TENANT, $id, $first), 'approved again, it has a job of its own');
        self::assertSame([], $this->sent);
    }

    public function testOnceItBeganItCanNotBeTakenBack(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $until = $this->timePasses($id);
        $this->duringSend = function () use ($id): void {
            self::assertSame(409, $this->inbox->takeBackHeld($this->as(self::AMRO), ['id' => (string) $id])->getStatusCode());
        };

        self::assertSame('ran', $this->inbox->runHeld(self::TENANT, $id, $until));
        self::assertSame('approved', $this->listed($id)['status']);
    }

    public function testItGoesWithTheWordsThePersonApproved(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true, 'arguments' => ['id' => 12, 'to' => 'other@example.com']]);
        $this->inbox->runHeld(self::TENANT, $id, $this->timePasses($id));

        self::assertSame('other@example.com', $this->listed($id)['arguments']['to']);
        self::assertNull($this->proposals->find($id, self::TENANT)['held']);
    }

    public function testAPermissionLostMeanwhileStopsItAndThePersonIsTold(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $this->mayRun = false;

        self::assertSame('not_sent', $this->inbox->runHeld(self::TENANT, $id, $this->timePasses($id)));
        self::assertSame([], $this->sent);
        self::assertTrue($this->listed($id)['result']['isError']);
        self::assertSame([$id], $this->told);
    }

    public function testATotalThatStoppedMatchingMeanwhileIsNotSent(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $this->pdo->exec('UPDATE acc_invoice_lines SET total_minor = 5220 WHERE invoice_id = 12');

        self::assertSame('not_sent', $this->inbox->runHeld(self::TENANT, $id, $this->timePasses($id)));
        self::assertSame([], $this->sent);
        self::assertSame([$id], $this->told);
        self::assertSame(['agent.proposal.held', 'agent.proposal.approved'], $this->audited);
    }

    public function testOneThatWasCutOffIsNeverSentAgainAndSaysSo(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $until = $this->timePasses($id);
        self::assertTrue($this->proposals->startHeld($id, self::TENANT));

        self::assertSame('running', $this->inbox->runHeld(self::TENANT, $id, $until), 'it may still be going');
        $this->pdo->exec("UPDATE agent_proposals SET run_started_at = '2026-01-02 00:00:00' WHERE id = {$id}");
        self::assertSame('unknown', $this->inbox->runHeld(self::TENANT, $id, $until));
        self::assertSame([], $this->sent);
        self::assertStringContainsString('may or may not have gone', $this->listed($id)['result']['content'][0]['text']);
        self::assertSame([$id], $this->told);
    }

    public function testAfterADayWithoutAServerItIsNotSentAnyMore(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $until = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
        $this->pdo->prepare('UPDATE agent_proposals SET run_after = ?, decided_at = ? WHERE id = ?')->execute([$until, $until, $id]);
        (new \Whity\Core\Agent\DecidedSecrets($this->pdo))->clear();
        $row = $this->proposals->find($id, self::TENANT);
        self::assertTrue($row['emptied']);
        self::assertNull($row['held']);

        self::assertSame('not_sent', $this->inbox->runHeld(self::TENANT, $id, $until));
        self::assertSame([], $this->sent);
        self::assertSame([$id], $this->told);
    }

    public function testWhenItCanNotBeQueuedNothingIsApproved(): void
    {
        $this->queueWorks = false;
        $id = $this->propose();

        self::assertSame(503, $this->inbox->approve($this->as(self::AMRO, ['hold' => true]), ['id' => (string) $id])->getStatusCode());
        self::assertSame('waiting', $this->listed($id)['status']);
        self::assertSame([], $this->sent);
    }

    public function testATotalThatIsNotItsLinesIsNeverApproved(): void
    {
        $this->pdo->exec('UPDATE acc_invoice_lines SET total_minor = 5220 WHERE invoice_id = 12');
        $id = $this->propose();

        self::assertSame(['total' => '$522.00', 'lines' => '$52.20'], $this->listed($id)['amount']['mismatch']);
        foreach ([[], ['hold' => true]] as $body) {
            $refused = $this->inbox->approve($this->as(self::AMRO, $body), ['id' => (string) $id]);
            self::assertSame(422, $refused->getStatusCode());
            self::assertStringContainsString('total_mismatch', $refused->getBody());
        }
        self::assertSame('waiting', $this->listed($id)['status']);
        self::assertSame([], $this->sent);
    }

    public function testWhatIsUnusualIsSaidInNumbers(): void
    {
        self::assertSame([['code' => 'first_time']], $this->unusualOf(12), 'nothing earlier to compare with, and nobody we know');

        $this->invoice(20, 5, 10000, '-2 months');
        self::assertSame([['code' => 'much_larger', 'times' => 5, 'largest' => '$100.00']], $this->unusualOf(12));

        $this->invoice(21, 6, 26100, '-3 months');
        self::assertSame([], $this->unusualOf(12), 'exactly twice the largest is not more than twice');

        $this->invoice(22, 6, 60000, '-3 months', 'draft');
        $this->invoice(23, 5, 10000, '-2 months', 'issued', 'JOD');
        $this->invoice(24, 5, 200000, '-2 months');
        self::assertSame([['code' => 'much_larger', 'times' => 20, 'largest' => 'JOD 10.000']], $this->unusualOf($this->invoice(25, 5, 200000, 'now', 'issued', 'JOD')), 'each currency by itself');
    }

    public function testAYearAgoIsNoLongerCompared(): void
    {
        $this->invoice(20, 5, 10000, '-13 months');

        self::assertSame([], $this->unusualOf(12));
    }

    public function testAnotherWorkspacesRecordIsNeverRead(): void
    {
        $this->pdo->exec("INSERT INTO acc_invoices (id, tenant_id, kind, number, contact_id, issue_date, status, currency, total_minor) VALUES (90, 2, 'sale', 'INV-SECRET', 9, '2026-11-01', 'issued', 'USD', 100)");

        self::assertNull((new ProposalAmounts($this->pdo))->of(self::TENANT, '/api/accounting/invoices/{id}/send', ['id' => 90]));
    }

    public function testAnUnusualAmountIsNeverApprovedInAGroup(): void
    {
        $id = $this->proposals->create(self::TENANT, 'jti-assistant', self::AMRO, 'post_api_accounting_invoices_id_send', ['id' => 12], ['tools:call'], ['invoices:write'], 'Send it', 300);

        $data = json_decode($this->inbox->bulkApprove($this->as(self::AMRO, ['ids' => [$id]]))->getBody(), true)['data'];
        self::assertSame([['id' => $id, 'reason' => 'open_on_its_own']], $data['refused']);
        self::assertSame([], $this->sent);
    }

    public function testTheKindIsTheServersAndUnknownStaysUnknown(): void
    {
        self::assertSame('letter', ProposalKind::of('/api/v1/accounting/invoices/{id:\d+}/send', 2));
        self::assertSame('order', ProposalKind::of('/api/inventory/purchase-orders/{id:\d+}/submit', 2));
        self::assertSame('message', ProposalKind::of('/api/messages/conversations/{id:\d+}/replies', 1), 'a message that can be undone is still a message');
        self::assertSame('money', ProposalKind::of('/api/payments/intents/{id:\d+}/refunds', 2));
        self::assertSame('change', ProposalKind::of('/api/contacts/{id:\d+}', 1));
        self::assertNull(ProposalKind::of('/api/something/{id:\d+}/publish', 2));
        self::assertNull(ProposalKind::of(null, 1), 'a plugin\'s own tool');
        self::assertFalse(ProposalKind::canWait('money'));
        self::assertFalse(ProposalKind::canWait(null));
    }

    /** @return list<array<string, mixed>> */
    private function unusualOf(int $invoice): array
    {
        return (new ProposalAmounts($this->pdo))->of(self::TENANT, '/api/accounting/invoices/{id:\d+}/send', ['id' => $invoice])['unusual'];
    }

    private function invoice(int $id, int $contact, int $total, string $when = 'now', string $status = 'issued', string $currency = 'USD'): int
    {
        $this->pdo->prepare("INSERT INTO acc_invoices (id, tenant_id, kind, number, contact_id, issue_date, status, currency, total_minor, subtotal_minor) VALUES (?, 1, 'sale', ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, 'INV-' . $id, $contact, gmdate('Y-m-d', strtotime($when)), $status, $currency, $total, $total]);
        $this->pdo->prepare('INSERT INTO acc_invoice_lines (tenant_id, invoice_id, line_no, quantity, tax_code_id, total_minor, account_id) VALUES (1, ?, 1, 1, 1, ?, 1)')->execute([$id, $total]);

        return $id;
    }

    private function propose(): int
    {
        return $this->proposals->create(self::TENANT, 'jti-assistant', self::AMRO, 'post_api_accounting_invoices_id_send', ['id' => 12, 'to' => 'mills@example.com'], ['tools:call'], ['invoices:write'], 'Send an invoice');
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function approve(int $id, array $body = []): array
    {
        $response = $this->inbox->approve($this->as(self::AMRO, $body), ['id' => (string) $id]);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }

    /** The half hour is over; answers when it was to go. */
    private function timePasses(int $id): string
    {
        $until = gmdate('Y-m-d H:i:s', time() - 1);
        $this->pdo->prepare('UPDATE agent_proposals SET run_after = ? WHERE id = ?')->execute([$until, $id]);

        return $until;
    }

    /** @return array<string, mixed> */
    private function listed(int $id): array
    {
        return array_column(json_decode($this->inbox->list($this->as(self::AMRO))->getBody(), true)['data'], null, 'id')[$id];
    }

    /** @param array<string, mixed> $body */
    private function as(int $profileId, array $body = []): Request
    {
        $request       = new Request('POST', '/api/me/agent-proposals', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }
}
