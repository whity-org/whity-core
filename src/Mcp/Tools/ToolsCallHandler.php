<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools;

use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Agent\ProposalSubjects;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Audit\SecretFields;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\MeterService;
use Whity\Core\i18n\RequestLanguageResolver;
use Whity\Core\Router;
use Whity\Core\Taskaat\TaskaatTools;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\RequestContext;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Sdk\Http\PrivateAnswer;
use Whity\Sdk\Mcp\McpToolContext;
use Whity\Mcp\JsonRpc\ErrorCode;
use Throwable;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\JsonRpc\MethodHandler;
use Whity\Core\Request;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\ProposalDoubts;
use Whity\Core\Agent\ProposalList;
use Whity\Core\Agent\ProposalTier;
use Whity\Mcp\Tools\Chat\ChatChanges;
use Whity\Mcp\Tools\Chat\ChatQuestions;
use Whity\Mcp\Tools\Chat\ChatQuestionText;
use Whity\Mcp\Tools\Chat\ChatTurn;
use Whity\Mcp\Tools\Undo\UndoSpec;
use Whity\Mcp\Tools\Undo\UndoConflictException;
use Whity\Core\Agent\AgentActionRepository;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\AskFirst;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpScope;
use Whity\Http\Middleware\PaymentWall;

/**
 * MCP tools/call handler (WC-2e6944d5, WC-b570dccd).
 *
 * Executes one MCP tool per JSON-RPC call:
 *   1. Validates the bearer token to obtain the AI principal (userId/tenantId).
 *   2. Resolves the tool name back to a route declaration via ToolDeriver.
 *   3. Validates and coerces arguments against the derived inputSchema so the
 *      server-side validation spec is always identical to what the AI client
 *      received from tools/list (WC-b570dccd).
 *   4. Synthesizes a versioned HTTP Request from the tool arguments.
 *   5. Resolves the live handler + access controls via Router::match().
 *   6. Enforces requiredPermission / requiredRole through RoleChecker —
 *      the same component HTTP uses, so MCP can never diverge from HTTP authz.
 *   7. Invokes the route handler and wraps its Response in the MCP result shape.
 *
 * Protocol errors (unknown tool, forbidden, a missing tool name) are thrown as
 * McpException so the Dispatcher returns the correct JSON-RPC error codes.
 * Arguments that fail the inputSchema and application errors (4xx/5xx from the
 * handler) are returned as isError:true results, as the spec requires: clients
 * show those to the model so it can correct its call, while a protocol error
 * often never reaches it (WHIT-710).
 */
final class ToolsCallHandler implements MethodHandler
{
    public function __construct(
        private readonly ToolDeriver            $toolDeriver,
        private readonly Router                 $router,
        private readonly RoleChecker            $roleChecker,
        private readonly TokenValidator         $tokenValidator,
        private readonly InputSchemaValidator   $schemaValidator = new InputSchemaValidator(),
        private readonly ?AuditLoggerInterface  $auditLogger = null,
        // SDK 1.43. Optional, so an installation with no tool-authoring plugin
        // behaves exactly as before and no existing construction site changes.
        private readonly ?AuthoredToolRegistry  $authoredTools = null,
        // WHIT-784: where an agent's Ask-first call is stored for its person
        // to approve. Null: Ask first is refused, as before proposals existed.
        private readonly ?AgentProposalRepository $proposals = null,
        // WHIT-833: previews of what a proposed call would change, stored as
        // the proposal's diff for the approvals card. Null: no previews.
        private readonly ?ProposalDiffRegistry $proposalDiffs = null,
        // WHIT-812: the undo log. When an agent runs an operation that
        // declares an undo, what its inverse needs is recorded here for the
        // person to undo it. Null: nothing is recorded and nothing undone.
        private readonly ?AgentActionRepository $actions = null,
        // WHIT-1015: the language a plugin's route handler reads on its Request.
        private readonly ?RequestLanguageResolver $languages = null,
        // WHIT-932: counts agent work against `agents.runs.per_month`. Never
        // refuses; null counts nothing.
        private readonly ?MeterService $agentWork = null,
        // WHIT-931: idempotency keys, so a retried call runs once. Null: keys
        // are ignored and every call runs, as before.
        private readonly ?McpCallKeys $callKeys = null,
        // The usage ledger (business model, BM.17): an agent's call is agent
        // work, a person's call is an API call. Null: nothing is recorded.
        private readonly ?\Whity\Core\Usage\McpUsage $usage = null,
        // WHIT-1729: which connected app is calling, for a plugin's handler.
        // Null: handlers are told no app.
        private readonly ?ConnectedApps $connectedApps = null,
        // WHIT-1670: holds an authored tool on a guided toolset to its
        // read-only label. Null: labels are trusted, as before.
        private readonly ?ReadLabelGuard $readLabels = null,
        // WHIT-1766: where a person opens Approvals, told to an app that asked for a list.
        private readonly string $approvalsUrl = '/admin/approvals',
        // WHIT-1892: whether a person's own app asks before it changes anything.
        // Null: it doesn't, as before.
        private readonly ?AskFirst $askFirst = null,
        // WHIT-2352: asks a person in the app's chat. Null: everything that
        // waits, waits in Whity.
        private readonly ?ChatQuestions $chatQuestions = null,
    ) {}

    /**
     * Plugins switched off for a workspace (WHIT-1123): their authored tools
     * answer as unknown there. Derived tools reach the plugin's route, whose
     * wrapper refuses the same way.
     */
    private ?\Whity\Core\Plugin\Workspace\PluginWorkspaceGate $workspaceGate = null;

    public function setWorkspaceGate(\Whity\Core\Plugin\Workspace\PluginWorkspaceGate $gate): void
    {
        $this->workspaceGate = $gate;
    }

    /** The payment wall, asked on every call as the website is on every request. */
    private ?PaymentWall $paymentWall = null;

    public function setPaymentWall(PaymentWall $wall): void
    {
        $this->paymentWall = $wall;
    }

    /** @throws McpException */
    private function assertPaid(int $tenantId, bool $isWrite, ?string $path = null): void
    {
        if ($this->paymentWall?->allowsCall($tenantId, $isWrite, $path) === false) {
            throw new McpException(ErrorCode::FORBIDDEN, PaymentWall::CALL_REFUSED);
        }
    }

    /**
     * The same wall before a change is asked for (WHIT-1892): nobody is asked to
     * approve what could not run. It is asked again when the approved call runs.
     *
     * @param array<string, mixed> $arguments
     * @throws McpException
     */
    private function assertPaidToAsk(int $tenantId, string $toolName, array $arguments): void
    {
        $path = $this->toolDeriver->findDeclarationByName($toolName)['path'] ?? null;
        $this->assertPaid($tenantId, true, is_string($path) ? $this->router->versionedPath($this->substitutePath($path, $arguments)[0]) : null);
    }

    /**
     * The same for the plugin whose route the tool runs (WHIT-2162): unknown
     * where the plugin is off, as its own tools are, and what the route itself
     * would answer once its paid access ended. Null when it may be asked for.
     *
     * @return array{content: list<array<string, mixed>>, isError: true}|null
     * @throws McpException
     */
    private function pluginRefusal(int $tenantId, string $toolName): ?array
    {
        $declaration = $this->toolDeriver->findDeclarationByName($toolName);
        $prefix      = $declaration['namespacePrefix'] ?? null;
        $refusal     = is_string($prefix) ? $this->workspaceGate?->routeRefusal($prefix, (string) ($declaration['method'] ?? 'GET'), $tenantId) : null;
        if ($refusal === null) {
            return null;
        }
        if ($refusal->getStatusCode() === 404) {
            throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$toolName}");
        }

        return ['content' => self::contentOf($refusal, ''), 'isError' => true];
    }

    /** @var (\Closure(string, string, array<string, mixed>): ?string)|null */
    private ?\Closure $argumentPermission = null;

    /**
     * The permission of a route that has none of its own because its handler
     * decides by the arguments (a data type's records): asked for with the
     * route's method and path and the call's arguments. An empty answer refuses
     * the call: the arguments name nothing that exists. The handler still checks.
     *
     * @param \Closure(string, string, array<string, mixed>): ?string $permission
     */
    public function setArgumentPermission(\Closure $permission): void
    {
        $this->argumentPermission = $permission;
    }

    /** Why a call with a private answer is not asked for, and not run after an approval. */
    private const PRIVATE_ANSWER = 'Its answer is private, and there is no way to hand it over once a person has approved the call. The person can do it themselves in the workspace.';

    /** @var (\Closure(string, array<string, mixed>): ?string)|null */
    private ?\Closure $recordPlugin = null;

    /**
     * Names the plugin whose records a call to a core route changes, from the
     * route's path and the call's arguments, so that plugin's own
     * `writesNeedApproval` counts there too.
     *
     * @param \Closure(string, array<string, mixed>): ?string $plugin
     */
    public function setRecordPlugin(\Closure $plugin): void
    {
        $this->recordPlugin = $plugin;
    }

    /** @var array<string, \Closure(Request, array<string, mixed>): ?\Whity\Sdk\Http\Response> */
    private array $checksFirst = [];

    /**
     * Gives core routes a check that says beforehand why a call would be refused
     * (WHIT-2341), so no person is asked to approve what can't be done. It reads
     * and never writes, and the call itself checks everything again. By method and
     * plain path, such as `POST /api/invitations`.
     *
     * @param array<string, \Closure(Request, array<string, mixed>): ?\Whity\Sdk\Http\Response> $checks
     */
    public function setChecksFirst(array $checks): void
    {
        $this->checksFirst = $checks;
    }

    /**
     * What the app would be told if the call ran now and was refused, or null. A
     * check that itself goes wrong stops nobody from asking.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>|null
     */
    private function refusedBeforehand(McpPrincipal $principal, string $toolName, array $arguments): ?array
    {
        $declaration = $this->toolDeriver->findDeclarationByName($toolName);
        $path        = (string) ($declaration['path'] ?? '');
        $method      = strtoupper((string) ($declaration['method'] ?? ''));
        $check       = $this->checksFirst[$method . ' ' . ProposalSubjects::plainPath($path)] ?? null;
        if ($declaration === null || $check === null) {
            return null;
        }
        [$concrete, $names] = $this->substitutePath($path, $arguments);
        $request            = $this->buildRequest($method, $concrete, $arguments, $names, $declaration, $principal);
        try {
            $response = \Whity\Mcp\Auth\McpCallerScope::runAs($request->user, static fn () => $check($request, array_intersect_key($arguments, array_flip($names))));
        } catch (Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure("[mcp] {$toolName} could not be checked before asking", $e);

            return null;
        }

        return $response === null || $response->getStatusCode() < 400 || $response->getStatusCode() >= 500
            ? null
            : ['isError' => true, 'content' => self::contentOf($response, $path)];
    }

    /** @param array<string, mixed> $arguments */
    private function recordPluginOf(?string $path, array $arguments): ?string
    {
        return $this->recordPlugin === null || $path === null ? null : ($this->recordPlugin)($path, $arguments);
    }

    /** @var (\Closure(string, array<string, mixed>, int): ?string)|null */
    private ?\Closure $recordVersion = null;

    /**
     * Gives the version of the record a call to a core route hands over or
     * changes, from the route's path, the call's arguments and the workspace,
     * so an approved call is refused when somebody changed it meanwhile
     * (WHIT-2055, WHIT-1986).
     *
     * @param \Closure(string, array<string, mixed>, int): ?string $version
     */
    public function setRecordVersion(\Closure $version): void
    {
        $this->recordVersion = $version;
    }

    /**
     * The version of what a call acts on: the one its plugin names, else that
     * of the record a core route changes, else the one a plugin's own address
     * answers with. Null when there is none to compare.
     *
     * @param array<string, mixed> $arguments
     * @throws \RuntimeException when there is one and it can't be read
     */
    private function versionFor(string $toolName, array $arguments, McpPrincipal $principal): ?string
    {
        $named = $this->proposalDiffs?->versionFor($toolName, $arguments, $principal->tenantId, $this->contextFor($principal, $principal->tenantId), $this->callerOf($principal));
        if ($named !== null) {
            return $named;
        }
        $declaration = $this->toolDeriver->findDeclarationByName($toolName);
        if ($declaration === null) {
            return null;
        }
        $version = $this->recordVersion === null ? null : ($this->recordVersion)((string) ($declaration['path'] ?? ''), $arguments, $principal->tenantId);

        return $version ?? $this->versionAtAddress($declaration, $arguments, $principal);
    }

    /**
     * The version a plugin's own address gives for the record a PUT, PATCH or
     * DELETE there changes: `_version`, or a sync table's numeric `version`.
     * Read as the caller, and only where they may read it.
     *
     * @param array<string, mixed> $declaration
     * @param array<string, mixed> $arguments
     * @throws \RuntimeException when it can't be read just now
     */
    private function versionAtAddress(array $declaration, array $arguments, McpPrincipal $principal): ?string
    {
        $plugin = $declaration['namespacePrefix'] ?? null;
        $path   = (string) ($declaration['path'] ?? '');
        if (!is_string($plugin) || $plugin === '' || !str_ends_with($path, '}')
            || !in_array(strtoupper((string) ($declaration['method'] ?? '')), ['PUT', 'PATCH', 'DELETE'], true)) {
            return null;
        }
        $record = $this->recordAt($path, $plugin, $arguments, $principal);
        if ($record === null) {
            return null;
        }
        $version = $record['_version'] ?? null;
        if (!is_string($version) || $version === '') {
            $version = is_int($record['version'] ?? null) ? (string) $record['version'] : null;
        }

        return $version === null ? null : hash('sha256', $version);
    }

    /**
     * What GET answers for a record, read as the caller, and only where they may
     * read it. Null when there is nothing to read there.
     *
     * @param string|null          $plugin    whose address it must be; null for core's own
     * @param array<string, mixed> $arguments
     * @param bool                 $toldToApp the app is told what is read, so its token must allow it too
     * @return array<string, mixed>|null
     * @throws \RuntimeException when it can't be read just now
     */
    private function recordAt(string $path, ?string $plugin, array $arguments, McpPrincipal $principal, bool $toldToApp = false): ?array
    {
        [$concrete, $names] = $this->substitutePath($path, $arguments);
        $matched = $this->router->match(new Request('GET', $concrete))
            ?? ($plugin === null ? $this->router->match(new Request('GET', $this->router->versionedPath($concrete))) : null);
        if ($matched === null || $matched['namespacePrefix'] !== $plugin) {
            return null;
        }
        $permission = $matched['requiredPermission'] ?? null;
        $role       = $matched['requiredRole'] ?? null;
        if (is_string($permission) && $permission !== '') {
            $may = $this->roleChecker->hasPermissionForProfile($principal->userId, $permission, $principal->tenantId);
        } else {
            $may = !is_string($role) || $role === '' || $this->roleChecker->hasRoleForProfile($principal->userId, $role, $principal->tenantId);
        }
        if (!$may || ($toldToApp && (!is_string($permission) || !McpScope::of($principal)->allowsPermission($permission)))) {
            return null;
        }

        $request = $this->buildRequest('GET', $concrete, array_intersect_key($arguments, array_flip($names)), $names, [], $principal);
        try {
            $response = \Whity\Mcp\Auth\McpCallerScope::runAs($request->user, static fn () => ($matched['handler'])($request, $matched['params']));
        } catch (\Throwable $e) {
            throw new \RuntimeException('The record could not be read.', 0, $e);
        }
        if ($response->getStatusCode() >= 500) {
            throw new \RuntimeException('The record could not be read.');
        }
        $answer = $response->getStatusCode() === 200 ? json_decode($response->getBody(), true) : null;
        $record = is_array($answer) && is_array($answer['data'] ?? null) ? $answer['data'] : $answer;

        return is_array($record) ? $record : null;
    }

    /** WHIT-812: on an agent's result, the action to undo and until when. */
    public const META_UNDO = 'dev.whity/undo';

    /**
     * WHIT-931: where a client puts its idempotency key, in the request's
     * `params._meta`. A plain `idempotencyKey` there is accepted too.
     */
    public const META_IDEMPOTENCY_KEY = 'dev.whity/idempotencyKey';

    /**
     * WHIT-2192: what the assistant says about a call that may wait for a person,
     * `{notChecked, against}`, in the request's `params._meta`; `call_operation`
     * takes it as `doubts`. Read by {@see ProposalDoubts}, and unused when the
     * call runs at once.
     */
    public const META_DOUBTS = 'dev.whity/doubts';

    /** WHIT-931: on a result handed back for a retry instead of running again. */
    public const META_REPLAYED = 'dev.whity/replayed';

    /** WHIT-1734: on a private answer, handed over now and kept nowhere. */
    public const META_NOT_KEPT = 'dev.whity/notKept';

    /** WHIT-2352: on a result kept for a retry, of a call its person approved in the chat. */
    public const META_APPROVED_IN_CHAT = 'dev.whity/approvedInChat';

    /**
     * Run a call a person approved (WHIT-784). Every check runs again for the
     * agent and its granting person, in the proposal's tenant; only the Ask-first
     * stop is passed, because the approval is that question answered. Off is
     * still refused: a grant changed since the agent asked wins.
     *
     * @param array<string, mixed> $arguments
     * @param string $which for one item of a list, what tells it apart in the activity (WHIT-1766)
     * @throws McpException
     */
    public function runApproved(McpPrincipal $principal, string $toolName, array $arguments, ?int $proposalId = null, string $which = ''): mixed
    {
        // Also a card from before the tool said so: it does not run.
        if ($this->answersPrivately($toolName)) {
            throw new McpException(ErrorCode::FORBIDDEN, 'It was not done. ' . self::PRIVATE_ANSWER);
        }
        $result = $this->run($principal, $toolName, $arguments, true, proposalId: $proposalId, which: $which);
        if (!self::isPrivate($result)) {
            return $result;
        }

        // WHIT-1734: what this returns is kept on the proposal and read back by
        // the agent, so a private answer stops here. Had the tool said so
        // beforehand, it would not have run (WHIT-1892).
        $this->warn(sprintf(
            "[mcp] %s'%s' ran after a person approved it, and its private answer was given to nobody (tenant %d). Declare 'answersPrivately' => true on it (SDK 1.292), so that it is refused before it runs.",
            ($plugin = $this->pluginOf($toolName)) !== null ? "plugin '{$plugin}' tool " : 'operation ',
            $toolName,
            $principal->tenantId,
        ));
        return self::notKept(
            'The approved call ran. Its answer is private, so no copy was kept and it can not be shown here.',
            is_array($result) && ($result['isError'] ?? false) === true,
        );
    }

    /**
     * What an approved call acts on is still as it was when it was asked for
     * (SDK 1.249): the person approved what the card showed, not what the record
     * became. Nothing to compare when no version was named then.
     *
     * @param array<string, mixed> $arguments
     * @throws McpException
     */
    public function assertUnchanged(McpPrincipal $principal, string $toolName, array $arguments, ?string $version): void
    {
        if ($version === null) {
            return;
        }
        try {
            $now = $this->versionFor($toolName, $arguments, $principal);
        } catch (\RuntimeException) {
            $now = null;
        }
        if ($now !== $version) {
            throw new McpException(ErrorCode::FORBIDDEN, 'It changed after this was asked for, so nothing was done. Ask again to see it as it is now.');
        }
    }

    /**
     * Whether the person has every permission a call needs, now (WHIT-2154).
     *
     * @param list<string> $permissions
     */
    public function personMay(int $profileId, int $tenantId, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (!$this->roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The preview of a waiting call once more, for the person who has to decide
     * (WHIT-1641), or null when it still can't be shown. Never run for a plugin
     * their workspace switched off, or a permission they no longer have. A
     * preview that now answers nothing shows nothing, so it is no success.
     *
     * @param array<string, mixed> $arguments
     * @param list<string>         $permissions what the call needs
     * @return array<array-key, mixed>|null
     */
    public function previewAgain(McpPrincipal $principal, string $toolName, array $arguments, array $permissions): ?array
    {
        if ($this->authoredTools?->get($toolName) !== null
            && $this->workspaceGate?->isToolsetOffForWorkspace($this->authoredTools->toolsetOf($toolName), $principal->tenantId) === true) {
            return null;
        }
        if (!$this->personMay($principal->userId, $principal->tenantId, $permissions)) {
            return null;
        }
        $diff = $this->proposalDiffs?->diffFor($toolName, $arguments, $principal->tenantId, $this->contextFor($principal, $principal->tenantId), $this->callerOf($principal));

        return $diff === [] ? null : $diff;
    }

    /**
     * Run a call for a workspace agent that core itself drives (WHIT-1633: the
     * Whity app's assistant), exactly as if the agent had sent it over MCP:
     * exposure, toolsets, the person's grant (Off refuses, Ask first answers
     * with a proposal waiting in their Approvals, Allowed runs with undo), RBAC
     * and the agent's work meter. The principal comes from the person's
     * assignment as it is now, never from anything the app sends.
     *
     * @param array<string, mixed> $arguments
     * @throws McpException
     */
    public function callAsAgent(McpPrincipal $agent, string $toolName, array $arguments): mixed
    {
        $this->countAgentWork($agent);

        return $this->run($agent, $toolName, $arguments, false);
    }

    /**
     * Undo an agent's action as the person it acted for (WHIT-812). Every check
     * runs again for them: exposure, RBAC, the inverse's own gate. When the
     * operation declared a read, undo is refused if what it would restore
     * changed since the agent's call.
     *
     * @param McpPrincipal         $person a person principal (not an agent)
     * @param array<string, mixed> $action the agent_actions row
     * @throws McpException
     * @throws UndoConflictException
     */
    public function undo(McpPrincipal $person, array $action): mixed
    {
        $inverse = is_array($action['inverse'] ?? null) ? $action['inverse'] : [];

        $read = $inverse['read'] ?? null;
        if (is_array($read) && is_array($inverse['watch'] ?? null)) {
            $current = $this->readJson($person, (string) $read['operation'], is_array($read['arguments'] ?? null) ? $read['arguments'] : []);
            if ($current === null) {
                throw new UndoConflictException('What this changed can no longer be read, so it is not undone.');
            }
            foreach ($inverse['watch'] as $path => $value) {
                [$found, $now] = UndoSpec::pointer($current, (string) $path);
                if (!$found || $now != $value) {
                    throw new UndoConflictException('It has changed since, so undoing it would overwrite a later change.');
                }
            }
        }

        if (is_string($inverse['operation'] ?? null)) {
            // Approved: the person pressed Undo themselves, so it never becomes a
            // request that waits for them while the action reads as undone.
            return $this->run($person, $inverse['operation'], is_array($inverse['arguments'] ?? null) ? $inverse['arguments'] : [], true);
        }

        if (($inverse['handler'] ?? false) === true) {
            $tool    = (string) ($action['tool'] ?? '');
            $authored = $this->authoredTools?->get($tool) ?? [];
            $handler  = $authored['undo']['handler'] ?? null;
            if (!is_callable($handler)) {
                throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$tool}");
            }
            $this->assertPersonMay($person, $authored);
            AuditContext::setActor($person->actor());
            $out = $handler($inverse['result'] ?? null, $action['arguments'] ?? [], $person->tenantId);
            return ['content' => [['type' => 'text', 'text' => is_string($out) ? $out : (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]]];
        }

        throw new McpException(ErrorCode::INVALID_PARAMS, 'This action has no inverse.');
    }

    /**
     * Whether an authored tool runs under {@see ReadLabelGuard}: it says it is
     * read-only and its toolset is a directory connector (WHIT-1670).
     *
     * @phpstan-assert-if-true !null $this->readLabels
     */
    private function labelledRead(string $toolName): bool
    {
        if ($this->readLabels === null || $this->authoredTools === null) {
            return false;
        }
        $tool = $this->authoredTool($toolName);
        return is_array($tool['annotations'] ?? null)
            && ($tool['annotations']['readOnlyHint'] ?? false) === true
            && $this->authoredTools->isGuided($this->authoredTools->toolsetOf($toolName));
    }

    /**
     * Run a HAND-AUTHORED tool (SDK 1.43).
     *
     * Deliberately parallel to {@see self::executeResolved()} in the order it
     * does things — validate the schema, enforce RBAC, then run — because the
     * two paths must be equally strict and the easiest way to keep them so is
     * for them to read the same way.
     *
     * What differs is where authority comes from. A derived tool inherits the
     * matched ROUTE's `requiredPermission`/`requiredRole`; an authored tool has
     * no route, so the requirement is the one its descriptor declared. The
     * registry has already refused any descriptor that declared no audience at
     * all, so by the time execution reaches here the tool is either gated or
     * deliberately marked open.
     *
     * @param array<string, mixed> $arguments
     * @param array{name: string, description: string, inputSchema: array<string, mixed>, handler: callable, requiredRole: ?string, requiredPermission: ?string, plugin: string, annotations: ?array<string, bool|string>} $tool
     * @return array{content: list<array{type: string, text: string}>, isError?: bool}
     * @throws McpException On RBAC failure.
     */
    private function executeAuthored(
        string $toolName,
        array $arguments,
        array $tool,
        McpPrincipal $principal,
    ): array {
        // The SAME validator, against the SAME schema tools/list advertised, so
        // a handler can never be handed arguments the published schema said
        // were impossible.
        $invalid = $this->validateArguments($toolName, $tool['inputSchema'], $arguments);
        if ($invalid !== null) {
            return $invalid;
        }

        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            throw new McpException(ErrorCode::UNAUTHENTICATED, 'No tenant context');
        }

        if (!McpScope::of($principal)->allowsPermission($tool['requiredPermission'])) {
            throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
        }
        if ($tool['requiredPermission'] !== null) {
            if (!$this->roleChecker->hasPermissionForProfile($principal->userId, $tool['requiredPermission'], $tenantId)) {
                throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
            }
        }
        if ($tool['requiredRole'] !== null) {
            if (!$this->roleChecker->hasRoleForProfile($principal->userId, $tool['requiredRole'], $tenantId)) {
                throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
            }
        }

        // BOTH are checked when both are set — an `elseif` here would silently
        // ignore the role whenever a permission was also declared, which reads
        // as "belt and braces" in the descriptor and would be one of them.

        $this->assertPaid($tenantId, ($tool['annotations']['readOnlyHint'] ?? false) !== true);

        // The tenant the gate above was checked in, and the caller, handed to
        // the tool explicitly (SDK 1.46, #1419): without it a plugin's tool
        // could only scope its queries by reaching into TenantContext, a core
        // internal. A handler written for 1.43-1.45 takes one parameter and
        // PHP ignores the extra argument.
        // SDK 1.59 (WHIT-837): and who is calling, so a tool can record
        // "agent X for person Y".
        $context = $this->contextFor($principal, $tenantId);

        try {
            // WHIT-1849: core's services answer a plugin's own tool as they answer a route.
            $result = McpCallerScope::runAs($this->callerOf($principal), static fn (): mixed => ($tool['handler'])($arguments, $context));
        } catch (McpException $e) {
            // A handler that speaks the protocol deliberately (a domain refusal
            // as FORBIDDEN, say) is relayed as it meant it.
            throw $e;
        } catch (Throwable $e) {
            // The guarantee the interface makes: a throwing tool costs its
            // caller an error, not the dispatcher. One plugin's bug must not
            // take down every other tool in the session.
            $this->warn(sprintf(
                "[Mcp] authored tool '%s' from plugin '%s' threw %s: %s",
                $toolName,
                $tool['plugin'],
                $e::class,
                $e->getMessage(),
            ));

            throw new McpException(ErrorCode::INTERNAL_ERROR, "Tool '{$toolName}' failed");
        }

        return $this->asToolResult($result);
    }

    /**
     * Wrap a handler's return value in the MCP tool-result envelope.
     *
     * A handler returns domain data, not protocol. Making it construct the
     * envelope itself would put the protocol shape into every plugin, where a
     * mistake surfaces to the model as a malformed response rather than as a
     * plugin bug.
     */
    /** @return array{content: list<array{type: string, text: string}>, _meta?: array<string, mixed>} */
    private function asToolResult(mixed $result): array
    {
        if ($result instanceof PrivateAnswer) {
            return $this->asToolResult($result->value) + ['_meta' => [self::META_NOT_KEPT => true]];
        }
        if (is_string($result)) {
            return ['content' => [['type' => 'text', 'text' => $result]]];
        }

        return ['content' => [[
            'type' => 'text',
            'text' => json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                ?: '{}',
        ]]];
    }

    /**
     * Check and coerce arguments; on failure, the tool error the model sees.
     *
     * A tool execution error, not a protocol error (MCP server/tools, Error
     * Handling): it is the model's mistake to fix, and clients pass these to the
     * model while they may drop a JSON-RPC error. The expected arguments are
     * listed so one retry can get it right instead of a guess per field. The
     * tool is one this caller can already see, so its schema is no secret.
     *
     * @param array<string, mixed>  $schema
     * @param array<string, mixed> &$arguments
     * @return array{content: list<array{type: string, text: string}>, isError: true}|null
     */
    private function validateArguments(string $toolName, array $schema, array &$arguments): ?array
    {
        try {
            $this->schemaValidator->validate($schema, $arguments);
            return null;
        } catch (McpException $e) {
            if ($e->errorCode !== ErrorCode::INVALID_PARAMS) {
                throw $e;
            }
        }

        $text = "Invalid arguments for {$toolName}: {$e->getMessage()}.";
        $expected = self::describeArguments($schema);
        if ($expected !== '') {
            $text .= " Expected: {$expected}.";
        }

        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true];
    }

    /**
     * "id (integer, required), name (string)" from an inputSchema.
     *
     * @param array<string, mixed> $schema
     */
    private static function describeArguments(array $schema): string
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required   = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $parts = [];
        foreach ($properties as $name => $property) {
            $type = is_array($property) && is_string($property['type'] ?? null) ? $property['type'] : 'any';
            $parts[] = $name . ' (' . $type . (in_array($name, $required, true) ? ', required' : '') . ')';
        }
        return implode(', ', $parts);
    }

    private function warn(string $message): void
    {
        error_log($message);
    }

    /**
     * @param array<string, mixed>|null $params
     * @throws McpException On protocol-level failures (invalid params, unknown tool, forbidden).
     */
    public function __invoke(?array $params, ?string $bearerToken): mixed
    {
        // 1. Validate params.
        $toolName = $params['name'] ?? null;
        if (!is_string($toolName) || $toolName === '') {
            throw new McpException(ErrorCode::INVALID_PARAMS, 'Missing required parameter: name');
        }
        /** @var array<string, mixed> $arguments */
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        // 2. Re-validate bearer token to obtain the principal (userId).
        //    The Dispatcher already validated auth at the transport level; the
        //    re-validation here is cheap (cached path) and provides userId for
        //    the per-call permission check without global/static state.
        $principal = $bearerToken !== null
            ? $this->tokenValidator->validateBearerForMcp($bearerToken)
            : null;
        if ($principal === null) {
            throw new McpException(ErrorCode::UNAUTHENTICATED, 'Unauthenticated');
        }

        // WHIT-765: on a split, what is outside it doesn't exist. Unknown, not
        // forbidden, and before anything else looks at the tool.
        $surface = ToolSurfaceRequest::fromParams($params);
        if ($surface->split !== null) {
            $toolset = $this->toolDeriver->findDeclarationByName($toolName) !== null
                ? $this->toolDeriver->toolsetOf($toolName)
                : $this->authoredTools?->toolsetOf($toolName);
            if (!$surface->selects($toolset)) {
                throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$toolName}");
            }
        }

        $unpaid = $this->unpaidPlugin($principal, $toolName);
        if ($unpaid !== null) {
            return $unpaid;
        }

        $doubts = ProposalDoubts::from(is_array($params['_meta'] ?? null) ? $params['_meta'][self::META_DOUBTS] ?? null : null);
        $chat   = ChatTurn::fromParams($params);
        $key    = self::idempotencyKeyOf($params);
        if ($key === null || $this->callKeys === null) {
            $this->countAgentWork($principal);
            return $this->run($principal, $toolName, $arguments, false, $surface->split, doubts: $doubts, chat: $chat);
        }

        return $this->runOnce($this->callKeys, $principal, $toolName, $arguments, $key, $surface->split, $doubts, $chat);
    }

    private ?\Whity\Core\Plugin\Workspace\UnpaidPluginNotice $unpaidPlugins = null;

    public function setUnpaidPluginNotice(\Whity\Core\Plugin\Workspace\UnpaidPluginNotice $notice): void
    {
        $this->unpaidPlugins = $notice;
    }

    /**
     * The refusal for a tool of a paid plugin that is off here because it is
     * not paid for (WHIT-1960), or null for any other tool. It says what the
     * person can do, which "Unknown tool" does not, and comes before anything
     * runs or is counted. A token kept to other toolsets is not told.
     *
     * @return array{content: list<array{type: string, text: string}>, isError: true}|null
     */
    private function unpaidPlugin(McpPrincipal $principal, string $toolName): ?array
    {
        if ($this->unpaidPlugins === null) {
            return null;
        }
        if ($this->toolDeriver->findDeclarationByName($toolName) !== null) {
            $toolset = $this->toolDeriver->isExposed($toolName) ? $this->toolDeriver->toolsetOf($toolName) : null;
        } else {
            $toolset = $this->authoredTools?->toolsetOf($toolName);
        }
        if ($toolset === null || !McpScope::of($principal)->allowsToolset($toolset, true)) {
            return null;
        }
        $notice = $this->unpaidPlugins->forToolset($toolset, $principal->tenantId, $principal->userId, RequestContext::languageOf($this->languages, $principal->userId));
        if ($notice === null) {
            return null;
        }
        $this->auditLogger?->record('mcp.tools.call', [
            'tenant_id'     => $principal->tenantId,
            'actor_user_id' => $principal->userId,
            'target_type'   => 'tool',
            'metadata'      => ['tool' => $toolName, 'principal_kind' => $principal->principalKind, 'outcome' => 'refused'],
        ]);

        return [
            'content' => [
                ['type' => 'text', 'text' => $notice['message']],
                ['type' => 'text', 'text' => 'Tell the person this in your own answer, and do not call it again until they say it is on.'],
            ],
            'isError' => true,
        ];
    }

    /**
     * The client's idempotency key, or null when it sent none (WHIT-931).
     *
     * @param array<string, mixed>|null $params
     * @throws McpException when the key is there but not a usable string
     */
    private static function idempotencyKeyOf(?array $params): ?string
    {
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $key  = $meta[self::META_IDEMPOTENCY_KEY] ?? $meta['idempotencyKey'] ?? null;
        if ($key === null) {
            return null;
        }
        if (!is_string($key) || trim($key) === '' || strlen($key) > McpCallKeys::MAX_KEY_LENGTH) {
            throw new McpException(ErrorCode::INVALID_PARAMS, 'The idempotency key must be a non-empty string of at most ' . McpCallKeys::MAX_KEY_LENGTH . ' characters.');
        }
        return $key;
    }

    /**
     * Run a call that came with an idempotency key at most once (WHIT-931).
     *
     * The key is claimed before anything runs. A retry while the first call
     * is still running is refused with CALL_IN_PROGRESS; once it is done the
     * retry gets the stored result, marked `dev.whity/replayed`, and counts
     * no agent work. The same key with other arguments is INVALID_PARAMS. A
     * call that fails releases its key, so the same key can try again.
     *
     * A private answer ({@see PrivateAnswer}, WHIT-1734) is never stored: the
     * retry is told it was already handed over. One a GET gave releases the
     * key instead, so the retry reads again, with today's permissions.
     *
     * @param array<string, mixed> $arguments
     * @throws McpException
     */
    private function runOnce(McpCallKeys $keys, McpPrincipal $principal, string $toolName, array $arguments, string $key, ?string $split, ProposalDoubts $doubts, ChatTurn $chat): mixed
    {
        $claim = $keys->claim($principal->tenantId, self::keyOwner($principal), $toolName, $key, McpCallKeys::hashArguments($arguments));

        if ($claim['state'] === 'mismatch') {
            throw new McpException(ErrorCode::INVALID_PARAMS, 'This idempotency key was already used for this tool with other arguments. Use a new key for a new call.');
        }
        if ($claim['state'] === 'running') {
            throw new McpException(ErrorCode::CALL_IN_PROGRESS, 'A call with this idempotency key is still running. Try again shortly with the same key to get its result.');
        }
        if ($claim['state'] === 'done') {
            // #2263: a stored result is handed back only to a caller who may
            // make this call NOW. Every gate run() applies is applied again
            // first: the tool still exists for them, their token's toolsets and
            // permission narrowing, an agent's grant, and the person's RBAC. A
            // revoked permission, a grant turned Off, a disabled plugin or a
            // narrower token of the same person gets the refusal, not the result.
            AuditContext::setActor($principal->actor());
            $since = hrtime(true);
            $end   = ['outcome' => 'ok'];
            try {
                $this->assertMayReplay($principal, $toolName, $arguments, $claim['result']);
            } catch (Throwable $e) {
                $end = self::endedBy($e);
                throw $e;
            } finally {
                $this->auditLogger?->record('mcp.tools.call', [
                    'tenant_id'     => $principal->tenantId,
                    'actor_user_id' => $principal->userId,
                    'target_type'   => 'tool',
                    'metadata'      => ['tool' => $toolName, 'principal_kind' => $principal->principalKind, 'replayed' => true] + $this->sent($toolName, $arguments)
                        + $end + self::took($since)
                        + ($split !== null ? ['split' => $split] : []),
                ]);
            }
            $result = $claim['result'];
            if (is_array($result)) {
                $result['_meta'] = (is_array($result['_meta'] ?? null) ? $result['_meta'] : []) + [self::META_REPLAYED => true];
            }
            return $result;
        }

        $id = $claim['id'];
        try {
            $this->countAgentWork($principal);
            $result = $this->run($principal, $toolName, $arguments, false, $split, doubts: $doubts, chat: $chat);
        } catch (Throwable $e) {
            $this->releaseKey($keys, $id, $principal->tenantId);
            throw $e;
        }

        // A question, or a no, is not what the call answered: the same key goes
        // with the answer, and may try again (WHIT-2352).
        if ((is_array($result) && ($result['isError'] ?? false) === true) || in_array($chat->outcome, [ChatTurn::ASKED, ChatTurn::NOTHING_DONE], true)) {
            $this->releaseKey($keys, $id, $principal->tenantId);
            return $result;
        }
        if ($chat->outcome === ChatTurn::APPROVED && is_array($result)) {
            $result['_meta'] = (is_array($result['_meta'] ?? null) ? $result['_meta'] : []) + [self::META_APPROVED_IN_CHAT => true];
        }
        $kept = $result;
        if (self::isPrivate($result)) {
            if (strtoupper((string) ($this->toolDeriver->findDeclarationByName($toolName)['method'] ?? '')) === 'GET') {
                $this->releaseKey($keys, $id, $principal->tenantId);
                return $result;
            }
            $kept = self::notKept(
                'This call already ran, and its answer was handed over then. The answer is private, so no copy was kept and it can not be given again. '
                    . 'Do not send it again with a new key unless you want the call to run again.',
                true,
            );
        }
        try {
            $keys->finish($id, $principal->tenantId, $kept);
        } catch (Throwable $e) {
            $this->warn("[mcp] storing the result of {$toolName} for its idempotency key failed (tenant {$principal->tenantId}): " . $e->getMessage());
        }
        return $result;
    }

    /**
     * The gates of {@see self::run()}, without running anything, for a caller
     * about to be handed a stored result (#2263). An agent whose grant is now
     * Ask first may have back the proposal it was given before, never the
     * result of a call that ran: that would be the call without the approval.
     *
     * @param array<string, mixed> $arguments
     * @throws McpException
     */
    private function assertMayReplay(McpPrincipal $principal, string $toolName, array $arguments, mixed $stored): void
    {
        [$toolset, $tool, $access, $declaration] = $this->reachable($principal, $toolName);
        // The gate tools/call enforces is the live Router route's.
        $access = ($declaration !== null ? $this->routeGate($declaration, $arguments) : null) ?? $access;

        $this->assertInTokenToolsets($principal, $toolset, $tool);
        if (AgentScopeGrant::appliesTo($principal)) {
            $mode = ToolsListHandler::agentModeFor($tool, $access, $principal);
            if ($mode === AgentScopeGrant::OFF) {
                throw new McpException(ErrorCode::FORBIDDEN, 'This agent is not granted this operation.');
            }
        }
        // Also for a person's own app that asks since (WHIT-1892).
        if ((($mode ?? null) === AgentScopeGrant::ASK || $this->asksFirst($principal, $tool, $toolName, [$arguments])) && !self::isProposalResult($stored) && !self::wasApprovedInChat($stored)) {
            throw new McpException(ErrorCode::FORBIDDEN, 'This operation now needs a person to approve it. Call it again with a new idempotency key.');
        }
        $this->assertPersonMayCall($principal, $access);
    }

    /**
     * The tool as this workspace has it, for a caller about to be refused or
     * answered without a run. Unknown when tools/list would not show it.
     *
     * @return array{0: ?string, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>|null} toolset, tool, access, route declaration
     * @throws McpException
     */
    private function reachable(McpPrincipal $principal, string $toolName): array
    {
        $declaration = $this->toolDeriver->findDeclarationByName($toolName);
        if ($declaration !== null) {
            if (!$this->toolDeriver->isExposed($toolName)) {
                throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$toolName}");
            }

            return [$this->toolDeriver->toolsetOf($toolName), $this->toolDeriver->toolFor($toolName) ?? [], $this->toolDeriver->buildAccessMap()[$toolName] ?? [], $declaration];
        }
        $registry = $this->authoredTools;
        $authored = $registry === null ? null : $registry->get($toolName);
        if ($registry === null || $authored === null) {
            throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$toolName}");
        }
        $toolset = $registry->toolsetOf($toolName);
        if ($this->workspaceGate?->isToolsetOffForWorkspace($toolset, $principal->tenantId) === true) {
            throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$toolName}");
        }

        return [$toolset, $this->authoredTool($toolName), $authored, null];
    }

    /**
     * {@see self::assertPersonMay()}, and the role as well when both are declared.
     *
     * @param array<string, mixed> $access
     * @throws McpException
     */
    private function assertPersonMayCall(McpPrincipal $principal, array $access): void
    {
        $this->assertPersonMay($principal, $access);
        // An authored tool checks its role as well as its permission.
        $role = is_string($access['requiredRole'] ?? null) && $access['requiredRole'] !== '' ? $access['requiredRole'] : null;
        $tenantId = TenantContext::getTenantId();
        if ($role !== null && $tenantId !== null && !$this->roleChecker->hasRoleForProfile($principal->userId, $role, $tenantId)) {
            throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
        }
    }

    /**
     * The access gate of the Router route a derived tool's call resolves to,
     * or null when it resolves to none.
     *
     * @param array<string, mixed> $declaration
     * @param array<string, mixed> $arguments
     * @return array{requiredPermission: ?string, requiredRole: ?string}|null
     */
    private function routeGate(array $declaration, array $arguments): ?array
    {
        $method = strtoupper((string) ($declaration['method'] ?? 'GET'));
        [$concretePath] = $this->substitutePath((string) ($declaration['path'] ?? ''), $arguments);
        $versionedPath = $this->router->versionedPath($concretePath);
        $matched = $this->router->match(new Request($method, $versionedPath));
        if ($matched === null && $versionedPath !== $concretePath) {
            $matched = $this->router->match(new Request($method, $concretePath));
        }
        if ($matched === null) {
            return null;
        }
        return $this->withArgumentPermission($declaration, $arguments, [
            'requiredPermission' => is_string($matched['requiredPermission'] ?? null) ? $matched['requiredPermission'] : null,
            'requiredRole'       => is_string($matched['requiredRole'] ?? null) ? $matched['requiredRole'] : null,
        ]);
    }

    /**
     * $access, with the permission the arguments decide when the route has no gate.
     *
     * @param array<string, mixed> $declaration
     * @param array<string, mixed> $arguments
     * @param array{requiredPermission: ?string, requiredRole: ?string} $access
     * @return array{requiredPermission: ?string, requiredRole: ?string}
     */
    private function withArgumentPermission(array $declaration, array $arguments, array $access): array
    {
        if ($access['requiredPermission'] === null && $access['requiredRole'] === null && $this->argumentPermission !== null) {
            $access['requiredPermission'] = ($this->argumentPermission)(strtoupper((string) ($declaration['method'] ?? 'GET')), (string) ($declaration['path'] ?? ''), $arguments);
            if ($access['requiredPermission'] === '') {
                throw new McpException(ErrorCode::INVALID_PARAMS, 'There is no such record type or action here.');
            }
        }

        return $access;
    }

    /** Whether a result must not be kept anywhere (WHIT-1734). */
    private static function isPrivate(mixed $result): bool
    {
        return is_array($result) && ($result['_meta'][self::META_NOT_KEPT] ?? false) === true;
    }

    /**
     * What is kept in place of a private answer.
     *
     * @return array<string, mixed>
     */
    private static function notKept(string $message, bool $isError): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $message]],
            'isError' => $isError,
            '_meta'   => [self::META_NOT_KEPT => true],
        ];
    }

    /** Whether a stored result is the "waiting for approval" answer {@see self::proposalResult()} builds. */
    private static function isProposalResult(mixed $result): bool
    {
        $text = is_array($result) ? ($result['content'][0]['text'] ?? null) : null;
        $decoded = is_string($text) ? json_decode($text, true) : null;

        return is_array($decoded) && is_array($decoded['proposal'] ?? null)
            && ($decoded['proposal']['status'] ?? null) === AgentProposalRepository::WAITING;
    }

    /** Whether a stored result is of a call its person approved in the chat, so its retry may have it back. */
    private static function wasApprovedInChat(mixed $result): bool
    {
        return is_array($result) && ($result['_meta'][self::META_APPROVED_IN_CHAT] ?? false) === true;
    }

    private function releaseKey(McpCallKeys $keys, int $id, int $tenantId): void
    {
        try {
            $keys->release($id, $tenantId);
        } catch (Throwable $e) {
            $this->warn("[mcp] releasing an idempotency key failed (tenant {$tenantId}): " . $e->getMessage());
        }
    }

    /**
     * Whose keys these are: an agent for its person, or the person. Two agents
     * of one person, or one agent for two people, never share a key.
     */
    private static function keyOwner(McpPrincipal $principal): string
    {
        return $principal->isAgent()
            ? 'agent:' . $principal->agentPrincipalId() . '@' . $principal->userId
            : 'profile:' . $principal->userId;
    }

    /**
     * One agent tool call is one unit of agent work (WHIT-932).
     *
     * Counted when the agent asks, whether the call runs at once or waits for
     * its person as a proposal: the agent did the work of asking either way.
     * Approving a proposal later is the person's act and counts nothing more.
     * Never refuses, and a counting failure never stops the call.
     */
    private function countAgentWork(McpPrincipal $principal): void
    {
        $startedRun = $this->recordUsage($principal);

        if ($this->agentWork === null || !$principal->isAgent()) {
            return;
        }
        // With the usage ledger, the allowance is on runs (BM.3: 300 agent
        // runs a month), so the meter that warns is spent once per run.
        if ($this->usage !== null && !$startedRun) {
            return;
        }

        try {
            $this->agentWork->record($principal->tenantId, [EntitlementRegistry::AGENTS_RUNS_PER_MONTH]);
        } catch (\Throwable $e) {
            $this->warn('Could not count agent work: ' . $e->getMessage());
        }
    }

    /**
     * Into the usage ledger; a failure there never stops the call. Returns
     * whether an agent's call started a run.
     */
    private function recordUsage(McpPrincipal $principal): bool
    {
        if ($this->usage === null) {
            return false;
        }
        try {
            if ($principal->isAgent()) {
                return $this->usage->agentCalled($principal->tenantId, $principal->agentPrincipalId());
            }
            $this->usage->personCalled($principal->tenantId);
        } catch (Throwable $e) {
            $this->warn('Could not record usage: ' . $e->getMessage());
        }

        return false;
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws McpException
     */
    private function run(McpPrincipal $principal, string $toolName, array $arguments, bool $approved, ?string $split = null, ?int $proposalId = null, string $which = '', ?ProposalDoubts $doubts = null, ?ChatTurn $chat = null): mixed
    {
        // Route the AI principal into AuditContext so that any hook-fired audit
        // entries (e.g. user.created by a mutation tool) also capture the MCP
        // actor rather than null.
        // WHIT-753: the actor is the principal's: the person, or an agent for them.
        AuditContext::setActor($principal->actor());

        // WHIT-1763: how the call ended, for its audit entry. A call that fails
        // reads the same as one that worked otherwise.
        $since  = hrtime(true);
        $end    = ['outcome' => 'error'];
        $status = null;

        // 3. Resolve tool name → route declaration, or a hand-authored tool.
        //
        // DERIVED IS TRIED FIRST, matching the collision rule the registry
        // enforces: a route-backed name is the one the OpenAPI document and the
        // typed clients already describe, so it must be the one that answers.
        // Checking authored first would let a plugin shadow a published
        // operation by naming a tool after it.
        $declaration = $this->toolDeriver->findDeclarationByName($toolName);
        // A tool tools/list would not show is not callable by name either
        // (ADR-0006 §4, WHIT-695). Answered as unknown, not forbidden: there is
        // nothing here for this caller, whoever they are.
        if ($declaration !== null && !$this->toolDeriver->isExposed($toolName)) {
            throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$toolName}");
        }
        if ($declaration === null) {
            $authored = $this->authoredTools?->get($toolName);
            if ($authored !== null && $this->workspaceGate?->isToolsetOffForWorkspace($this->authoredTools->toolsetOf($toolName), $principal->tenantId) === true) {
                throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$toolName}");
            }
            if ($authored !== null) {
                try {
                    $this->assertInTokenToolsets($principal, $this->authoredTools->toolsetOf($toolName), $this->authoredTool($toolName));
                    $proposal = $this->assertAgentMayRun($principal, $toolName, $arguments, $this->authoredTool($toolName), $authored, $approved, $this->authoredTools->toolsetOf($toolName), doubts: $doubts, chat: $chat);
                    if ($proposal !== null) {
                        $end = ['outcome' => $chat?->outcome === ChatTurn::NOTHING_DONE ? 'refused' : 'waiting'];
                        return $proposal;
                    }
                    $result = $this->withUndo(
                        $principal,
                        $toolName,
                        $arguments,
                        $proposalId,
                        UndoSpec::fromAuthored($authored['undo'] ?? null),
                        $this->summaryOf($toolName, $authored) . $which,
                        $authored['requiredPermission'],
                        fn (): mixed => $this->labelledRead($toolName)
                            ? $this->readLabels->run(fn (): array => $this->executeAuthored($toolName, $arguments, $authored, $principal))
                            : $this->executeAuthored($toolName, $arguments, $authored, $principal),
                        $chat?->outcome === ChatTurn::APPROVED,
                    );
                    $end = self::endedWith($result, null);
                    return $result;
                } catch (Throwable $e) {
                    $end = self::endedBy($e);
                    throw $e;
                } finally {
                    $this->auditLogger?->record('mcp.tools.call', [
                        'tenant_id'     => $principal->tenantId,
                        'actor_user_id' => $principal->userId,
                        'target_type'   => 'tool',
                        'metadata'      => [
                            'tool'   => $toolName,
                            // ADR-0006 §6: which kind of principal called.
                            'principal_kind' => $principal->principalKind,
                            // WHIT-765: which split it came in on, if any.
                            'split' => $split,
                            // Named so an authored tool is distinguishable in
                            // the trail: it ran plugin code directly rather
                            // than dispatching through the router, so "which
                            // route did this hit" has no answer for it.
                            'plugin' => $authored['plugin'],
                        ] + $this->sent($toolName, $arguments) + $end + self::took($since),
                    ]);
                }
            }

            throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$toolName}");
        }

        // From here the tool is known — audit the invocation regardless of
        // outcome (RBAC denial, handler error, or success).
        try {
            $this->assertInTokenToolsets($principal, $this->toolDeriver->toolsetOf($toolName), $this->toolDeriver->toolFor($toolName) ?? []);
            // WHIT-1988: something only a person does is refused now, not held for one to approve.
            if (is_string($declaration['personOnlyReason'] ?? null)) {
                $end = ['outcome' => 'refused'];
                return self::notAsked($declaration['personOnlyReason']);
            }
            $access   = $this->withArgumentPermission($declaration, $arguments, $this->toolDeriver->buildAccessMap()[$toolName] ?? ['requiredRole' => null, 'requiredPermission' => null]);
            $proposal = $this->assertAgentMayRun($principal, $toolName, $arguments, $this->toolDeriver->toolFor($toolName) ?? [], $access, $approved, $this->toolDeriver->toolsetOf($toolName), $this->recordPluginOf(is_string($declaration['path'] ?? null) ? $declaration['path'] : null, $arguments), $doubts, $chat);
            if ($proposal !== null) {
                $end = ['outcome' => ($proposal['isError'] ?? false) === true || $chat?->outcome === ChatTurn::NOTHING_DONE ? 'refused' : 'waiting'];
                return $proposal;
            }
            $result = $this->withUndo(
                $principal,
                $toolName,
                $arguments,
                $proposalId,
                // WHIT-2154: what waited before it went has had its time to be taken back.
                \Whity\Core\Agent\HeldRun::active() ? null : $this->toolDeriver->undoFor($toolName),
                ($this->toolDeriver->toolFor($toolName)['description'] ?? $toolName) . $which,
                $access['requiredPermission'],
                function () use ($toolName, $arguments, $declaration, $principal, &$status): mixed {
                    return $this->executeResolved($toolName, $arguments, $declaration, $principal, $status);
                },
                $chat?->outcome === ChatTurn::APPROVED,
            );
            $end = self::endedWith($result, $status);
            return $result;
        } catch (Throwable $e) {
            $end = self::endedBy($e);
            throw $e;
        } finally {
            $this->auditLogger?->record('mcp.tools.call', [
                'tenant_id'    => $principal->tenantId,
                'actor_user_id' => $principal->userId,
                'target_type'  => 'tool',
                'metadata'     => ['tool' => $toolName, 'principal_kind' => $principal->principalKind] + $this->sent($toolName, $arguments) + ($split !== null ? ['split' => $split] : []) + $end + self::took($since),
            ]);
        }
    }

    /**
     * How a call that answered ended (WHIT-1763): `ok`, `refused` (the
     * arguments or the operation said no) or `error` (it broke), with the
     * operation's HTTP status when it has one. Never what it answered.
     *
     * @return array{outcome: string, status?: int}
     */
    private static function endedWith(mixed $result, ?int $status): array
    {
        $failed = is_array($result) && ($result['isError'] ?? false) === true;

        return ['outcome' => !$failed ? 'ok' : (($status ?? 0) >= 500 ? 'error' : 'refused')]
            + ($status !== null ? ['status' => $status] : []);
    }

    /** @return array{outcome: string} */
    private static function endedBy(Throwable $e): array
    {
        return ['outcome' => $e instanceof McpException && $e->errorCode !== ErrorCode::INTERNAL_ERROR ? 'refused' : 'error'];
    }

    /** @return array{duration_ms: int} */
    private static function took(int|float $since): array
    {
        return ['duration_ms' => (int) round((hrtime(true) - $since) / 1_000_000)];
    }

    /**
     * The person behind the principal may make this call: the token's
     * permission narrowing, then RBAC, as the execution path checks them.
     *
     * @param array<string, mixed> $access
     * @throws McpException
     */
    private function assertPersonMay(McpPrincipal $principal, array $access): void
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            throw new McpException(ErrorCode::UNAUTHENTICATED, 'No tenant context');
        }
        $permission = is_string($access['requiredPermission'] ?? null) && $access['requiredPermission'] !== '' ? $access['requiredPermission'] : null;
        $role       = is_string($access['requiredRole'] ?? null) && $access['requiredRole'] !== '' ? $access['requiredRole'] : null;

        if (!McpScope::of($principal)->allowsPermission($permission)) {
            throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
        }
        if ($permission !== null) {
            if (!$this->roleChecker->hasPermissionForProfile($principal->userId, $permission, $tenantId)) {
                throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
            }
        } elseif ($role !== null && !$this->roleChecker->hasRoleForProfile($principal->userId, $role, $tenantId)) {
            throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
        }
    }

    /**
     * Run $execute, and record what an agent did (WHIT-812): an approved
     * proposal always, and any run of an operation that declares an undo,
     * with what its inverse needs. When it can be undone the result gains
     * `_meta['dev.whity/undo'] = {actionId, until, windowSeconds}`.
     *
     * Undo is offered only when it can be built: a read that fails before the
     * call, or an inverse argument that points at nothing, records the action
     * as one that can't be undone. Recording never fails the call itself.
     *
     * A private answer (WHIT-1734) is not undone either: the record would hold
     * parts of it. Nor is a call whose "before" could only be read privately.
     *
     * @param array<string, mixed> $arguments
     * @param \Closure(): mixed   $execute
     * @param bool                 $inChat  the person approved it in the app's chat: recorded as an approved proposal is
     */
    private function withUndo(McpPrincipal $principal, string $toolName, array $arguments, ?int $proposalId, ?UndoSpec $spec, string $summary, ?string $permission, \Closure $execute, bool $inChat = false): mixed
    {
        // A person's own app is recorded only for what they approved (WHIT-1892).
        if ($this->actions === null || ($proposalId === null && !$inChat && (!AgentScopeGrant::appliesTo($principal) || $spec === null))) {
            return $execute();
        }
        $approved    = $proposalId !== null || $inChat;
        $actor       = $inChat ? ConnectedApps::askerOf($principal) : $principal->agentPrincipalId();
        $permissions = $permission !== null && $permission !== '' ? [$permission] : [];
        $plain       = function (mixed $result) use ($principal, $actor, $toolName, $arguments, $proposalId, $summary, $permissions): mixed {
            if (is_array($result) && ($result['isError'] ?? false) !== true) {
                try {
                    $this->actions->record($principal->tenantId, $actor, $principal->userId, $proposalId, $toolName, SecretFields::cover($arguments), $summary, $permissions, null, null);
                } catch (\Throwable $e) {
                    error_log("[mcp] recording {$toolName} failed (tenant {$principal->tenantId}): " . $e->getMessage());
                }
            }
            return $result;
        };
        if ($spec === null) {
            return $plain($execute());
        }

        $readArguments = null;
        $before        = null;
        if ($spec->readOperation !== null) {
            $readArguments = UndoSpec::resolve($spec->readArguments, ['arguments' => $arguments]);
            $before        = $readArguments !== null ? $this->readJson($principal, $spec->readOperation, $readArguments) : null;
            if ($before === null) {
                return $approved ? $plain($execute()) : $execute();
            }
        }

        $result = $execute();
        if (!is_array($result) || ($result['isError'] ?? false) === true) {
            return $result;
        }
        if (self::isPrivate($result)) {
            return $approved ? $plain($result) : $result;
        }

        try {
            $text      = $result['content'][0]['text'] ?? null;
            $decoded   = is_string($text) ? json_decode($text, true) : null;
            $answer    = is_array($decoded) ? $decoded : [];
            $document  = ['arguments' => $arguments, 'result' => $answer, 'before' => $before ?? []];
            $inverse   = ['operation' => $spec->operation];

            if ($spec->operation !== null) {
                // An authored tool's `operation` without `arguments` takes
                // what the tool answered as the inverse's arguments.
                $inverseArguments = $spec->arguments === [] && $spec->hasHandler === false && $this->toolDeriver->findDeclarationByName($toolName) === null
                    ? $answer
                    : UndoSpec::resolve($spec->arguments, $document);
                if ($inverseArguments === null) {
                    error_log("[mcp] undo for {$toolName} not offered: an inverse argument points at nothing");
                    return $approved ? $plain($result) : $result;
                }
                $inverse['arguments'] = $inverseArguments;
            } else {
                $inverse['handler'] = true;
                $inverse['result']  = $answer;
            }

            // A read operation with no resolved arguments returned above.
            if ($spec->readOperation !== null) {
                $after = $this->readJson($principal, $spec->readOperation, $readArguments);
                if ($after !== null) {
                    $watch = [];
                    foreach ($spec->watchedPaths() as $path) {
                        $watch[$path] = UndoSpec::pointer($after, $path)[1];
                    }
                    $inverse['read']  = ['operation' => $spec->readOperation, 'arguments' => $readArguments];
                    $inverse['watch'] = $watch;
                }
            }

            $id = $this->actions->record(
                $principal->tenantId,
                $actor,
                $principal->userId,
                $proposalId,
                $toolName,
                $arguments,
                $summary,
                $permissions,
                $inverse,
                $spec->windowSeconds,
            );
        } catch (\Throwable $e) {
            error_log("[mcp] recording undo for {$toolName} failed (tenant {$principal->tenantId}): " . $e->getMessage());
            return $result;
        }

        $result['_meta'] = (is_array($result['_meta'] ?? null) ? $result['_meta'] : []) + [self::META_UNDO => [
            'actionId'      => $id,
            'until'         => gmdate('Y-m-d\TH:i:s\Z', time() + $spec->windowSeconds),
            'windowSeconds' => $spec->windowSeconds,
        ]];
        return $result;
    }

    /**
     * Run a read as $principal and return its JSON body, or null when it
     * failed, answered privately (what is read here is stored for undo) or
     * answered something that is not a JSON object.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>|null
     */
    private function readJson(McpPrincipal $principal, string $operation, array $arguments): ?array
    {
        try {
            $result = $this->run($principal, $operation, $arguments, false);
        } catch (McpException) {
            return null;
        }
        if (!is_array($result) || ($result['isError'] ?? false) === true || self::isPrivate($result)) {
            return null;
        }
        $text    = $result['content'][0]['text'] ?? null;
        $decoded = is_string($text) ? json_decode($text, true) : null;
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * What the activity log keeps of a call's arguments: the number of the
     * record it was about, and which of the operation's own fields were sent
     * (WHIT-2052). Never a value, nor a name the operation doesn't have: the
     * log is sealed, so nothing could be taken out of it later.
     *
     * @param array<string, mixed> $arguments
     * @return array{record?: int, fields: list<string>, other_fields?: int}
     */
    private function sent(string $toolName, array $arguments): array
    {
        $record = ProposalSubjects::idOf($arguments);

        $schema = $this->toolDeriver->getToolInputSchema($toolName) ?? $this->authoredTool($toolName)['inputSchema'] ?? null;

        return ($record !== null ? ['record' => $record] : []) + SecretFields::sent($arguments, is_array($schema) ? $schema : []);
    }

    /**
     * WHIT-753, WHIT-784: what an agent's scope grant lets it do with this
     * tool. Off is refused. Ask first is not executed: it is stored as a
     * proposal for the granting person, and the proposal is the call's result.
     * Returns that result, or null when the call may run now.
     *
     * Checked only after every other gate (exposure, token toolsets), and
     * before RBAC runs in the execution path, which approval repeats.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $access
     * @return array<string, mixed>|null
     * @throws McpException
     */
    private function assertAgentMayRun(McpPrincipal $principal, string $toolName, array $arguments, array $tool, array $access, bool $approved, ?string $toolset = null, ?string $recordPlugin = null, ?ProposalDoubts $doubts = null, ?ChatTurn $chat = null): ?array
    {
        // WHIT-1670: a toolset that declared `writesNeedApproval` turns every
        // write an AI app asks for into a proposal, whoever's app it is.
        $areaApproval = $this->writeNeedsApproval($toolset, $tool, $recordPlugin);
        if (!AgentScopeGrant::appliesTo($principal)) {
            if ($approved) {
                return null;
            }
            // One question, whichever of the two asks for it. What an area
            // holds for approval keeps running as it did; what the connection
            // holds runs as the person's own app (WHIT-1892).
            if ($areaApproval) {
                return $this->propose($principal, $toolName, $arguments, $tool, $access, doubts: $doubts, chat: $chat);
            }
            return $this->asksFirst($principal, $tool, $toolName, [$arguments])
                ? $this->propose($principal, $toolName, $arguments, $tool, $access, $principal->principalKind, $doubts, $chat)
                : null;
        }
        $mode = ToolsListHandler::agentModeFor($tool, $access, $principal);
        if ($mode === AgentScopeGrant::OFF) {
            throw new McpException(ErrorCode::FORBIDDEN, 'This agent is not granted this operation.');
        }
        if ($approved || ($mode === AgentScopeGrant::ALLOW && !$areaApproval && !$this->asksFirst($principal, $tool, $toolName, [$arguments]))) {
            return null;
        }
        return $this->propose($principal, $toolName, $arguments, $tool, $access, doubts: $doubts);
    }

    /**
     * Whether this call waits because of who asks: the person's choice for the
     * app, or the workspace's for all of them (WHIT-1892). Reads never wait.
     * What only a person may set off waits whatever was chosen, each time.
     *
     * @param array<string, mixed>       $tool
     * @param list<array<string, mixed>> $calls the arguments of each call
     */
    private function asksFirst(McpPrincipal $principal, array $tool, string $toolName, array $calls): bool
    {
        if ($principal->principalKind !== 'session' && array_filter($calls, static fn (array $arguments): bool => TaskaatTools::alwaysWaits($toolName, $arguments)) !== []) {
            return true;
        }

        return $this->askFirst !== null && AskFirst::changes($tool) && $this->askFirst->asks($principal);
    }

    /**
     * Whether a write in $toolset waits for a person (WHIT-1670): the tool
     * changes data and its toolset, or one it sits under, declared
     * `writesNeedApproval`, or it changes the records of a plugin that did.
     * Reads never wait.
     *
     * @param array<string, mixed> $tool
     */
    private function writeNeedsApproval(?string $toolset, array $tool, ?string $recordPlugin = null): bool
    {
        if ($this->authoredTools === null) {
            return false;
        }
        return AskFirst::changes($tool) && (($toolset !== null && $this->authoredTools->writesNeedApproval($toolset))
            || ($recordPlugin !== null && $this->authoredTools->recordsNeedApproval($recordPlugin)));
    }

    /**
     * Stores the call as a proposal for the person the caller acts for, and
     * answers with it (WHIT-784). Approving it runs the call as they asked.
     *
     * Everyday work of a person's own app is asked in its chat instead, where the
     * app can show Whity's question (WHIT-2352). Null: they just said yes there,
     * and the call runs now.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $access
     * @param string|null          $runsAs the kind of the person's own app the approved call runs as; null: an agent
     * @return array<string, mixed>|null
     * @throws McpException
     */
    private function propose(McpPrincipal $principal, string $toolName, array $arguments, array $tool, array $access, ?string $runsAs = null, ?ProposalDoubts $doubts = null, ?ChatTurn $chat = null): ?array
    {
        if ($this->proposals === null) {
            throw new McpException(ErrorCode::FORBIDDEN, 'This operation needs a person to approve it, and approvals are not available here.');
        }

        $refused = $this->pluginRefusal($principal->tenantId, $toolName);
        // WHIT-825: nor a call its person could not make. An agent never
        // reaches past the person it acts for; approval checks again anyway.
        $this->assertPersonMay($principal, $access);
        if ($refused !== null) {
            return $refused;
        }
        $this->assertPaidToAsk($principal->tenantId, $toolName, $arguments);
        if ($this->answersPrivately($toolName)) {
            return self::notAsked('Nothing was asked for. ' . self::PRIVATE_ANSWER);
        }

        // The schema is checked now, so a person is never asked to approve a
        // call that could not run.
        $schema  = is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : ['type' => 'object'];
        $invalid = $this->validateArguments($toolName, $schema, $arguments);
        if ($invalid !== null) {
            return $invalid;
        }

        $refused = $this->refusedBeforehand($principal, $toolName, $arguments);
        if ($refused !== null) {
            return $refused;
        }

        $permission = is_string($access['requiredPermission'] ?? null) ? $access['requiredPermission'] : null;
        $summary    = $this->summaryOf($toolName, $tool);

        // WHIT-931: the same call asked again (a retry with no key) while the
        // first is still waiting is that proposal, not a second card.
        // Read before the preview: a change between the two is then caught, not missed.
        try {
            $version = $this->versionFor($toolName, $arguments, $principal);
        } catch (\RuntimeException) {
            return self::notAsked('What this would change could not be read just now, so nothing was asked for. Try again.');
        }

        // A card for what the record was before is another card.
        $hash    = McpCallKeys::hashArguments($version === null ? $arguments : ['call' => $arguments, 'version' => $version]);
        $asker   = ConnectedApps::askerOf($principal);
        if ($chat?->code !== null && $chat->answer !== null && $chat->answer !== ChatTurn::YES) {
            $this->chatQuestions?->decline($chat->code, $principal->tenantId, $principal->userId, $asker, $toolName, McpCallKeys::hashArguments($arguments));

            return self::nothingDone($chat, $chat->answer === 'cancel'
                ? 'Nothing was done: the person closed the question without answering. Ask them in your own words whether they still want it before you call it again.'
                : 'Nothing was done: the person said no. Do not ask again unless they want it after all.');
        }
        $waiting = $this->proposals->findWaitingCall($principal->tenantId, $asker, $principal->userId, $toolName, $hash);
        if ($waiting !== null) {
            return $this->proposalResult($principal, $waiting['id'], $waiting['summary'], $waiting['permissions'], true);
        }

        $preview     = null;
        $makePreview = function () use (&$preview, $principal, $toolName, $arguments): array {
            return $preview ??= $this->proposalDiffs?->preview($toolName, $arguments, $principal->tenantId, $this->contextFor($principal, $principal->tenantId), $this->callerOf($principal)) ?? ['diff' => null, 'failed' => false];
        };
        $inChat = $this->askInChat($principal, $toolName, $arguments, $tool, $version, $runsAs !== null, $makePreview, $chat);
        if (is_array($inChat)) {
            return $inChat;
        }
        if ($inChat === true) {
            return null;
        }
        $why     = $inChat;
        $preview = $makePreview();
        $id = $this->proposals->create(
            $principal->tenantId,
            $asker,
            $principal->userId,
            $toolName,
            $arguments,
            array_values(array_filter($principal->scope, 'is_string')),
            $permission !== null ? [$permission] : [],
            $summary,
            diff: $preview['diff'],
            previewFailed: $preview['failed'],
            // WHIT-812: the card says how long it can be undone once it runs.
            undoWindowSeconds: is_int($tool['_meta'][ToolSurface::META_UNDO_WINDOW] ?? null) ? $tool['_meta'][ToolSurface::META_UNDO_WINDOW] : null,
            argumentsHash: $hash,
            itemVersion: $version,
            principalKind: $runsAs,
            doubts: $doubts,
        );
        if ($id === 0) {
            // An identical call stored its proposal between the lookup and now.
            $waiting = $this->proposals->findWaitingCall($principal->tenantId, $asker, $principal->userId, $toolName, $hash);
            if ($waiting === null) {
                throw new McpException(ErrorCode::INTERNAL_ERROR, 'The proposal could not be stored.');
            }
            return $this->proposalResult($principal, $waiting['id'], $waiting['summary'], $waiting['permissions'], true);
        }

        return $this->proposalResult($principal, $id, $summary, $permission !== null ? [$permission] : [], false, $why);
    }

    /**
     * Asks the person in the app's chat, or takes the answer they gave there
     * (WHIT-2352). What decides is read again with each call: the person's choice,
     * the workspace's rule, the record, and, before this, their permission and the
     * workspace's plan.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $tool
     * @param bool $connectionAsks false when the area asks, which the chat never settles
     * @param \Closure(): array{diff: array<array-key, mixed>|null, failed: bool} $preview
     * @return array<string, mixed>|true|string the call's answer, true when it may run now, or why it waits in Whity
     */
    private function askInChat(McpPrincipal $principal, string $toolName, array $arguments, array $tool, ?string $version, bool $connectionAsks, \Closure $preview, ?ChatTurn $chat): array|true|string
    {
        if ($this->askFirst === null || $this->chatQuestions === null || $chat === null || AgentScopeGrant::appliesTo($principal)) {
            return '';
        }
        if ($this->askFirst->required($principal->tenantId)) {
            return 'This workspace has AI apps approved in Whity. ';
        }
        // Where only the area asks, the person's choice is not why it waits.
        if ($connectionAsks && $this->askFirst->modeFor($principal) !== AskFirst::CHAT) {
            return 'Changes by this app are approved in Whity. ';
        }
        if (!$connectionAsks || TaskaatTools::alwaysWaits($toolName, $arguments) || !$this->isForTheChat($toolName, $tool) || ChatChanges::sendsMore($arguments)) {
            return 'This is not one of the everyday changes that can be approved in the chat, so it is approved in Whity. ';
        }
        if (!$chat->canAsk) {
            return 'This app can not show Whity\'s question in the chat, so it is approved in Whity. ';
        }

        $asker   = ConnectedApps::askerOf($principal);
        $hash    = McpCallKeys::hashArguments($arguments);
        $changed = false;
        if ($chat->code !== null && $chat->answer === ChatTurn::YES) {
            $answer = $this->chatQuestions->accept($chat->code, $principal->tenantId, $principal->userId, $asker, $toolName, $hash, $version);
            if ($answer === ChatQuestions::OK) {
                $chat->outcome = ChatTurn::APPROVED;
                $record        = ProposalSubjects::idOf($arguments);
                $this->auditLogger?->record('mcp.change.approved_in_chat', [
                    'tenant_id'     => $principal->tenantId,
                    'actor_user_id' => $principal->userId,
                    'target_type'   => 'mcp_app',
                    'target_id'     => $this->connectedApps?->callingApp($principal)?->id,
                    'metadata'      => ['name' => $this->appName($principal), 'tool' => $toolName, 'way' => 'question'] + ($record !== null ? ['record' => $record] : []),
                ]);

                return true;
            }
            if ($answer !== ChatQuestions::OUTDATED) {
                return self::nothingDone($chat, match ($answer) {
                    ChatQuestions::USED => 'Nothing was done now: this answer was already used, and it counts once. See what the change did before you ask for it again.',
                    ChatQuestions::LATE => 'Nothing was done: the answer came too late. Call it again to ask once more.',
                    default             => 'Nothing was done: this answer is not for this change. Call it again without requestState to ask for it.',
                }, true);
            }
            $changed = true;
        }

        if (!$this->chatQuestions->mayAsk($principal->tenantId, $principal->userId, $asker)) {
            return 'This app asked many questions in the chat within an hour, so the rest is approved in Whity. ';
        }
        $text  = null;
        $shown = $preview();
        if (!$shown['failed']) {
            $language = RequestContext::languageOf($this->languages, $principal->userId);
            $titles   = $this->authoredTools?->get($toolName)['titles'] ?? [];
            $declared = $this->toolDeriver->findDeclarationByName($toolName);
            $name     = ToolCatalogue::forPeople(['name' => $toolName] + $tool, null, $declared === null ? $titles : [], $declared === null || ($declared['namespacePrefix'] ?? null) !== null);
            $rows     = $shown['diff'];
            $text     = $name['named'] !== true || ($rows !== null && !array_is_list($rows)) ? null : ChatQuestionText::of(
                $language,
                $this->appName($principal),
                $this->proposals?->workspace($principal->tenantId)['name'] ?? null,
                ['en' => (string) $name['plainName'], 'ar' => $name['plainNameAr']],
                $this->recordName($declared, $arguments, $principal),
                $rows === [] ? null : $rows,
                $arguments,
            );
        }
        if ($text === null) {
            return 'It can not be shown in full in the chat, so it is approved in Whity. ';
        }
        if ($changed) {
            $text = ($language === 'ar' ? 'تغيّر السجل بعد سؤالك، ولم يُنفَّذ شيء. ' : 'It changed after you were asked, so nothing was done yet. ') . $text;
        }
        $chat->outcome = ChatTurn::ASKED;

        return [
            'resultType'    => 'input_required',
            'inputRequests' => [ChatTurn::QUESTION => [
                'method' => 'elicitation/create',
                // No fields: the answer is the yes or the no itself.
                'params' => ['mode' => 'form', 'message' => $text, 'requestedSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ]],
            'requestState'  => $this->chatQuestions->ask($principal->tenantId, $principal->userId, $asker, $toolName, $hash, $version),
        ];
    }

    /**
     * Whether an operation is everyday work that may be settled in the chat.
     *
     * @param array<string, mixed> $tool
     */
    private function isForTheChat(string $toolName, array $tool): bool
    {
        $declared   = $this->toolDeriver->findDeclarationByName($toolName);
        $undo       = $tool['_meta'][ToolSurface::META_UNDO_WINDOW] ?? null;
        // The operation's own gate, not one its arguments decided.
        $permission = ($declared !== null ? $this->toolDeriver->buildAccessMap()[$toolName] ?? [] : $this->authoredTools?->get($toolName) ?? [])['requiredPermission'] ?? null;

        return ChatChanges::allows(
            (string) ($declared['method'] ?? ''),
            ($declared['path'] ?? '') . ' ' . $toolName,
            is_string($permission) ? $permission : null,
            is_int($undo) ? $undo : null,
            is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [],
            $this->answersPrivately($toolName),
            // A route wins over a plugin's tool of the same name, so a mark counts only for what runs.
            $declared !== null ? $this->toolDeriver->isEveryday($toolName) : $this->authoredTools?->isEveryday($toolName) === true,
        );
    }

    private function appName(McpPrincipal $principal): string
    {
        return $this->connectedApps?->callingApp($principal)->name ?? 'AI app';
    }

    /**
     * The name of the record a call is about, read as the caller, so the person is
     * not asked about a number. Null when it names none.
     *
     * @param array<string, mixed>|null $declaration
     * @param array<string, mixed>      $arguments
     */
    private function recordName(?array $declaration, array $arguments, McpPrincipal $principal): ?string
    {
        if ($declaration === null || ProposalSubjects::idOf($arguments) === null
            || preg_match('#^(.*\{id(?::[^}]*)?\})(?:/|$)#', (string) ($declaration['path'] ?? ''), $at) !== 1) {
            return null;
        }
        $plugin = $declaration['namespacePrefix'] ?? null;
        try {
            $record = $this->recordAt($at[1], is_string($plugin) ? $plugin : null, $arguments, $principal, true);
        } catch (\RuntimeException) {
            return null;
        }
        foreach (['title', 'name', 'display_name', 'label', 'number'] as $field) {
            $name = $record[$field] ?? null;
            if (is_string($name) && trim($name) !== '') {
                return \Whity\Core\i18n\LocalizedText::decode($name)[RequestContext::languageOf($this->languages, $principal->userId)] ?? (str_starts_with($name, '{') ? null : $name);
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function nothingDone(ChatTurn $chat, string $why, bool $isError = false): array
    {
        $chat->outcome = ChatTurn::NOTHING_DONE;

        return ['content' => [['type' => 'text', 'text' => $why]]] + ($isError ? ['isError' => true] : []);
    }

    /** For a connection that covers several workspaces: the person may be looking at another one. */
    private static function whereItWaits(McpPrincipal $principal, string $workspace): string
    {
        return $principal->allWorkspaces ? "It waits only in the workspace {$workspace}; they switch to it there first. " : '';
    }

    /** For a connection that covers several workspaces, what get_proposal needs to find it again. */
    private static function whereToAsk(McpPrincipal $principal): string
    {
        return $principal->allWorkspaces ? " and workspace {$principal->tenantId}" : '';
    }

    /**
     * What an agent is told about its Ask-first call: the proposal waiting for
     * its person, marked `alreadyWaiting` when it had asked the same before.
     *
     * @param list<string> $permissions
     * @param string       $why         why it waits in Whity and not in the chat (WHIT-2352), ending in a space
     * @return array<string, mixed>
     */
    private function proposalResult(McpPrincipal $principal, int $id, string $summary, array $permissions, bool $alreadyWaiting, string $why = ''): array
    {
        $proposal = [
            'id'            => $id,
            'workspace'     => $this->proposals?->workspace($principal->tenantId),
            'status'        => AgentProposalRepository::WAITING,
            'summary'       => $summary,
            'permissions'   => $permissions,
            'approveAt'     => $this->approvalsUrl,
            'expiresInDays' => intdiv(AgentProposalRepository::LIFETIME_SECONDS, 86400),
        ];
        if ($alreadyWaiting) {
            $proposal['alreadyWaiting'] = true;
        }
        $where = self::whereToAsk($principal);

        return [
            'content' => [[
                'type' => 'text',
                'text' => (string) json_encode([
                    'proposal' => $proposal,
                    'message'  => ($alreadyWaiting
                        ? 'Not done yet: you asked for this already and it is still waiting. Nothing new was added. '
                        : 'Not done yet: nothing has changed. ')
                        . $why
                        . "The person you act for approves or declines it in Whity, under Approvals: {$this->approvalsUrl} . "
                        . self::whereItWaits($principal, $proposal['workspace']['name'] ?? '')
                        . 'Tell them it is waiting, and wait: do not call it again and do not try another way. '
                        . "Afterwards get_proposal with id {$id}{$where} says what they decided. "
                        . 'For the same change to several items, ask once with call_operation_for_list, at most five at a time.',
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]],
        ];
    }

    /**
     * Ask the person for a list of calls to one operation, as one card in their
     * Approvals (WHIT-1766). It always waits, whoever's app asks and whatever the
     * operation is set to: nothing here runs anything.
     *
     * Every item is checked first as a call on its own would be. One that could
     * not run means nothing is asked, and the answer says which and why, so a
     * person is never shown a list that can't be done.
     *
     * @param array<array-key, mixed> $items each one call's arguments
     * @return array<string, mixed>
     * @throws McpException
     */
    public function askForList(McpPrincipal $principal, string $toolName, array $items, ToolSurfaceRequest $surface, ?ProposalDoubts $doubts = null): array
    {
        AuditContext::setActor($principal->actor());
        $since = hrtime(true);
        $end   = ['outcome' => 'error'];
        try {
            $this->countAgentWork($principal);
            $result = $this->storeList($principal, $toolName, $items, $surface, $doubts);
            $end    = ($result['isError'] ?? false) === true ? ['outcome' => 'refused'] : ['outcome' => 'waiting'];
            return $result;
        } catch (Throwable $e) {
            $end = self::endedBy($e);
            throw $e;
        } finally {
            $this->auditLogger?->record('mcp.tools.call', [
                'tenant_id'     => $principal->tenantId,
                'actor_user_id' => $principal->userId,
                'target_type'   => 'tool',
                'metadata'      => ['tool' => $toolName, 'principal_kind' => $principal->principalKind, 'list_of' => count($items)]
                    + ($surface->split !== null ? ['split' => $surface->split] : []) + $end + self::took($since),
            ]);
        }
    }

    /**
     * @param array<array-key, mixed> $items
     * @return array<string, mixed>
     * @throws McpException
     */
    private function storeList(McpPrincipal $principal, string $toolName, array $items, ToolSurfaceRequest $surface, ?ProposalDoubts $doubts): array
    {
        if ($this->proposals === null) {
            throw new McpException(ErrorCode::FORBIDDEN, 'Approvals are not available here, so a list can not be asked for.');
        }
        [$toolset, $tool, $access, $declaration] = $this->reachable($principal, $toolName);
        if ($surface->split !== null && !$surface->selects($toolset)) {
            throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown tool: {$toolName}");
        }
        $this->assertInTokenToolsets($principal, $toolset, $tool);
        $refused = $this->pluginRefusal($principal->tenantId, $toolName);
        if (AgentScopeGrant::appliesTo($principal) && ToolsListHandler::agentModeFor($tool, $access, $principal) === AgentScopeGrant::OFF) {
            throw new McpException(ErrorCode::FORBIDDEN, 'This agent is not granted this operation.');
        }
        if (is_string($declaration['personOnlyReason'] ?? null)) {
            return self::notAsked($declaration['personOnlyReason']);
        }
        if (ToolSurface::readsOnly($tool) || ($tool['annotations']['readOnlyHint'] ?? false) === true) {
            return self::notAsked("{$toolName} only reads, so it needs no approval. Call it directly.");
        }
        if ($this->answersPrivately($toolName)) {
            return self::notAsked('Nothing was asked for. ' . self::PRIVATE_ANSWER);
        }
        $limit = AgentProposalsApiHandler::BULK_LIMIT;
        if ($items === [] || !array_is_list($items) || count($items) > $limit) {
            return self::notAsked("items must be a list of 1 to {$limit} argument objects. Ask for more in another list.");
        }

        $path        = is_string($declaration['path'] ?? null) ? $declaration['path'] : null;
        $undoWindow  = is_int($tool['_meta'][ToolSurface::META_UNDO_WINDOW] ?? null) ? $tool['_meta'][ToolSurface::META_UNDO_WINDOW] : null;
        $schema      = is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : ['type' => 'object'];
        $permissions = [];
        $seen        = [];
        $checked     = [];
        $problems    = [];
        foreach ($items as $i => $arguments) {
            $n = $i + 1;
            if (!is_array($arguments)) {
                $problems[] = "Item {$n}: it must be an object of arguments.";
                continue;
            }
            /** @var array<string, mixed> $arguments */
            $gate = ($declaration !== null ? $this->routeGate($declaration, $arguments) : null) ?? $access;
            $this->assertPersonMayCall($principal, $gate);
            if ($refused !== null) {
                return $refused;
            }
            $this->assertPaidToAsk($principal->tenantId, $toolName, $arguments);
            $permission = is_string($gate['requiredPermission'] ?? null) && $gate['requiredPermission'] !== '' ? $gate['requiredPermission'] : null;
            if ($permission !== null) {
                $permissions[$permission] = true;
            }
            if (ProposalTier::of($permission !== null ? [$permission] : [], $undoWindow) === ProposalTier::NEEDS_VERIFYING) {
                return self::notAsked("{$toolName} can't be asked for in a list: the person confirms it is them for each one. Call it on its own.");
            }
            if (ProposalList::mustBeDecidedAlone($path, $permission, $arguments)) {
                return self::notAsked("{$toolName} can't be asked for in a list: each application is decided on its own.");
            }
            $invalid = $this->validateArguments($toolName, $schema, $arguments);
            if ($invalid !== null) {
                $problems[] = "Item {$n}: " . ProposalList::message($invalid);
                continue;
            }
            $hash = McpCallKeys::hashArguments($arguments);
            if (isset($seen[$hash])) {
                $problems[] = "Item {$n}: it is the same as item {$seen[$hash]}.";
                continue;
            }
            $seen[$hash] = $n;
            $beforehand  = $this->refusedBeforehand($principal, $toolName, $arguments);
            if ($beforehand !== null) {
                $problems[] = "Item {$n}: " . ProposalList::message($beforehand);
                continue;
            }
            $checked[] = $arguments;
        }
        if ($problems !== []) {
            return self::notAsked("Nothing was asked for. Fix these and send the whole list again.\n" . implode("\n", $problems));
        }

        // Another plugin's records in the same list don't change who it runs as: one area that waits is enough.
        $held    = $checked !== [] && array_filter($checked, fn (array $arguments): bool => $this->writeNeedsApproval($toolset, $tool, $this->recordPluginOf($path, $arguments))) !== [];
        $runsAs  = !AgentScopeGrant::appliesTo($principal) && !$held && $this->asksFirst($principal, $tool, $toolName, $checked)
            ? $principal->principalKind
            : null;
        $app     = ConnectedApps::namedKeyOf($principal);
        $agentId = ConnectedApps::askerOf($principal);
        $context = $this->contextFor($principal, $principal->tenantId);
        // Read before the previews: a change between the two is then caught, not missed.
        $versions = [];
        $caller   = $this->callerOf($principal);
        foreach ($checked as $i => $arguments) {
            try {
                $versions[] = $this->versionFor($toolName, $arguments, $principal);
            } catch (\RuntimeException) {
                return self::notAsked('Nothing was asked for: item ' . ($i + 1) . ' could not be read just now. Try again.');
            }
        }
        $hash    = McpCallKeys::hashArguments(['list' => $checked, 'versions' => $versions]);
        $waiting = $this->proposals->findWaitingList($principal->tenantId, $agentId, $app, $principal->userId, $toolName, $hash);
        if ($waiting !== null) {
            return $this->listResult($principal, $waiting['id'], $waiting['summary'], count($checked), true);
        }

        $rows = [];
        foreach ($checked as $i => $arguments) {
            $preview = $this->proposalDiffs?->preview($toolName, $arguments, $principal->tenantId, $context, $caller);
            $diff    = $preview['diff'] ?? null;
            if (AgentProposalsApiHandler::hasImpactPlan($toolName, $diff)) {
                return self::notAsked("{$toolName} can't be asked for in a list: its plan is read on its own.");
            }
            $rows[] = ['arguments' => $arguments === [] ? new \stdClass() : $arguments, 'name' => ProposalList::nameFrom($diff), 'diff' => $diff, 'version' => $versions[$i], 'status' => ProposalList::WAITING]
                + (($preview['failed'] ?? false) ? ['previewFailed' => true] : []);
        }
        // One name for all of them names none of them.
        if (count($rows) > 1 && count(array_unique(array_column($rows, 'name'))) === 1) {
            $rows = array_map(static fn (array $row): array => ['name' => null] + $row, $rows);
        }

        $summary = $this->summaryOf($toolName, $tool) . ' × ' . count($rows);
        $id      = $this->proposals->create(
            $principal->tenantId,
            $agentId,
            $principal->userId,
            $toolName,
            [],
            array_values(array_filter($principal->scope, 'is_string')),
            array_map('strval', array_keys($permissions)),
            $summary,
            undoWindowSeconds: $undoWindow,
            argumentsHash: $hash,
            itemList: ['app' => $app, 'appName' => $context->app?->name, 'items' => $rows],
            principalKind: $runsAs,
            doubts: $doubts,
        );
        if ($id === 0) {
            // The same list was stored between the lookup and now.
            $id = (int) ($this->proposals->findWaitingList($principal->tenantId, $agentId, $app, $principal->userId, $toolName, $hash)['id']
                ?? throw new McpException(ErrorCode::INTERNAL_ERROR, 'The proposal could not be stored.'));
        }

        return $this->listResult($principal, $id, $summary, count($rows), false);
    }

    /**
     * Whether the app that asked may read what an approved call answered: only when
     * the operation says so itself (WHIT-1844). A route wins over a plugin's tool of
     * the same name, as it does when the call runs.
     */
    public function answersInFull(string $toolName): bool
    {
        return $this->toolDeriver->findDeclarationByName($toolName) !== null
            ? $this->toolDeriver->answersInFull($toolName)
            : $this->authoredTools?->answersInFull($toolName) === true;
    }

    /** The plugin whose own tool this is; null for a route's. */
    private function pluginOf(string $toolName): ?string
    {
        return $this->toolDeriver->findDeclarationByName($toolName) === null ? ($this->authoredTools?->get($toolName)['plugin'] ?? null) : null;
    }

    /** Whether what an approved call left behind is only that its answer was private (WHIT-1734). */
    public static function answerLost(mixed $result): bool
    {
        return self::isPrivate($result) && ($result['isError'] ?? false) !== true;
    }

    /**
     * Whether the operation says beforehand that its answer is private: core
     * keeps no copy of one, so after an approval neither the person nor the app
     * would get it. A route wins over a plugin's tool of the same name.
     */
    private function answersPrivately(string $toolName): bool
    {
        return $this->toolDeriver->findDeclarationByName($toolName) !== null
            ? $this->toolDeriver->answersPrivately($toolName)
            : $this->authoredTools?->answersPrivately($toolName) === true;
    }

    /**
     * What the person reads on the card: its name for people, from core or the
     * plugin (SDK 1.249). A plugin's description is written for AI apps, so without a
     * name it is a plain sentence with the app's name (WHIT-2294). A route's is its summary.
     *
     * @param array<string, mixed> $tool
     */
    private function summaryOf(string $toolName, array $tool): string
    {
        if ($this->toolDeriver->findDeclarationByName($toolName) === null && ($own = $this->authoredTools?->get($toolName)) !== null) {
            return ToolCatalogue::nameOf($toolName) ?? $own['titles']['en'] ?? ToolCatalogue::unnamed(ToolCatalogue::area($own['toolset']))['en'];
        }
        $description = $tool['description'] ?? null;

        return is_string($description) && $description !== '' ? $description : $toolName;
    }

    /** @return array{content: list<array{type: string, text: string}>, isError: true} */
    private static function notAsked(string $why): array
    {
        return ['content' => [['type' => 'text', 'text' => $why]], 'isError' => true];
    }

    /**
     * What the app is told: it waits, and where. Plain enough that it doesn't go
     * on with one call after another instead.
     *
     * @return array<string, mixed>
     */
    private function listResult(McpPrincipal $principal, int $id, string $summary, int $count, bool $alreadyWaiting): array
    {
        $where     = self::whereToAsk($principal);
        $workspace = $this->proposals?->workspace($principal->tenantId);

        return ['content' => [['type' => 'text', 'text' => (string) json_encode([
            'proposal' => [
                'id'            => $id,
                'workspace'     => $workspace,
                'status'        => AgentProposalRepository::WAITING,
                'summary'       => $summary,
                'items'         => $count,
                'approveAt'     => $this->approvalsUrl,
                'expiresInDays' => intdiv(AgentProposalRepository::LIFETIME_SECONDS, 86400),
            ] + ($alreadyWaiting ? ['alreadyWaiting' => true] : []),
            'message' => ($alreadyWaiting ? 'You asked for this list already. ' : '')
                . "Not done yet. The person approves this list once, in Whity under Approvals: {$this->approvalsUrl} . "
                . self::whereItWaits($principal, $workspace['name'] ?? '')
                . 'Tell them, and stop here: do not make these calls one by one. They can leave items out. '
                . "Afterwards get_proposal with id {$id}{$where} says what happened to each item.",
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]]];
    }

    /**
     * The tool of that name as tools/list publishes it, whoever may call it; null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function toolNamed(string $name): ?array
    {
        return $this->toolDeriver->toolFor($name) ?? ($this->authoredTool($name) ?: null);
    }

    /** Where a person decides on what was asked for. */
    public function approvalsUrl(): string
    {
        return $this->approvalsUrl;
    }

    /** Who is calling, for a plugin's handler or preview (SDK 1.46, 1.59). */
    private function contextFor(McpPrincipal $principal, int $tenantId): McpToolContext
    {
        return new McpToolContext(
            $tenantId,
            $principal->profileId,
            $principal->isAgent() ? McpToolContext::ACTOR_AGENT : McpToolContext::ACTOR_PERSON,
            $principal->principalKind,
            $principal->isAgent() ? $principal->agentPrincipalId() : null,
            $principal->isAgent() ? $principal->agentName : null,
            $principal->subject,
            $this->connectedApps?->callingApp($principal),
        );
    }

    /**
     * The tool object of an authored tool, as tools/list publishes it.
     *
     * @return array<string, mixed>
     */
    private function authoredTool(string $name): array
    {
        foreach ($this->authoredTools?->toolObjects() ?? [] as $tool) {
            if (($tool['name'] ?? null) === $name) {
                return $tool;
            }
        }
        return [];
    }

    /**
     * WHIT-749: a token that names toolsets may only CALL tools in them, not
     * just list them (owner decision 3). Refused as forbidden rather than
     * answered "unknown": the tool exists and the caller may well hold its
     * permission; it is this token that can't reach it, and saying which
     * toolsets it can reach tells the person what to change.
     *
     * @param array<string, mixed> $tool the tool definition; its readOnlyHint
     *                                   decides whether a `:read` entry reaches it
     * @throws McpException
     */
    private function assertInTokenToolsets(McpPrincipal $principal, ?string $toolset, array $tool = []): void
    {
        $scope    = McpScope::of($principal);
        $readOnly = is_array($tool['annotations'] ?? null) && ($tool['annotations']['readOnlyHint'] ?? false) === true;
        if (!$scope->allowsToolset($toolset, $readOnly)) {
            throw new McpException(
                ErrorCode::FORBIDDEN,
                'This token can only use the toolsets: ' . implode(', ', $scope->toolsetEntries()),
            );
        }
    }

    /**
     * Execute a resolved tool call (steps 3b–9). Separated so the audit
     * finally block in {@see self::__invoke()} wraps the entire execution.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $declaration
     * @param int|null             $status the route's HTTP status, once it answered
     * @throws McpException On RBAC failure or unresolvable route.
     * @return array<string, mixed>
     */
    private function executeResolved(
        string $toolName,
        array $arguments,
        array $declaration,
        McpPrincipal $principal,
        ?int &$status = null,
    ): array {
        // 3b. Validate and coerce arguments against the derived inputSchema.
        //     The same schema the AI client received from tools/list is used here,
        //     so validation can never diverge from the advertised spec.
        $inputSchema = $this->toolDeriver->getToolInputSchema($toolName);
        if (is_array($inputSchema)) {
            $invalid = $this->validateArguments($toolName, $inputSchema, $arguments);
            if ($invalid !== null) {
                return $invalid;
            }
        }

        $method  = strtoupper((string) ($declaration['method'] ?? 'GET'));
        $rawPath = (string) ($declaration['path'] ?? '');

        // 4. Substitute path parameters from arguments into the route path.
        [$concretePath, $pathParamNames] = $this->substitutePath($rawPath, $arguments);

        // 5. Apply the router version prefix to get the stored (versioned) path.
        //    For plugin routes already stored with the version prefix, the first
        //    match attempt produces a double-prefixed path that the router rejects;
        //    the fallback retries with the path as-is.
        $versionedPath = $this->router->versionedPath($concretePath);
        $matched       = $this->router->match(new Request($method, $versionedPath));

        if ($matched === null && $versionedPath !== $concretePath) {
            // Retry with the path as-is (already versioned — plugin route case).
            $matched = $this->router->match(new Request($method, $concretePath));
            if ($matched !== null) {
                $versionedPath = $concretePath;
            }
        }

        if ($matched === null) {
            throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Tool route not found: {$toolName}");
        }
        // The grant, Ask first, the approval label and undo all follow the tool
        // named, so the call must reach that tool's own route and no other (TM-6).
        if (!$this->isOwnRoute($matched, $rawPath)) {
            throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Tool route not found: {$toolName}");
        }

        // 6. Enforce access controls via RoleChecker — same component as HTTP.
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            throw new McpException(ErrorCode::UNAUTHENTICATED, 'No tenant context');
        }

        $requiredPermission = $matched['requiredPermission'] ?? null;
        $requiredRole       = $matched['requiredRole'] ?? null;

        // WHIT-695: the token's permission narrowing, on top of RBAC below.
        $gate = is_string($requiredPermission) && $requiredPermission !== '' ? $requiredPermission : null;
        if (!McpScope::of($principal)->allowsPermission($gate)) {
            throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
        }

        if (is_string($requiredPermission) && $requiredPermission !== '') {
            if (!$this->roleChecker->hasPermissionForProfile($principal->userId, $requiredPermission, $tenantId)) {
                throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
            }
        } elseif (is_string($requiredRole) && $requiredRole !== '') {
            if (!$this->roleChecker->hasRoleForProfile($principal->userId, $requiredRole, $tenantId)) {
                throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
            }
        }

        $this->assertPaid($tenantId, !in_array($method, ['GET', 'HEAD'], true), $versionedPath);

        // 7. Synthesize the HTTP Request from the tool arguments.
        $httpRequest = $this->buildRequest(
            $method,
            $versionedPath,
            $arguments,
            $pathParamNames,
            $declaration,
            $principal,
        );

        // 8. Invoke the route handler.
        \Whity\Database\QueryLimits::takeStopped();
        \Whity\Core\Http\Outcome::start();
        try {
            $response = \Whity\Mcp\Auth\McpCallerScope::runAs(
                $httpRequest->user,
                static fn () => ($matched['handler'])($httpRequest, $matched['params']),
            );
        } catch (\Throwable $e) {
            // The caller is told nothing more, so this line is the only trace of it.
            \Whity\Core\Log\ScrubbedErrorLog::write(sprintf('[mcp] %s failed (tenant %d): %s at %s:%d', $toolName, $tenantId, $e::class, $e->getFile(), $e->getLine()));
            $status = 500;
            $stopped = \Whity\Database\QueryLimits::stopped();
            return [
                'isError' => true,
                'content' => $stopped !== null
                    ? self::contentOf($stopped->answer($httpRequest), $versionedPath)
                    : [['type' => 'text', 'text' => 'Internal error']],
            ];
        }
        $stopped = $response->getStatusCode() >= 500 ? \Whity\Database\QueryLimits::stopped() : null;
        if ($stopped !== null) {
            $response = $stopped->answer($httpRequest);
        }

        // 9. Wrap in the MCP result shape.
        $status = $response->getStatusCode();
        return [
            'isError' => $response->getStatusCode() >= 400,
            'content' => self::contentOf($response, $versionedPath),
        ] + (PrivateAnswer::isMarked($response) ? ['_meta' => [self::META_NOT_KEPT => true]] : []);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /** The largest file handed over inside a reply; base64 adds a third to it. */
    private const MAX_FILE_BYTES = 5 * 1024 * 1024;

    /**
     * A response as MCP content. A file (a PDF, an image, a zip) travels as an
     * embedded resource, base64 as the protocol asks: its bytes are not text,
     * and putting them in a text block made the whole reply impossible to
     * encode, so the caller got a 502 instead of the file.
     *
     * @return list<array<string, mixed>>
     */
    private static function contentOf(\Whity\Sdk\Http\Response $response, string $path): array
    {
        $body = $response->getBody();
        if (mb_check_encoding($body, 'UTF-8')) {
            return [['type' => 'text', 'text' => $body]];
        }

        $type = 'application/octet-stream';
        $name = basename((string) parse_url($path, PHP_URL_PATH));
        foreach ($response->getHeaders() as $header => $value) {
            if (strcasecmp((string) $header, 'Content-Type') === 0 && $value !== '') {
                $type = trim(explode(';', $value)[0]);
            } elseif (strcasecmp((string) $header, 'Content-Disposition') === 0
                && preg_match('/filename="?([^";]+)"?/i', $value, $m) === 1 && mb_check_encoding($m[1], 'UTF-8')) {
                $name = $m[1];
            }
        }
        $size = strlen($body);
        if ($size > self::MAX_FILE_BYTES) {
            return [['type' => 'text', 'text' => sprintf(
                'The file "%s" (%s, %.1f MB) is too large to hand over here. Open it in the workspace instead.',
                $name,
                $type,
                $size / 1048576,
            )]];
        }

        return [
            ['type' => 'text', 'text' => (string) json_encode(
                ['file' => $name, 'type' => $type, 'bytes' => $size],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            )],
            ['type' => 'resource', 'resource' => [
                'uri' => 'file:///' . rawurlencode($name),
                'mimeType' => $type,
                'blob' => base64_encode($body),
            ]],
        ];
    }

    /**
     * Whether the router matched the route the tool was derived from.
     *
     * @param array<string, mixed> $matched
     */
    private function isOwnRoute(array $matched, string $declaredPath): bool
    {
        $path = $matched['path'] ?? null;

        return is_string($path)
            && ($path === $declaredPath || $path === $this->router->versionedPath($declaredPath));
    }

    /**
     * Substitute {param} / {param:regex} placeholders in a route path with
     * concrete argument values.
     *
     * @param array<string, mixed> $arguments
     * @return array{0: string, 1: list<string>} [substituted path, consumed param names]
     */
    private function substitutePath(string $path, array $arguments): array
    {
        $pathParamNames = [];
        $substituted = preg_replace_callback(
            // A constraint may carry {n} / {n,m} quantifiers (Router::pathToPattern()).
            '#\{([a-zA-Z_][a-zA-Z0-9_]*)(?::(?:[^{}]|\{\d+(?:,\d*)?\})+)?\}#',
            function (array $matches) use ($arguments, &$pathParamNames): string {
                $name             = $matches[1];
                $pathParamNames[] = $name;
                // Encoded, so a value can't add path segments: `5/two-step-requirement`
                // must not turn "delete user 5" into a different route
                // (READINESS TM-6). The router decodes each value exactly once.
                return isset($arguments[$name]) && is_scalar($arguments[$name])
                    ? rawurlencode((string) $arguments[$name])
                    : $matches[0];
            },
            $path,
        );

        return [is_string($substituted) ? $substituted : $path, $pathParamNames];
    }

    /**
     * Build the HTTP Request to pass to the route handler.
     *
     * - Path params are already embedded in $path.
     * - Query params (those declared as 'in:query' in the route schema) are
     *   appended as a query string.
     * - Body params (everything else, for non-GET verbs) are JSON-encoded into
     *   the request body.
     * - For GET/DELETE/HEAD all remaining args go to the query string.
     * - JWT claims are stashed on the request so downstream consumers can read
     *   the authenticated identity without re-decoding the token, mirroring
     *   what EnforceTenantIsolation does for the HTTP path.
     *
     * @param array<string, mixed> $arguments    Full argument set from the MCP call.
     * @param list<string>         $pathParamNames Already-consumed path param names.
     * @param array<string, mixed> $declaration  Route declaration (for schema lookup).
     */
    private function buildRequest(
        string $method,
        string $path,
        array $arguments,
        array $pathParamNames,
        array $declaration,
        McpPrincipal $principal,
    ): Request {
        // Remove path params — they are already embedded in $path.
        $remaining = array_diff_key($arguments, array_flip($pathParamNames));

        // Separate query params (declared in schema) from body params.
        $queryParamNames = $this->extractQueryParamNames((array) ($declaration['schema'] ?? []));
        $queryArgs       = array_intersect_key($remaining, array_flip($queryParamNames));
        $bodyArgs        = array_diff_key($remaining, array_flip($queryParamNames));

        // For read-only verbs all remaining args become query-string params.
        if (in_array($method, ['GET', 'DELETE', 'HEAD'], true)) {
            $queryArgs = array_merge($queryArgs, $bodyArgs);
            $bodyArgs  = [];
        }

        if ($queryArgs !== []) {
            $sep  = str_contains($path, '?') ? '&' : '?';
            $path .= $sep . http_build_query($queryArgs);
        }

        $body    = '';
        $headers = ['content-type' => 'application/json'];
        if ($bodyArgs !== []) {
            $body = (string) json_encode($bodyArgs, JSON_THROW_ON_ERROR);
        }

        $request = new Request($method, $path, $headers, $body);

        // Stash JWT claims — mirrors EnforceTenantIsolation for the HTTP path.
        $claims = $this->claimsOf($principal);
        $request->setAttribute(Request::ATTR_JWT_CLAIMS, $claims);
        $request->user = (object) $claims;
        RequestContext::stamp(
            $request,
            $principal->tenantId > 0 ? $principal->tenantId : null,
            RequestContext::languageOf($this->languages, $principal->userId),
            $principal->actor()->kind,
        );

        return $request;
    }

    /**
     * The caller as handlers read it off the request.
     * Post-identity-cutover handlers read the caller off the CANONICAL
     * {profile_id, active_tenant_id} claims, so stamp those (the legacy
     * {user_id, tenant_id} aliases are retained for any consumer still on
     * them). Without profile_id, a handler that reads $request->user->profile_id
     * gets null.
     *
     * @return array<string, mixed>
     */
    private function claimsOf(McpPrincipal $principal): array
    {
        return [
            'profile_id'       => $principal->userId,
            'active_tenant_id' => $principal->tenantId,
            'user_id'          => $principal->userId,
            'tenant_id'        => $principal->tenantId,
            'type'             => 'mcp',
            'principal_kind'   => $principal->principalKind,
            'scope'            => $principal->scope,
            // Which agent is calling (`agent:<assignmentId>`), for handlers whose
            // answer depends on the agent and not only its person: a team chat
            // shows an agent only the chats it is a member of (CH.2).
            'agent_principal_id' => $principal->isAgent() ? $principal->agentPrincipalId() : null,
            \Whity\Sdk\Mcp\CallingApp::CLAIM => $this->connectedApps?->callingApp($principal),
        ];
    }

    /** The same, for {@see McpCallerScope::runAs()} around a plugin's own code. */
    private function callerOf(McpPrincipal $principal): object
    {
        return (object) $this->claimsOf($principal);
    }

    /**
     * Extract names of query parameters declared in a route schema.
     *
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private function extractQueryParamNames(array $schema): array
    {
        $names  = [];
        $params = $schema['parameters'] ?? [];
        if (!is_array($params)) {
            return [];
        }
        foreach ($params as $param) {
            if (!is_array($param) || ($param['in'] ?? '') !== 'query') {
                continue;
            }
            $name = $param['name'] ?? null;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }
        return $names;
    }
}
