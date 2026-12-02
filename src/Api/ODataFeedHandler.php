<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Ou\OuReachResolver;
use Whity\Core\RBAC\ScopedPermissionSet;
use Whity\Core\Report\Feed\FeedCursor;
use Whity\Core\Report\Feed\FeedDatasetRegistry;
use Whity\Core\Report\Feed\FeedMetadata;
use Whity\Core\Report\Feed\FeedQueryException;
use Whity\Core\Report\Feed\FeedRequestParser;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\FeedDataset;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * The data feed: Whity's figures for Power BI, Excel and any OData v4 client
 * (WHIT-1469, design section 43 §5, DF.1–DF.9).
 *
 *   GET /odata/v1/                  the service document: the datasets this caller may read
 *   GET /odata/v1/$metadata         CSDL, generated from the datasets' columns
 *   GET /odata/v1/{Set}             a page of a dataset, JSON
 *   GET /odata/v1/{Set}/$count      how many rows match, as plain text
 *
 * WHO IS ASKING
 * -------------
 * Until feed keys land (F2, WHIT-1470) the feed answers a signed-in session
 * only, through the same tenant resolution as every /api route. The workspace
 * is the session's, never something in the address. `FEED_ENABLED=false` in
 * the environment turns the whole feed off for the deployment.
 *
 * WHAT A CALLER SEES
 * ------------------
 * A dataset whose permission the caller does not hold is not in the service
 * document, not in `$metadata`, and answers 404 like a dataset that does not
 * exist: a 403 would confirm it is there. Each dataset narrows further in its
 * own WHERE.
 */
final class ODataFeedHandler
{
    /**
     * @param \Closure(int, int): callable $permissionsFor (profile, workspace) to the
     *        caller's capability closure, {@see ScopedPermissionSet::forProfile()}
     * @param \Closure(int, int): callable $reachFor (workspace, profile) to the
     *        caller's OU reach, {@see OuReachResolver::reachFor()}
     */
    public function __construct(
        private readonly FeedDatasetRegistry $datasets,
        private readonly FeedCursor $cursor,
        private readonly \Closure $permissionsFor,
        private readonly \Closure $reachFor,
        private readonly bool $enabled = true,
        private readonly int $maxPage = FeedDataset::MAX_PAGE,
    ) {
    }

    /** The production wiring: RBAC and OU reach as every report source sees them. */
    public static function create(
        FeedDatasetRegistry $datasets,
        FeedCursor $cursor,
        RoleChecker $roleChecker,
        OuReachResolver $ouReach,
        bool $enabled,
    ): self {
        return new self(
            $datasets,
            $cursor,
            static fn (int $profileId, int $tenantId): callable => ScopedPermissionSet::forProfile($roleChecker, $profileId, $tenantId),
            static fn (int $tenantId, int $profileId): callable => $ouReach->reachFor($tenantId, $profileId),
            $enabled,
        );
    }

    /** @param array<string, mixed> $env */
    public static function enabledFromEnv(array $env): bool
    {
        $value = strtolower(trim((string) ($env['FEED_ENABLED'] ?? 'true')));

        return !in_array($value, ['0', 'false', 'off', 'no'], true);
    }

    public function service(Request $request): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        $base = self::baseUrl($request);
        $value = array_map(static fn (FeedDataset $d): array => [
            'name' => $d->entitySet(),
            'kind' => 'EntitySet',
            'url' => $d->entitySet(),
            'title' => $d->label('en'),
        ], $this->datasets->readableBy($caller['can']));

        return self::json(['@odata.context' => $base . '/$metadata', 'value' => $value]);
    }

    public function metadata(Request $request): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }

        return new Response(200, FeedMetadata::xml($this->datasets->readableBy($caller['can'])), [
            'Content-Type' => 'application/xml; charset=utf-8',
            'OData-Version' => '4.0',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<string, string> $params */
    public function entitySet(Request $request, array $params): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        $dataset = $this->readable((string) ($params['set'] ?? ''), $caller['can']);
        if ($dataset === null) {
            return self::error(404, 'NotFound', 'There is no such dataset in this feed, or you cannot read it.');
        }
        $query = self::query($request);
        $tenantId = $caller['tenant'];

        try {
            $parsed = FeedRequestParser::parse($dataset, $query);
            $feedQuery = $parsed['query'];
            if ($parsed['token'] !== null) {
                $opened = $this->cursor->open($parsed['token'], $tenantId, $dataset->entitySet(), $parsed['hash']);
                $remaining = $opened['remaining'];
                $feedQuery = new \Whity\Core\Report\Feed\FeedQuery(
                    $feedQuery->filters,
                    $feedQuery->orderByChange,
                    $remaining === null ? FeedDataset::MAX_PAGE : max(0, min(FeedDataset::MAX_PAGE, $remaining)),
                    $remaining,
                    $opened['after'],
                    $feedQuery->select,
                    $feedQuery->withCount,
                );
            }
            if ($feedQuery->pageSize > $this->maxPage) {
                $feedQuery = new \Whity\Core\Report\Feed\FeedQuery(
                    $feedQuery->filters,
                    $feedQuery->orderByChange,
                    $this->maxPage,
                    $feedQuery->remaining,
                    $feedQuery->after,
                    $feedQuery->select,
                    $feedQuery->withCount,
                );
            }
            $reach = ($this->reachFor)($tenantId, $caller['profile']);
            $page = $dataset->page($tenantId, $caller['profile'], $caller['can'], $reach, $feedQuery);
            $count = $feedQuery->withCount
                ? $dataset->count($tenantId, $caller['profile'], $caller['can'], $reach, $feedQuery)
                : null;
        } catch (FeedQueryException $e) {
            return self::error($e->status, $e->status === 501 ? 'NotImplemented' : 'BadRequest', $e->clientMessage);
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[ODataFeedHandler] reading ' . $dataset->entitySet() . ' failed', $e);

            return self::error(503, 'Unavailable', 'The feed could not read this dataset just now. Try the refresh again in a few minutes.');
        }

        $base = self::baseUrl($request);
        $context = $base . '/$metadata#' . $dataset->entitySet()
            . ($feedQuery->select !== null ? '(' . implode(',', $feedQuery->select) . ')' : '');
        $strings = self::ieee754Compatible($request);
        $body = ['@odata.context' => $context];
        if ($count !== null) {
            $body['@odata.count'] = $strings ? (string) $count : $count;
        }
        $body['value'] = self::typed($page->rows, $dataset, $strings);
        if ($page->next !== null) {
            $remainingAfter = $feedQuery->remaining === null ? null : $feedQuery->remaining - count($page->rows);
            $token = $this->cursor->sign($tenantId, $dataset->entitySet(), $parsed['hash'], $page->next, $remainingAfter);
            $next = $query;
            unset($next['$skiptoken'], $next['$count']);
            $next['$skiptoken'] = $token;
            $body['@odata.nextLink'] = $base . '/' . $dataset->entitySet() . '?' . self::encodeQuery($next);
        }

        return self::json($body, $strings);
    }

    /** @param array<string, string> $params */
    public function count(Request $request, array $params): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        $dataset = $this->readable((string) ($params['set'] ?? ''), $caller['can']);
        if ($dataset === null) {
            return self::error(404, 'NotFound', 'There is no such dataset in this feed, or you cannot read it.');
        }
        try {
            $parsed = FeedRequestParser::parse($dataset, self::query($request));
            $count = $dataset->count(
                $caller['tenant'],
                $caller['profile'],
                $caller['can'],
                ($this->reachFor)($caller['tenant'], $caller['profile']),
                $parsed['query'],
            );
        } catch (FeedQueryException $e) {
            return self::error($e->status, $e->status === 501 ? 'NotImplemented' : 'BadRequest', $e->clientMessage);
        }

        return new Response(200, (string) $count, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'OData-Version' => '4.0',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // ── the caller ─────────────────────────────────────────────────────

    /**
     * @return array{tenant: int, profile: int, can: callable(string, int|null=): bool}|Response
     */
    private function caller(Request $request): array|Response
    {
        if (!$this->enabled) {
            return self::error(404, 'NotFound', 'The data feed is turned off on this server.');
        }
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($profileId === null || $tenantId === null || $tenantId === 0) {
            return self::error(401, 'Unauthorized', 'Sign in to read the data feed.');
        }
        return ['tenant' => $tenantId, 'profile' => $profileId, 'can' => ($this->permissionsFor)($profileId, $tenantId)];
    }

    /** @param callable(string, int|null=): bool $can */
    private function readable(string $name, callable $can): ?FeedDataset
    {
        $dataset = $this->datasets->get($name);

        return $dataset !== null && $can($dataset->requiredPermission()) ? $dataset : null;
    }

    // ── the wire ───────────────────────────────────────────────────────

    /**
     * Decimals become JSON numbers, or strings when the client asked for
     * IEEE754Compatible (OData's way of keeping every digit).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function typed(array $rows, FeedDataset $dataset, bool $strings): array
    {
        if ($strings) {
            return $rows;
        }
        $decimals = [];
        foreach ($dataset->feedColumns() as $column) {
            if ($column->type === FeedColumn::DECIMAL) {
                $decimals[] = $column->name;
            }
        }
        foreach ($rows as $i => $row) {
            foreach ($decimals as $name) {
                if (isset($row[$name]) && is_string($row[$name])) {
                    $rows[$i][$name] = (float) $row[$name];
                }
            }
        }

        return $rows;
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body, bool $strings = false): Response
    {
        return new Response(200, (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), [
            'Content-Type' => 'application/json;odata.metadata=minimal;IEEE754Compatible=' . ($strings ? 'true' : 'false') . ';charset=utf-8',
            'OData-Version' => '4.0',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function error(int $status, string $code, string $message): Response
    {
        return new Response($status, (string) json_encode(['error' => ['code' => $code, 'message' => $message]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), [
            'Content-Type' => 'application/json;odata.metadata=minimal;charset=utf-8',
            'OData-Version' => '4.0',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function ieee754Compatible(Request $request): bool
    {
        return stripos((string) $request->getHeader('Accept'), 'IEEE754Compatible=true') !== false;
    }

    /**
     * The request's query string, decoded once, keys kept as sent: PHP's own
     * parsing would turn `$filter`'s spaces and dots in keys into underscores.
     *
     * @return array<string, string>
     */
    public static function query(Request $request): array
    {
        $path = $request->getPath();
        $raw = str_contains($path, '?') ? (string) substr($path, (int) strpos($path, '?') + 1) : (string) ($_SERVER['QUERY_STRING'] ?? '');
        $query = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            $key = rawurldecode(str_replace('+', ' ', $parts[0]));
            $query[$key] = rawurldecode(str_replace('+', ' ', $parts[1] ?? ''));
        }

        return $query;
    }

    /** @param array<string, string> $query */
    private static function encodeQuery(array $query): string
    {
        $pairs = [];
        foreach ($query as $key => $value) {
            $pairs[] = str_replace('%24', '$', rawurlencode($key)) . '=' . rawurlencode($value);
        }

        return implode('&', $pairs);
    }

    /** `https://<host>/odata/v1`, from the host the client asked for. */
    public static function baseUrl(Request $request): string
    {
        $host = \Whity\Core\Http\RequestHost::fromRequest($request);
        $proto = strtolower((string) $request->getHeader('X-Forwarded-Proto'));
        $https = $proto === 'https'
            || (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off');
        $local = $host === '' || preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host) === 1;
        $scheme = $https || !$local ? 'https' : 'http';

        return $scheme . '://' . ($host === '' ? 'localhost' : $host) . '/odata/v1';
    }
}
