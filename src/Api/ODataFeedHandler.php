<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Ou\OuReachResolver;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\FeedCursor;
use Whity\Core\Report\Feed\FeedDatasetRegistry;
use Whity\Core\Report\Feed\FeedMetadata;
use Whity\Core\Report\Feed\FeedQuery;
use Whity\Core\Report\Feed\FeedQueryException;
use Whity\Core\Report\Feed\FeedRequestParser;
use Whity\Core\Report\Feed\ReportFeedDataset;
use Whity\Core\Report\Feed\Keys\FeedCaller;
use Whity\Core\Report\Feed\Keys\FeedGate;
use Whity\Core\Report\Feed\Keys\FeedRefusal;
use Whity\Core\Report\FeedDataset;
use Whity\Core\Request;
use Whity\Core\Response;

/**
 * The data feed: Whity's figures for Power BI, Excel and any OData v4 client
 * (WHIT-1469, WHIT-1470, design section 43 §5–6, DF.1–DF.15).
 *
 *   GET /odata/v1/                  the service document: the datasets this key may read
 *   GET /odata/v1/$metadata         CSDL, generated from the datasets' columns
 *   GET /odata/v1/{Set}             a page of a dataset, JSON
 *   GET /odata/v1/{Set}/$count      how many rows match, as plain text
 *
 * WHO IS ASKING
 * -------------
 * A feed key, sent by Basic (user `key`) or Bearer, and nothing else: the
 * workspace and the person come from the key, never from the address or a
 * browser session. {@see FeedGate} checks the key, the person, the workspace
 * and the limits before anything is read, and counts the answer after.
 * `FEED_ENABLED=false` in the environment turns the whole feed off.
 *
 * WHAT A CALLER SEES
 * ------------------
 * The datasets whose permission the key's person holds NOW, narrowed to the
 * datasets the key was made for. Any other dataset is not in the service
 * document, not in `$metadata`, and answers 404 like one that does not
 * exist: a 403 would confirm it is there. Each dataset narrows further in its
 * own WHERE.
 */
final class ODataFeedHandler
{
    /**
     * @param \Closure(int, int): callable $reachFor (workspace, profile) to the
     *        caller's OU reach, {@see OuReachResolver::reachFor()}
     */
    public function __construct(
        private readonly FeedDatasetRegistry $datasets,
        private readonly FeedCursor $cursor,
        private readonly FeedGate $gate,
        private readonly \Closure $reachFor,
        private readonly int $maxPage = FeedDataset::MAX_PAGE,
    ) {
    }

    /** @param array<string, mixed> $env */
    public static function enabledFromEnv(array $env): bool
    {
        $value = strtolower(trim((string) ($env['FEED_ENABLED'] ?? 'true')));

        return !in_array($value, ['0', 'false', 'off', 'no'], true);
    }

    public function service(Request $request): Response
    {
        $caller = $this->gate->admit($request, self::query($request));
        if ($caller instanceof FeedRefusal) {
            return self::refused($caller);
        }
        $base = self::baseUrl($request);
        $value = array_map(static fn (FeedDataset $d): array => [
            'name' => $d->entitySet(),
            'kind' => 'EntitySet',
            'url' => $d->entitySet(),
            'title' => $d->label('en'),
        ], $this->readableBy($caller));
        $this->gate->finish($request, $caller, 0);

        return self::json(['@odata.context' => $base . '/$metadata', 'value' => $value]);
    }

    public function metadata(Request $request): Response
    {
        $caller = $this->gate->admit($request, self::query($request));
        if ($caller instanceof FeedRefusal) {
            return self::refused($caller);
        }
        $xml = FeedMetadata::xml($this->readableBy($caller));
        $this->gate->finish($request, $caller, 0);

        return new Response(200, $xml, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'OData-Version' => '4.0',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<string, string> $params */
    public function entitySet(Request $request, array $params): Response
    {
        $query = self::query($request);
        $caller = $this->gate->admit($request, $query);
        if ($caller instanceof FeedRefusal) {
            return self::refused($caller);
        }
        $dataset = $this->readable((string) ($params['set'] ?? ''), $caller);
        if ($dataset === null) {
            $this->gate->finish($request, $caller, 0);

            return self::error(404, 'NotFound', 'There is no such dataset in this feed, or this key cannot read it.');
        }
        $tenantId = $caller->tenantId;
        $can = $caller->permissions();

        try {
            $parsed = FeedRequestParser::parse($dataset, self::withReportParameters($dataset, $query));
            $feedQuery = $parsed['query'];
            if ($parsed['token'] !== null) {
                $opened = $this->cursor->open($parsed['token'], $tenantId, $dataset->entitySet(), $parsed['hash']);
                $remaining = $opened['remaining'];
                $feedQuery = new FeedQuery(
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
                $feedQuery = new FeedQuery(
                    $feedQuery->filters,
                    $feedQuery->orderByChange,
                    $this->maxPage,
                    $feedQuery->remaining,
                    $feedQuery->after,
                    $feedQuery->select,
                    $feedQuery->withCount,
                );
            }
            $reach = ($this->reachFor)($tenantId, $caller->profileId);
            $page = $dataset->page($tenantId, $caller->profileId, $can, $reach, $feedQuery);
            $count = $feedQuery->withCount
                ? $dataset->count($tenantId, $caller->profileId, $can, $reach, $feedQuery)
                : null;
        } catch (FeedQueryException $e) {
            $this->gate->finish($request, $caller, 0);

            return self::error($e->status, $e->status === 501 ? 'NotImplemented' : 'BadRequest', $e->clientMessage);
        } catch (\Throwable $e) {
            $this->gate->finish($request, $caller, 0);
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
        $this->gate->finish($request, $caller, count($page->rows));

        return self::json($body, $strings);
    }

    /** @param array<string, string> $params */
    public function count(Request $request, array $params): Response
    {
        $query = self::query($request);
        $caller = $this->gate->admit($request, $query);
        if ($caller instanceof FeedRefusal) {
            return self::refused($caller);
        }
        $dataset = $this->readable((string) ($params['set'] ?? ''), $caller);
        if ($dataset === null) {
            $this->gate->finish($request, $caller, 0);

            return self::error(404, 'NotFound', 'There is no such dataset in this feed, or this key cannot read it.');
        }
        try {
            $parsed = FeedRequestParser::parse($dataset, self::withReportParameters($dataset, $query));
            $count = $dataset->count(
                $caller->tenantId,
                $caller->profileId,
                $caller->permissions(),
                ($this->reachFor)($caller->tenantId, $caller->profileId),
                $parsed['query'],
            );
        } catch (FeedQueryException $e) {
            return self::error($e->status, $e->status === 501 ? 'NotImplemented' : 'BadRequest', $e->clientMessage);
        } finally {
            $this->gate->finish($request, $caller, 0);
        }

        return new Response(200, (string) $count, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'OData-Version' => '4.0',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // ── the caller ─────────────────────────────────────────────────────

    /** @return list<FeedDataset> */
    private function readableBy(FeedCaller $caller): array
    {
        return array_values(array_filter(
            $this->datasets->readableBy($caller->permissions(), $caller->tenantId),
            static fn (FeedDataset $d): bool => $caller->covers($d->entitySet())
        ));
    }

    private function readable(string $name, FeedCaller $caller): ?FeedDataset
    {
        $dataset = $this->datasets->get($name);

        return $dataset !== null && $caller->covers($name) && FeedDatasetRegistry::isIn($dataset, $caller->tenantId)
            && $caller->can($dataset->requiredPermission()) ? $dataset : null;
    }

    private static function refused(FeedRefusal $refusal): Response
    {
        $headers = [];
        if ($refusal->retryAfter !== null) {
            $headers['Retry-After'] = (string) $refusal->retryAfter;
        }
        if ($refusal->challenge) {
            $headers['WWW-Authenticate'] = 'Basic realm="Whity data feed", charset="UTF-8"';
        }
        $response = self::error($refusal->status, $refusal->code, $refusal->message);

        return $headers === [] ? $response : $response->withHeaders($headers);
    }

    /**
     * A report's query keys given as plain parameters (`?from=2026-01-01`),
     * which Power BI keeps as part of the feed address, folded into `$filter`
     * as `eq` (WHIT-1554, design section 43 §5.2). Only for a report dataset,
     * only its own keys, and each value is still checked by the parser.
     *
     * @param array<string, string> $query
     * @return array<string, string>
     * @throws FeedQueryException
     */
    private static function withReportParameters(FeedDataset $dataset, array $query): array
    {
        if (!$dataset instanceof ReportFeedDataset) {
            return $query;
        }
        $columns = [];
        foreach ($dataset->feedColumns() as $column) {
            $columns[$column->name] = $column;
        }
        $terms = [];
        foreach (ReportFeedDataset::PARAMETERS as $name) {
            if (!isset($query[$name]) || $query[$name] === '' || !isset($columns[$name])) {
                continue;
            }
            $value = $query[$name];
            $literal = match ($columns[$name]->type) {
                FeedColumn::INT => ctype_digit($value) ? $value : null,
                FeedColumn::DATE => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null,
                default => preg_match('/^[a-z_]{1,40}$/', $value) === 1 ? "'" . $value . "'" : null,
            };
            if ($literal === null) {
                throw FeedQueryException::badRequest(sprintf('%s is not a value %s takes.', $name, $dataset->entitySet()));
            }
            $terms[] = $name . ' eq ' . $literal;
        }
        if ($terms === []) {
            return $query;
        }
        $filter = trim($query['$filter'] ?? '');
        $query['$filter'] = ($filter !== '' ? '(' . $filter . ') and ' : '') . implode(' and ', $terms);

        return $query;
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
        return self::origin($request) . '/odata/v1';
    }

    /** This server's address as the caller reached it, such as `https://app.example.com`. */
    public static function origin(Request $request): string
    {
        $host = \Whity\Core\Http\RequestHost::fromRequest($request);
        $proto = strtolower((string) $request->getHeader('X-Forwarded-Proto'));
        $https = $proto === 'https'
            || (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off');
        $local = $host === '' || preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host) === 1;
        $scheme = $https || !$local ? 'https' : 'http';

        return $scheme . '://' . ($host === '' ? 'localhost' : $host);
    }
}
