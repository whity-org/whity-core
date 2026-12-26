<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Api\DataTypesApiHandler;
use Whity\Api\LoyaltyApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\DataType\DataTypeLifecycleService;
use Whity\Core\DataType\DataTypeRegistry;
use Whity\Core\DataType\GatedDataTypeLifecycle;
use Whity\Core\Document\Signing\SigningChallengeRepository;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Security\IdentityCheck;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TableOwnershipRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentGrantView;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;
use Whity\OpenAPI\CoreApiSchemas;
use Whity\Sdk\Http\Response;

/**
 * An agent's grant and its approval step follow the permission the live route
 * checks, also where the declaration names only a role, and where a handler
 * decides the permission by the arguments (a data type's records).
 *
 * Core's real declarations, with the routes gated as public/index.php gates them.
 */
final class AgentToolLivePermissionRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const RANA   = 101;

    private PDO $pdo;
    private ToolDeriver $deriver;
    private ToolsCallHandler $toolsCall;
    private ToolsListHandler $toolsList;
    private AgentProposalsApiHandler $inbox;
    private McpPrincipal $caller;

    /** @var list<string> what the handlers actually ran */
    private array $ran = [];

    private AuthoredToolRegistry $authored;

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);

        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery') ON CONFLICT DO NOTHING");
        $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                             VALUES (?, 'Rana', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([self::RANA]);
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->pdo->exec('CREATE TABLE acme_records (id INTEGER PRIMARY KEY, tenant_id INTEGER)');
        $this->pdo->exec('CREATE TABLE acme_notes (id INTEGER PRIMARY KEY, tenant_id INTEGER, title TEXT, status TEXT)');

        $roles = $this->createMock(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $roles->method('hasRoleForProfile')->willReturn(true);
        $tokens = $this->createMock(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturnCallback(fn (): McpPrincipal => $this->caller);

        $types     = $this->dataTypes();
        $lifecycle = new DataTypeLifecycleService($this->pdo, $types);
        $dataTypes = new DataTypesApiHandler(
            $types,
            $lifecycle,
            new GatedDataTypeLifecycle($types, $lifecycle, $roles),
            new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
        );

        $router = new Router();
        $ran    = function (string $what): Response {
            $this->ran[] = $what;
            return Response::json(['data' => []]);
        };
        $router->register('GET', '/api/users', static fn (): Response => $ran('list people'), null, null, 'users:read');
        $router->register('DELETE', '/api/users/{id:\d+}', static fn (): Response => $ran('delete a person'), null, null, 'users:delete');
        $router->register('DELETE', '/api/data-types/{type}/{id}', [$dataTypes, 'delete']);
        $router->register('POST', '/api/data-types/{type}/bulk', [$dataTypes, 'bulk']);
        $router->register('POST', '/api/data-types/{type}/{id}/trash', [$dataTypes, 'trash']);
        $router->register('GET', '/api/entity-tags', static fn (): Response => $ran('read tags'), null, null, 'tags:read');
        $router->register('POST', '/api/entity-tags', static fn (): Response => $ran('tag'), null, null, 'tags:manage');

        $router->register('PATCH', '/api/loyalty/settings', static fn (): Response => $ran('turn the name check off'), null, null, 'loyalty:manage');
        // A plugin's own address, whose record says which version it is.
        $schema = ['parameters' => [], 'summary' => 'A note', 'mcp' => ['expose' => true]];
        $router->register('GET', '/api/acme/notes/{id:\d+}', function (Request $request, array $params): Response {
            $read = $this->pdo->prepare('SELECT title FROM acme_notes WHERE id = ?');
            $read->execute([$params['id']]);
            $title = $read->fetchColumn();
            return $title === false ? Response::error('Not found', 404) : Response::json(['data' => ['title' => $title, '_version' => md5((string) $title)]]);
        }, null, 'Acme\\Notes\\', 'notes:read', $schema);
        $router->register('DELETE', '/api/acme/notes/{id:\d+}', static fn (Request $request, array $params): Response => $ran('delete note ' . $params['id']), null, 'Acme\\Notes\\', 'notes:manage', $schema);

        $this->deriver   = new ToolDeriver(CoreApiSchemas::routes(), CoreApiSchemas::components(), $router, static fn (string $m): null => null);
        $proposals       = new AgentProposalRepository($this->pdo);
        $this->authored  = new AuthoredToolRegistry();
        $this->toolsCall = new ToolsCallHandler($this->deriver, $router, $roles, $tokens, authoredTools: $this->authored, proposals: $proposals);
        $this->toolsCall->setRecordPlugin($dataTypes->pluginForCall(...));
        $this->toolsCall->setRecordVersion($dataTypes->versionForCall(...));
        $this->toolsCall->setArgumentPermission($dataTypes->permissionForCall(...));
        $this->toolsList = new ToolsListHandler($this->deriver, $roles, $tokens);
        $this->inbox     = new AgentProposalsApiHandler(
            $proposals,
            $this->toolsCall,
            gate: new GatedApproval(new IdentityCheck($this->pdo, new SigningChallengeRepository($this->pdo))),
        );
        $this->actAs([]);
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testPeopleSetToOffAreNotReadByTheAgent(): void
    {
        $this->actAs(['users:read' => AgentScopeGrant::OFF]);

        self::assertNotContains('get_api_users', array_column($this->toolsList->listFor($this->caller, self::TENANT), 'name'));
        try {
            ($this->toolsCall)(['name' => 'get_api_users', 'arguments' => []], 'bearer');
            self::fail('the call was let through');
        } catch (McpException $e) {
            self::assertSame(ErrorCode::FORBIDDEN, $e->errorCode);
        }
        self::assertSame([], $this->ran);
    }

    public function testPeopleAreStillReadWithTheStartingGrant(): void
    {
        ($this->toolsCall)(['name' => 'get_api_users', 'arguments' => []], 'bearer');

        self::assertSame(['list people'], $this->ran);
    }

    public function testDeletingAPersonNamesItsPermissionAndNeedsTheIdentityCheck(): void
    {
        $proposal = $this->propose('delete_api_users_id', ['id' => 7]);

        self::assertSame(['users:delete'], $proposal['permissions']);
        $answer = $this->inbox->approve($this->asRana(), ['id' => (string) $proposal['id']]);
        self::assertSame(403, $answer->getStatusCode(), $answer->getBody());
        self::assertSame([], $this->ran, 'nothing ran without the check');
    }

    public function testDeletingADataTypesRecordFollowsTheTypesOwnPermission(): void
    {
        $one  = $this->propose('delete_api_data_types_type_id', ['type' => 'acme:record', 'id' => '5']);
        $many = $this->propose('post_api_data_types_type_bulk', ['type' => 'acme:record', 'action' => 'delete', 'ids' => ['5', '6']]);

        self::assertSame(['acme:delete'], $one['permissions']);
        self::assertSame(['acme:delete'], $many['permissions']);
        foreach ([$one, $many] as $proposal) {
            self::assertSame(403, $this->inbox->approve($this->asRana(), ['id' => (string) $proposal['id']])->getStatusCode());
        }
    }

    /** Nobody is asked to approve something that can't happen. */
    public function testACallForATypeOrActionThatDoesNotExistIsRefused(): void
    {
        foreach ([
            ['delete_api_data_types_type_id', ['type' => 'acme:unknown', 'id' => '5']],
            ['post_api_data_types_type_bulk', ['type' => 'acme:record', 'action' => 'vanish', 'ids' => ['5']]],
        ] as [$tool, $arguments]) {
            try {
                ($this->toolsCall)(['name' => $tool, 'arguments' => $arguments], 'bearer');
                self::fail($tool . ' was let through');
            } catch (McpException $e) {
                self::assertSame(ErrorCode::INVALID_PARAMS, $e->errorCode);
            }
        }
        $waiting = $this->pdo->prepare('SELECT COUNT(*) FROM agent_proposals');
        $waiting->execute();
        self::assertSame(0, (int) $waiting->fetchColumn());
    }

    /** What only a person does is refused at once, for an agent and for a person's own app: nobody is asked to approve it. */
    public function testAnAppIsToldThatAPersonTurnsTheNameCheckOff(): void
    {
        $call = ['name' => 'patch_api_loyalty_settings', 'arguments' => ['redeem_check' => 'off']];
        $agent = $this->caller;
        foreach ([$agent, new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:token-1')] as $caller) {
            $this->caller = $caller;
            $answer = ($this->toolsCall)($call, 'bearer');
            self::assertSame([true, LoyaltyApiHandler::PERSON_CHANGES_CHECK], [$answer['isError'] ?? false, $answer['content'][0]['text']]);
        }
        self::assertSame([], $this->ran);
        $waiting = $this->pdo->prepare('SELECT COUNT(*) FROM agent_proposals');
        $waiting->execute();
        self::assertSame(0, (int) $waiting->fetchColumn());
    }

    /** A person's own AI app: a plugin whose changes wait keeps that for its records too. */
    public function testAPluginsRecordsWaitWhenItsChangesDo(): void
    {
        $this->caller = new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:token-1');
        $delete = ['name' => 'delete_api_data_types_type_id', 'arguments' => ['type' => 'acme:record', 'id' => '5']];

        $area = ['id' => 'records', 'title' => 'Records', 'description' => 'Records.'];
        $this->authored->registerToolsets([$area], 'Plugins\\Acme\\AcmePlugin', 'Acme');
        self::assertStringNotContainsString('"proposal"', (string) json_encode(($this->toolsCall)($delete, 'bearer')), 'nothing waits when the plugin did not ask');

        $this->authored->registerToolsets([$area + ['writesNeedApproval' => true]], 'Plugins\\Acme\\AcmePlugin', 'Acme');
        $one  = $this->propose($delete['name'], $delete['arguments']);
        $many = $this->propose('post_api_data_types_type_bulk', ['type' => 'acme:record', 'action' => 'delete', 'ids' => ['5']]);
        self::assertSame(['waiting', 'waiting'], [$one['status'], $many['status']]);
        $tag  = $this->propose('post_api_entity_tags', ['entity_type' => 'acme:record', 'entity_id' => '5', 'tag_id' => 1]);
        self::assertSame('waiting', $tag['status']);
        self::assertSame([], $this->ran);
        ($this->toolsCall)(['name' => 'get_api_entity_tags', 'arguments' => ['entity_type' => 'acme:record', 'entity_id' => '5']], 'bearer');
        ($this->toolsCall)(['name' => 'post_api_entity_tags', 'arguments' => ['entity_type' => 'contact', 'entity_id' => '5', 'tag_id' => 1]], 'bearer');
        self::assertSame(['read tags', 'tag'], $this->ran, 'reading never waits, nor does a record of nobody that asked');
    }

    /** WHIT-1986: the yes was for the record as it was when the agent asked. */
    public function testAnApprovedChangeIsNotMadeToARecordSomebodyChangedSince(): void
    {
        $this->pdo->exec("INSERT INTO acme_notes (id, tenant_id, title, status) VALUES (5, 1, 'Closed on Friday', 'active'), (6, 1, 'Open on Sunday', 'active')");
        $state = function (int $id): string {
            $read = $this->pdo->prepare('SELECT status FROM acme_notes WHERE id = ?');
            $read->execute([$id]);
            return (string) $read->fetchColumn();
        };

        $changed = $this->propose('post_api_data_types_type_id_trash', ['type' => 'acme:note', 'id' => '5']);
        $many    = $this->propose('post_api_data_types_type_bulk', ['type' => 'acme:note', 'action' => 'trash', 'ids' => ['5', '6']]);
        $same    = $this->propose('post_api_data_types_type_id_trash', ['type' => 'acme:note', 'id' => '6']);
        $this->pdo->exec("UPDATE acme_notes SET title = 'Open on Friday after all' WHERE id = 5");

        foreach ([$changed, $many] as $proposal) {
            $answer = $this->inbox->approve($this->asRana(), ['id' => (string) $proposal['id']]);
            self::assertStringContainsString('It changed after this was asked for', $answer->getBody());
        }
        self::assertSame(['active', 'active'], [$state(5), $state(6)]);

        $this->inbox->approve($this->asRana(), ['id' => (string) $same['id']]);
        self::assertSame('trashed', $state(6), 'a record nobody touched is changed as before');
    }

    /** WHIT-1986: the same for a tool made from a plugin's own address. */
    public function testAnApprovedCallToAPluginsAddressIsNotMadeToARecordSomebodyChangedSince(): void
    {
        $this->pdo->exec("INSERT INTO acme_notes (id, tenant_id, title, status) VALUES (5, 1, 'Closed on Friday', 'active'), (6, 1, 'Open on Sunday', 'active')");
        $tool    = $this->deriver->toolNameForRoute('DELETE', '/api/acme/notes/{id:\d+}');
        self::assertNotNull($tool);
        $changed = $this->propose($tool, ['id' => 5]);
        $gone    = $this->propose($tool, ['id' => 6]);
        $this->pdo->exec("UPDATE acme_notes SET title = 'Open on Friday after all' WHERE id = 5");
        $this->pdo->exec('DELETE FROM acme_notes WHERE id = 6');

        foreach ([$changed, $gone] as $proposal) {
            $answer = $this->inbox->approve($this->asRana(), ['id' => (string) $proposal['id']]);
            self::assertStringContainsString('It changed after this was asked for', $answer->getBody());
        }
        self::assertSame([], $this->ran);

        $again = $this->propose($tool, ['id' => 5]);
        $this->inbox->approve($this->asRana(), ['id' => (string) $again['id']]);
        self::assertSame(['delete note 5'], $this->ran, 'a record nobody touched since is changed as before');
    }

    public function testTheGrantScreenOffersThePermissionTheRouteChecks(): void
    {
        $tool = $this->deriver->toolFor('get_api_users');
        self::assertNotNull($tool);

        self::assertSame(['users:read'], array_column(AgentGrantView::operationsFrom([$tool], $this->deriver->buildAccessMap()), 'permission'));
    }

    /** @param array<string, string> $grant */
    private function actAs(array $grant): void
    {
        $scope = ['tools:call'];
        foreach ($grant as $permission => $mode) {
            $scope[] = "grant:{$permission}={$mode}";
        }
        $this->caller = new McpPrincipal(self::RANA, self::RANA, self::TENANT, AgentScopeGrant::AGENT_KIND, $scope, 'jti-office-assistant');
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function propose(string $tool, array $arguments): array
    {
        $result   = ($this->toolsCall)(['name' => $tool, 'arguments' => $arguments], 'bearer');
        $proposal = json_decode((string) ($result['content'][0]['text'] ?? ''), true)['proposal'] ?? null;
        self::assertIsArray($proposal, (string) json_encode($result));

        return $proposal;
    }

    private function asRana(): Request
    {
        $request       = new Request('POST', '/api/me/agent-proposals/1/approve', [], '');
        $request->user = (object) ['profile_id' => self::RANA, 'active_tenant_id' => self::TENANT];

        return $request;
    }

    private function dataTypes(): DataTypeRegistry
    {
        $tables = new TableOwnershipRegistry();
        $tables->register('Acme', ['acme_records' => TableOwnershipRegistry::SCOPE_TENANT, 'acme_notes' => TableOwnershipRegistry::SCOPE_TENANT]);
        $registry = new DataTypeRegistry($tables);
        $registry->register('Acme', ['record' => [
            'table'         => 'acme_records',
            'key'           => 'id',
            'tenant_column' => 'tenant_id',
            'label'         => ['en' => 'Record'],
            'permissions'   => ['read' => 'acme:read', 'delete' => 'acme:delete'],
        ], 'note' => [
            'table'         => 'acme_notes',
            'key'           => 'id',
            'tenant_column' => 'tenant_id',
            'label'         => ['en' => 'Note'],
            'lifecycle'     => ['column' => 'status', 'states' => ['active', 'trashed'], 'default_state' => 'active', 'trashable' => true],
            'permissions'   => ['read' => 'acme:read', 'trash' => 'acme:edit'],
        ]]);

        return $registry;
    }
}
