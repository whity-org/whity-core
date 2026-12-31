<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools;

use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditLoggerInterface;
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
 * Everyone who shares a sign-in shares that choice. So a question to the person can
 * name its own workspace (WHIT-2304, {@see self::namedIn()}): it works there and moves nobody.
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

    /** The tools that may name the workspace they are for. */
    private const NAMING = [QuestionTools::ASK, QuestionTools::READ];

    /**
     * Where a tool result names the workspace it acted in, and where a request
     * may name the one it is for (`{"id": 7}`).
     */
    public const META_WORKSPACE = 'whity/workspace';

    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly WorkspaceChoices $choices,
        private readonly ?AuditLoggerInterface $auditLogger = null,
    ) {}

    /** @return list<array<string, mixed>> */
    public static function definitions(): array
    {
        return [
            [
                'name'        => self::LIST,
                'title'       => 'List workspaces',
                'description' => 'List the Whity workspaces you can work in through this connection, and which one you are working in now. Call this first, then choose_workspace.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
                'annotations' => ['title' => 'List workspaces', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name'        => self::CHOOSE,
                'title'       => 'Choose workspace',
                'description' => 'Choose the Whity workspace to work in. Every other tool then works there, and this app remembers the choice next time. It moves every session that shares this sign-in, so change it only when the person asks. Ask the person which one when it is not clear.',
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
                if ($this->tools->principalFor($bearerToken)?->allWorkspaces !== true || !is_array($result) || !is_array($result['tools'] ?? null)) {
                    return $result;
                }
                $result['tools'] = [...WorkspaceTools::definitions(), ...$result['tools']];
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
     * The workspace a call names for itself in its `workspace` argument, or null when it names
     * none. Only for the tools in {@see self::NAMING}, by their own name or through call_operation.
     * `workspace` is null when this connection may not work there, whether or not it exists.
     *
     * @param array<string, mixed>|null $params
     * @return array{workspace: ?int, params: array<string, mixed>}|null `params` is the call without the name
     */
    public function namedIn(McpPrincipal $principal, ?array $params): ?array
    {
        $params  ??= [];
        $arguments = $params['arguments'] ?? null;
        $through   = ($params['name'] ?? null) === DiscoveryTools::CALL && is_array($arguments);
        $tool      = $through ? ($arguments['operationId'] ?? null) : ($params['name'] ?? null);
        $given     = $through ? ($arguments['arguments'] ?? null) : $arguments;
        if (!in_array($tool, self::NAMING, true) || !is_array($given) || !array_key_exists('workspace', $given)) {
            return null;
        }
        $wanted = $given['workspace'];
        unset($given['workspace']);
        if ($through) {
            $params['arguments']['arguments'] = $given;
        } else {
            $params['arguments'] = $given;
        }

        $available = $principal->allWorkspaces
            ? $this->choices->available($principal->profileId, $principal->onlyWorkspaces)
            : array_filter([$this->choices->named($principal->tenantId)]);
        $workspace = self::match($available, $wanted)['id'] ?? null;
        if ($workspace === null) {
            $this->auditLogger?->record('mcp.workspace.refused', [
                'tenant_id'     => $principal->tenantId,
                'actor_user_id' => $principal->userId,
                'target_type'   => 'workspace',
                'target_id'     => $principal->tenantId,
                'metadata'      => ['principal_kind' => $principal->principalKind, 'meant_for' => is_int($wanted) ? $wanted : null, 'tool' => $tool],
            ]);
        }

        return ['workspace' => $workspace, 'params' => $params];
    }

    /** @return array<string, mixed> what a call gets that names a workspace this connection may not work in */
    public static function notYours(): array
    {
        return self::error('That is not one of the workspaces this connection can work in. Nothing was read or changed. If it covers several, list_workspaces shows them.', []);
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
        if ($current === null) {
            return self::error(
                "Choose which workspace to work in first. Ask the person if it is not clear, then call choose_workspace.\n"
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
        $meta    = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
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

        $text = sprintf('Now working in %s. Every tool works there until you choose another, and this app will remember it.', self::label($workspace));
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
            : sprintf('Working in %s now. Call choose_workspace to work in another.', self::label((array) self::find($available, $current)));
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
