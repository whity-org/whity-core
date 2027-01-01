<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Search\MessagesSearchSource;
use Whity\Core\Search\SearchContext;
use Whity\Core\Search\SearchQuery;
use Whity\Core\Search\SearchPace;
use Whity\Core\Search\SearchService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * `GET /api/search?q=&types=&limit=` (WHIT-783, docs/design/MCP-TOOL-SURFACE.md §5.13).
 *
 * One search across documents, forms, people, organisational units and the
 * plugin records that opted in. It serves the always-on "search records" MCP
 * tool and the ⌘K command palette.
 *
 * The route itself has no permission gate: any signed-in member may search.
 * Each record type is searched only when the caller holds that type's list
 * permission, and with that type's per-record rule, so a member sees exactly
 * what the list routes would show them, and nothing about types they can't
 * list. The route schema opts into MCP for that reason (`'mcp' => true`): the
 * handler authorises per type.
 *
 * `GET /api/search/types` lists the types this caller could search, for a
 * client that offers a filter.
 *
 * Over MCP the credential narrows this further (#2253): a type whose list
 * permission the token leaves out, or an agent's grant does not leave
 * Allowed, is neither searched nor listed.
 */
final class SearchApiHandler
{
    /** The search field the request comes from: a name it made up when it opened. */
    public const FIELD = 'X-Search-Field';

    public function __construct(
        private readonly SearchService $search,
        private readonly RoleChecker $roleChecker,
        private readonly ?\PDO $db = null,
        private readonly ?SharedStoreInterface $store = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function search(Request $request, array $params = []): Response
    {
        $context = $this->context($request);
        if ($context instanceof Response) {
            return $context;
        }

        $query = self::query($request);
        $q     = is_string($query['q'] ?? null) ? trim($query['q']) : '';
        if ($q === '') {
            return Response::error('q is required', 422);
        }
        if (mb_strlen($q) > 200) {
            return Response::error('q must be at most 200 characters', 422);
        }

        $types = null;
        if (is_string($query['types'] ?? null) && trim($query['types']) !== '') {
            $types = array_values(array_filter(array_map('trim', explode(',', $query['types'])), static fn (string $t): bool => $t !== ''));
        }
        $time = is_string($query['time'] ?? null) && $query['time'] !== '' ? $query['time'] : null;
        if ($time !== null && !in_array($time, SearchQuery::times(), true)) {
            return Response::error('time must be one of ' . implode(', ', SearchQuery::times()), 422);
        }
        $limit = isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : SearchService::DEFAULT_LIMIT;

        try {
            $pace = $this->db === null ? null : new SearchPace($this->db, $this->dropped($context, $request->getHeader(self::FIELD)));
            $find = fn (): array => $this->search->search($context, $q, $types, $limit, pace: $pace, time: $time);
            $found = $pace === null ? $find() : $pace->during($find);
            $dates = array_merge(...array_map(static fn (array $group): array => array_column($group['results'], 'at'), $found));

            return Response::json(['data' => $found, 'times' => SearchQuery::narrowing($dates)] + ($pace?->isCutShort() ? ['incomplete' => true] : []), 200);
        } catch (\Throwable $e) {
            error_log('[search] ' . $e->getMessage());
            return Response::error('Search failed', 500);
        }
    }

    /**
     * A search field names itself, so that its next search stops this one. Two
     * windows, or a person and their assistant, don't stop each other.
     *
     * @return (\Closure(): bool)|null
     */
    private function dropped(SearchContext $context, ?string $field): ?\Closure
    {
        $store = $this->store;
        if ($store === null || $field === null || preg_match('/^[a-z0-9-]{8,40}$/', $field) !== 1) {
            return null;
        }
        $key = "search:{$context->tenantId}:{$context->profileId}:{$field}";
        $mine = $store->increment($key, 600);

        return static fn (): bool => $store->count($key) > $mine;
    }

    /** @param array<string, string> $params */
    public function types(Request $request, array $params = []): Response
    {
        $context = $this->context($request);
        if ($context instanceof Response) {
            return $context;
        }

        return Response::json(['data' => $this->search->typesFor($context)], 200);
    }

    private function context(Request $request): SearchContext|Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor    = $request->user;
        $profile  = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $profile === null) {
            return Response::error('Unauthenticated', 401);
        }

        // #2253: over MCP, a type is searched only when the credential also
        // reaches its permission: a narrowed token's scope, and an agent's grant
        // (a read, so only Allowed). The person's RBAC alone is not enough.
        $checker = $this->roleChecker;
        return new SearchContext(
            $tenantId,
            $profile,
            static fn (string $permission): bool => $permission === MessagesSearchSource::IN_THE_CHAT
                // The query itself holds who is in which chat. An assistant is in none of the person's.
                ? ($actor->type ?? null) !== 'mcp' && McpCallerScope::active() === null
                : McpCallerScope::permits($actor, $permission, true) && $checker->hasPermissionForProfile($profile, $permission, $tenantId),
        );
    }

    /**
     * The query string, from the request path (tests, internal callers) or
     * `$_GET` (production: Request::fromGlobals() keeps only the path).
     *
     * @return array<string, mixed>
     */
    private static function query(Request $request): array
    {
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $fromPath);
        $query = [];
        foreach ($fromPath + $_GET as $key => $value) {
            $query[(string) $key] = $value;
        }
        return $query;
    }
}
