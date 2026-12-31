<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Auth\ActiveTenantMembershipGuard;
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
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpCallerScope;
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
    /** @var \Closure(PDO): AgentProposalsApiHandler the approvals, as another server has them */
    private \Closure $inboxOn;
    private bool $checksFail = false;
    private bool $mayRun = true;
    private bool $queueWorks = true;
    private ?\Closure $duringSend = null;
    private ConnectedApps $apps;

    /** @var list<array{id: int, heldRun: bool}> */
    private array $sent = [];
    private ?bool $byAgent = null;
    /** @var list<array{int, int, string}> */
    private array $queued = [];
    /** @var list<string> */
    private array $audited = [];
    /** @var list<array{int, string}> */
    private array $told = [];
    private ?string $out = null;
    /** @var list<string> */
    private array $logged = [];
    /** @var list<string> */
    private array $mayNot = [];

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
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (101, 1, 1, 'active', CURRENT_TIMESTAMP), (202, 1, 1, 'active', CURRENT_TIMESTAMP)");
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
                $this->byAgent = $request->isAgent();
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
        $this->inboxOn = fn (PDO $pdo): AgentProposalsApiHandler => new AgentProposalsApiHandler(
            new AgentProposalRepository($pdo),
            new ToolsCallHandler($deriver, $router, $roles, $tokens, proposals: new AgentProposalRepository($pdo)),
            $audit,
            checks: new ProposalChecks(static fn (string $tool): ?string => $deriver->findDeclarationByName($tool)['path'] ?? null, new ProposalAmounts($pdo), may: fn (int $tenantId, int $profileId, string $permission): bool => !in_array($permission, $this->mayNot, true)),
            queueHeld: function (int $tenantId, int $id, string $until): void {
                if (!$this->queueWorks) {
                    throw new \RuntimeException('no queue');
                }
                $this->queued[] = [$tenantId, $id, $until];
            },
            tellNotSent: function (int $tenantId, int $profileId, array $proposal, string $why): void {
                $this->told[] = [(int) $proposal['id'], $why];
            },
            standing: fn (): ?string => $this->checksFail ? throw new \RuntimeException('the checks broke') : $this->out,
            connectedApps: new ConnectedApps($pdo),
            membership: new ActiveTenantMembershipGuard($pdo),
        );
        $this->inbox = ($this->inboxOn)($this->pdo);
        $this->apps  = new ConnectedApps($this->pdo);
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
            // The person's own request, beside the app's call.
            $taken = McpCallerScope::runAs(null, fn (): Response => $this->inbox->takeBackHeld($this->as(self::AMRO), ['id' => (string) $id]));
            self::assertSame(409, $taken->getStatusCode());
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
        self::assertNull($this->row($id)['held']);
    }

    /** @return array<string, array{\Closure(self): void, string}> */
    public static function whatStopsIt(): array
    {
        return [
            'the person lost the right' => [static function (self $t): void { $t->mayRun = false; }, 'not_allowed'],
            'the person left or is suspended' => [static function (self $t): void { $t->out = 'person_out'; }, 'person_out'],
            'the workspace is closing' => [static function (self $t): void { $t->out = 'workspace_closed'; }, 'workspace_closed'],
            'the total changed' => [static function (self $t): void { $t->pdo->exec('UPDATE acc_invoices SET total_minor = 5220 WHERE id = 12'); }, 'changed'],
            'a line changed' => [static function (self $t): void { $t->pdo->exec("UPDATE acc_invoice_lines SET description = 'Other flour' WHERE invoice_id = 12"); }, 'changed'],
            'it would go to another address' => [static function (self $t): void { $t->pdo->exec("UPDATE contacts SET email = 'else@example.com' WHERE id = 5"); }, 'changed'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('whatStopsIt')]
    public function testWhatMayNotRunAnyMoreWaitsForThePersonAgain(\Closure $meanwhile, string $why): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $until = $this->timePasses($id);
        $meanwhile($this);

        self::assertSame('back', $this->inbox->runHeld(self::TENANT, $id, $until));
        self::assertSame([], $this->sent);
        self::assertSame([[$id, $why]], $this->told);
        self::assertSame(['agent.proposal.held', 'agent.proposal.came_back'], $this->audited);
        $card = $this->listed($id);
        self::assertSame(['waiting', $why, null, null, null], [$card['status'], $card['cameBack'], $card['goesAt'], $card['result'], $card['decidedAt']]);
        self::assertGreaterThan(time() + 86000, strtotime($card['expiresAt'] . ' UTC'), 'with a day at least to decide');
        self::assertNull($this->row($id)['held']);
        self::assertSame('skipped', $this->inbox->runHeld(self::TENANT, $id, $until), 'the same job again sends nothing');
    }

    // WHIT-1892: a person's own app, which asks first and then waits.

    public function testWhatAPersonsOwnAppAskedForGoesAsThatApp(): void
    {
        $id = $this->askedByOwnApp();
        $this->approve($id, ['hold' => true]);

        self::assertSame('ran', $this->inbox->runHeld(self::TENANT, $id, $this->timePasses($id)));
        self::assertCount(1, $this->sent);
        self::assertFalse($this->byAgent, 'the person did it, with their app');
    }

    /** @return array<string, array{\Closure(self): void, string}> */
    public static function whatStopsTheirApp(): array
    {
        return [
            'they removed the app' => [static function (self $t): void { self::assertTrue($t->apps->revoke($t->apps->list(self::TENANT, self::AMRO)[0]['id'], self::TENANT, self::AMRO, self::AMRO)); }, 'agent_off'],
            'the app signed in again and may no longer change anything' => [static function (self $t): void { self::assertTrue($t->apps->admit($t->ownApp(['resources:read'], 20), null, null)); }, 'not_allowed'],
            'they left the workspace' => [static function (self $t): void { $t->pdo->exec('DELETE FROM memberships WHERE profile_id = 101'); }, 'agent_off'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('whatStopsTheirApp')]
    public function testWhatTheirAppMayNoLongerDoDoesNotGoAfterTheWait(\Closure $meanwhile, string $why): void
    {
        $id = $this->askedByOwnApp();
        $this->approve($id, ['hold' => true]);
        $until = $this->timePasses($id);
        $meanwhile($this);

        self::assertSame('back', $this->inbox->runHeld(self::TENANT, $id, $until));
        self::assertSame([], $this->sent);
        self::assertSame([[$id, $why]], $this->told);
    }

    public function testApprovedAgainItGoesAndNoLongerSaysItCameBack(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $this->mayRun = false;
        $this->inbox->runHeld(self::TENANT, $id, $this->timePasses($id));
        $this->mayRun = true;

        $card = $this->approve($id, ['hold' => true]);
        self::assertNull($card['cameBack']);
        self::assertSame('ran', $this->inbox->runHeld(self::TENANT, $id, $this->timePasses($id)));
        self::assertCount(1, $this->sent);
    }

    public function testComingBackBesideTheSameQuestionAskedAgain(): void
    {
        $ask = fn (): int => $this->proposals->create(self::TENANT, 'jti-assistant', self::AMRO, 'post_api_accounting_invoices_id_send', ['id' => 12], ['tools:call'], ['invoices:write'], 'Send an invoice', argumentsHash: 'the-same');
        $id = $ask();
        $this->approve($id, ['hold' => true]);
        $again = $ask();
        self::assertNotSame($id, $again);

        self::assertSame(200, $this->inbox->takeBackHeld($this->as(self::AMRO), ['id' => (string) $id])->getStatusCode());
        self::assertSame(['waiting', 'waiting'], [$this->listed($id)['status'], $this->listed($again)['status']]);
    }

    public function testApprovingWhatWasNotReadIsRefused(): void
    {
        $id   = $this->propose();
        $read = $this->listed($id)['fingerprint'];
        self::assertIsString($read);
        self::assertSame($read, $this->listed($id)['fingerprint'], 'the same as long as nothing changes');
        // Issued or numbered meanwhile: what the person approves is the same.
        $this->pdo->exec("UPDATE acc_invoices SET status = 'paid', updated_at = '2026-01-01 00:00:00' WHERE id = 12");
        self::assertSame($read, $this->listed($id)['fingerprint']);

        $this->pdo->exec('UPDATE acc_invoices SET total_minor = 60000 WHERE id = 12');
        $this->pdo->exec('UPDATE acc_invoice_lines SET unit_price_minor = 60000, total_minor = 60000 WHERE invoice_id = 12');
        foreach ([['fingerprint' => $read], ['fingerprint' => $read, 'hold' => true], ['fingerprint' => ''], ['fingerprint' => 7]] as $body) {
            $refused = $this->inbox->approve($this->as(self::AMRO, $body), ['id' => (string) $id]);
            self::assertSame(409, $refused->getStatusCode());
            self::assertSame(['error' => 'This changed. Read it again.', 'details' => ['code' => 'changed']], json_decode($refused->getBody(), true));
        }
        self::assertSame([], $this->sent);
        self::assertSame('waiting', $this->listed($id)['status']);

        $card = $this->approve($id, ['fingerprint' => $this->listed($id)['fingerprint']]);
        self::assertSame(['state' => 'ran', 'until' => null], $card['outcome']);
        self::assertNull($card['fingerprint']);
        self::assertCount(1, $this->sent);
    }

    public function testTheAnswerSaysWhetherItRanOrIsHeld(): void
    {
        $id   = $this->propose();
        $card = $this->approve($id, ['hold' => true]);
        self::assertSame(['state' => 'held', 'until' => $card['goesAt']], $card['outcome']);
        self::assertArrayNotHasKey('outcome', $this->listed($id));

        $this->mayRun = false;
        $card = $this->approve($this->propose());
        self::assertSame(['state' => 'failed', 'until' => null], $card['outcome']);
    }

    public function testNothingThatMustNotLieAroundIsKept(): void
    {
        $id = $this->proposals->create(self::TENANT, 'jti-assistant', self::AMRO, 'post_api_accounting_invoices_id_send', ['id' => 12, 'to' => 'a@example.com', 'password' => 'first-hidden-value'], ['tools:call'], ['invoices:write'], 'Send an invoice');

        foreach ([['password' => 'a-new-hidden-value'], ['to' => 'data:application/pdf;base64,JVBERi0x'], ['to' => str_repeat('x', 70000)]] as $edit) {
            $refused = $this->inbox->approve($this->as(self::AMRO, ['hold' => true, 'arguments' => $edit + $this->listed($id)['arguments']]), ['id' => (string) $id]);
            self::assertSame(422, $refused->getStatusCode());
            self::assertStringContainsString('can_not_wait', $refused->getBody());
        }

        $this->approve($id, ['hold' => true, 'arguments' => ['to' => 'b@example.com'] + $this->listed($id)['arguments']]);
        $kept = (string) json_encode($this->row($id)['held']);
        self::assertStringContainsString('b@example.com', $kept);
        self::assertStringNotContainsString('hidden-value', $kept);
        self::assertSame('ran', $this->inbox->runHeld(self::TENANT, $id, $this->timePasses($id)));
        $row = $this->row($id);
        self::assertSame(['first-hidden-value', 'b@example.com', null], [$row['arguments']['password'], $row['arguments']['to'], $row['held']], 'it ran with the real one');
    }

    public function testAnApiKeyNeverDecides(): void
    {
        $id = $this->propose();
        foreach (['', '/bulk-approve', '/1/approve', '/1/take-back', '/1/decline'] as $path) {
            self::assertNull(\Whity\Core\ApiKeys\ApiKeyScopes::areaOf('/api/me/agent-proposals' . $path), 'no scope opens it');
        }
        \Whity\Core\ApiKeys\ActiveApiKey::set(new \Whity\Core\ApiKeys\ActiveApiKey(1, self::TENANT, self::AMRO, 'personal', 'A key', [], null));
        try {
            $as = fn (): Request => $this->as(self::AMRO, ['ids' => [$id], 'hold' => false]);
            foreach ([
                $this->inbox->approve($as(), ['id' => (string) $id]), $this->inbox->bulkApprove($as()), $this->inbox->decline($as(), ['id' => (string) $id]),
                $this->inbox->takeBackHeld($as(), ['id' => (string) $id]), $this->inbox->takeBack($as(), ['id' => (string) $id]),
            ] as $answer) {
                self::assertSame(403, $answer->getStatusCode());
                self::assertStringContainsString('person_only', $answer->getBody());
            }
        } finally {
            \Whity\Core\ApiKeys\ActiveApiKey::reset();
        }
        self::assertSame('waiting', $this->listed($id)['status']);
        self::assertSame([], $this->sent);
    }

    public function testDecidingIsNeverAToolOfAnAiApp(): void
    {
        $router = new Router('');
        $routes = [];
        foreach (['/api/me/agent-proposals/{id:\d+}/approve', '/api/me/agent-proposals/{id:\d+}/take-back', '/api/me/agent-proposals/bulk-approve'] as $path) {
            $routes[] = ['method' => 'POST', 'path' => $path, 'requiredPermission' => null, 'schema' => ['summary' => 'Decide', 'tags' => ['me']]];
        }
        $deriver = new ToolDeriver($routes, [], $router, static fn (string $m): null => null);
        foreach (['post_api_me_agent_proposals_id_approve', 'post_api_me_agent_proposals_id_take_back', 'post_api_me_agent_proposals_bulk_approve'] as $tool) {
            self::assertFalse($deriver->isExposed($tool));
        }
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
        self::assertSame("We don't know if it was done. Check before you do it again.", $this->listed($id)['result']['content'][0]['text']);
        self::assertSame(['state' => 'failed', 'until' => null, 'reason' => 'unknown'], $this->listed($id)['outcome'], 'a code, so no app compares the words');
        self::assertSame([[$id, 'unknown']], $this->told);
        self::assertSame('skipped', $this->inbox->runHeld(self::TENANT, $id, $until), 'never retried');
    }

    public function testAfterADayWithoutAServerItIsNotSentAnyMore(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $until = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
        $this->pdo->prepare('UPDATE agent_proposals SET run_after = ?, decided_at = ? WHERE id = ?')->execute([$until, $until, $id]);
        (new \Whity\Core\Agent\DecidedSecrets($this->pdo))->clear();
        $row = $this->row($id);
        self::assertTrue($row['emptied']);
        self::assertNull($row['held']);

        self::assertSame('not_sent', $this->inbox->runHeld(self::TENANT, $id, $until));
        self::assertSame([], $this->sent);
        self::assertSame([[$id, 'too_late']], $this->told);
        self::assertSame('too_late', $this->listed($id)['outcome']['reason'] ?? null);
    }

    public function testApprovedWithNothingQueuedItIsFoundAndGoesOnce(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        self::assertSame(['queued' => 0, 'more' => false], $this->lookAgain(), 'it still waits');
        $this->late($id, 300);
        self::assertSame(['queued' => 0, 'more' => false], $this->lookAgain(), 'its own job may still be on it');
        $this->late($id, 601);

        self::assertSame(['queued' => 1, 'more' => false], $this->lookAgain());
        self::assertSame(['queued' => 0, 'more' => false], $this->lookAgain(), 'one job for each in ten minutes');
        self::assertSame([], $this->sent, 'looking sends nothing by itself');
        $this->work();

        self::assertSame([['id' => 12, 'heldRun' => true]], $this->sent);
        self::assertSame(['agent.proposal.held', 'agent.proposal.approved'], $this->audited);
        self::assertSame([], $this->told);
        $this->pdo->exec('DELETE FROM jobs');
        self::assertSame(['queued' => 0, 'more' => false], $this->lookAgain(), 'it has its outcome');
    }

    public function testItsOwnJobAndTheOneQueuedAgainSendItOnce(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $until = $this->late($id, 700);
        \Whity\Core\Agent\HeldProposalJob::schedule($this->queue(), self::TENANT, $id, $until, 0);
        self::assertSame(1, $this->lookAgain()['queued']);
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM jobs WHERE name = 'core.agents.held_proposal'"));
        $this->work();

        self::assertCount(1, $this->sent);
        self::assertSame([], $this->told);
    }

    /** Two servers at the same moment, each with its own connection: the second waits for the row and then finds it taken. */
    public function testTwoServersAtTheSameMomentSendItOnce(): void
    {
        $dsn = $_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN') ?: null;
        if (!is_string($dsn)) {
            self::markTestSkipped('Two connections to one PostgreSQL are needed.');
        }
        $database = $this->scalar('SELECT current_database()');
        $schema   = $this->scalar('SELECT current_schema()');
        $other = new PDO(
            preg_match('/\bdbname=/i', $dsn) === 1 ? (string) preg_replace('/\bdbname=[^;]*/i', 'dbname=' . $database, $dsn) : rtrim($dsn, ';') . ';dbname=' . $database,
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity'),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        $other->exec('SET search_path TO "' . $schema . '", public');
        $second = ($this->inboxOn)($other);
        $id     = $this->propose();
        $this->approve($id, ['hold' => true]);
        $until = $this->late($id, 700);

        // The first has claimed it and not said so yet; the second reads it as free and tries too.
        $this->pdo->beginTransaction();
        $other->exec("SET lock_timeout = '300ms'");
        $this->duringSend = function () use ($second, $id, $until): void {
            try {
                $second->runHeld(self::TENANT, $id, $until);
                self::fail('The second one has to wait for the first.');
            } catch (\PDOException $e) {
                self::assertSame('55P03', $e->getCode(), 'it waits for the row');
            }
        };
        self::assertSame('ran', $this->inbox->runHeld(self::TENANT, $id, $until));
        $this->pdo->commit();
        $other->exec('SET lock_timeout = 0');

        self::assertSame('skipped', $second->runHeld(self::TENANT, $id, $until));
        self::assertCount(1, $this->sent);
        self::assertSame([], $this->told);
    }

    public function testBegunAndCutOffWithItsJobGoneItSaysSoAndIsNotSentAgain(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $this->late($id, 700);
        self::assertTrue($this->proposals->startHeld($id, self::TENANT));
        self::assertSame(0, $this->lookAgain()['queued'], 'it may still be going');
        $this->pdo->prepare('UPDATE agent_proposals SET run_started_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 601), $id]);

        self::assertSame(1, $this->lookAgain()['queued']);
        $this->work();
        self::assertSame([], $this->sent);
        self::assertSame([[$id, 'unknown']], $this->told);
        self::assertSame(AgentProposalsApiHandler::UNKNOWN_WORDS, $this->listed($id)['result']['content'][0]['text']);
    }

    public function testLeftBehindForMoreThanTwelveHoursItGoesBackToThePerson(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $this->late($id, AgentProposalsApiHandler::HELD_TOO_LATE_SECONDS + 60);

        self::assertSame(1, $this->lookAgain()['queued']);
        $this->work();
        self::assertSame([], $this->sent);
        self::assertSame([[$id, 'too_late']], $this->told);
        self::assertSame(['waiting', 'too_late'], [$this->listed($id)['status'], $this->listed($id)['cameBack']]);
    }

    public function testOneRoundTakesALimitedNumberAndSaysThatMoreWait(): void
    {
        $limit = \Whity\Core\Agent\HeldProposalSweepJob::LIMIT;
        for ($i = 0; $i <= $limit; $i++) {
            $id = $this->proposals->create(self::TENANT, 'jti-assistant', self::AMRO, 'post_api_accounting_invoices_id_send', ['id' => 1000 + $i], ['tools:call'], ['invoices:write'], 'Send an invoice');
            $until = gmdate('Y-m-d H:i:s', time() - 700 - $i);
            self::assertTrue($this->proposals->decide($id, self::TENANT, self::AMRO, 'approved', held: ['until' => $until, 'with' => []]));
        }
        self::assertSame($id, $this->proposals->leftBehind(600, 1)[0]['id'], 'the oldest first');

        self::assertSame(['queued' => $limit, 'more' => true], $this->lookAgain());
        self::assertStringContainsString('the rest wait for the next', implode("\n", $this->logged));
    }

    public function testAnErrorInTheChecksSendsItBackBecauseNothingRan(): void
    {
        $id = $this->propose();
        $this->approve($id, ['hold' => true]);
        $until = $this->timePasses($id);
        $this->checksFail = true;

        self::assertSame('back', $this->inbox->runHeld(self::TENANT, $id, $until));
        self::assertSame([], $this->sent);
        self::assertSame([[$id, 'not_checked']], $this->told);
        self::assertSame(['waiting', 'not_checked'], [$this->listed($id)['status'], $this->listed($id)['cameBack']]);
    }

    public function testWhenWhatItActsOnCanNotBeReadNothingIsApproved(): void
    {
        $id = $this->propose();
        $this->pdo->exec('ALTER TABLE acc_invoice_lines RENAME TO acc_invoice_lines_away');

        self::assertSame([503, 'could_not_read'], self::refusal($this->inbox->approve($this->as(self::AMRO, ['hold' => true]), ['id' => (string) $id])));
        $this->pdo->exec('ALTER TABLE acc_invoice_lines_away RENAME TO acc_invoice_lines');
        self::assertSame('waiting', $this->listed($id)['status']);
        self::assertSame([], $this->queued);
    }

    public function testWhenItCanNotBeQueuedNothingIsApproved(): void
    {
        $this->queueWorks = false;
        $id = $this->propose();

        self::assertSame([503, 'could_not_queue'], self::refusal($this->inbox->approve($this->as(self::AMRO, ['hold' => true]), ['id' => (string) $id])));
        self::assertSame('waiting', $this->listed($id)['status']);
        self::assertSame([], $this->sent);
    }

    public function testATotalThatIsNotItsLinesIsNeverApproved(): void
    {
        $this->pdo->exec('UPDATE acc_invoice_lines SET unit_price_minor = 5220 WHERE invoice_id = 12');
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
        $this->invoice(20, 6, 10000, '-2 months');
        $this->invoice(21, 6, 9000, '-3 months');
        self::assertSame([], $this->unusualOf(12), 'two earlier ones are too few to be unlike');

        $this->invoice(22, 6, 8000, '-4 months');
        self::assertSame([['code' => 'first_time'], ['code' => 'much_larger', 'times' => 5, 'largest' => '$100.00']], $this->unusualOf(12));

        $this->invoice(23, 5, 26100, '-3 months');
        self::assertSame([], $this->unusualOf(12), 'exactly twice the largest is not more than twice, and the contact is known');

        $this->invoice(24, 6, 60000, '-3 months', 'draft');
        foreach ([25, 26] as $id) {
            $this->invoice($id, 5, 10000, '-2 months', 'issued', 'JOD');
        }
        $dinars = $this->invoice(27, 5, 200000, 'now', 'issued', 'JOD');
        self::assertSame([], $this->unusualOf($dinars), 'enough in dollars is not enough in dinars');
        $this->invoice(28, 5, 10000, '-2 months', 'issued', 'JOD');
        self::assertSame([['code' => 'much_larger', 'times' => 20, 'largest' => 'JOD 10.000']], $this->unusualOf($dinars), 'each currency by itself');
    }

    public function testHowItComparesIsOnlyForSomebodyWhoMayReadTheOthers(): void
    {
        foreach ([20, 21, 22] as $id) {
            $this->invoice($id, 6, 10000, '-2 months');
        }
        $id = $this->propose();
        self::assertCount(2, $this->listed($id)['amount']['unusual']);

        $this->mayNot = ['invoices:read'];
        self::assertSame(['text' => '$522.00', 'contact' => 'Example Mills', 'unusual' => [], 'mismatch' => null], $this->listed($id)['amount']);
        self::assertSame([], (new ProposalAmounts($this->pdo))->of(self::TENANT, '/api/accounting/invoices/{id}/send', ['id' => 12])['unusual'] ?? null, 'nothing when nobody says who reads it');
    }

    public function testAYearAgoIsNoLongerCompared(): void
    {
        foreach ([20, 21, 22] as $id) {
            $this->invoice($id, 5, 10000, '-13 months');
        }

        self::assertSame([], $this->unusualOf(12));
    }

    public function testAnotherWorkspacesRecordIsNeverRead(): void
    {
        $this->pdo->exec("INSERT INTO acc_invoices (id, tenant_id, kind, number, contact_id, issue_date, status, currency, total_minor) VALUES (90, 2, 'sale', 'INV-SECRET', 9, '2026-11-01', 'issued', 'USD', 100)");

        self::assertNull((new ProposalAmounts($this->pdo))->of(self::TENANT, '/api/accounting/invoices/{id}/send', ['id' => 90]));
    }

    public function testAnUnusualAmountIsNeverApprovedInAGroup(): void
    {
        foreach ([20, 21, 22] as $earlier) {
            $this->invoice($earlier, 6, 10000, '-2 months');
        }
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
        return (new ProposalAmounts($this->pdo))->of(self::TENANT, '/api/accounting/invoices/{id:\d+}/send', ['id' => $invoice], static fn (): bool => true)['unusual'] ?? [];
    }

    private function invoice(int $id, int $contact, int $total, string $when = 'now', string $status = 'issued', string $currency = 'USD'): int
    {
        $this->pdo->prepare("INSERT INTO acc_invoices (id, tenant_id, kind, number, contact_id, issue_date, status, currency, total_minor, subtotal_minor) VALUES (?, 1, 'sale', ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, 'INV-' . $id, $contact, gmdate('Y-m-d', (int) strtotime($when)), $status, $currency, $total, $total]);
        $this->pdo->prepare('INSERT INTO acc_invoice_lines (tenant_id, invoice_id, line_no, quantity, unit_price_minor, tax_code_id, total_minor, account_id) VALUES (1, ?, 1, 1, ?, 1, ?, 1)')->execute([$id, $total, $total]);

        return $id;
    }

    /** @param list<string> $scope */
    private function ownApp(array $scope, int $issued = 0): McpPrincipal
    {
        return new McpPrincipal(self::AMRO, self::AMRO, self::TENANT, 'oauth', $scope, 'oauth:token-' . $issued, clientId: 'claude', issuedAt: time() + $issued);
    }

    private function askedByOwnApp(): int
    {
        $app = $this->ownApp(['tools:call']);
        self::assertTrue($this->apps->admit($app, null, null));

        return $this->proposals->create(self::TENANT, ConnectedApps::askerOf($app), self::AMRO, 'post_api_accounting_invoices_id_send', ['id' => 12, 'to' => 'mills@example.com'], ['tools:call'], ['invoices:write'], 'Send an invoice', principalKind: 'oauth');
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

    /** It was to go so long ago; answers when. */
    private function late(int $id, int $seconds): string
    {
        $until = gmdate('Y-m-d H:i:s', time() - $seconds);
        $this->pdo->prepare('UPDATE agent_proposals SET run_after = ? WHERE id = ?')->execute([$until, $id]);

        return $until;
    }

    private function scalar(string $sql): string
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (string) $stmt->fetchColumn();
    }

    private function queue(): \Whity\Core\Queue\QueueService
    {
        return new \Whity\Core\Queue\QueueService(new \Whity\Core\Queue\JobRepository($this->pdo));
    }

    /** @return array{queued: int, more: bool} */
    private function lookAgain(): array
    {
        $logger = $this->createStub(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $line): void {
            $this->logged[] = $line;
        });

        return (new \Whity\Core\Agent\HeldProposalSweepJob(fn (): AgentProposalRepository => $this->proposals, $this->queue(), $logger))->handle([]);
    }

    /** The worker does everything that is queued. */
    private function work(): void
    {
        $registry = new \Whity\Core\Queue\JobRegistry();
        $registry->register(\Whity\Core\Agent\HeldProposalJob::NAME, new \Whity\Core\Agent\HeldProposalJob($this->inbox->runHeld(...), $this->queue()), false);
        $runner = new \Whity\Core\Queue\JobRunner(new \Whity\Core\Queue\JobRepository($this->pdo), $registry);
        while ($runner->processNext()) {
            // the next one
        }
        TenantContext::setTenantId(self::TENANT);
    }

    /** The half hour is over; answers when it was to go. */
    private function timePasses(int $id): string
    {
        $until = gmdate('Y-m-d H:i:s', time() - 1);
        $this->pdo->prepare('UPDATE agent_proposals SET run_after = ? WHERE id = ?')->execute([$until, $id]);

        return $until;
    }

    /** @return array<string, mixed> as it is stored */
    private function row(int $id): array
    {
        return $this->proposals->find($id, self::TENANT) ?? self::fail('No such proposal');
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

    /**
     * Its status and the fixed code a screen words in the reader's language.
     *
     * @return array{int, ?string}
     */
    private static function refusal(\Whity\Core\Response $answer): array
    {
        return [$answer->getStatusCode(), json_decode($answer->getBody(), true)['details']['code'] ?? null];
    }
}
