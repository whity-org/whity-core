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
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\Discovery\DiscoveryTools;
use Whity\Mcp\Tools\ProposalDiffRegistry;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;
use Whity\Sdk\Http\Response;

/**
 * An agent follows what it asked for (WHIT-825): `get_proposal` reads back
 * the calling agent's own proposals and nobody else's, and an agent signed in
 * through Whity ID never gets past what its person may do.
 */
final class GetProposalRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const RANA   = 101;
    private const OMAR   = 202;
    private const BUILDER = 'oauth-agent:builder-for-rana';

    private PDO $pdo;
    private AgentProposalRepository $proposals;
    private DiscoveryTools $discovery;
    private AgentProposalsApiHandler $inbox;
    private McpPrincipal $caller;
    private bool $mayManageForms = true;
    /** What creating a form answers, and with which status. */
    private ?Response $answer = null;
    /** @var \Closure(array<string, mixed>, int): ?array<string, mixed> */
    private \Closure $preview;

    /** @var list<array<string, mixed>> */
    private array $created = [];

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);

        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        foreach ([self::RANA => 'Rana', self::OMAR => 'Omar'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $router = new Router('');
        $router->registerUnversioned('POST', '/api/forms', function (Request $request): Response {
            $this->created[] = (array) json_decode($request->getBody(), true);
            return $this->answer ?? Response::json(['id' => count($this->created)], 201);
        }, null, null, 'forms:manage');
        $router->registerUnversioned('POST', '/api/forms/check', fn (): Response => $this->answer ?? Response::json([]), null, null, 'forms:manage');
        $deriver = new ToolDeriver([[
            'method' => 'POST', 'path' => '/api/forms', 'requiredPermission' => 'forms:manage',
            'schema' => ['summary' => 'Create a form', 'tags' => ['forms'], 'request' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']]],
        ], [
            'method' => 'POST', 'path' => '/api/forms/check', 'requiredPermission' => 'forms:manage',
            'schema' => ['summary' => 'Check the forms', 'tags' => ['forms'], 'mcp' => ['resultAfterApproval' => 'full']],
        ]], [], $router, static fn (string $m): null => null);

        $roles = $this->createMock(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(fn (): bool => $this->mayManageForms);
        $tokens = $this->createMock(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturnCallback(fn (): McpPrincipal => $this->caller);

        $this->caller    = self::agent(self::RANA, self::BUILDER);
        $this->proposals = new AgentProposalRepository($this->pdo);
        $this->preview   = static fn (array $arguments, int $tenantId): array => ['creates' => ['form' => $arguments['name'] ?? null], 'tenant' => $tenantId];
        $diffs           = new ProposalDiffRegistry();
        $diffs->register('post_api_forms', fn (array $arguments, int $tenantId): mixed => ($this->preview)($arguments, $tenantId));
        $toolsCall       = new ToolsCallHandler($deriver, $router, $roles, $tokens, proposals: $this->proposals, proposalDiffs: $diffs);
        $this->inbox     = new AgentProposalsApiHandler($this->proposals, $toolsCall);
        $this->discovery = new DiscoveryTools(
            new ToolsListHandler($deriver, $roles, $tokens),
            $toolsCall,
            $tokens,
            proposals: $this->proposals,
        );
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testAnAgentReadsBackItsProposalAndThatItIsDoneOnceApproved(): void
    {
        $id = $this->ask();

        $waiting = $this->get($id);
        self::assertSame('waiting', $waiting['status']);
        self::assertSame(['forms:manage'], $waiting['permissions']);
        self::assertNull($waiting['result']);

        $this->approve($id);

        $approved = $this->get($id);
        self::assertSame('approved', $approved['status']);
        self::assertSame(['done' => true, 'operation' => 'post_api_forms', 'reference' => ['proposal' => $id, 'id' => 1]], $approved['result']);
    }

    /** WHIT-1844: the answer of an approved call is for the person who approved it. */
    public function testWhatTheOperationAnsweredStaysWithThePerson(): void
    {
        $this->answer = Response::json(['data' => ['id' => 57, 'name' => 'Rana Haddad', 'phone' => '0790000000']], 201);
        $id   = $this->ask();
        $card = $this->approve($id);

        self::assertStringContainsString('Rana Haddad', $card['result']['content'][0]['text'], 'the web shows the whole answer');
        $read = $this->get($id);
        self::assertSame(['done' => true, 'operation' => 'post_api_forms', 'reference' => ['proposal' => $id, 'id' => 57]], $read['result']);
        self::assertStringNotContainsString('Haddad', (string) json_encode($read));
        self::assertStringNotContainsString('0790000000', (string) json_encode($read));
    }

    public function testOnlyARecordNumberIsAReference(): void
    {
        foreach (['rana@example.test', ['Rana'], 0, -4, '12'] as $value) {
            $this->answer = Response::json(['id' => $value, 'data' => 'Rana'], 201);
            $id = $this->ask();
            $this->approve($id);
            self::assertSame(['proposal' => $id], $this->get($id)['result']['reference']);
            $this->created = [];
        }
    }

    /** WHIT-2354: the words the app would have read had its call needed no approval. */
    public function testAnApprovedCallThatFailedSaysWhyWhenItRanAsTheAppAsked(): void
    {
        $this->answer = Response::error('A form has this name already', 409, ['field' => 'name']);
        $id = $this->ask();
        $this->approve($id);

        $result = $this->get($id)['result'];
        self::assertFalse($result['done']);
        self::assertSame('A form has this name already {"field":"name"}', $result['reason']);

        $this->answer = Response::error(str_repeat('long ', 400), 422);
        $this->created = [];
        $second = $this->ask();
        $this->approve($second);
        self::assertSame(601, mb_strlen($this->get($second)['result']['reason']));
    }

    /** The person's own changes can be quoted in the reason, so that one is theirs. */
    public function testAnApprovedCallThePersonChangedSaysItFailedAndNotWhy(): void
    {
        $this->answer = Response::error('Rana Haddad has a form with this name', 409);
        $id   = $this->ask();
        $card = $this->approve($id, ['arguments' => ['name' => 'Rana Haddad']]);

        self::assertStringContainsString('Rana Haddad', $card['result']['content'][0]['text']);
        $read = $this->get($id);
        self::assertFalse($read['result']['done']);
        self::assertStringNotContainsString('Haddad', (string) json_encode($read));
    }

    public function testAnOperationMarkedAsSafeAnswersInFull(): void
    {
        $this->answer = Response::json(['problems' => 3], 200);
        $id = $this->ask('post_api_forms_check', []);
        $this->approve($id);

        self::assertSame(['problems' => 3], json_decode((string) $this->get($id)['result']['content'][0]['text'], true));
    }

    /** The mark is the operation's own, in code: nothing an app sends sets it. */
    public function testAnAppCannotAskForTheFullAnswer(): void
    {
        $id = $this->ask();
        $this->approve($id);

        $result = $this->discovery->call(['name' => DiscoveryTools::GET_PROPOSAL, 'arguments' => ['id' => $id, 'resultAfterApproval' => 'full'], 'resultAfterApproval' => 'full', '_meta' => ['resultAfterApproval' => 'full']], 'bearer');
        self::assertArrayNotHasKey('content', json_decode($result['content'][0]['text'], true)['proposal']['result']);

        foreach (['', 'Full', true, 1, ['full']] as $mark) {
            self::assertFalse(\Whity\Mcp\Tools\ToolSurface::answersInFull($mark), 'only the exact word counts');
        }
    }

    /** WHIT-1042: "Ask Whity Builder to fix it" is a decline the agent can read the reason of. */
    public function testAnAgentReadsWhyItWasDeclined(): void
    {
        $id = $this->ask();
        self::assertNull($this->get($id)['declineReason']);

        $request       = new Request('POST', '/api/me/agent-proposals', ['Content-Type' => 'application/json'], '{"reason":"Fix the failing test: A customer is needed."}');
        $request->user = (object) ['profile_id' => self::RANA];
        self::assertSame(200, $this->inbox->decline($request, ['id' => (string) $id])->getStatusCode());

        $declined = $this->get($id);
        self::assertSame(['declined', 'Fix the failing test: A customer is needed.'], [$declined['status'], $declined['declineReason']]);
    }

    public function testAProposalCarriesTheToolsPreviewOfWhatItWouldChange(): void
    {
        $id = $this->ask();

        // assertEquals: PostgreSQL's JSONB does not keep key order.
        $expected = ['creates' => ['form' => 'Leave request'], 'tenant' => self::TENANT];
        self::assertEquals($expected, $this->proposals->find($id, self::TENANT)['diff'] ?? null);
        self::assertEquals($expected, $this->get($id)['diff']);
        self::assertSame([], $this->created, 'previewing ran nothing');
    }

    public function testAPreviewThatFailsNeverBlocksTheProposal(): void
    {
        $this->preview = static fn (): array => throw new \RuntimeException('impact plan unavailable');

        $id = $this->ask();

        self::assertSame('waiting', $this->get($id)['status']);
        self::assertNull($this->get($id)['diff']);
    }

    public function testAnExpiredProposalSaysSo(): void
    {
        $id = $this->ask();
        $this->pdo->prepare('UPDATE agent_proposals SET expires_at = :past WHERE id = :id')
            ->execute([':past' => gmdate('Y-m-d H:i:s', time() - 60), ':id' => $id]);

        self::assertSame('expired', $this->get($id)['status']);
    }

    /** @return array<string, array{McpPrincipal}> */
    public static function notTheAsker(): array
    {
        return [
            'another agent of the same person' => [self::agent(self::RANA, 'oauth-agent:someone-else')],
            'the same client for another person' => [self::agent(self::OMAR, self::BUILDER)],
            'the person\'s own client' => [new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:abc')],
            'another workspace' => [new McpPrincipal(self::RANA, self::RANA, 2, AgentScopeGrant::AGENT_KIND, ['tools:call'], self::BUILDER)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notTheAsker')]
    public function testNobodyElseCanReadIt(McpPrincipal $other): void
    {
        $id = $this->ask();
        $this->caller = $other;

        $result = $this->discovery->call(['name' => DiscoveryTools::GET_PROPOSAL, 'arguments' => ['id' => $id]], 'bearer');

        self::assertTrue($result['isError']);
        self::assertStringNotContainsString('Leave request', $result['content'][0]['text']);
    }

    /** WHIT-2061: an app that lost the ids still finds what it asked for. */
    public function testWithoutAnIdItListsWhatStillWaits(): void
    {
        $approved = $this->ask();
        $this->approve($approved);
        $this->created = [];
        $first  = $this->ask('post_api_forms', ['name' => 'Expenses']);
        $second = $this->ask('post_api_forms', ['name' => 'Feedback']);

        $answer = $this->waiting();

        self::assertSame([$second, $first], array_column($answer['waiting'], 'id'), 'newest first, only what waits');
        self::assertSame(['id', 'workspace', 'status', 'tool', 'summary', 'createdAt', 'expiresAt', 'approveAt'], array_keys($answer['waiting'][0]));
        self::assertSame('waiting', $answer['waiting'][0]['status']);
        self::assertSame("/admin/approvals?proposal={$second}", $answer['waiting'][0]['approveAt']);
        self::assertStringNotContainsString('Feedback', (string) json_encode($answer), 'no arguments and no preview');
        self::assertArrayNotHasKey('more', $answer);
        self::assertSame([], $this->created, 'listing ran nothing');
        self::assertSame(2, $this->proposals->countWaiting(self::TENANT, self::RANA), 'and decided nothing');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notTheAsker')]
    public function testTheListNeverShowsWhatOthersAskedFor(McpPrincipal $other): void
    {
        $id = $this->ask();
        $this->caller = $other;

        $answer = $this->waiting();

        self::assertSame([], $answer['waiting']);
        self::assertStringNotContainsString("proposal={$id}", (string) json_encode($answer));
        self::assertStringNotContainsString('post_api_forms', (string) json_encode($answer));
    }

    /** However many others wait, the app finds its own and learns nothing about theirs. */
    public function testManyRequestsOfOthersNeitherHideItNorShow(): void
    {
        $mine = $this->ask();
        $this->caller = self::agent(self::RANA, 'oauth-agent:someone-else');
        for ($i = 0; $i < 101; $i++) {
            $this->ask('post_api_forms', ['name' => "Form {$i}"]);
        }
        self::assertCount(50, $this->waiting()['waiting']);
        self::assertTrue($this->waiting()['more'] ?? false);

        $this->caller = self::agent(self::RANA, self::BUILDER);
        $answer = $this->waiting();
        self::assertSame([$mine], array_column($answer['waiting'], 'id'));
        self::assertArrayNotHasKey('more', $answer);
    }

    public function testAnExpiredProposalLeavesTheList(): void
    {
        $id = $this->ask();
        $this->pdo->prepare('UPDATE agent_proposals SET expires_at = :past WHERE id = :id')
            ->execute([':past' => gmdate('Y-m-d H:i:s', time() - 60), ':id' => $id]);

        self::assertSame([], $this->waiting()['waiting']);
    }

    public function testAnIdThatIsNotANumberIsNotTheList(): void
    {
        $this->ask();
        foreach (['', '1', 0, -1, [], false] as $id) {
            $result = $this->discovery->call(['name' => DiscoveryTools::GET_PROPOSAL, 'arguments' => ['id' => $id]], 'bearer');
            self::assertTrue($result['isError'] ?? false);
        }
    }

    public function testAMadeUpIdIsNotFound(): void
    {
        $result = $this->discovery->call(['name' => DiscoveryTools::GET_PROPOSAL, 'arguments' => ['id' => 999]], 'bearer');

        self::assertTrue($result['isError']);
        self::assertSame('No proposal of yours has that id.', $result['content'][0]['text']);
    }

    public function testAgentsAndAPersonsOwnAppsAreOfferedIt(): void
    {
        self::assertContains(DiscoveryTools::GET_PROPOSAL, $this->listed());

        $this->caller = new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:abc');
        // An app asks for lists (WHIT-1766), so it follows them too.
        self::assertContains(DiscoveryTools::GET_PROPOSAL, $this->listed());
        self::assertContains(DiscoveryTools::CALL_LIST, $this->listed());
    }

    /** WHIT-1766: an operation derived from a route, asked for as a list by an agent. */
    public function testAnAgentsListOfARouteRunsWhatThePersonKept(): void
    {
        $asked = $this->discovery->call(['name' => DiscoveryTools::CALL_LIST, 'arguments' => [
            'operationId' => 'post_api_forms',
            'items'       => [['name' => 'Leave request'], ['name' => 'Expenses'], ['name' => 'Feedback']],
        ]], 'bearer');
        $id = json_decode($asked['content'][0]['text'], true)['proposal']['id'];
        self::assertSame([], $this->created);

        $request       = new Request('POST', '/api/me/agent-proposals', ['Content-Type' => 'application/json'], '{"items":[1,3]}');
        $request->user = (object) ['profile_id' => self::RANA];
        self::assertSame(200, $this->inbox->approve($request, ['id' => (string) $id])->getStatusCode());
        self::assertSame(['Leave request', 'Feedback'], array_column($this->created, 'name'));
    }

    /**
     * The other half of "never more than the person": an agent whose person
     * may not create forms is refused outright. Nothing runs and nothing is
     * put to anyone for approval.
     */
    public function testAnAgentNeverReachesPastItsPerson(): void
    {
        $this->mayManageForms = false;

        try {
            $result = $this->discovery->call(['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_forms', 'arguments' => ['name' => 'Leave request']]], 'bearer');
            self::assertTrue($result['isError'] ?? false);
        } catch (\Whity\Mcp\JsonRpc\McpException) {
            // Refused before the handler: also fine.
        }

        self::assertSame([], $this->created);
        self::assertSame([], $this->proposals->listFor(self::TENANT, self::RANA));
    }

    /** WHIT-2192: what the assistant says about its request, beside it and never part of it. */
    public function testThePersonReadsWhatTheAssistantDidNotCheckAndItsReasonAgainst(): void
    {
        $this->askWith(['notChecked' => " Whether the form\nexists ", 'against' => 'x' . str_repeat('é', 400)]);
        $card = $this->card();

        self::assertSame('Whether the form exists', $card['doubts']['notChecked']);
        self::assertSame(300, mb_strlen($card['doubts']['against']));
        self::assertStringEndsWith('…', $card['doubts']['against']);
        self::assertSame(['name' => 'Leave request'], $card['arguments']);
        self::assertStringNotContainsString('Whether', (string) json_encode($card['diff']));
    }

    public function testAnythingElseThanTextIsLeftOutAndTheRequestStillWaits(): void
    {
        foreach ([null, 'text', ['notChecked' => ['a'], 'against' => 4], ['notChecked' => "\u{202E} \n", 'against' => "\xff"]] as $i => $doubts) {
            $this->askWith($doubts, ['name' => "Form {$i}"]);
            self::assertSame(['notChecked' => null, 'against' => null], $this->card()['doubts']);
        }
    }

    /** The same call asked again is the request that waits already: what the person may have read stays. */
    public function testAskingAgainDoesNotChangeWhatWasSaid(): void
    {
        $first = $this->askWith(['against' => 'It may be a copy']);
        self::assertSame($first, $this->askWith(['against' => 'Nothing at all']));
        self::assertSame('It may be a copy', $this->card()['doubts']['against']);
    }

    public function testAListAndACallByItsOwnNameCarryThemToo(): void
    {
        $this->discovery->call(['name' => DiscoveryTools::CALL_LIST, 'arguments' => [
            'operationId' => 'post_api_forms', 'items' => [['name' => 'A'], ['name' => 'B']], 'doubts' => ['notChecked' => 'B'],
        ]], 'bearer');
        self::assertSame(['notChecked' => 'B', 'against' => null], $this->card()['doubts']);

        $this->discovery->call(['name' => 'post_api_forms', 'arguments' => ['name' => 'C'], '_meta' => ['dev.whity/doubts' => ['against' => 'C']]], 'bearer');
        self::assertSame(['notChecked' => null, 'against' => 'C'], $this->card()['doubts']);
    }

    public function testASecretInTheCallIsCoveredInTheAssistantsWordsToo(): void
    {
        $id = $this->proposals->create(self::TENANT, self::BUILDER, self::RANA, 'x', ['password' => 'Olive-Tree-58'], [], [], 'x', doubts: \Whity\Core\Agent\ProposalDoubts::from(['against' => 'Olive-Tree-58 is weak']));

        $row = $this->proposals->find($id, self::TENANT);
        self::assertStringNotContainsString('Olive', (string) ($row['reason_against'] ?? null));
        self::assertStringEndsWith(' is weak', (string) ($row['reason_against'] ?? null));
    }

    /** @param array<string, mixed> $arguments */
    private function askWith(mixed $doubts, array $arguments = ['name' => 'Leave request']): int
    {
        $result = $this->discovery->call(['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => 'post_api_forms', 'arguments' => $arguments, 'doubts' => $doubts]], 'bearer');
        return (int) json_decode($result['content'][0]['text'], true)['proposal']['id'];
    }

    /** @return array<string, mixed> the newest card */
    private function card(): array
    {
        return AgentProposalsApiHandler::present($this->proposals->newestFor(self::TENANT, self::RANA, true, 1, 0)[0]);
    }

    /**
     * @param array<string, mixed> $body what the person changed
     * @return array<string, mixed> the card, as the person sees it
     */
    private function approve(int $id, array $body = []): array
    {
        $request       = new Request('POST', '/api/me/agent-proposals', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => self::RANA];
        $response      = $this->inbox->approve($request, ['id' => (string) $id]);
        self::assertSame(200, $response->getStatusCode());

        return json_decode($response->getBody(), true)['data'];
    }

    /** @param array<string, mixed> $arguments */
    private function ask(string $operation = 'post_api_forms', array $arguments = ['name' => 'Leave request']): int
    {
        $result = $this->discovery->call(['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => $operation, 'arguments' => $arguments]], 'bearer');
        self::assertSame([], $this->created, 'an agent\'s write waits for approval');
        return (int) json_decode($result['content'][0]['text'], true)['proposal']['id'];
    }

    /** @return array<string, mixed> */
    private function get(int $id): array
    {
        $result = $this->discovery->call(['name' => DiscoveryTools::GET_PROPOSAL, 'arguments' => ['id' => $id]], 'bearer');
        self::assertArrayNotHasKey('isError', $result);
        return json_decode($result['content'][0]['text'], true)['proposal'];
    }

    /** @return array<string, mixed> */
    private function waiting(): array
    {
        $result = $this->discovery->call(['name' => DiscoveryTools::GET_PROPOSAL, 'arguments' => []], 'bearer');
        self::assertArrayNotHasKey('isError', $result);
        return json_decode($result['content'][0]['text'], true);
    }

    /** @return list<string> */
    private function listed(): array
    {
        return array_column(($this->discovery->defaultListHandler())(null, 'bearer')['tools'], 'name');
    }

    private static function agent(int $profileId, string $id): McpPrincipal
    {
        return new McpPrincipal($profileId, $profileId, self::TENANT, AgentScopeGrant::AGENT_KIND, ['tools:call'], $id);
    }
}
