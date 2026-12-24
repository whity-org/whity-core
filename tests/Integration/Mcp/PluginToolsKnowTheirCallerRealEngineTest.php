<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\HostAuditTrail;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\McpScope;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\Resources\PluginResourceRegistry;
use Whity\Mcp\Resources\ResourcesReadHandler;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\ProposalDiffRegistry;
use Whity\Mcp\Tools\ReadOnlyRun;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;

/**
 * A plugin's own tool or resource, called by an AI app, gets from core's
 * services what a route called by that app gets (WHIT-1849): private people are
 * left out, and the plugin's activity entries carry no values.
 */
final class PluginToolsKnowTheirCallerRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const RANA   = 101;

    private PDO $pdo;
    private HostAuditTrail $trail;
    private McpPrincipal $caller;
    private AgentProposalRepository $proposals;
    private ToolsCallHandler $tools;
    private ResourcesReadHandler $resources;

    protected function setUp(): void
    {
        McpCallerScope::reset();
        ToolDeriver::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery') ON CONFLICT DO NOTHING");
        $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                             VALUES (?, 'Rana', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([self::RANA]);
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->trail = new HostAuditTrail($this->pdo, new AuditLogger($this->pdo), 'stock', static fn (): int => self::TENANT);
        $this->trail->record('shelf.counted', 'shelf', 7, ['note' => 'Value-One']);
        $this->caller = new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'user', McpScope::CAPABILITIES, 'jti-rana');

        $authored = new AuthoredToolRegistry();
        $tool     = ['inputSchema' => ['type' => 'object'], 'requiredPermission' => 'stock:write'];
        self::assertNull($authored->register($tool + [
            'name'        => 'stock_history',
            'description' => 'What was done to a shelf.',
            'handler'     => fn (): array => $this->seen(),
            'version'     => fn (): string => (string) json_encode($this->seen()),
            'preview'     => fn (): array => [
                ['label' => 'Seen', 'after' => (string) json_encode($this->seen())],
                ['label' => 'For the person', 'after' => (string) json_encode($this->seen()), 'peopleOnly' => true],
            ],
        ], 'Stock'));
        self::assertNull($authored->register($tool + [
            'name'        => 'stock_broken',
            'description' => 'A tool that throws.',
            'handler'     => static fn (): never => throw new \RuntimeException('no stock today'),
        ], 'Stock'));
        $registry = new PluginResourceRegistry();
        self::assertNull($registry->register([
            'path'               => 'history',
            'name'               => 'History',
            'requiredPermission' => 'stock:read',
            'read'               => fn (): string => (string) json_encode($this->seen()),
        ], 'Stock'));
        self::assertNull($registry->register([
            'path'               => 'broken',
            'name'               => 'Broken',
            'requiredPermission' => 'stock:read',
            'read'               => static fn (): never => throw new \RuntimeException('no stock today'),
        ], 'Stock'));

        $roles = $this->createMock(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $tokens = $this->createMock(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturnCallback(fn (): McpPrincipal => $this->caller);
        $diffs = new ProposalDiffRegistry();
        $diffs->useAuthoredTools($authored, new ReadOnlyRun($this->pdo));

        $this->proposals = new AgentProposalRepository($this->pdo);
        $this->tools     = new ToolsCallHandler(new ToolDeriver([], [], new Router(''), static fn (string $m): null => null), new Router(''), $roles, $tokens, authoredTools: $authored, proposals: $this->proposals, proposalDiffs: $diffs);
        $this->resources = new ResourcesReadHandler(new Router(''), $roles, $tokens, pluginResources: $registry);
    }

    protected function tearDown(): void
    {
        McpCallerScope::reset();
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testAPluginsToolIsRunForAnAiApp(): void
    {
        $answer = ($this->tools)(['name' => 'stock_history', 'arguments' => []], 'bearer');

        self::assertIsArray($answer);
        $this->assertForAnApp((string) $answer['content'][0]['text']);
        $this->assertNothingIsLeftOver();
    }

    public function testAPluginsResourceIsReadForAnAiApp(): void
    {
        $answer = ($this->resources)(['uri' => 'whity-plugin://stock/history'], 'bearer');

        self::assertIsArray($answer);
        $this->assertForAnApp((string) $answer['contents'][0]['text']);
        $this->assertNothingIsLeftOver();
    }

    public function testTheMarkEndsWhenTheirCodeThrows(): void
    {
        $calls = [
            'tool'     => fn (): mixed => ($this->tools)(['name' => 'stock_broken', 'arguments' => []], 'bearer'),
            'resource' => fn (): mixed => ($this->resources)(['uri' => 'whity-plugin://stock/broken'], 'bearer'),
        ];
        foreach ($calls as $what => $call) {
            try {
                $call();
                self::fail("the {$what} did not throw");
            } catch (McpException) {
                $this->assertNothingIsLeftOver();
            }
        }
    }

    /**
     * get_proposal hands a preview to the app that asked, so it is made of what
     * the app may read, also when the person has it made again on the web. A row
     * for people only is no exception: one preview is made once, by one rule.
     */
    public function testAPreviewIsMadeOfWhatTheAppMayRead(): void
    {
        $this->caller = new McpPrincipal(self::RANA, self::RANA, self::TENANT, AgentScopeGrant::AGENT_KIND, ['tools:call'], 'oauth-agent:stock-clerk');
        $answer       = ($this->tools)(['name' => 'stock_history', 'arguments' => []], 'bearer');

        self::assertIsArray($answer);
        $asked = json_decode((string) $answer['content'][0]['text'], true);
        self::assertIsArray($asked['proposal'] ?? null, 'the call waits for its person');
        $stored = $this->proposals->find((int) $asked['proposal']['id'], self::TENANT);
        self::assertIsArray($stored);
        $again = $this->tools->previewAgain($this->caller, 'stock_history', [], ['stock:write']);
        foreach (['asked' => $stored['diff'], 'made again' => $again] as $what => $diff) {
            self::assertIsArray($diff, $what);
            self::assertCount(2, $diff, $what);
            foreach ($diff as $row) {
                $this->assertForAnApp((string) $row['after']);
            }
        }
        $this->assertNothingIsLeftOver();

        // The version is read by the same rule both times, or no approved call would run.
        self::assertIsString($stored['item_version']);
        $this->tools->assertUnchanged($this->caller, 'stock_history', [], $stored['item_version']);
    }

    /**
     * What core's services tell the plugin while its code runs.
     *
     * @return array<string, mixed>
     */
    private function seen(): array
    {
        $entry = $this->trail->entries()[0];

        return ['private people left out' => PrivatePeople::areLeftOut(), 'action' => $entry->action, 'target' => $entry->targetId, 'values' => $entry->metadata];
    }

    private function assertForAnApp(string $json): void
    {
        self::assertSame(['private people left out' => true, 'action' => 'shelf.counted', 'target' => 7, 'values' => []], json_decode($json, true));
    }

    /** The next request of this worker, a person's on the web, reads as ever. */
    private function assertNothingIsLeftOver(): void
    {
        self::assertNull(McpCallerScope::active());
        self::assertSame(['private people left out' => false, 'action' => 'shelf.counted', 'target' => 7, 'values' => ['note' => 'Value-One']], $this->seen());
    }
}
