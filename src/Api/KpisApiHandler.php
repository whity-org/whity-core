<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Goals\GoalsRejectedException;
use Whity\Core\Goals\KpiCounter;
use Whity\Core\Goals\Kpis;
use Whity\Core\Goals\KpiViewer;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * KPIs (WHIT-1511, design section 48 §4, §10), under `/api/kpis`, and the
 * workspace's period calendars they can be counted by (#2863), under
 * `/api/kpis/calendars`.
 *
 * Every route is gated in the router: `goals:read` to see, `goals:manage` to
 * make and change, `kpis:enter` to type or send a number. On top of that the
 * number itself follows the permission of the data behind it, for a person, an
 * agent (what it was granted) and an API key (its areas) alike: the viewer
 * built here answers for all three, and {@see Kpis} never asks anything else.
 */
final class KpisApiHandler
{
    /**
     * @param \Closure(int, int): (\Closure(int): bool) $reach the branches a person reaches: `(tenant, profile)`
     */
    public function __construct(
        private readonly Kpis $kpis,
        private readonly KpiCounter $counter,
        private readonly RoleChecker $roleChecker,
        private readonly \Closure $reach,
        private readonly BranchAccess $branches,
    ) {
    }

    public function list(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, KpiViewer $viewer) use ($request): Response {
            $archived = self::wantsArchived($request);

            return Response::json(['data' => $this->kpis->list($tenantId, $viewer, $archived), 'can' => ['create' => $viewer->manages()]]);
        });
    }

    public function choices(Request $request): Response
    {
        return $this->run($request, fn (int $tenantId, KpiViewer $viewer): Response => Response::json(['data' => $this->kpis->choices($tenantId, $viewer)]));
    }

    public function create(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, KpiViewer $viewer) use ($request): Response {
            $id = $this->kpis->create($tenantId, $viewer, JsonBody::parsed($request));
            $this->countIfCounted($tenantId, $id, $viewer);

            return Response::json(['data' => $this->kpis->get($tenantId, $id, $viewer)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, KpiViewer $viewer): Response => Response::json(['data' => $this->kpis->get($tenantId, (int) $params['id'], $viewer)]));
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, KpiViewer $viewer) use ($request, $params): Response {
            $this->kpis->update($tenantId, (int) $params['id'], $viewer, JsonBody::parsed($request));

            return Response::json(['data' => $this->kpis->get($tenantId, (int) $params['id'], $viewer)]);
        });
    }

    /** @param array<string, string> $params */
    public function setTargets(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, KpiViewer $viewer) use ($request, $params): Response {
            $this->kpis->setTargets($tenantId, (int) $params['id'], $viewer, JsonBody::parsed($request)['targets'] ?? null);

            return Response::json(['data' => $this->kpis->get($tenantId, (int) $params['id'], $viewer)]);
        });
    }

    /** @param array<string, string> $params */
    public function history(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, KpiViewer $viewer): Response => Response::json(['data' => $this->kpis->history($tenantId, (int) $params['id'], $viewer)]));
    }

    /** @param array<string, string> $params */
    public function enter(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, KpiViewer $viewer) use ($request, $params): Response {
            if (($request->user->type ?? null) === 'mcp') {
                // Section 48 §10: an agent never types a KPI's number, not even as a proposal.
                throw GoalsRejectedException::forbidden('An agent can\'t type a KPI\'s number');
            }
            $this->kpis->enter($tenantId, (int) $params['id'], $viewer, JsonBody::parsed($request));

            return Response::json(['data' => $this->kpis->get($tenantId, (int) $params['id'], $viewer)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function count(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, KpiViewer $viewer) use ($params): Response {
            $id = (int) $params['id'];
            $this->counter->now($tenantId, $this->kpis->countable($tenantId, $id, $viewer), $viewer->profileId);

            // `count_failed` says when it could not be counted; the last number stays.
            return Response::json(['data' => $this->kpis->get($tenantId, $id, $viewer)]);
        });
    }

    /** The workspace's period calendars with their periods (#2863). */
    public function calendars(Request $request): Response
    {
        return $this->run($request, fn (int $tenantId, KpiViewer $viewer): Response => Response::json([
            'data' => $this->kpis->calendars()->list($tenantId),
            'can' => ['manage' => $viewer->manages()],
        ]));
    }

    public function createCalendar(Request $request): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): Response {
            $id = $this->kpis->calendars()->create($tenantId, JsonBody::parsed($request));

            return Response::json(['data' => $this->kpis->calendars()->get($tenantId, $id)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateCalendar(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($request, $params): Response {
            $this->kpis->calendars()->update($tenantId, (int) $params['id'], JsonBody::parsed($request));

            return Response::json(['data' => $this->kpis->calendars()->get($tenantId, (int) $params['id'])]);
        });
    }

    /** @param array<string, string> $params */
    public function deleteCalendar(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($params): Response {
            $this->kpis->calendars()->delete($tenantId, (int) $params['id']);

            return Response::json(['data' => ['deleted' => true]]);
        });
    }

    /** Who is asking, as narrow as the call: a person, an agent's grant or an API key's areas. */
    public function viewer(Request $request, int $tenantId, int $profileId): KpiViewer
    {
        $user = $request->user;

        return new KpiViewer(
            $profileId,
            // Every permission here opens something to read, except the three that are writes.
            fn (string $permission): bool => $this->roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId)
                && McpCallerScope::permits($user, $permission, !in_array($permission, [CorePermissions::GOALS_MANAGE, CorePermissions::GOALS_WRITE, CorePermissions::KPIS_ENTER], true)),
            ($this->reach)($tenantId, $profileId),
            ActiveApiKey::current() !== null,
            // Money has branches; other metrics follow their permission alone.
            fn (string $permission, ?int $ouId): bool => !in_array($permission, [CorePermissions::ACCOUNTING_READ, CorePermissions::INVOICES_READ, CorePermissions::BILLS_READ, CorePermissions::PAYMENTS_READ], true)
                || $this->branches->reads($tenantId, $profileId, $permission, $ouId),
        );
    }

    private static function wantsArchived(Request $request): bool
    {
        $query = [];
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);

        return ($query['archived'] ?? $_GET['archived'] ?? '') === 'true';
    }

    /** A new counted KPI has its numbers at once. */
    private function countIfCounted(int $tenantId, int $id, KpiViewer $viewer): void
    {
        try {
            $this->counter->now($tenantId, $this->kpis->countable($tenantId, $id, $viewer), $viewer->profileId);
        } catch (GoalsRejectedException) {
            // Typed or sent: there is nothing to count.
        }
    }

    /** @param callable(int, KpiViewer): Response $work */
    private function run(Request $request, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for KPIs', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;
            if ($actor === null) {
                return Response::error('KPIs need a person or a service account', 403);
            }

            return $work($tenantId, $this->viewer($request, $tenantId, $actor));
        } catch (GoalsRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[KpisApiHandler] failed', $e);

            return Response::error('Something went wrong with the KPIs. Try again.', 500);
        }
    }
}
