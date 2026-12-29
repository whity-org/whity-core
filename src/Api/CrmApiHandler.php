<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\BranchedInvoices;
use Whity\Core\Crm\Activities;
use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\DealLinks;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Leads;
use Whity\Core\Crm\PipelineReportCsv;
use Whity\Core\Crm\PipelineReports;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * The sales pipeline (WHIT-1451, design section 42, register CR.7-CR.17),
 * under `/api/crm`: pipelines and their stages, lost reasons, deals (list,
 * add, change, move, win, lose, reopen, archive), a pipeline's summary per
 * stage, and the pipeline settings.
 *
 * Every route is gated in the router (`deals:read`, `deals:write`,
 * `deals:manage`, `settings:write`). On top of that, with
 * `crm.own_deals_only` on, a person without `deals:manage` sees and changes
 * only the deals they own ({@see DealViewer}); another deal answers 404.
 */
final class CrmApiHandler
{
    private const MAX_PER_PAGE = 500;

    public function __construct(
        private readonly Pipelines $pipelines,
        private readonly Deals $deals,
        private readonly SettingsService $settings,
        private readonly ?RoleChecker $roleChecker = null,
        private readonly ?Activities $activities = null,
        private readonly ?DealLinks $links = null,
        private readonly ?Leads $leads = null,
        private readonly ?PipelineReports $reports = null,
        private readonly ?BranchedInvoices $invoices = null,
    ) {
    }

    // ── pipelines ────────────────────────────────────────────────────────

    public function pipelines(Request $request): Response
    {
        return $this->run($request, 'pipelines', function (int $tenantId) use ($request): Response {
            $all = (self::query($request)['archived'] ?? '') === 'true';

            return Response::json(['data' => $this->pipelines->list($tenantId, $all)]);
        });
    }

    public function createPipeline(Request $request): Response
    {
        return $this->run($request, 'pipelines', fn (int $tenantId): Response => Response::json(['data' => $this->pipelines->create($tenantId, JsonBody::parsed($request))], 201));
    }

    /** @param array<string, string> $params */
    public function updatePipeline(Request $request, array $params): Response
    {
        return $this->run($request, 'pipelines', fn (int $tenantId): Response => Response::json(['data' => $this->pipelines->update($tenantId, (int) $params['id'], JsonBody::parsed($request))]));
    }

    /** @param array<string, string> $params */
    public function archivePipeline(Request $request, array $params): Response
    {
        return $this->run($request, 'pipelines', fn (int $tenantId): Response => Response::json(['data' => $this->pipelines->archive($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function restorePipeline(Request $request, array $params): Response
    {
        return $this->run($request, 'pipelines', fn (int $tenantId): Response => Response::json(['data' => $this->pipelines->restore($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function summary(Request $request, array $params): Response
    {
        return $this->run($request, 'summary', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $q = self::query($request);
            $owner = null;
            if (isset($q['owner'])) {
                $owner = $q['owner'] === 'me' ? $actor : self::intParam($q['owner'], 'owner');
            }

            return Response::json(['data' => $this->deals->summary($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], $owner)]);
        });
    }

    /** @param array<string, string> $params */
    public function addStage(Request $request, array $params): Response
    {
        return $this->run($request, 'stages', fn (int $tenantId): Response => Response::json(['data' => $this->pipelines->addStage($tenantId, (int) $params['id'], JsonBody::parsed($request))], 201));
    }

    /** @param array<string, string> $params */
    public function orderStages(Request $request, array $params): Response
    {
        return $this->run($request, 'stages', fn (int $tenantId): Response => Response::json([
            'data' => $this->pipelines->reorderStages($tenantId, (int) $params['id'], JsonBody::parsed($request)['stage_ids'] ?? null),
        ]));
    }

    /** @param array<string, string> $params */
    public function updateStage(Request $request, array $params): Response
    {
        return $this->run($request, 'stages', fn (int $tenantId): Response => Response::json(['data' => $this->pipelines->updateStage($tenantId, (int) $params['id'], JsonBody::parsed($request))]));
    }

    /** @param array<string, string> $params */
    public function archiveStage(Request $request, array $params): Response
    {
        return $this->run($request, 'stages', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $to = JsonBody::parsed($request)['move_to_stage_id'] ?? null;
            if ($to !== null && !is_int($to)) {
                throw CrmRejectedException::field('move_to_stage_id', 'move_to_stage_id is a stage id');
            }

            return Response::json(['data' => $this->pipelines->archiveStage($tenantId, (int) $params['id'], $to, $actor)]);
        });
    }

    // ── lost reasons ─────────────────────────────────────────────────────

    public function lostReasons(Request $request): Response
    {
        return $this->run($request, 'lost reasons', function (int $tenantId) use ($request): Response {
            $all = (self::query($request)['archived'] ?? '') === 'true';

            return Response::json(['data' => $this->pipelines->lostReasons($tenantId, $all)]);
        });
    }

    public function addLostReason(Request $request): Response
    {
        return $this->run($request, 'lost reasons', fn (int $tenantId): Response => Response::json([
            'data' => $this->pipelines->addLostReason($tenantId, JsonBody::parsed($request)['name'] ?? null),
        ], 201));
    }

    /** @param array<string, string> $params */
    public function updateLostReason(Request $request, array $params): Response
    {
        return $this->run($request, 'lost reasons', fn (int $tenantId): Response => Response::json([
            'data' => $this->pipelines->updateLostReason($tenantId, (int) $params['id'], JsonBody::parsed($request)),
        ]));
    }

    // ── deals ────────────────────────────────────────────────────────────

    public function deals(Request $request): Response
    {
        return $this->run($request, 'deals', function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $filter = [];
            foreach (['pipeline_id', 'stage_id', 'contact_id', 'company_id'] as $key) {
                if (isset($q[$key])) {
                    $filter[$key] = self::intParam($q[$key], $key);
                }
            }
            if (isset($q['owner'])) {
                $filter['owner_profile_id'] = $q['owner'] === 'me' ? ($actor ?? 0) : self::intParam($q['owner'], 'owner');
            }
            foreach (['status', 'q', 'close_from', 'close_to', 'sort', 'direction'] as $key) {
                if (isset($q[$key]) && $q[$key] !== '') {
                    $filter[$key] = $q[$key];
                }
            }
            if (($q['archived'] ?? '') === 'true') {
                $filter['archived'] = true;
            }
            $result = $this->deals->list(
                $tenantId,
                $this->viewer($tenantId, $actor),
                $filter,
                max(1, min(self::MAX_PER_PAGE, (int) ($q['limit'] ?? 50))),
                max(0, (int) ($q['offset'] ?? 0)),
            );

            return Response::json($result);
        });
    }

    public function createDeal(Request $request): Response
    {
        return $this->run($request, 'deal', function (int $tenantId, ?int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            $result = $this->deals->create($tenantId, $this->viewer($tenantId, $actor), $actor, $body, [
                'external_ref' => is_string($body['external_ref'] ?? null) && $body['external_ref'] !== '' ? $body['external_ref'] : null,
            ]);

            return $this->made($result['deal'], $result['repeated'], fn (int $id): array => $this->deals->get($tenantId, $this->viewer($tenantId, $actor), $id));
        });
    }

    /** @param array<string, string> $params */
    public function deal(Request $request, array $params): Response
    {
        return $this->run($request, 'deal', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->deals->get($tenantId, $this->viewer($tenantId, $actor), (int) $params['id']),
        ]));
    }

    /** @param array<string, string> $params */
    public function updateDeal(Request $request, array $params): Response
    {
        return $this->run($request, 'deal', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->deals->update($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], JsonBody::parsed($request), $actor),
        ]));
    }

    /** @param array<string, string> $params */
    public function moveDeal(Request $request, array $params): Response
    {
        return $this->run($request, 'deal', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->deals->move($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], JsonBody::parsed($request), $actor),
        ]));
    }

    /** @param array<string, string> $params */
    public function winDeal(Request $request, array $params): Response
    {
        return $this->run($request, 'deal', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->deals->win($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], JsonBody::parsed($request), $actor),
        ]));
    }

    /** @param array<string, string> $params */
    public function loseDeal(Request $request, array $params): Response
    {
        return $this->run($request, 'deal', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->deals->lose($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], JsonBody::parsed($request), $actor),
        ]));
    }

    /** @param array<string, string> $params */
    public function reopenDeal(Request $request, array $params): Response
    {
        return $this->run($request, 'deal', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->deals->reopen($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], $actor),
        ]));
    }

    /** @param array<string, string> $params */
    public function archiveDeal(Request $request, array $params): Response
    {
        return $this->run($request, 'deal', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $archived = JsonBody::parsed($request)['archived'] ?? true;
            if (!is_bool($archived)) {
                throw CrmRejectedException::field('archived', 'archived is true (hide it) or false (bring it back)');
            }

            return Response::json(['data' => $this->deals->archive($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], $archived)]);
        });
    }

    // ── activities and the timeline (WHIT-1455) ──────────────────────────

    /** @param array<string, string> $params */
    public function dealTimeline(Request $request, array $params): Response
    {
        return $this->run($request, 'timeline', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->activities()->timeline($tenantId, $this->viewer($tenantId, $actor), 'deal', (int) $params['id'], $this->can($tenantId, $actor), self::only($request), self::query($request)['before'] ?? null, $this->theirInvoices($tenantId, $actor)),
        ]));
    }

    /** @param array<string, string> $params */
    public function contactTimeline(Request $request, array $params): Response
    {
        return $this->run($request, 'timeline', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->activities()->timeline($tenantId, $this->viewer($tenantId, $actor), 'contact', (int) $params['id'], $this->can($tenantId, $actor), self::only($request), self::query($request)['before'] ?? null, $this->theirInvoices($tenantId, $actor)),
        ]));
    }

    public function createActivity(Request $request): Response
    {
        return $this->run($request, 'activity', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->activities()->log($tenantId, $this->viewer($tenantId, $actor), $actor, JsonBody::parsed($request)),
        ], 201));
    }

    /** @param array<string, string> $params */
    public function updateActivity(Request $request, array $params): Response
    {
        return $this->run($request, 'activity', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->activities()->update($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], JsonBody::parsed($request), $actor),
        ]));
    }

    /** @param array<string, string> $params */
    public function completeActivity(Request $request, array $params): Response
    {
        return $this->run($request, 'activity', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->activities()->complete($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], JsonBody::parsed($request), $actor),
        ]));
    }

    /** @param array<string, string> $params */
    public function deleteActivity(Request $request, array $params): Response
    {
        return $this->run($request, 'activity', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->activities()->delete($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], $actor);

            return Response::json(['data' => ['deleted' => true]]);
        });
    }

    // ── leads (WHIT-1457) ────────────────────────────────────────────────

    public function leadsList(Request $request): Response
    {
        return $this->run($request, 'leads', function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $filter = [];
            if (isset($q['owner'])) {
                $filter['owner_profile_id'] = $q['owner'] === 'me' ? ($actor ?? 0) : self::intParam($q['owner'], 'owner');
            }
            foreach (['status', 'source', 'q'] as $key) {
                if (isset($q[$key]) && $q[$key] !== '') {
                    $filter[$key] = $q[$key];
                }
            }

            return Response::json($this->leads()->list(
                $tenantId,
                $this->viewer($tenantId, $actor),
                $filter,
                max(1, min(self::MAX_PER_PAGE, (int) ($q['limit'] ?? 50))),
                max(0, (int) ($q['offset'] ?? 0)),
            ));
        });
    }

    public function createLead(Request $request): Response
    {
        return $this->run($request, 'lead', function (int $tenantId, ?int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            $result = $this->leads()->capture($tenantId, $this->viewer($tenantId, $actor), $actor, $body, [
                'external_ref' => is_string($body['external_ref'] ?? null) && $body['external_ref'] !== '' ? $body['external_ref'] : null,
                'source' => is_string($body['source'] ?? null) && $body['source'] !== '' ? $body['source'] : 'manual',
                'source_ref' => is_string($body['source_ref'] ?? null) && $body['source_ref'] !== '' ? $body['source_ref'] : null,
            ]);

            return $this->made($result['lead'], $result['repeated'], fn (int $id): array => $this->leads()->get($tenantId, $this->viewer($tenantId, $actor), $id));
        });
    }

    /** @param array<string, string> $params */
    public function lead(Request $request, array $params): Response
    {
        return $this->run($request, 'lead', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->leads()->get($tenantId, $this->viewer($tenantId, $actor), (int) $params['id']),
        ]));
    }

    /** @param array<string, string> $params */
    public function updateLead(Request $request, array $params): Response
    {
        return $this->run($request, 'lead', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->leads()->update($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], JsonBody::parsed($request), $actor),
        ]));
    }

    /** @param array<string, string> $params */
    public function convertLead(Request $request, array $params): Response
    {
        return $this->run($request, 'lead', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            if (($body['create_deal'] ?? true) !== false) {
                // Converting with a deal adds a deal: that needs deals:write too.
                $this->needs($tenantId, $actor, CorePermissions::DEALS_WRITE);
            }

            return Response::json(['data' => $this->leads()->convert($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], $body, $actor)]);
        });
    }

    /** @param array<string, string> $params */
    public function disqualifyLead(Request $request, array $params): Response
    {
        return $this->run($request, 'lead', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $reason = JsonBody::parsed($request)['reason'] ?? '';

            return Response::json(['data' => $this->leads()->disqualify($tenantId, $this->viewer($tenantId, $actor), (int) $params['id'], is_string($reason) ? $reason : '', $actor)]);
        });
    }

    /** @param array<string, string> $params */
    public function leadTimeline(Request $request, array $params): Response
    {
        return $this->run($request, 'timeline', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->activities()->timeline($tenantId, $this->viewer($tenantId, $actor), 'lead', (int) $params['id'], $this->can($tenantId, $actor), self::only($request), self::query($request)['before'] ?? null, $this->theirInvoices($tenantId, $actor)),
        ]));
    }

    /** @param array<string, string> $params */
    public function createLeadActivity(Request $request, array $params): Response
    {
        return $this->run($request, 'activity', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $body = ['lead_id' => (int) $params['id']] + array_diff_key(JsonBody::parsed($request), array_flip(['deal_id', 'contact_id', 'lead_id']));

            return Response::json(['data' => $this->activities()->log($tenantId, $this->viewer($tenantId, $actor), $actor, $body)], 201);
        });
    }

    // ── reports (WHIT-1459) ──────────────────────────────────────────────

    /**
     * One pipeline report (§9): `period` (this_month … last_12_months) or
     * `from`/`to`, `pipeline_id`, `owner`, `by` (win rate), `format=csv` and
     * `lang`. Without deals:reports the figures are always the caller's own.
     *
     * @param array<string, string> $params
     */
    public function report(Request $request, array $params): Response
    {
        return $this->run($request, 'report', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $reports = $this->reports ?? throw new CrmRejectedException('Reports are not available here', 503);
            $key = (string) $params['key'];
            if (!in_array($key, PipelineReports::KEYS, true)) {
                throw CrmRejectedException::notFound('Report');
            }
            if ($key === 'leads') {
                $this->needs($tenantId, $actor, CorePermissions::LEADS_READ);
            }
            $q = self::query($request);
            if (isset($q['from']) || isset($q['to'])) {
                [$from, $to, $previousFrom] = $reports->range($tenantId, (string) ($q['from'] ?? ''), (string) ($q['to'] ?? ''));
            } else {
                [$from, $to, $previousFrom] = $reports->period($tenantId, ($q['period'] ?? '') !== '' ? (string) $q['period'] : 'this_month');
            }
            $owner = $this->reportOwner($tenantId, $actor, $q);
            $report = $reports->build($tenantId, $key, $from, $to, $previousFrom, [
                'owner_profile_id' => $owner,
                'pipeline_id' => isset($q['pipeline_id']) ? self::intParam($q['pipeline_id'], 'pipeline_id') : null,
                'by' => ($q['by'] ?? '') !== '' ? $q['by'] : 'owner',
            ]) + ['own' => !$this->seesEveryonesReports($tenantId, $actor)];

            if (($q['format'] ?? '') === 'csv') {
                return new Response(200, PipelineReportCsv::write($report, (string) ($q['lang'] ?? 'en')), [
                    'Content-Type' => 'text/csv; charset=utf-8',
                    'Content-Disposition' => 'attachment; filename="sales-' . str_replace('_', '-', $key) . '-' . substr((string) $report['from'], 0, 10) . '.csv"',
                    'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }

            return Response::json(['data' => $report]);
        });
    }

    /** The dashboard's Sales pipeline card (§9): the caller's own figures without deals:reports. */
    public function dashboardCard(Request $request): Response
    {
        return $this->run($request, 'card', function (int $tenantId, ?int $actor) use ($request): Response {
            $reports = $this->reports ?? throw new CrmRejectedException('Reports are not available here', 503);
            // Everyone's while the workspace shares deals; your own when it shows people only theirs.
            $q = self::query($request);
            $everyone = $this->seesEveryonesReports($tenantId, $actor);
            $owner = isset($q['owner']) && $q['owner'] !== '' ? ($q['owner'] === 'me' ? $actor : self::intParam($q['owner'], 'owner')) : null;
            if ($owner !== null && $owner !== $actor && !$everyone) {
                throw new CrmRejectedException('Seeing other people\'s figures needs the deals:reports permission. You can always see your own.', 403, ['code' => 'forbidden']);
            }
            if ($owner === null && $actor !== null && !$everyone && $this->ownDealsOnly($tenantId)) {
                $owner = $actor;
            }

            return Response::json(['data' => $reports->card($tenantId, $owner) + ['own' => $owner !== null]]);
        });
    }

    /**
     * Whose figures: `owner` (a profile id or `me`) for someone with
     * deals:reports; the caller's own otherwise.
     *
     * @param array<string, string> $q
     */
    private function reportOwner(int $tenantId, ?int $actor, array $q): ?int
    {
        $asked = null;
        if (isset($q['owner']) && $q['owner'] !== '') {
            $asked = $q['owner'] === 'me' ? $actor : self::intParam($q['owner'], 'owner');
        }
        if ($this->seesEveryonesReports($tenantId, $actor)) {
            return $asked;
        }
        if ($asked !== null && $asked !== $actor) {
            throw new CrmRejectedException('Seeing other people\'s figures needs the deals:reports permission. You can always see your own.', 403, ['code' => 'forbidden']);
        }

        return $actor;
    }

    private function seesEveryonesReports(int $tenantId, ?int $actor): bool
    {
        return ($this->can($tenantId, $actor))(CorePermissions::DEALS_REPORTS);
    }

    // ── a deal's quotes and invoices (WHIT-1455) ─────────────────────────

    /** @param array<string, string> $params */
    public function dealLinks(Request $request, array $params): Response
    {
        return $this->run($request, 'links', function (int $tenantId, ?int $actor) use ($params): Response {
            $dealId = (int) $params['id'];
            $this->deals->get($tenantId, $this->viewer($tenantId, $actor), $dealId);
            $can = $this->can($tenantId, $actor);

            return Response::json(['data' => [
                'quotes' => $can(CorePermissions::QUOTES_READ) ? $this->links()->quotes($tenantId, $dealId) : null,
                'invoices' => $can(CorePermissions::INVOICES_READ) ? $this->links()->invoices($tenantId, $dealId, $this->theirInvoices($tenantId, $actor)) : null,
                'accepted_quote' => $can(CorePermissions::QUOTES_READ) ? $this->links()->acceptedQuote($tenantId, $dealId) : null,
            ]]);
        });
    }

    /** @param array<string, string> $params */
    public function linkQuote(Request $request, array $params): Response
    {
        return $this->run($request, 'links', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $this->needs($tenantId, $actor, CorePermissions::QUOTES_WRITE);
            $quoteId = JsonBody::parsed($request)['quote_id'] ?? null;
            if (!is_int($quoteId)) {
                throw CrmRejectedException::field('quote_id', 'quote_id is the id of a quote');
            }
            $this->links()->setQuoteDeal($tenantId, $this->viewer($tenantId, $actor), $quoteId, (int) $params['id']);

            return Response::json(['data' => $this->links()->quotes($tenantId, (int) $params['id'])]);
        });
    }

    /** @param array<string, string> $params */
    public function unlinkQuote(Request $request, array $params): Response
    {
        return $this->run($request, 'links', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->needs($tenantId, $actor, CorePermissions::QUOTES_WRITE);
            $this->deals->get($tenantId, $this->viewer($tenantId, $actor), (int) $params['id']);
            $this->links()->setQuoteDeal($tenantId, $this->viewer($tenantId, $actor), (int) $params['quote_id'], null);

            return Response::json(['data' => $this->links()->quotes($tenantId, (int) $params['id'])]);
        });
    }

    /** @param array<string, string> $params */
    public function linkInvoice(Request $request, array $params): Response
    {
        return $this->run($request, 'links', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $this->needs($tenantId, $actor, CorePermissions::INVOICES_WRITE);
            $invoiceId = JsonBody::parsed($request)['invoice_id'] ?? null;
            if (!is_int($invoiceId)) {
                throw CrmRejectedException::field('invoice_id', 'invoice_id is the id of an invoice');
            }
            $this->links()->setInvoiceDeal($tenantId, $this->viewer($tenantId, $actor), $invoiceId, (int) $params['id'], $this->theirInvoices($tenantId, $actor));

            return Response::json(['data' => $this->links()->invoices($tenantId, (int) $params['id'], $this->theirInvoices($tenantId, $actor))]);
        });
    }

    /** @param array<string, string> $params */
    public function unlinkInvoice(Request $request, array $params): Response
    {
        return $this->run($request, 'links', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->needs($tenantId, $actor, CorePermissions::INVOICES_WRITE);
            $this->deals->get($tenantId, $this->viewer($tenantId, $actor), (int) $params['id']);
            $this->links()->setInvoiceDeal($tenantId, $this->viewer($tenantId, $actor), (int) $params['invoice_id'], null, $this->theirInvoices($tenantId, $actor));

            return Response::json(['data' => $this->links()->invoices($tenantId, (int) $params['id'], $this->theirInvoices($tenantId, $actor))]);
        });
    }

    /** The people who can own a deal, for the owner picker. */
    public function people(Request $request): Response
    {
        return $this->run($request, 'people', fn (int $tenantId): Response => Response::json(['data' => $this->deals->owners($tenantId)]));
    }

    // ── settings ─────────────────────────────────────────────────────────

    public function showSettings(Request $request): Response
    {
        return $this->run($request, 'settings', fn (int $tenantId): Response => Response::json(['data' => $this->settingsFor($tenantId)]));
    }

    public function updateSettings(Request $request): Response
    {
        return $this->run($request, 'settings', function (int $tenantId) use ($request): Response {
            foreach (JsonBody::parsed($request) as $field => $value) {
                if ($field === 'own_deals_only') {
                    if (!is_bool($value)) {
                        throw CrmRejectedException::field('own_deals_only', 'own_deals_only is true or false');
                    }
                    $this->settings->setTenant($tenantId, SettingsRegistry::CRM_OWN_DEALS_ONLY, $value ? 'true' : 'false');
                } elseif ($field === 'won_route_template_id') {
                    if (!is_int($value) || $value < 0) {
                        throw CrmRejectedException::field('won_route_template_id', 'won_route_template_id is a route template id, or 0 for none');
                    }
                    $this->settings->setTenant($tenantId, SettingsRegistry::CRM_WON_ROUTE_TEMPLATE_ID, (string) $value);
                } else {
                    throw CrmRejectedException::field((string) $field, $field . ' is not a pipeline setting');
                }
            }

            return Response::json(['data' => $this->settingsFor($tenantId)]);
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array{own_deals_only: bool, won_route_template_id: int} */
    private function settingsFor(int $tenantId): array
    {
        return [
            'own_deals_only' => $this->ownDealsOnly($tenantId),
            'won_route_template_id' => (int) ($this->settings->effective($tenantId)[SettingsRegistry::CRM_WON_ROUTE_TEMPLATE_ID] ?? 0),
        ];
    }

    private function ownDealsOnly(int $tenantId): bool
    {
        $effective = $this->settings->effective($tenantId);

        return (string) ($effective[SettingsRegistry::CRM_OWN_DEALS_ONLY] ?? 'false') === 'true';
    }

    private function activities(): Activities
    {
        return $this->activities ?? throw new CrmRejectedException('Activities are not available here', 503);
    }

    private function leads(): Leads
    {
        return $this->leads ?? throw new CrmRejectedException('Leads are not available here', 503);
    }

    /** ` AND …` for the invoices this person reads, by branch. */
    private function theirInvoices(int $tenantId, ?int $actor): string
    {
        return $actor === null ? '' : ($this->invoices?->readable($tenantId, $actor, 'i') ?? '');
    }

    private function links(): DealLinks
    {
        return $this->links ?? throw new CrmRejectedException('Deal links are not available here', 503);
    }

    private mixed $activeUser = null;

    /** @return \Closure(string): bool whether the caller holds a permission here */
    private function can(int $tenantId, ?int $actor): \Closure
    {
        $checker = $this->roleChecker;
        $user = $this->activeUser ?? \Whity\Mcp\Auth\McpCallerScope::active();

        return static function (string $permission) use ($actor, $checker, $tenantId, $user): bool {
            $readOnly = str_ends_with($permission, ':read') || str_ends_with($permission, ':reports');
            if (!\Whity\Mcp\Auth\McpCallerScope::permits($user, $permission, $readOnly)) {
                return false;
            }

            return $actor === null
                || ($checker !== null && $checker->hasPermissionForProfile($actor, $permission, $tenantId));
        };
    }

    private function needs(int $tenantId, ?int $actor, string $permission): void
    {
        if (!($this->can($tenantId, $actor))($permission)) {
            throw new CrmRejectedException('You can not change these here', 403, ['code' => 'forbidden']);
        }
    }

    /** @return list<string> */
    private static function only(Request $request): array
    {
        $raw = self::query($request)['only'] ?? '';

        return $raw === '' ? [] : array_values(array_filter(explode(',', $raw), static fn (string $t): bool => preg_match('/^[a-z0-9_.-]{1,40}$/', $t) === 1));
    }

    /**
     * A record just made, or the one made before with the same reference:
     * that one as the caller sees it, and only its id when they don't.
     *
     * @param array<string, mixed> $record
     * @param \Closure(int): array<string, mixed> $read
     */
    private function made(array $record, bool $repeated, \Closure $read): Response
    {
        if (!$repeated) {
            return Response::json(['data' => $record], 201);
        }
        try {
            return Response::json(['data' => $read((int) $record['id'])]);
        } catch (CrmRejectedException $e) {
            if ($e->status !== 404) {
                throw $e;
            }

            return Response::json(['data' => ['id' => (int) $record['id']], 'repeated' => true]);
        }
    }

    private function viewer(int $tenantId, ?int $actor): DealViewer
    {
        if ($actor === null) {
            // An API key or a system call with no person: the router already checked deals:read.
            return DealViewer::everyone();
        }
        $user = $this->activeUser ?? \Whity\Mcp\Auth\McpCallerScope::active();
        $canManage = $this->roleChecker !== null
            && $this->roleChecker->hasPermissionForProfile($actor, CorePermissions::DEALS_MANAGE, $tenantId)
            && \Whity\Mcp\Auth\McpCallerScope::permits($user, CorePermissions::DEALS_MANAGE, false);

        return DealViewer::person($actor, $this->ownDealsOnly($tenantId), $canManage);
    }

    private function run(Request $request, string $area, callable $work): Response
    {
        $prevUser = $this->activeUser;
        $this->activeUser = $request->user;
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for the sales pipeline', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;

            return $work($tenantId, $actor);
        } catch (CrmRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[CrmApiHandler] ' . $area . ' failed', $e);

            return Response::error('Something went wrong with the sales pipeline. Try again.', 500);
        } finally {
            $this->activeUser = $prevUser;
        }
    }

    private static function intParam(string $value, string $field): int
    {
        if (preg_match('/^[1-9][0-9]{0,9}$/', $value) !== 1) {
            throw CrmRejectedException::field($field, "{$field} is an id");
        }

        return (int) $value;
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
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
}
