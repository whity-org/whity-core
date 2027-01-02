<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools;

use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Mcp\Auth\AskFirst;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\OAuth\WorkspaceChoices;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\JsonRpc\MethodHandler;
use Whity\Mcp\Protocol\McpProtocol;
use Whity\Mcp\Tools\Discovery\DiscoveryTools;
use Whity\Mcp\Tools\Discovery\QuestionTools;

/**
 * One connection, all workspaces (WHIT-1532, owner decision 6 Dec 2026).
 *
 * An app signed in with a token that covers all of a person's workspaces
 * ({@see McpPrincipal::$allWorkspaces}) gets two more tools:
 *
 *   list_workspaces   the workspaces it may work in, and the current one
 *   choose_workspace  the one to work in from now on, remembered for this
 *                     person and app
 *
 * When the person picked only some of their workspaces for the app
 * ({@see McpPrincipal::$onlyWorkspaces}), only those are listed and chosen.
 *
 * Until the person chooses, every other tool answers with the list and asks
 * for a choice, and resources are not read: nothing is done in a workspace
 * nobody picked. Once chosen, every tool result says which workspace it acted
 * in, in words the model reads and in `_meta`.
 *
 * A connection to one workspace gets no extra tools and no extra words, but its
 * results name the workspace in `_meta` too (WHIT-1836), so an app that shows a
 * workspace can tell whether its connection is really for that one. And an app
 * may say in a request's own `_meta` which workspace the call is for: one that
 * would act in another is refused before anything runs.
 *
 * Everyone who shares a sign-in shares that choice. So a call can name its own
 * workspace (WHIT-2304, {@see self::namedIn()}): it works there and moves nobody. And
 * where the connection covers several, a change must: the choice serves only reading.
 *
 * Wraps the tools/list, tools/call and resources/read handlers of every tool
 * surface (full, default, discover), so a surface cannot miss it.
 *
 * Membership is not checked here: the principal is re-verified on each call,
 * which checks the active membership of the workspace it acts in, and a choice
 * is only ever one of {@see WorkspaceChoices::available()} for that call.
 *
 * Worker-safe: dependencies only.
 */
final class WorkspaceTools
{
    public const LIST   = 'list_workspaces';
    public const CHOOSE = 'choose_workspace';

    /** The argument in which a call names the workspace it is for, and its name where the operation has a `workspace` of its own. */
    private const NAME = 'workspace';
    private const IN   = 'in_workspace';

    /** Whity's own tools: their `workspace` always means this one. */
    private const OWN = [
        DiscoveryTools::INIT, DiscoveryTools::SEARCH, DiscoveryTools::GET_PROPOSAL, DiscoveryTools::CALL_LIST,
        QuestionTools::ASK, QuestionTools::READ,
    ];

    /**
     * Where a tool result names the workspace it acted in, and where a request
     * may name the one it is for (`{"id": 7}`).
     */
    public const META_WORKSPACE = 'whity/workspace';

    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly WorkspaceChoices $choices,
        private readonly ?AuditLoggerInterface $auditLogger = null,
        /** @var (\Closure(string): (array<string, mixed>|null))|null the tool of that name as it is listed; null: no change is asked where it goes */
        private readonly ?\Closure $toolNamed = null,
    ) {}

    /** @return list<array<string, mixed>> */
    public static function definitions(): array
    {
        return [
            [
                'name'        => self::LIST,
                'title'       => 'List workspaces',
                'description' => 'List the Whity workspaces you can work in through this connection, and which one you read in now. Call this first. A change names the workspace it is for.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
                'annotations' => ['title' => 'List workspaces', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name'        => self::CHOOSE,
                'title'       => 'Choose workspace',
                'description' => 'Choose the Whity workspace to read in when a call names none, and this app remembers the choice next time. A change still names its own. It moves every session that shares this sign-in, so change it only when the person asks. Ask the person which one when it is not clear.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'workspace' => [
                            'type'        => ['integer', 'string'],
                            'description' => 'The workspace\'s id, @handle or name, as list_workspaces gives them.',
                        ],
                    ],
                    'required'             => ['workspace'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['title' => 'Choose workspace', 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
        ];
    }

    public function wrapList(MethodHandler $inner): MethodHandler
    {
        $self = $this;
        return new class ($self, $inner) implements MethodHandler {
            public function __construct(private readonly WorkspaceTools $tools, private readonly MethodHandler $inner) {}

            /** @param array<string, mixed>|null $params */
            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                $result = ($this->inner)($params, $bearerToken);
                $principal = $this->tools->principalFor($bearerToken);
                if ($principal?->allWorkspaces !== true || !is_array($result) || !is_array($result['tools'] ?? null)) {
                    return $result;
                }
                $result['tools'] = [...WorkspaceTools::definitions(), ...$this->tools->withName($principal, $result['tools'])];
                return $result;
            }
        };
    }

    public function wrapCall(MethodHandler $inner): MethodHandler
    {
        $self = $this;
        return new class ($self, $inner) implements MethodHandler {
            public function __construct(private readonly WorkspaceTools $tools, private readonly MethodHandler $inner) {}

            /** @param array<string, mixed>|null $params */
            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                $principal = $this->tools->principalFor($bearerToken);
                if ($principal === null) {
                    return ($this->inner)($params, $bearerToken);
                }
                if (!$principal->allWorkspaces) {
                    $this->tools->mustBeFor($principal, $params);
                    return $this->tools->named($principal->tenantId, ($this->inner)($params, $bearerToken));
                }
                return $this->tools->call($principal, $params, fn (): mixed => ($this->inner)($params, $bearerToken));
            }
        };
    }

    public function wrapRead(MethodHandler $inner): MethodHandler
    {
        $self = $this;
        return new class ($self, $inner) implements MethodHandler {
            public function __construct(private readonly WorkspaceTools $tools, private readonly MethodHandler $inner) {}

            /** @param array<string, mixed>|null $params */
            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                $principal = $this->tools->principalFor($bearerToken);
                if ($principal !== null && $principal->allWorkspaces && !$principal->workspaceChosen) {
                    throw new McpException(ErrorCode::INVALID_PARAMS, 'Choose a workspace first: call list_workspaces, then choose_workspace.');
                }
                if ($principal !== null) {
                    $this->tools->mustBeFor($principal, $params);
                }
                return ($this->inner)($params, $bearerToken);
            }
        };
    }

    /** @internal for the wrapped handlers */
    public function principalFor(?string $bearerToken): ?McpPrincipal
    {
        return $bearerToken !== null ? $this->tokenValidator->validateBearerForMcp($bearerToken) : null;
    }

    /**
     * Refuse a request that names another workspace than the one it would act
     * in, or names one that cannot be read, and record that it was refused. A
     * request that names none is as before.
     *
     * @internal for the wrapped handlers
     * @param array<string, mixed>|null $params
     */
    public function mustBeFor(McpPrincipal $principal, ?array $params): void
    {
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        if (!array_key_exists(self::META_WORKSPACE, $meta)) {
            return;
        }
        $wanted = $meta[self::META_WORKSPACE];
        $id = is_array($wanted) ? ($wanted['id'] ?? null) : null;
        if ($id !== $principal->tenantId) {
            // In the records of the workspace it would have acted in; the
            // caller's own words are kept only when they are a number or a
            // tool's name.
            $tool = $params['name'] ?? null;
            $this->auditLogger?->record('mcp.workspace.refused', [
                'tenant_id'     => $principal->tenantId,
                'actor_user_id' => $principal->userId,
                'target_type'   => 'workspace',
                'target_id'     => $principal->tenantId,
                'metadata'      => [
                    'principal_kind' => $principal->principalKind,
                    'meant_for'      => is_int($id) ? $id : null,
                    'tool'           => is_string($tool) && preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $tool) === 1 ? $tool : null,
                ],
            ]);
            throw new McpException(ErrorCode::INVALID_PARAMS, 'This call is for another workspace than the one this connection works in now. Nothing was read or changed.');
        }
    }

    /**
     * The workspace a call names for itself, or null when it names none: `workspace` beside the
     * operation for call_operation, among the arguments for any other tool. An operation with a
     * `workspace` argument of its own keeps it, and is told with {@see self::IN} instead.
     * `refusal` is the answer when it may not work there, whether or not that workspace exists.
     *
     * @param array<string, mixed>|null $params
     * @return array{workspace: ?int, params: array<string, mixed>, refusal: ?array<string, mixed>}|null `params` is the call without the name
     */
    public function namedIn(McpPrincipal $principal, ?array $params): ?array
    {
        $params  ??= [];
        [$tool, $through] = self::calledTool($params);
        if ($tool === self::CHOOSE || $tool === self::LIST) {
            return null;
        }
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        // A connection to one workspace passes an operation's own arguments on as they are.
        $reads  = $tool !== null && ($principal->allWorkspaces || in_array($tool, self::OWN, true));
        $wanted = [];
        if ($through) {
            if (array_key_exists(self::NAME, $arguments)) {
                $wanted[] = $arguments[self::NAME];
                unset($arguments[self::NAME]);
            }
            $inner = $arguments['arguments'] ?? null;
            if ($reads && is_array($inner) && array_key_exists(self::NAME, $inner) && !$this->hasItsOwn($tool)) {
                $wanted[] = $inner[self::NAME];
                unset($inner[self::NAME]);
                $arguments['arguments'] = $inner;
            }
        } elseif ($reads) {
            $key = $this->hasItsOwn($tool) ? self::IN : self::NAME;
            if (array_key_exists($key, $arguments)) {
                $wanted[] = $arguments[$key];
                unset($arguments[$key]);
            }
        }
        if ($wanted === []) {
            return null;
        }
        $params['arguments'] = $arguments;

        $available = $principal->allWorkspaces
            ? $this->choices->available($principal->profileId, $principal->onlyWorkspaces)
            : array_filter([$this->choices->named($principal->tenantId)]);
        $ids = array_values(array_unique(array_map(static fn (mixed $one): ?int => self::match($available, $one)['id'] ?? null, $wanted), SORT_REGULAR));
        if (count($ids) === 1 && $ids[0] !== null) {
            return ['workspace' => $ids[0], 'params' => $params, 'refusal' => null];
        }
        $this->auditLogger?->record('mcp.workspace.refused', [
            'tenant_id'     => $principal->tenantId,
            'actor_user_id' => $principal->userId,
            'target_type'   => 'workspace',
            'target_id'     => $principal->tenantId,
            'metadata'      => [
                'principal_kind' => $principal->principalKind,
                'meant_for'      => is_int($wanted[0]) ? $wanted[0] : null,
                'tool'           => $tool !== null && preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $tool) === 1 ? $tool : null,
            ],
        ]);

        return ['workspace' => null, 'params' => $params, 'refusal' => in_array(null, $ids, true)
            ? self::error('That is not one of the workspaces this connection can work in. Nothing was read or changed. If it covers several, list_workspaces shows them.', [])
            : self::error('This call names two different workspaces. Nothing was read or changed. Name the one it is for once.', [])];
    }

    /**
     * What a call is really for: the tool itself, or the operation it goes through to.
     *
     * @param array<string, mixed>|null $params
     * @return array{0: ?string, 1: bool} the name, and whether call_operation carries it
     */
    private static function calledTool(?array $params): array
    {
        $name    = $params['name'] ?? null;
        $through = $name === DiscoveryTools::CALL || $name === DiscoveryTools::LEGACY_CALL;
        if ($through) {
            $name = is_array($params['arguments'] ?? null) ? $params['arguments'][$name === DiscoveryTools::CALL ? 'operationId' : 'name'] ?? null : null;
        }

        return [is_string($name) ? $name : null, $through];
    }

    /** Whether the operation has a `workspace` argument that means something else. */
    private function hasItsOwn(string $tool): bool
    {
        $schema = in_array($tool, self::OWN, true) || $this->toolNamed === null ? null : ($this->toolNamed)($tool)['inputSchema'] ?? null;

        return is_array($schema) && array_key_exists(self::NAME, (array) ($schema['properties'] ?? []));
    }

    /**
     * Whether the call may change something, so it must say where. A tool nobody
     * knows is left to the answer it gets anyway.
     *
     * @param array<string, mixed>|null $params
     */
    private function changes(?array $params): bool
    {
        [$name] = self::calledTool($params);
        $tool   = $name === null || $this->toolNamed === null ? null : ($this->toolNamed)($name);

        return $tool !== null && self::isChange($tool);
    }

    /** @param array<string, mixed> $tool */
    private static function isChange(array $tool): bool
    {
        // Reading an answer only marks it as read.
        return AskFirst::changes($tool) && !ToolSurface::readsOnly($tool) && ($tool['name'] ?? null) !== QuestionTools::READ;
    }

    /**
     * A connection that covers several shares its chosen workspace with everyone who
     * uses it, so a change says itself where it goes (WHIT-2304). The answer is enough
     * to put the call right, for an assistant that knows only the old way.
     *
     * @param list<array{id: int, name: string, slug: ?string}> $available
     * @param array<string, mixed>|null $params
     * @return array<string, mixed>
     */
    private function sayWhere(array $available, ?array $params): array
    {
        [$tool, $through] = self::calledTool($params);
        $how = $through
            ? '"workspace" beside "operationId"'
            : sprintf('"%s" among its arguments', $tool !== null && $this->hasItsOwn($tool) ? self::IN : self::NAME);

        return self::error(
            "Nothing was changed. This connection covers several workspaces, so a change must say which one it is for. "
            . "Send the same call again with {$how}, set to the id of the workspace the person meant; it is taken even if your copy of the tool's arguments does not list it. If you are not sure which, ask them; never guess.\n"
            . self::describe($available, null),
            ['workspaces' => array_map(self::metaOf(...), $available)],
        );
    }

    /**
     * The tools of a connection that covers several workspaces, each with a place to name one.
     *
     * @internal for the wrapped handler
     * @param array<array-key, mixed> $tools
     * @return array<array-key, mixed>
     */
    public function withName(McpPrincipal $principal, array $tools): array
    {
        if (count($this->choices->available($principal->profileId, $principal->onlyWorkspaces)) < 2) {
            return $tools;
        }

        return array_map(static function (mixed $tool): mixed {
            if (!is_array($tool) || in_array($tool['name'] ?? null, [QuestionTools::ASK, QuestionTools::READ], true)) {
                return $tool;
            }
            $schema     = is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : ['type' => 'object'];
            $properties = (array) ($schema['properties'] ?? []);
            $key        = array_key_exists(self::NAME, $properties) ? self::IN : self::NAME;
            $carries    = ($tool['name'] ?? null) === DiscoveryTools::CALL;
            $change     = self::isChange($tool);
            $schema['properties'] = $properties + [$key => ['type' => ['integer', 'string'], 'description' => $carries
                ? 'The workspace this is for, by id or @handle. Needed for anything that changes data. Never guess it.'
                : 'Workspace id or @handle.' . ($change ? '' : ' Without it, the chosen one.')]];
            if ($change && !$carries) {
                $schema['required'] = [...(is_array($schema['required'] ?? null) ? $schema['required'] : []), $key];
            }
            $tool['inputSchema'] = $schema;

            return $tool;
        }, $tools);
    }

    /**
     * A single-workspace connection's result, naming its workspace in `_meta`.
     *
     * @internal for the wrapped handler
     */
    public function named(int $tenantId, mixed $result): mixed
    {
        if (!is_array($result) || !is_array($result['content'] ?? null)) {
            return $result;
        }
        $workspace = $this->choices->named($tenantId);
        if ($workspace !== null) {
            $result['_meta'] = (is_array($result['_meta'] ?? null) ? $result['_meta'] : [])
                + [self::META_WORKSPACE => self::metaOf($workspace)];
        }
        return $result;
    }

    /**
     * @param array{id: int, name: string, slug: ?string} $workspace
     * @return array{id: int, name: string, handle: ?string}
     */
    private static function metaOf(array $workspace): array
    {
        return ['id' => $workspace['id'], 'name' => $workspace['name'], 'handle' => $workspace['slug']];
    }

    /**
     * A tools/call for a principal covering all workspaces.
     *
     * @internal for the wrapped handler
     * @param array<string, mixed>|null $params
     * @param \Closure(): mixed $next the call as any other principal makes it
     */
    public function call(McpPrincipal $principal, ?array $params, \Closure $next): mixed
    {
        $name      = $params['name'] ?? null;
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $available = $this->choices->available($principal->profileId, $principal->onlyWorkspaces);
        $current   = $principal->workspaceChosen ? $principal->tenantId : null;

        if ($name === self::LIST) {
            return $this->listResult($available, $current);
        }
        if ($name === self::CHOOSE) {
            return $this->choose($principal, $available, $arguments['workspace'] ?? null);
        }
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        if (count($available) > 1 && !$this->tokenValidator->isWorkingIn() && !array_key_exists(self::META_WORKSPACE, $meta) && $this->changes($params)) {
            return $this->sayWhere($available, $params);
        }
        if ($current === null) {
            return self::error(
                "Choose which workspace to work in first. Ask the person if it is not clear, then name it with \"workspace\" in the call, which every tool takes even if your copy of its arguments does not list it, or call choose_workspace.\n"
                . self::describe($available, null),
                ['workspaces' => self::rows($available, null), 'current' => null],
            );
        }

        $this->mustBeFor($principal, $params);

        $result = $next();
        $workspace = self::find($available, $current);
        if (!is_array($result) || !is_array($result['content'] ?? null) || $workspace === null) {
            return $result;
        }
        $version = is_string($meta[McpProtocol::META_VERSION] ?? null) ? $meta[McpProtocol::META_VERSION] : '';
        $result  = McpProtocol::withStructuredContentFor($result, $version);
        $result['content'][] = ['type' => 'text', 'text' => sprintf('Workspace: %s', self::label($workspace))];
        $result['_meta'] = (is_array($result['_meta'] ?? null) ? $result['_meta'] : []) + [
            self::META_WORKSPACE => self::metaOf($workspace),
        ];
        return $result;
    }

    /**
     * @param list<array{id: int, name: string, slug: ?string}> $available
     * @return array<string, mixed>
     */
    private function choose(McpPrincipal $principal, array $available, mixed $wanted): array
    {
        $workspace = self::match($available, $wanted);
        if ($workspace === null) {
            return self::error(
                "That is not one of the workspaces you can work in here. Choose one of these:\n" . self::describe($available, null),
                ['workspaces' => self::rows($available, null), 'current' => null],
            );
        }

        $this->choices->choose($principal->profileId, (string) $principal->clientKey, $workspace['id']);
        $this->auditLogger?->record('mcp.workspace.chosen', [
            'tenant_id'     => $workspace['id'],
            'actor_user_id' => $principal->userId,
            'target_type'   => 'workspace',
            'target_id'     => $workspace['id'],
            'metadata'      => ['principal_kind' => $principal->principalKind],
        ]);

        $text = sprintf('Now working in %s until you choose another, and this app will remember it.', self::label($workspace))
            . (count($available) > 1 ? ' A change still says itself which workspace it is for, with "workspace".' : '');
        return [
            'content'           => [['type' => 'text', 'text' => $text]],
            'structuredContent' => ['current' => self::row($workspace, $workspace['id'])],
            '_meta'             => [self::META_WORKSPACE => self::metaOf($workspace)],
        ];
    }

    /**
     * @param list<array{id: int, name: string, slug: ?string}> $available
     * @return array<string, mixed>
     */
    private function listResult(array $available, ?int $current): array
    {
        $intro = $current === null
            ? 'No workspace is chosen yet. Ask the person which one to work in, then call choose_workspace.'
            : sprintf('Working in %s now. To work in another, name it with "workspace" in the call. choose_workspace moves everyone who shares this sign-in.', self::label((array) self::find($available, $current)));
        return [
            'content'           => [['type' => 'text', 'text' => $intro . "\n" . self::describe($available, $current)]],
            'structuredContent' => ['workspaces' => self::rows($available, $current), 'current' => $current],
        ];
    }

    /**
     * @param list<array{id: int, name: string, slug: ?string}> $available
     * @return array{id: int, name: string, slug: ?string}|null
     */
    private static function match(array $available, mixed $wanted): ?array
    {
        if (is_string($wanted) && ctype_digit(trim($wanted))) {
            $wanted = (int) trim($wanted);
        }
        if (is_int($wanted)) {
            return self::find($available, $wanted);
        }
        if (!is_string($wanted) || trim($wanted) === '') {
            return null;
        }
        $needle = mb_strtolower(ltrim(trim($wanted), '@'));
        foreach ($available as $workspace) {
            if ($workspace['slug'] !== null && mb_strtolower($workspace['slug']) === $needle) {
                return $workspace;
            }
        }
        $byName = array_values(array_filter($available, static fn (array $w): bool => mb_strtolower(trim($w['name'])) === $needle));
        // Two workspaces of one name: the id or handle must say which.
        return count($byName) === 1 ? $byName[0] : null;
    }

    /**
     * @param list<array{id: int, name: string, slug: ?string}> $available
     * @return array{id: int, name: string, slug: ?string}|null
     */
    private static function find(array $available, int $id): ?array
    {
        foreach ($available as $workspace) {
            if ($workspace['id'] === $id) {
                return $workspace;
            }
        }
        return null;
    }

    /** @param array{id?: int, name?: string, slug?: ?string} $workspace */
    private static function label(array $workspace): string
    {
        $name = (string) ($workspace['name'] ?? '');
        $slug = $workspace['slug'] ?? null;
        return $slug !== null && $slug !== '' ? sprintf('%s (@%s)', $name, $slug) : $name;
    }

    /** @param list<array{id: int, name: string, slug: ?string}> $available */
    private static function describe(array $available, ?int $current): string
    {
        $lines = array_map(
            static fn (array $w): string => sprintf('- %s, id %d%s', self::label($w), $w['id'], $w['id'] === $current ? ' (current)' : ''),
            $available,
        );
        return implode("\n", $lines);
    }

    /**
     * @param list<array{id: int, name: string, slug: ?string}> $available
     * @return list<array<string, mixed>>
     */
    private static function rows(array $available, ?int $current): array
    {
        return array_map(static fn (array $w): array => self::row($w, $current), $available);
    }

    /**
     * @param array{id: int, name: string, slug: ?string} $workspace
     * @return array<string, mixed>
     */
    private static function row(array $workspace, ?int $current): array
    {
        return ['id' => $workspace['id'], 'name' => $workspace['name'], 'handle' => $workspace['slug'], 'current' => $workspace['id'] === $current];
    }

    /**
     * @param array<string, mixed> $structured
     * @return array<string, mixed>
     */
    private static function error(string $text, array $structured): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'structuredContent' => $structured, 'isError' => true];
    }
}
