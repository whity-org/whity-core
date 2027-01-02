<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools\Discovery;

use Whity\Api\AgentProposalsApiHandler;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\ProposalDoubts;
use Whity\Core\Agent\ProposalList;
use Whity\Core\Audit\SecretFields;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Text\SearchText;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\JsonRpc\MethodHandler;
use Whity\Mcp\Tools\CoreToolsets;
use Whity\Mcp\Tools\ToolAnnotations;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;
use Whity\Mcp\Tools\ToolSurface;
use Whity\Mcp\Tools\ToolSurfaceRequest;

/**
 * Search and call: two tools in place of the whole catalogue (WHIT-707,
 * WHIT-750, docs/design/MCP-TOOL-SURFACE.md §5.5).
 *
 * Core alone derives over three hundred operations, about 150 KB of
 * definitions a model would pay for before doing anything, and every plugin
 * adds more. Instead a client gets:
 *
 *   search_operations  find operations by what they do; with `operationId`,
 *                      the one operation in full (its arguments, what it
 *                      changes, its agent policy)
 *   call_operation     call one operation with its arguments
 *
 * The catalogue stays whole; it is reached on demand instead of loaded up
 * front, so the cost is the same whether a deployment has 50 operations or 5000.
 *
 * NOTHING HERE DECIDES ACCESS. Search reads the list through
 * {@see ToolsListHandler::listFor()}, the filter tools/list itself applies
 * (exposure, token toolsets and permissions, RBAC), so an operation this caller
 * could not call cannot be found here either. call_operation hands the call to
 * the real {@see ToolsCallHandler}, which re-checks everything and audits it.
 * Calling an operation by its own name with tools/call also works.
 *
 * The WHIT-707 names (`search_tools`, `describe_tool`, `call_tool`) still
 * answer for one minor release, unlisted, then go (owner decision 13).
 */
final class DiscoveryTools
{
    public const SEARCH = 'search_operations';
    public const CALL   = 'call_operation';
    /** WHIT-1766: one approval for up to 50 calls of one operation. */
    public const CALL_LIST = 'call_operation_for_list';

    /** WHIT-794: the briefing a model reads first. Always-on in the search-and-call list. */
    public const INIT   = 'init_session';
    /** WHIT-825: an agent reads back one of its own proposals. */
    public const GET_PROPOSAL = 'get_proposal';

    /** WHIT-707 names, callable but unlisted for one minor release. */
    public const LEGACY_SEARCH   = 'search_tools';
    public const LEGACY_DESCRIBE = 'describe_tool';
    public const LEGACY_CALL     = 'call_tool';

    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT     = 50;
    /** How many of the person's waiting proposals are read at a time to find the caller's own. */
    private const WAITING_READ  = 100;
    private const SUMMARY_CHARS = 200;

    /**
     * Words people use for what an operation does, mapped to the HTTP verb its
     * derived name starts with (`post_api_forms` creates a form).
     */
    private const VERBS = [
        'create' => 'post', 'add' => 'post', 'new' => 'post', 'make' => 'post', 'issue' => 'post', 'send' => 'post',
        'update' => 'patch', 'edit' => 'patch', 'change' => 'patch', 'rename' => 'patch', 'set' => 'put',
        'delete' => 'delete', 'remove' => 'delete',
        'list' => 'get', 'show' => 'get', 'get' => 'get', 'find' => 'get', 'read' => 'get', 'view' => 'get',
    ];

    public function __construct(
        private readonly ToolsListHandler $toolsList,
        private readonly ToolsCallHandler $toolsCall,
        private readonly TokenValidator $tokenValidator,
        private readonly SessionBriefing $briefing = new SessionBriefing(),
        // WHIT-754: the plugin tools a workspace's admin turned on as
        // always-on (setting mcp.always_on_plugin_tools), by tenant. Null:
        // none, which is also every workspace's default (owner decision 5).
        private readonly ?\Closure $enabledPluginAlwaysOn = null,
        // WHIT-825: where an agent's proposals are kept, for get_proposal.
        // Null: the tool is neither listed nor callable.
        private readonly ?AgentProposalRepository $proposals = null,
        // WHIT-2034: the toolsets plugins declared (AuthoredToolRegistry::toolsets()),
        // read at each call. Null: an area a plugin brought shows its id only.
        private readonly ?\Closure $pluginToolsets = null,
        // WHIT-2274: asking the person, and reading the answer. Null: neither listed nor callable.
        private readonly ?QuestionTools $questions = null,
        // WHIT-2353: what products say about doing their jobs. Null: only Whity's own lines.
        private readonly ?ProductGuidance $guidance = null,
    ) {}

    /** The most a bare list may hold, always-on tools included (design §5.6). */
    public const LIST_MAX_TOOLS = 14;
    public const LIST_MAX_BYTES = 10240;

    /** The tools/list handler for `?tools=discover`: the two tools only. */
    public function listHandler(): MethodHandler
    {
        return new class implements MethodHandler {
            /** @param array<string, mixed>|null $params */
            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                return ['tools' => DiscoveryTools::definitions()];
            }
        };
    }

    /**
     * The tools/list handler for `?tools=default` (WHIT-748) and, from
     * WHIT-750, the bare `/mcp`: the always-on tools this caller may use, then
     * search and call for everything else.
     */
    public function defaultListHandler(): MethodHandler
    {
        $self = $this;
        return new class ($self) implements MethodHandler {
            public function __construct(private readonly DiscoveryTools $discovery) {}

            /** @param array<string, mixed>|null $params */
            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                return ['tools' => [DiscoveryTools::initDefinition(), ...$this->discovery->alwaysOnTools($params, $bearerToken), ...DiscoveryTools::definitions(), ...$this->discovery->listTools(), ...$this->discovery->questionTools()]];
            }
        };
    }

    /**
     * The always-on tools the caller may use, in the stable order, within the
     * request's `?toolsets=`. Plugin tools are not listed here yet: a plugin's
     * always-on tool shows only once a tenant admin enables it (WHIT-754).
     * Until then they are found through search like any other plugin tool.
     *
     * @param array<string, mixed>|null $params
     * @return list<array<string, mixed>>
     */
    public function alwaysOnTools(?array $params, ?string $bearerToken): array
    {
        $principal = $bearerToken !== null ? $this->tokenValidator->validateBearerForMcp($bearerToken) : null;
        if ($principal === null) {
            return [];
        }
        $surface  = ToolSurfaceRequest::fromParams($params);
        $tenantId = TenantContext::getTenantId();
        $enabled  = $this->enabledPluginAlwaysOn !== null && $tenantId !== null ? ($this->enabledPluginAlwaysOn)($tenantId) : [];

        $core    = [];
        $plugins = [];
        foreach ($this->toolsList->listFor($principal, $tenantId) as $tool) {
            $meta = is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
            $name = (string) ($tool['name'] ?? '');
            if (($meta[ToolSurface::META_VISIBILITY] ?? null) !== ToolSurface::VISIBILITY_ALWAYS_ON || !$surface->selectsTool($tool)) {
                continue;
            }
            if (CoreToolsets::isAlwaysOn($name)) {
                $core[] = $tool;
            } elseif (in_array($name, $enabled, true)) {
                // A plugin's always-on tool, listed only once this
                // workspace's admin turned it on (WHIT-754).
                $plugins[] = $tool;
            }
        }

        // The list budget (design §5.6): core's picks always fit; plugin tools
        // are added in order until the next one would break it, and the rest
        // stay reachable through search.
        // get_proposal, to follow what was asked for (WHIT-825): a person's own
        // app asks for lists as well (WHIT-1766).
        $agentTools = $this->proposals !== null ? [self::proposalDefinition()] : [];
        $core   = [...$agentTools, ...$core];
        $listed = $core;
        $fixed  = [self::initDefinition(), ...self::definitions(), ...$this->listTools(), ...$this->questionTools()];
        $room   = self::LIST_MAX_TOOLS - count($fixed) - count($core);
        $bytes  = strlen((string) json_encode([...$core, ...$fixed]));
        foreach ($plugins as $tool) {
            $size = strlen((string) json_encode($tool));
            if ($room <= 0 || $bytes + $size > self::LIST_MAX_BYTES) {
                break;
            }
            $listed[] = $tool;
            $room--;
            $bytes += $size;
        }

        return $listed;
    }

    /**
     * `call_operation_for_list`, where approvals exist (WHIT-1766).
     *
     * @return list<array<string, mixed>>
     */
    public function listTools(): array
    {
        return $this->proposals === null ? [] : [self::listDefinition()];
    }

    /**
     * `ask_person` and `read_answers` (WHIT-2274), where questions are kept.
     *
     * @return list<array<string, mixed>>
     */
    public function questionTools(): array
    {
        return $this->questions === null ? [] : QuestionTools::definitions();
    }

    /**
     * Every tool of Whity's own that this server answers by name, by that name.
     *
     * Apps keep the tool list they got when they connected, so one that connected
     * before a tool existed can't call it directly. Every tool in here is therefore
     * also found by search_operations and run by call_operation (WHIT-2274). A new
     * tool of this class belongs here and in {@see call()}, and nowhere else.
     *
     * @return array<string, array<string, mixed>>
     */
    public function ownTools(): array
    {
        $own = [];
        foreach ([
            self::initDefinition(),
            ...($this->proposals !== null ? [self::proposalDefinition()] : []),
            ...self::definitions(),
            ...$this->listTools(),
            ...$this->questionTools(),
        ] as $tool) {
            // Core wrote these hints itself, so here they are its decision too.
            if ($tool['annotations']['readOnlyHint'] === true) {
                $tool['_meta'] = [ToolSurface::META_READS_ONLY => true];
            }
            $own[$tool['name']] = $tool;
        }
        return $own;
    }

    /**
     * The tool a call of that name reaches, as it is listed, or null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function toolNamed(string $name): ?array
    {
        $name = in_array($name, [self::LEGACY_SEARCH, self::LEGACY_DESCRIBE], true) ? self::SEARCH : $name;

        return $this->ownTools()[$name] ?? $this->toolsCall->toolNamed($name);
    }

    /**
     * The own tools a search is about: every word is in the name or the title, and
     * not only an action word ("list" is no search for call_operation_for_list).
     * Searching and calling themselves are left out: whoever searches has them.
     *
     * @param list<string> $terms
     * @return list<array<string, mixed>>
     */
    private function ownToolsFor(array $terms): array
    {
        if (array_diff($terms, array_keys(self::VERBS)) === []) {
            return [];
        }
        $found = [];
        foreach ($this->ownTools() as $name => $tool) {
            $words = [...self::nameWords($tool), ...self::terms($tool['annotations']['title'])];
            if ($name !== self::SEARCH && $name !== self::CALL && array_diff($terms, $words) === []) {
                $found[] = $tool;
            }
        }
        return $found;
    }

    /** @return array<string, mixed> */
    public static function listDefinition(): array
    {
        return [
            'name'        => self::CALL_LIST,
            'description' => 'Ask the person to approve several calls of ONE operation together, instead of one call at a time. '
                . 'Nothing runs now: the list waits in their Approvals, where they go through the items one by one and can leave any out, whatever approval the operation usually needs. '
                . 'Ask for at most five items at once: a person reads each one. Send the next five after they decided. '
                . 'Not for reading, nor for decisions on people\'s applications.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'operationId' => ['type' => 'string', 'description' => 'The operation to call for each item.'],
                    'items'       => [
                        'type'        => 'array',
                        'minItems'    => 1,
                        'maxItems'    => AgentProposalsApiHandler::BULK_LIMIT,
                        'description' => 'Each item is the arguments of one call.',
                        'items'       => ['type' => 'object', 'additionalProperties' => true],
                    ],
                    'doubts'      => self::doubtsSchema(),
                ],
                'required'             => ['operationId', 'items'],
                'additionalProperties' => false,
            ],
            'annotations' => ['title' => 'Ask for a list', 'readOnlyHint' => false, 'openWorldHint' => false],
        ];
    }

    /**
     * Ask the person, or read what they answered (WHIT-2274).
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function question(string $tool, array $arguments, ?string $bearerToken): array
    {
        $principal = $bearerToken !== null ? $this->tokenValidator->validateBearerForMcp($bearerToken) : null;
        if ($principal === null) {
            throw new McpException(ErrorCode::UNAUTHENTICATED, 'Unauthenticated');
        }
        if ($this->questions === null) {
            return self::error('Questions are not available here.');
        }
        try {
            return self::result($tool === QuestionTools::ASK ? $this->questions->ask($principal, $arguments) : $this->questions->read($principal, $arguments));
        } catch (\InvalidArgumentException $e) {
            return self::error($e->getMessage());
        }
    }

    /** The tools/call handler for the search-and-call modes. */
    public function callHandler(): MethodHandler
    {
        $self = $this;
        return new class ($self) implements MethodHandler {
            public function __construct(private readonly DiscoveryTools $discovery) {}

            /** @param array<string, mixed>|null $params */
            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                return $this->discovery->call($params, $bearerToken);
            }
        };
    }

    /**
     * The tools/list handler for `?tools=guided`: init_session and
     * search_operations, then the full list this caller may call (the same
     * filter as `?tools=full`: exposure, RBAC, the token's permissions and
     * toolsets, the request's toolsets). No call_operation: every operation is
     * called by its own name and keeps its own annotations.
     */
    public function guidedListHandler(MethodHandler $fullList, ?\Closure $limitOf = null): MethodHandler
    {
        return new class ($this, $fullList, $limitOf, [...($this->proposals === null ? [] : [self::proposalDefinition(), self::listDefinition()]), ...$this->questionTools()]) implements MethodHandler {
            /**
             * @param (\Closure(string): ?int)|null $limitOf  split => the most operations it lists (WHIT-1670)
             * @param list<array<string, mixed>>    $approval asking for a list and following it (WHIT-1766), and asking the person (WHIT-2274)
             */
            public function __construct(private readonly DiscoveryTools $discovery, private readonly MethodHandler $fullList, private readonly ?\Closure $limitOf, private readonly array $approval) {}

            /** @param array<string, mixed>|null $params */
            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                $full  = ($this->fullList)($params, $bearerToken);
                $tools = is_array($full) && is_array($full['tools'] ?? null) ? array_values(array_filter($full['tools'], 'is_array')) : [];
                // Keep whatever else the full list returns (a cursor), replace the tools.
                $result = is_array($full) ? $full : [];
                // WHIT-1670: every tool says whether it changes data.
                $tools  = array_map(static fn (array $tool): array => ToolAnnotations::withExplicitReadHint($tool), $tools);
                $split  = ToolSurfaceRequest::fromParams($params)->split;
                $limit  = $split !== null && $this->limitOf !== null ? ($this->limitOf)($split) : null;
                $jobs   = $split !== null ? $this->discovery->toolsOfJobs($tools, $bearerToken) : [];
                $tools  = DiscoveryTools::first($tools, $jobs);
                if ($limit !== null && count($tools) > $limit) {
                    // WHIT-1670: the rest are found with search_operations and called by name.
                    $result['_meta'] = (is_array($result['_meta'] ?? null) ? $result['_meta'] : [])
                        + [DiscoveryTools::META_UNLISTED => count($tools) - $limit];
                    $tools = DiscoveryTools::capped($tools, $limit, $jobs);
                }
                $result['tools'] = [DiscoveryTools::initDefinition(), DiscoveryTools::guidedSearchDefinition(), ...$this->approval, ...$tools];
                return $result;
            }
        };
    }

    /**
     * The tools a product's jobs name for this caller, in the order of the jobs (WHIT-2353).
     *
     * @internal for the guided list
     * @param list<array<string, mixed>> $tools the tools this caller can reach here
     * @return list<string>
     */
    public function toolsOfJobs(array $tools, ?string $bearerToken): array
    {
        try {
            $principal = $this->guidance !== null && $bearerToken !== null ? $this->tokenValidator->validateBearerForMcp($bearerToken) : null;
            $said      = $principal !== null ? $this->guidance->for($principal, $tools, 'en') : [];
        } catch (\Throwable $e) {
            // The order is a help; the list must come whatever happens to it.
            \Whity\Core\Log\ScrubbedErrorLog::failure('[mcp] the jobs of a product could not be read for its list', $e);

            return [];
        }
        $names = [];
        foreach ($said as $area) {
            $now = $area['now']['tool'] ?? null;
            array_push($names, ...($now !== null ? [$now] : []), ...array_merge(...array_column($area['firstSteps'] ?? [], 'steps')));
        }

        return array_values(array_unique($names));
    }

    /**
     * The same tools with the named ones at the top.
     *
     * @param list<array<string, mixed>> $tools
     * @param list<string>               $names
     * @return list<array<string, mixed>>
     */
    public static function first(array $tools, array $names): array
    {
        $place = array_flip($names);
        usort($tools, static fn (array $a, array $b): int => ($place[$a['name'] ?? ''] ?? PHP_INT_MAX) <=> ($place[$b['name'] ?? ''] ?? PHP_INT_MAX));

        return $tools;
    }

    /** How many operations a capped guided list left out (WHIT-1670). */
    public const META_UNLISTED = 'dev.whity/unlistedOperations';

    /**
     * The first $limit tools of a guided list, reads before writes, each group
     * in its own order: a person asking an AI app about their data most often
     * reads, and a write left out is still found with search (WHIT-1670). The
     * tools of the product's own jobs come before both (WHIT-2353).
     *
     * @param list<array<string, mixed>> $tools
     * @param list<string>               $jobs
     * @return list<array<string, mixed>>
     */
    public static function capped(array $tools, int $limit, array $jobs = []): array
    {
        $named  = [];
        $reads  = [];
        $writes = [];
        foreach ($tools as $tool) {
            $readOnly = is_array($tool['annotations'] ?? null) && ($tool['annotations']['readOnlyHint'] ?? false) === true;
            if (in_array($tool['name'] ?? null, $jobs, true)) {
                $named[] = $tool;
            } elseif ($readOnly) {
                $reads[] = $tool;
            } else {
                $writes[] = $tool;
            }
        }
        return array_slice([...$named, ...$reads, ...$writes], 0, max(0, $limit));
    }

    /**
     * The tools/call handler for `?tools=guided`: like search and call, but
     * call_operation (and its WHIT-707 name) is refused with a pointer to the
     * operation's own tool, so nothing bypasses the per-operation annotations.
     */
    public function guidedCallHandler(): MethodHandler
    {
        $self = $this;
        return new class ($self) implements MethodHandler {
            public function __construct(private readonly DiscoveryTools $discovery) {}

            /** @param array<string, mixed>|null $params */
            public function __invoke(?array $params, ?string $bearerToken): mixed
            {
                $name = $params['name'] ?? null;
                if ($name === DiscoveryTools::CALL || $name === DiscoveryTools::LEGACY_CALL) {
                    throw new McpException(
                        ErrorCode::INVALID_PARAMS,
                        'On this address each operation is its own tool: call it by its operationId instead of call_operation.',
                    );
                }
                return $this->discovery->call($params, $bearerToken);
            }
        };
    }

    /**
     * search_operations as guided mode offers it: the same tool, pointing at
     * the operations' own tools rather than call_operation.
     *
     * @return array<string, mixed>
     */
    public static function guidedSearchDefinition(): array
    {
        $search                = self::definitions()[0];
        $search['description'] = 'Find what you can do here. Search with a few words ("list exams", "approve exam", '
            . '"إجازة"); an empty query lists the areas. Pass operationId to get one operation in full: '
            . 'its arguments, whether it changes data, and whether it needs a person to approve it. '
            . 'Each operation is its own tool, named by its operationId. On a large address not every operation '
            . 'is in the tool list: search finds the rest, and each is still called by its operationId.';
        return $search;
    }

    /**
     * `init_session` (WHIT-794): first in the search-and-call list, read-only.
     *
     * @return array<string, mixed>
     */
    public static function initDefinition(): array
    {
        return [
            'name'        => self::INIT,
            'description' => 'Call this first. Says who you act as and in which workspace, which areas you can reach, '
                . 'what needs a person\'s approval, how to work here and your limits. Read-only.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'language' => ['type' => 'string', 'enum' => ['en', 'ar'], 'description' => 'Language of the briefing (default en).'],
                ],
                'additionalProperties' => false,
            ],
            'annotations' => ['title' => 'Start a session', 'readOnlyHint' => true, 'openWorldHint' => false],
        ];
    }

    /**
     * `get_proposal` (WHIT-825): listed for agents only, read-only.
     *
     * @return array<string, mixed>
     */
    public static function proposalDefinition(): array
    {
        return [
            'name'        => self::GET_PROPOSAL,
            'description' => 'Check on something you asked to do that needs approval: pass the proposal id a call returned, or no id to list what you asked for that still waits. '
                . 'People see it as your suggestion; it is not a proposal to a customer. '
                . 'Says whether it is still waiting, was approved (whether it is done, with a reference), declined (with the reason, when the person gave one) or expired. Read-only.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The proposal id from the call that created it. Leave it out to list your waiting ones.'],
                ],
                'additionalProperties' => false,
            ],
            'annotations' => ['title' => 'Check a suggestion', 'readOnlyHint' => true, 'openWorldHint' => false],
        ];
    }

    /**
     * The two tool definitions.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            [
                'name'        => self::SEARCH,
                'description' => 'Find what you can do here. Search with a few words ("list users", "create invoice", '
                    . '"إجازة"); an empty query lists the areas. Pass operationId to get one operation in full: '
                    . 'its arguments, whether it changes data, and whether it needs a person to approve it. '
                    . 'Then use call_operation.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'query'       => ['type' => 'string', 'description' => 'Words describing what you want to do. Empty: the areas you can search.'],
                        'toolset'     => ['type' => 'string', 'description' => 'Search one area only, by its id from an empty query (core.forms).'],
                        'operationId' => ['type' => 'string', 'description' => 'Return this one operation in full instead of searching.'],
                        'limit'       => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'Most results (default ' . self::DEFAULT_LIMIT . ').'],
                    ],
                    'additionalProperties' => false,
                ],
                'annotations' => ['title' => 'Search operations', 'readOnlyHint' => true, 'openWorldHint' => false],
            ],
            [
                'name'        => self::CALL,
                'description' => 'Call one operation with its arguments, as search_operations described them. '
                    . 'Read it first: an operation that changes or deletes data does so for real.',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'operationId' => ['type' => 'string', 'description' => 'The operation to call.'],
                        'arguments'   => ['type' => 'object', 'description' => 'Its arguments.', 'additionalProperties' => true],
                        'doubts'      => self::doubtsSchema(),
                    ],
                    'required'             => ['operationId'],
                    'additionalProperties' => false,
                ],
                // Whatever it calls may write or delete, so it keeps the
                // spec's cautious default for destructiveHint.
                'annotations' => ['title' => 'Call an operation', 'readOnlyHint' => false, 'openWorldHint' => false],
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null $params
     * @throws McpException
     */
    public function call(?array $params, ?string $bearerToken): mixed
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new McpException(ErrorCode::INVALID_PARAMS, 'Missing required parameter: name');
        }
        /** @var array<string, mixed> $arguments */
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $surface   = ToolSurfaceRequest::fromParams($params);

        return match ($name) {
            self::INIT            => $this->initSession($arguments, $bearerToken, $surface),
            self::GET_PROPOSAL    => $this->getProposal($arguments, $bearerToken),
            self::SEARCH          => $this->search($arguments, $bearerToken, $surface),
            self::CALL            => $this->callThrough(self::str($arguments, 'operationId'), $arguments, $bearerToken, $surface),
            self::CALL_LIST       => $this->callForList($arguments, $bearerToken, $surface),
            QuestionTools::ASK, QuestionTools::READ => $this->question($name, $arguments, $bearerToken),
            // WHIT-707 names, for clients that remember them.
            self::LEGACY_SEARCH   => $this->search(['query' => $arguments['query'] ?? '', 'limit' => $arguments['limit'] ?? null], $bearerToken, $surface),
            self::LEGACY_DESCRIBE => $this->search(['operationId' => self::str($arguments, 'name')], $bearerToken, $surface),
            self::LEGACY_CALL     => $this->callThrough(self::str($arguments, 'name'), $arguments, $bearerToken, $surface),
            // A real operation called by its own name: the real handler decides.
            default               => ($this->toolsCall)($params, $bearerToken),
        };
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function search(array $arguments, ?string $bearerToken, ToolSurfaceRequest $surface): array
    {
        $tools = $this->visibleTools($bearerToken, $surface);

        $operationId = self::str($arguments, 'operationId');
        if ($operationId !== '') {
            return $this->describe($operationId, [...$tools, ...array_values($this->ownTools())]);
        }

        $toolset = self::str($arguments, 'toolset');
        if ($toolset !== '') {
            $tools = array_values(array_filter($tools, static fn (array $t): bool => ToolSurface::isWithin(self::toolsetOf($t), $toolset)));
        }

        $query = self::str($arguments, 'query');
        $limit = is_int($arguments['limit'] ?? null) ? max(1, min(self::MAX_LIMIT, $arguments['limit'])) : self::DEFAULT_LIMIT;
        $terms = self::terms($query);
        $mine  = self::asksAboutSelf($query);

        if ($terms === [] && !$mine && $toolset === '') {
            return self::result(['toolsets' => $this->tableOfContents($tools)]);
        }

        // WHIT-2034: areas whose everyday words are in the query. Their
        // operations are the answer only when no operation matches by itself.
        $areas  = $this->areasFor($tools, $terms);
        $scored = $this->ranked($toolset === '' ? [...$tools, ...$this->ownToolsFor($terms)] : $tools, $terms, $mine);
        $byArea = $scored === [] && $areas !== [];
        // WHIT-2168: people write more words than an operation has ("my tasks due
        // today"). With no match for all of them, the closest are offered, and the
        // hint says so, instead of an answer that reads as "Whity can't do this".
        // By what the query is about, never by its action word alone: "delete
        // invoice" must not offer to delete a user.
        $closest = false;
        $about   = array_values(array_diff($terms, array_keys(self::VERBS)));
        if ($scored === [] && !$byArea && $about !== [] && count($terms) > 1) {
            $scored  = $this->closest($tools, $terms, $about, self::namesSeveral($query));
            $closest = $scored !== [];
        }
        if ($byArea) {
            $ids    = array_column($areas, 'id');
            $scored = $this->ranked(array_values(array_filter($tools, static function (array $tool) use ($ids): bool {
                foreach ($ids as $id) {
                    if (ToolSurface::isWithin(self::toolsetOf($tool), $id)) {
                        return true;
                    }
                }
                return false;
            })), $terms, $mine, false);
        }

        $hint = count($scored) > $limit ? 'More operations match; narrow the query, pick a toolset, or raise limit.' : null;
        return self::result([
            'matches' => array_map(static fn (array $entry): array => self::summary($entry[1]), array_slice($scored, 0, $limit)),
            'total'   => count($scored),
            'hint'    => match (true) {
                $byArea  => 'No operation matches all of these words. These belong to the areas that say they help with this; read their descriptions first.',
                $closest => 'No operation matches all of these words. These match some of them, best first; read their descriptions, or search with fewer words.',
                default  => $hint,
            },
        ] + ($areas === [] ? [] : ['areas' => $areas]));
    }

    /**
     * The tools that match, best first, each with its score.
     *
     * @param list<array<string, mixed>> $tools
     * @param list<string>               $terms
     * @param bool $everyWord false: keep every tool and rank it by the words it does match
     * @return list<array{0: int, 1: array<string, mixed>}>
     */
    private function ranked(array $tools, array $terms, bool $mine, bool $everyWord = true): array
    {
        $scored = [];
        foreach ($tools as $tool) {
            $score = $terms === [] ? 1 : self::score($tool, $terms, $everyWord);
            if ($score > 0 && $mine) {
                // "my notifications", "who am I": the caller's own operations
                // are the ones under /api/me.
                $score += in_array('me', self::nameWords($tool), true) ? 8 : 0;
            }
            if ($score > 0 || !$everyWord) {
                $scored[] = [$score, $tool];
            }
        }
        // Equal scores: when the query names no action, reads before writes,
        // then the shorter name, which is the more general operation
        // (`get_api_documents` before `get_api_documents_id_routes`).
        $asksForAction = array_intersect($terms, array_keys(self::VERBS)) !== [];
        $rank = static function (array $entry) use ($asksForAction, $everyWord): array {
            $name = (string) $entry[1]['name'];
            // A plugin's own tools aren't named by verb, so an area's list goes by what they
            // say they do. A hint is enough here: it orders a list and allows nothing.
            $first = $everyWord ? $asksForAction || str_starts_with($name, 'get_') : self::readOnly($entry[1]) || ($entry[1]['annotations']['readOnlyHint'] ?? false) === true;
            return [-$entry[0], $first ? 0 : 1, strlen($name), $name];
        };
        usort($scored, static fn (array $a, array $b): int => $rank($a) <=> $rank($b));

        return $scored;
    }

    /**
     * The tools nearest to a query that none matches in full (WHIT-2168): those
     * named after most of what it is about first, then reads unless it asks for
     * an action, then lists when it names several, then as {@see ranked()} would.
     *
     * @param list<array<string, mixed>> $tools
     * @param list<string>               $terms
     * @param list<string>               $about the terms without their action words
     * @param bool $many the query names something in the plural
     * @return list<array{0: int, 1: array<string, mixed>}>
     */
    private function closest(array $tools, array $terms, array $about, bool $many): array
    {
        $near   = array_values(array_filter($tools, static fn (array $tool): bool => self::score($tool, $about, false) > 0));
        $ranked = $this->ranked($near, $about, false, false);
        $acts   = count($about) < count($terms);
        $rank   = static fn (array $entry): array => [
            -count(array_intersect($about, self::nameWords($entry[1]))),
            $acts || self::readOnly($entry[1]) ? 0 : 1,
            // "my tasks" wants the list, not one of them.
            $many && !self::lists($entry[1]) ? 1 : 0,
        ];
        // usort is stable, so equal entries keep the order ranked() gave them.
        usort($ranked, static fn (array $a, array $b): int => $rank($a) <=> $rank($b));

        return $ranked;
    }

    /**
     * The plugin areas a query is about, among those the caller has a tool in
     * ({@see EverydayWords}).
     *
     * @param list<array<string, mixed>> $tools the caller's visible tools
     * @param list<string>               $terms
     * @return list<array{id: string, title: string, titleAr: string, description: ?string, operations: int}>
     */
    private function areasFor(array $tools, array $terms): array
    {
        if ($terms === [] || $this->pluginToolsets === null) {
            return [];
        }
        $reachable = array_column($this->tableOfContents($tools), null, 'id');
        $areas     = [];
        foreach (EverydayWords::areasFor(array_intersect_key(($this->pluginToolsets)(), $reachable), $terms) as $id) {
            $areas[] = $reachable[$id];
        }
        return $areas;
    }

    /**
     * One operation in full, or a tool error. Unknown and hidden read the same:
     * there is nothing here for this caller.
     *
     * @param list<array<string, mixed>> $tools
     * @return array<string, mixed>
     */
    private function describe(string $operationId, array $tools): array
    {
        foreach ($tools as $tool) {
            if ($tool['name'] === $operationId) {
                $annotations = is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [];
                $meta        = is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
                return self::result([
                    'operationId' => $tool['name'],
                    'title'       => $annotations['title'] ?? null,
                    'description' => $tool['description'] ?? '',
                    'inputSchema' => $tool['inputSchema'] ?? ['type' => 'object'],
                    'readOnly'    => self::readOnly($tool),
                    'destructive' => self::destructive($tool),
                    'toolset'     => $meta[ToolSurface::META_TOOLSET] ?? null,
                ] + self::approval($tool));
            }
        }
        return self::error("No operation '{$operationId}' is available. Use search_operations to find one.");
    }

    /** @param array<string, mixed> $arguments */
    private function callThrough(string $operationId, array $arguments, ?string $bearerToken, ToolSurfaceRequest $surface): mixed
    {
        if ($operationId === '') {
            return self::error('call_operation needs the operationId to call; find one with search_operations.');
        }
        if (in_array($operationId, [self::CALL, self::LEGACY_SEARCH, self::LEGACY_DESCRIBE, self::LEGACY_CALL], true)) {
            return self::error("{$operationId} is one of the search tools; call it directly.");
        }
        $toolArguments = is_array($arguments['arguments'] ?? null) ? $arguments['arguments'] : [];
        // WHIT-2274: for an app whose tool list is older than the tool. The very same
        // call as by its own name, so the same person, workspace and limits.
        if (isset($this->ownTools()[$operationId])) {
            if ($operationId === self::CALL_LIST) {
                $toolArguments += ['doubts' => $arguments['doubts'] ?? null];
            }
            return $this->call([
                'name'      => $operationId,
                'arguments' => $toolArguments,
                '_meta'     => [ToolSurfaceRequest::META_KEY => $surface->toArray()],
            ], $bearerToken);
        }

        // The surface goes with it: on a split, the operation must be inside it.
        return self::forTheModel($operationId, fn (): mixed => ($this->toolsCall)([
            'name'      => $operationId,
            'arguments' => $toolArguments,
            '_meta'     => [ToolSurfaceRequest::META_KEY => $surface->toArray(), ToolsCallHandler::META_DOUBTS => $arguments['doubts'] ?? null],
        ], $bearerToken));
    }

    /**
     * What the person who approves reads beside the request (WHIT-2192).
     *
     * @return array<string, mixed>
     */
    private static function doubtsSchema(): array
    {
        return [
            'type'        => 'object',
            'description' => 'If a person must approve: what they should know, one short sentence each.',
            'properties'  => [
                'notChecked' => ['type' => 'string', 'description' => 'What you did not check.'],
                'against'    => ['type' => 'string', 'description' => 'The best reason not to.'],
            ],
        ];
    }

    /**
     * WHIT-1766: a list for the person to approve once.
     *
     * @param array<string, mixed> $arguments
     */
    private function callForList(array $arguments, ?string $bearerToken, ToolSurfaceRequest $surface): mixed
    {
        $principal = $bearerToken !== null ? $this->tokenValidator->validateBearerForMcp($bearerToken) : null;
        if ($principal === null) {
            throw new McpException(ErrorCode::UNAUTHENTICATED, 'Unauthenticated');
        }
        $operationId = self::str($arguments, 'operationId');
        if ($operationId === '') {
            return self::error('call_operation_for_list needs the operationId to call; find one with search_operations.');
        }
        if (isset($this->ownTools()[$operationId])) {
            return self::error("{$operationId} can't be asked for as a list; call it by itself.");
        }

        return self::forTheModel($operationId, fn (): array => $this->toolsCall->askForList($principal, $operationId, is_array($arguments['items'] ?? null) ? $arguments['items'] : [], $surface, ProposalDoubts::from($arguments['doubts'] ?? null)));
    }

    /**
     * @param \Closure(): mixed $call
     * @throws McpException
     */
    private static function forTheModel(string $operationId, \Closure $call): mixed
    {
        try {
            return $call();
        } catch (McpException $e) {
            // At the top level these are protocol errors. Here the operation is
            // an argument the model chose, so it is the model's to fix, and the
            // reason has to reach it (WHIT-710).
            if ($e->errorCode === ErrorCode::METHOD_NOT_FOUND) {
                return self::error("No operation '{$operationId}' is available. Use search_operations to find one.");
            }
            if ($e->errorCode === ErrorCode::FORBIDDEN) {
                return self::error("Not allowed to call '{$operationId}': " . $e->getMessage());
            }
            throw $e;
        }
    }

    /**
     * WHIT-794: the session briefing, from exactly the tools this caller can
     * reach within this request's selection.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function initSession(array $arguments, ?string $bearerToken, ToolSurfaceRequest $surface): array
    {
        $principal = $bearerToken !== null ? $this->tokenValidator->validateBearerForMcp($bearerToken) : null;
        if ($principal === null) {
            throw new McpException(ErrorCode::UNAUTHENTICATED, 'Unauthenticated');
        }
        $language = self::str($arguments, 'language') === 'ar' ? 'ar' : 'en';

        $tools    = $this->visibleTools($bearerToken, $surface);

        return self::result($this->briefing->brief(
            $principal,
            $tools,
            $language,
            $this->pluginToolsets !== null ? ($this->pluginToolsets)() : [],
            $this->guidance?->for($principal, $tools, $language) ?? [],
        ));
    }

    /**
     * What a product's own address adds to the connection's text (WHIT-2353):
     * its jobs, for an app that never calls init_session. Nothing elsewhere. In
     * English, because a connection doesn't say which language its person speaks.
     *
     * @param array<string, mixed>|null $params
     */
    public function connectionText(?array $params, ?string $bearerToken, string $general): string
    {
        $surface = ToolSurfaceRequest::fromParams($params);
        if ($this->guidance === null || $surface->split === null) {
            return $general;
        }
        try {
            $principal = $bearerToken !== null ? $this->tokenValidator->validateBearerForMcp($bearerToken) : null;
            if ($principal === null) {
                return $general;
            }
            $said = $this->guidance->for($principal, $this->visibleTools($bearerToken, $surface), 'en');
        } catch (\Throwable $e) {
            // Help that can't be given must never cost the app its connection.
            \Whity\Core\Log\ScrubbedErrorLog::failure('[mcp] the connection text of a product could not be built', $e);

            return $general;
        }

        return $general . ProductGuidance::sentences($said, ProductGuidance::MAX_CONNECTION_WORDS - ProductGuidance::words($general));
    }

    /**
     * One of the caller's own proposals: same workspace, same person, same
     * agent or app. Anything else reads as not found, so an id never reveals
     * whether someone else's proposal exists.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     * @throws McpException
     */
    private function getProposal(array $arguments, ?string $bearerToken): array
    {
        $principal = $bearerToken !== null ? $this->tokenValidator->validateBearerForMcp($bearerToken) : null;
        if ($principal === null) {
            throw new McpException(ErrorCode::UNAUTHENTICATED, 'Unauthenticated');
        }
        if ($this->proposals === null) {
            return self::error('Approvals are not available here.');
        }
        $id = $arguments['id'] ?? null;
        if ($id === null) {
            return self::result($this->waitingOf($principal, $this->proposals));
        }
        if (!is_int($id) || $id < 1) {
            return self::error('id must be the proposal id a call returned.');
        }

        $this->proposals->expireDue($principal->tenantId);
        $proposal = $this->proposals->find($id, $principal->tenantId);
        if ($proposal === null || !self::isTheirs($proposal, $principal)) {
            return self::error('No proposal of yours has that id' . ($principal->allWorkspaces ? ' in this workspace. If you asked in another, name it with "workspace".' : '.'));
        }

        [$diff, $kept] = ProposalList::forAgent(SecretFields::coverRows($proposal['diff'], $proposal['secret_fields']));
        $full          = $this->toolsCall->answersInFull($proposal['tool']);

        return self::result(['proposal' => [
            'id'          => $proposal['id'],
            'workspace'   => $proposal['workspace'],
            'status'      => $proposal['status'],
            'tool'        => $proposal['tool'],
            'summary'     => $proposal['summary'],
            'diff'        => $diff,
            'permissions' => $proposal['permissions'],
            // WHIT-1844: that it is done, not what it answered. A list's own result is
            // core's count of its items, whose answers are kept back below.
            'result'      => $full || $proposal['item_list'] !== null
                ? $proposal['result']
                : ApprovedResult::of($proposal['id'], $proposal['tool'], $proposal['result']),
            'decidedAt'   => $proposal['decided_at'],
            'expiresAt'   => $proposal['expires_at'],
            'createdAt'   => $proposal['created_at'],
            // WHIT-1042: why the person declined, when they said ("fix these tests").
            'declineReason' => $proposal['decline_reason'] ?? null,
        ]
            // WHIT-2154: approved, and nothing has gone yet: the person can still take it back.
            + ($proposal['run_after'] !== null && $proposal['run_started_at'] === null && $proposal['status'] === AgentProposalRepository::APPROVED ? ['goesAt' => $proposal['run_after']] : [])
            + ($kept ? ['shownToPersonOnly' => true] : []) + ($proposal['preview_failed'] ? ['previewFailed' => true] : []) + self::listOutcome($proposal, $full)]);
    }

    /**
     * Whether this caller asked for the proposal, for this person.
     *
     * @param array<string, mixed> $proposal
     */
    private static function isTheirs(array $proposal, McpPrincipal $principal): bool
    {
        return $proposal['on_behalf_of_profile_id'] === $principal->userId
            && (AgentProposalRepository::askedBy($proposal, $principal->agentPrincipalId(), ConnectedApps::namedKeyOf($principal))
                || $proposal['agent_principal_id'] === ConnectedApps::askerOf($principal));
    }

    /**
     * What this caller asked for that still waits (WHIT-2061), for an app that
     * no longer has the ids. Where each one stands and where the person decides
     * it, never its arguments or preview, and nothing about what others asked.
     *
     * @return array<string, mixed>
     */
    private function waitingOf(McpPrincipal $principal, AgentProposalRepository $proposals): array
    {
        // Read on until there are enough of the caller's own: how many others
        // wait must neither hide one of theirs nor show in the answer.
        $mine = [];
        $from = 0;
        do {
            $page = $proposals->newestFor($principal->tenantId, $principal->userId, true, self::WAITING_READ, $from);
            $mine = [...$mine, ...array_values(array_filter($page, static fn (array $proposal): bool => self::isTheirs($proposal, $principal)))];
            $from += self::WAITING_READ;
        } while (count($page) === self::WAITING_READ && count($mine) <= self::MAX_LIMIT);
        $url = $this->toolsCall->approvalsUrl();

        return [
            'waiting' => array_map(static fn (array $proposal): array => [
                'id'        => $proposal['id'],
                'workspace' => $proposal['workspace'],
                'status'    => $proposal['status'],
                'tool'      => $proposal['tool'],
                'summary'   => $proposal['summary'],
                'createdAt' => $proposal['created_at'],
                'expiresAt' => $proposal['expires_at'],
                'approveAt' => $url . '?proposal=' . $proposal['id'],
            ], array_slice($mine, 0, self::MAX_LIMIT)),
            'message' => $mine === []
                ? 'Nothing you asked for is waiting. This covers your own requests only: other things may wait for the person in Approvals.'
                : 'These wait for the person you act for, newest first. Only they can approve or decline them, in Approvals. Do not ask for them again.',
        ] + (count($mine) > self::MAX_LIMIT ? ['more' => true] : []);
    }

    /**
     * What became of each item of a list (WHIT-1766).
     *
     * @param array<string, mixed> $proposal
     * @param bool                 $full     whether the app may read what each item answered
     * @return array<string, mixed>
     */
    private static function listOutcome(array $proposal, bool $full): array
    {
        $items = ProposalList::present($proposal);
        if ($items === null) {
            return [];
        }
        $records = array_map(static fn (array $item): mixed => $item['record'] ?? null, $proposal['item_list']['items']);
        $items   = array_map(static fn (array $item): array => array_intersect_key($item, ['item' => 1, 'name' => 1, 'status' => 1] + ($full ? ['message' => 1] : []))
            + (!$full && isset($records[$item['item'] - 1]) ? ['reference' => ['id' => $records[$item['item'] - 1]]] : [])
            // SDK 1.249: that there is something for the person, never what it says.
            + (ProposalList::forAgent($item['diff'])[1] ? ['shownToPersonOnly' => true] : []), $items);
        $with    = static fn (string $status): array => array_column(array_filter($items, static fn (array $item): bool => $item['status'] === $status), 'item');
        $leftOut = $with(ProposalList::LEFT_OUT);
        $say     = array_keys(array_filter([
            'The person left out the items in leftOut. Do not ask for them again unless they tell you to.' => $leftOut !== [],
            'It is not sure whether the items with status unsure were done: the run was cut short while they ran. Do not repeat them. Check first whether each was done, or tell the person to check.' => $with(ProposalList::UNSURE) !== [],
            'The items with status refused or failed did not go through. The person can see why in Approvals: ask them before you try again.' => !$full && [...$with(ProposalList::REFUSED), ...$with(ProposalList::FAILED)] !== [],
            'The items with status running are not finished. Do not ask for them again; read this proposal again in a minute.' => $with(ProposalList::RUNNING) !== [],
        ]));

        return ['items' => $items]
            + ($leftOut === [] ? [] : ['leftOut' => $leftOut])
            + ($say === [] ? [] : ['message' => implode(' ', $say)]);
    }

    /** @return list<array<string, mixed>> */
    private function visibleTools(?string $bearerToken, ToolSurfaceRequest $surface): array
    {
        $principal = $bearerToken !== null ? $this->tokenValidator->validateBearerForMcp($bearerToken) : null;
        if ($principal === null) {
            throw new McpException(ErrorCode::UNAUTHENTICATED, 'Unauthenticated');
        }
        $tools = $this->toolsList->listFor($principal, TenantContext::getTenantId());

        // WHIT-748: `?toolsets=` limits what search looks at.
        return array_values(array_filter($tools, static fn (array $tool): bool => $surface->selectsTool($tool)));
    }

    /**
     * The areas the caller can search, with how many operations each holds:
     * what a model reads before it knows what to ask for.
     *
     * @param list<array<string, mixed>> $tools
     * @return list<array{id: string, title: string, titleAr: string, description: ?string, operations: int}>
     */
    private function tableOfContents(array $tools): array
    {
        $counts = [];
        foreach ($tools as $tool) {
            $id          = self::toolsetOf($tool);
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }
        ksort($counts);

        $declared = $this->pluginToolsets !== null ? ($this->pluginToolsets)() : [];
        $out      = [];
        foreach ($counts as $id => $count) {
            $core  = CoreToolsets::TOOLSETS[$id] ?? $declared[$id] ?? null;
            $out[] = [
                'id'          => $id,
                'title'       => $core['title'] ?? $id,
                'titleAr'     => $core['titleAr'] ?? $id,
                'description' => $core['description'] ?? null,
                'operations'  => $count,
            ];
        }
        return $out;
    }

    /**
     * What a search match carries: enough to choose, not enough to call. The
     * schema comes from a second search with `operationId`, so results stay small.
     *
     * @param array<string, mixed> $tool
     * @return array<string, mixed>
     */
    private static function summary(array $tool): array
    {
        $annotations = is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [];
        $meta        = is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
        $description = (string) ($tool['description'] ?? '');
        if (mb_strlen($description) > self::SUMMARY_CHARS) {
            $description = rtrim(mb_substr($description, 0, self::SUMMARY_CHARS - 1)) . '…';
        }

        return [
            'operationId' => $tool['name'],
            'title'       => $annotations['title'] ?? null,
            'summary'     => $description,
            'toolset'     => $meta[ToolSurface::META_TOOLSET] ?? null,
            'readOnly'    => self::readOnly($tool),
            'destructive' => self::destructive($tool),
        ] + self::approval($tool);
    }

    /**
     * Whether a call by this caller waits for a person, before it is made
     * (WHIT-2168). `agentPolicy` used to repeat what the operation declares, so one
     * that waits because of who asks still said "allow".
     *
     * @param array<string, mixed> $tool
     * @return array{needsApproval: bool, agentPolicy: string}
     */
    private static function approval(array $tool): array
    {
        $meta     = is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
        $declared = is_string($meta[ToolSurface::META_AGENT_POLICY] ?? null) ? $meta[ToolSurface::META_AGENT_POLICY] : ToolSurface::AGENT_ALLOW;
        $waits    = ($meta[ToolsListHandler::META_AGENT_MODE] ?? null) === AgentScopeGrant::ASK;

        return ['needsApproval' => $waits, 'agentPolicy' => $waits && $declared === ToolSurface::AGENT_ALLOW ? ToolSurface::AGENT_PROPOSE : $declared];
    }

    /** Filler that names nothing an operation does. */
    private const STOP_WORDS = ['the', 'an', 'of', 'for', 'to', 'all', 'is', 'are', 'what', 'who', 'am', 'with', 'in', 'on', 'items', 'waiting', 'please', 'any', 'some'];

    /** Words that mean the caller themselves. */
    private const SELF_WORDS = ['my', 'me', 'i', 'mine', 'myself'];

    /** Whether the query is about the caller (`my inbox`, `who am I`). */
    private static function asksAboutSelf(string $query): bool
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', SearchText::fold($query)) ?: [];
        return array_intersect($words, self::SELF_WORDS) !== [];
    }

    /**
     * A tool name's words, singular: `get_api_documents_id` → get, api, document, id.
     *
     * @param array<string, mixed> $tool
     * @return list<string>
     */
    private static function nameWords(array $tool): array
    {
        return array_map(self::singular(...), explode('_', strtolower((string) ($tool['name'] ?? ''))));
    }

    private static function singular(string $word): string
    {
        return mb_strlen($word) > 3 && str_ends_with($word, 's') && !str_ends_with($word, 'ss') ? mb_substr($word, 0, -1) : $word;
    }

    /** Whether a word of the query is an English plural ("tasks"). */
    private static function namesSeveral(string $query): bool
    {
        foreach (preg_split('/[^\p{L}\p{N}]+/u', SearchText::fold($query)) ?: [] as $word) {
            if (!in_array($word, self::STOP_WORDS, true) && self::singular($word) !== $word) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a tool gives a list, by its name: `taskaat_list_tasks`, or a GET with no id in its path.
     *
     * @param array<string, mixed> $tool
     */
    private static function lists(array $tool): bool
    {
        $words = self::nameWords($tool);
        return in_array('list', $words, true) || (($words[0] ?? '') === 'get' && !in_array('id', $words, true));
    }

    /**
     * The query as folded terms (Arabic letters and marks folded, lower case),
     * with a crude English singular: "users" should find `get_api_users_id`.
     * A near miss here costs one more search, not a wrong answer.
     *
     * @return list<string>
     */
    public static function terms(string $query): array
    {
        return array_values(array_map(
            self::singular(...),
            array_filter(
                preg_split('/[^\p{L}\p{N}]+/u', SearchText::fold($query)) ?: [],
                static fn (string $term): bool => mb_strlen($term) >= 2
                    && !in_array($term, self::STOP_WORDS, true)
                    && !in_array($term, self::SELF_WORDS, true),
            ),
        ));
    }

    /**
     * How well a tool matches: a term in the name counts most, then the title
     * and toolset, then the description and argument names. Every term has to
     * match somewhere: "delete user" must not rank a tool that merely mentions
     * users above one that deletes them. A verb word ("create") also matches the
     * HTTP verb a derived name starts with (`post_`).
     *
     * @param array<string, mixed> $tool
     * @param list<string>         $terms
     * @param bool $everyWord false: a term that matches nothing counts for nothing, instead of ruling the tool out
     */
    private static function score(array $tool, array $terms, bool $everyWord = true): int
    {
        $annotations = is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [];
        $name        = SearchText::fold(str_replace('_', ' ', (string) ($tool['name'] ?? '')));
        $verb        = strstr($name . ' ', ' ', true);
        $title       = SearchText::fold((string) ($annotations['title'] ?? ''));
        $toolset     = self::toolsetOf($tool);
        $core        = CoreToolsets::TOOLSETS[$toolset] ?? null;
        $area        = SearchText::fold($toolset . ' ' . ($core['title'] ?? '') . ' ' . ($core['titleAr'] ?? ''));
        $description = SearchText::fold((string) ($tool['description'] ?? ''));
        $schema      = is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [];
        $arguments   = SearchText::fold(str_replace('_', ' ', implode(' ', array_keys(is_array($schema['properties'] ?? null) ? $schema['properties'] : []))));

        $words = self::nameWords($tool);

        $score = 0;
        foreach ($terms as $term) {
            // A whole word of the name counts most; a word starting with the
            // same five letters ("invite", "invitations") or a substring less.
            $inName = in_array($term, $words, true) ? 4 : (str_contains($name, $term) ? 2 : 0);
            if ($inName === 0 && mb_strlen($term) >= 5) {
                $stem = mb_substr($term, 0, 5);
                foreach ($words as $word) {
                    if (str_starts_with($word, $stem)) {
                        $inName = 2;
                        break;
                    }
                }
            }
            $hit = $inName
                + ((self::VERBS[$term] ?? null) === $verb ? 3 : 0)
                + (str_contains($title, $term) ? 2 : 0)
                + (str_contains($area, $term) ? 2 : 0)
                + (str_contains($description, $term) ? 1 : 0)
                + (str_contains($arguments, $term) ? 1 : 0);
            if ($hit === 0 && $everyWord) {
                return 0;
            }
            $score += $hit;
        }
        return $score;
    }

    /** @param array<string, mixed> $tool */
    private static function toolsetOf(array $tool): string
    {
        $meta = is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
        return (string) ($meta[ToolSurface::META_TOOLSET] ?? '');
    }

    /** @param array<string, mixed> $tool */
    private static function readOnly(array $tool): bool
    {
        // WHIT-912: core's decision, so what an agent is told matches the check.
        return ToolSurface::readsOnly($tool);
    }

    /** @param array<string, mixed> $tool */
    private static function destructive(array $tool): bool
    {
        $annotations = is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [];
        return !self::readOnly($tool) && ($annotations['destructiveHint'] ?? true) === true;
    }

    /** @param array<string, mixed> $arguments */
    private static function str(array $arguments, string $key): string
    {
        return is_string($arguments[$key] ?? null) ? trim($arguments[$key]) : '';
    }

    /** @return array{content: list<array{type: string, text: string}>} */
    private static function result(mixed $data): array
    {
        return ['content' => [[
            'type' => 'text',
            'text' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
        ]]];
    }

    /** @return array{content: list<array{type: string, text: string}>, isError: true} */
    private static function error(string $message): array
    {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
    }
}
