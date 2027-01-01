<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\Ou\OuReachResolver;
use Whity\Core\RBAC\ScopedPermissionSet;
use Whity\Core\Report\InvalidReportQueryException;
use Whity\Core\Report\QueryableReportSource;
use Whity\Core\Report\ReportAssembler;
use Whity\Core\Report\ReportColumn;
use Whity\Core\Report\ReportSourceInterface;
use Whity\Core\Report\SpreadsheetWriter;
use Whity\Core\Report\TitledReportSource;
use Whity\Core\Report\WorkspaceReportSource;
use Whity\Http\JsonBody;
use Whity\Core\Report\ReportSourceRegistry;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Render\RenderRejectedException;
use Whity\Sdk\Render\RenderUnavailableException;

/**
 * Tabular reports, emitted as documents (#947 item 6):
 *
 *   GET  /api/reports                       — what may be run (documents:render)
 *   POST /api/reports/{source}/document     — run one, issue the document
 *   GET  /api/reports/{source}/spreadsheet  — run one, as an Excel workbook
 *                                             (the source's own permission;
 *                                             WHIT-1461)
 *   GET  /api/reports/{source}/rows         — run one, as rows for a screen
 *                                             (the same; WHIT-1524)
 *
 * A source that takes the reader's choices ({@see QueryableReportSource}:
 * the money reports' dates, branch and basis) reads them from the body's
 * `query` object for a document and from the query string for a workbook or a screen.
 *
 * TWO GATES, AND BOTH MEAN SOMETHING DIFFERENT
 * ---------------------------------------------
 * The ROUTE is gated on `documents:render`: producing a document spends a
 * headless-browser page and writes to the tenant's storage, so it is the same
 * capability the render endpoint already requires, and a population that may
 * not render should not be able to make the platform render on their behalf by
 * calling it a report.
 *
 * The SOURCE is gated on its own existing permission, checked here — reporting
 * on documents needs `documents:read`, reporting on anything else needs
 * whatever already governs reading that. There is deliberately no `reports:run`
 * permission: a report is a READ, and a second vocabulary for it would be a
 * second answer to "may this person see these rows", drifting from the first
 * the moment either moved.
 *
 * The two compose as AND. Holding `documents:render` does not let anyone report
 * over data they cannot read, and holding `documents:read` does not let them
 * spend a render.
 *
 * A SOURCE THE CALLER MAY NOT READ IS A 404, NOT A 403
 * -----------------------------------------------------
 * Same rule the template and document handlers already follow: a 403 confirms
 * the source exists, and the catalogue is filtered to what the caller may run,
 * so a 403 here would leak the existence of a report they were not shown.
 *
 * ROW CEILING. Bounded by `documents.flow_max_table_rows`, the same tenant
 * setting the renderer enforces — asking for more would produce a payload the
 * render service refuses, so the ceiling is applied where the reason can still
 * be explained. When it bites, the DOCUMENT says so on its own first page; see
 * {@see ReportAssembler}. A caller is never handed a silent truncation.
 */
final class ReportsApiHandler
{
    public function __construct(
        private readonly ReportSourceRegistry $sources,
        private readonly ReportAssembler $assembler,
        private readonly RoleChecker $roleChecker,
        private readonly SettingsService $settings,
        private readonly OuReachResolver $ouReach,
        private readonly LanguageRegistry $languages,
    ) {
    }

    /**
     * The reports this caller may actually run.
     *
     * FILTERED, not annotated. Returning every source with a `permitted: false`
     * beside it would publish the existence of reports over data the caller
     * cannot see, and would leave every client to implement the same filter
     * again — differently.
     */
    public function index(Request $request): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $callerId] = $ctx;

        $can = $this->permissionResolver($callerId, $tenantId);
        $language = $this->language();

        $catalogue = array_values(array_filter(
            $this->sources->catalogue($language),
            static fn (array $entry): bool => $can($entry['required_permission'])
        ));

        return Response::json(['data' => $catalogue]);
    }

    /**
     * Run a report and issue the document.
     *
     * @param array<string, string> $params
     */
    public function document(Request $request, array $params): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $callerId] = $ctx;

        $source = $this->sources->get((string) ($params['source'] ?? ''));
        $can = $this->permissionResolver($callerId, $tenantId);

        if ($source === null || !$can($source->requiredPermission())) {
            // One branch for both, so the response cannot distinguish "no such
            // report" from "not yours" by timing or by wording.
            return Response::error('Report not found', 404);
        }

        $effective = $this->settings->effective($tenantId);
        $limit = (int) ($effective[SettingsRegistry::DOCUMENTS_FLOW_MAX_TABLE_ROWS]
            ?? SettingsRegistry::defaultFor(SettingsRegistry::DOCUMENTS_FLOW_MAX_TABLE_ROWS));

        $language = $this->language();
        $reach = $this->ouReach->reachFor($tenantId, $callerId);

        try {
            $body = JsonBody::parsed($request);
            $source = $this->bound($source, is_array($body['query'] ?? null) ? $body['query'] : [], $language);
            $rows = $source->rows($tenantId, $callerId, $can, $reach, $limit);
            $total = $source->total($tenantId, $callerId, $can, $reach);
        } catch (InvalidReportQueryException $e) {
            return Response::error($e->clientMessage, 422, $e->details());
        } catch (\Throwable $e) {
            error_log('[ReportsApiHandler] running report ' . $source->key() . ' failed: ' . $e->getMessage());

            return Response::error('The report could not be run', 503);
        }

        try {
            $issued = $this->assembler->issue(
                $source instanceof TitledReportSource ? $source->title($language) : $source->label($language),
                $source->columns($language),
                $rows,
                $total,
                $language,
                $this->isRightToLeft($language),
            );
        } catch (RenderRejectedException $e) {
            // ->clientMessage, never ->getMessage(): the first is written to be
            // shown, the second is whatever the nearest throw site put there.
            return Response::error($e->clientMessage, 422, ['code' => 'render_refused']);
        } catch (RenderUnavailableException $e) {
            error_log('[ReportsApiHandler] rendering report ' . $source->key() . ' failed: ' . $e->getMessage());

            return Response::error('Report rendering is temporarily unavailable', 503);
        }

        return Response::json([
            'data' => [
                'document_id' => $issued->documentId,
                'title' => $issued->title,
                'page_count' => $issued->pageCount,
                // The reader needs BOTH numbers, for the same reason the printed
                // page carries both: `rows` alone cannot say whether it is the
                // whole set.
                'row_count' => count($rows),
                'total_rows' => $total,
                'truncated' => count($rows) < $total,
                'content_url' => $issued->contentUrl,
            ],
        ], $issued->hasArtifact() ? 201 : 202);
    }

    /**
     * Run a report and answer its rows, for a screen (WHIT-1524). The same table
     * as the workbook, gated and bounded the same way, with the number of
     * matching rows beside it so a screen can say when it was cut.
     *
     * @param array<string, string> $params
     */
    public function table(Request $request, array $params): Response
    {
        $run = $this->ran($request, $params);
        if ($run instanceof Response) {
            return $run;
        }

        return Response::json(['data' => [
            'key' => $run['source']->key(),
            'title' => $run['title'],
            'columns' => array_map(static fn (ReportColumn $c): array => ['key' => $c->key, 'label' => $c->label, 'type' => $c->type], $run['columns']),
            'rows' => array_map(static fn (array $row): object => (object) $row, $run['rows']),
            'total_rows' => $run['total'],
            'truncated' => count($run['rows']) < $run['total'],
        ]]);
    }

    /**
     * Run a report and answer it as an Excel workbook (WHIT-1461).
     *
     * Gated on the source's own permission only: a workbook spends no render
     * and stores nothing, so `documents:render` would refuse a reader for a
     * reason that does not apply. A source the caller may not read is a 404,
     * as for a document. Bounded by the same row ceiling, and a workbook that
     * was cut says so in its last row rather than ending quietly.
     *
     * @param array<string, string> $params
     */
    public function spreadsheet(Request $request, array $params): Response
    {
        $run = $this->ran($request, $params);
        if ($run instanceof Response) {
            return $run;
        }
        ['source' => $source, 'title' => $title, 'columns' => $columns, 'rows' => $rows, 'total' => $total] = $run;
        if (count($rows) < $total && $columns !== []) {
            $rows[] = [$columns[0]->key => strtr(
                'Showing {shown} of {total} matching records. This report was limited; it is not the full set.',
                ['{shown}' => (string) count($rows), '{total}' => (string) $total]
            )];
        }
        try {
            $bytes = SpreadsheetWriter::xlsx($title, $columns, $rows, $this->isRightToLeft($this->language()));
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[ReportsApiHandler] workbook for ' . $source->key() . ' failed', $e);

            return Response::error('The report could not be run', 503);
        }

        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $source->key()) . '-' . gmdate('Y-m-d') . '.xlsx';

        return new Response(200, $bytes, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * A report run for its reader with the choices in the query string, or why
     * it was not. The source's own permission is the gate.
     *
     * @param array<string, string> $params
     * @return array{source: ReportSourceInterface, title: string, columns: list<ReportColumn>, rows: list<array<string, mixed>>, total: int}|Response
     */
    private function ran(Request $request, array $params): array|Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $callerId] = $ctx;

        $source = $this->sources->get((string) ($params['source'] ?? ''));
        $can = $this->permissionResolver($callerId, $tenantId);
        if ($source === null || !$can($source->requiredPermission())) {
            return Response::error('Report not found', 404);
        }

        $effective = $this->settings->effective($tenantId);
        $limit = (int) ($effective[SettingsRegistry::DOCUMENTS_FLOW_MAX_TABLE_ROWS]
            ?? SettingsRegistry::defaultFor(SettingsRegistry::DOCUMENTS_FLOW_MAX_TABLE_ROWS));
        $language = $this->language();
        $reach = $this->ouReach->reachFor($tenantId, $callerId);

        try {
            $source = $this->bound($source, self::queryString($request), $language);

            return [
                'source' => $source,
                'rows' => $source->rows($tenantId, $callerId, $can, $reach, $limit),
                'total' => $source->total($tenantId, $callerId, $can, $reach),
                'columns' => $source->columns($language),
                'title' => $source instanceof TitledReportSource ? $source->title($language) : $source->label($language),
            ];
        } catch (InvalidReportQueryException $e) {
            return Response::error($e->clientMessage, 422, $e->details());
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[ReportsApiHandler] running report ' . $source->key() . ' failed', $e);

            return Response::error('The report could not be run', 503);
        }
    }

    /**
     * A per-request copy of a source bound to the reader's choices; a source
     * that takes none is returned as it is.
     *
     * @param array<mixed> $query
     */
    private function bound(ReportSourceInterface $source, array $query, string $language): ReportSourceInterface
    {
        if (!$source instanceof QueryableReportSource) {
            return $source;
        }
        $strings = [];
        foreach ($query as $k => $v) {
            if (is_string($k) && (is_string($v) || is_int($v))) {
                $strings[$k] = (string) $v;
            }
        }

        return $source->withQuery($strings, $language);
    }

    /** @return array<string, string> */
    private static function queryString(Request $request): array
    {
        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $query[$k] = $v;
            }
        }
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $query[$k] = $v;
                }
            }
        }

        return $query;
    }

    /**
     * The reader's language, as the request already resolved it.
     *
     * Read from the registry rather than from a request field, because the
     * registry is what `ResolveLanguage` sets and what every translator in the
     * process is already answering against — a report that picked its language
     * a second way could print its own furniture in one language and its
     * source's column labels in another.
     */
    private function language(): string
    {
        return $this->languages->getCurrentLanguageCode();
    }

    /**
     * Whether the document is laid out right-to-left.
     *
     * Derived from the language rather than from a caller-supplied flag: a
     * caller that could ask for Arabic text in a left-to-right document would
     * be able to produce one, and it would look almost right — which is the
     * hardest kind of wrong to notice in a printed report.
     */
    private function isRightToLeft(string $language): bool
    {
        $base = strtolower(explode('-', $language)[0]);

        return in_array($base, ['ar', 'fa', 'he', 'ur'], true);
    }

    /**
     * @return array{0: int, 1: int}|Response
     */
    private function context(Request $request): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }

        $actor = $request->user;
        $callerId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;
        if ($callerId === null) {
            return Response::error('Authentication required', 401);
        }

        return [$tenantId, $callerId];
    }

    /**
     * @return callable(string, int|null=): bool
     */
    private function permissionResolver(int $callerId, int $tenantId): callable
    {
        $rbac = ScopedPermissionSet::forProfile($this->roleChecker, $callerId, $tenantId);
        $mcpUser = \Whity\Mcp\Auth\McpCallerScope::active();

        return static fn (string $permission, ?int $ouId = null): bool =>
            \Whity\Mcp\Auth\McpCallerScope::permits($mcpUser, $permission, true) && $rbac($permission, $ouId);
    }
}
