<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Goals\Goals;
use Whity\Core\Goals\GoalsRejectedException;
use Whity\Core\Goals\KpiViewer;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Goals (WHIT-1512, design section 48 §3, §10), under `/api/goals`.
 *
 * Every route is gated on `goals:read` in the router; who may make, change,
 * check in on or close a goal depends on its level and branch, so
 * {@see Goals} decides that (`goals:write`, `goals:manage`). The viewer is
 * the one {@see KpisApiHandler} builds, so a goal's numbers follow the same
 * rules as its KPI's for a person, an agent and an API key.
 *
 * AGENTS ONLY READ HERE. Section 48 §10: what an agent does to a goal is a
 * proposal a person accepts (G7), so every change refuses an agent's call.
 */
final class GoalsApiHandler
{
    /** @param \Closure(Request, int, int): KpiViewer $viewer `(request, tenant, profile)` */
    public function __construct(private readonly Goals $goals, private readonly \Closure $viewer)
    {
    }

    public function list(Request $request): Response
    {
        return $this->run($request, false, function (int $tenantId, KpiViewer $viewer) use ($request): Response {
            $query = self::query($request);
            $filter = ['state' => ($query['state'] ?? '') === 'closed' ? 'closed' : 'open', 'mine' => ($query['mine'] ?? '') === 'true'];
            if (isset($query['branch_id']) && is_string($query['branch_id']) && ctype_digit($query['branch_id'])) {
                $filter['branch_id'] = (int) $query['branch_id'];
            }

            return Response::json(['data' => $this->goals->list($tenantId, $viewer, $filter), 'can' => ['create' => $this->goals->canCreate($viewer)], 'today' => $this->goals->today($tenantId)]);
        });
    }

    public function choices(Request $request): Response
    {
        return $this->run($request, false, fn (int $tenantId, KpiViewer $viewer): Response => Response::json(['data' => $this->goals->choices($tenantId, $viewer)]));
    }

    public function create(Request $request): Response
    {
        return $this->run($request, true, function (int $tenantId, KpiViewer $viewer) use ($request): Response {
            $id = $this->goals->create($tenantId, $viewer, JsonBody::parsed($request));

            return Response::json(['data' => $this->goals->get($tenantId, $id, $viewer)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, false, fn (int $tenantId, KpiViewer $viewer): Response => Response::json(['data' => $this->goals->get($tenantId, (int) $params['id'], $viewer)]));
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        return $this->run($request, true, function (int $tenantId, KpiViewer $viewer) use ($request, $params): Response {
            $this->goals->update($tenantId, (int) $params['id'], $viewer, JsonBody::parsed($request));

            return Response::json(['data' => $this->goals->get($tenantId, (int) $params['id'], $viewer)]);
        });
    }

    /** @param array<string, string> $params */
    public function checkIn(Request $request, array $params): Response
    {
        return $this->run($request, true, function (int $tenantId, KpiViewer $viewer) use ($request, $params): Response {
            $this->goals->checkIn($tenantId, (int) $params['id'], $viewer, JsonBody::parsed($request));

            return Response::json(['data' => $this->goals->get($tenantId, (int) $params['id'], $viewer)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function close(Request $request, array $params): Response
    {
        return $this->run($request, true, function (int $tenantId, KpiViewer $viewer) use ($request, $params): Response {
            $this->goals->close($tenantId, (int) $params['id'], $viewer, JsonBody::parsed($request));

            return Response::json(['data' => $this->goals->get($tenantId, (int) $params['id'], $viewer)]);
        });
    }

    /** @return array<string, mixed> */
    private static function query(Request $request): array
    {
        $query = [];
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
        $named = [];
        foreach ($query + $_GET as $key => $value) {
            if (is_string($key)) {
                $named[$key] = $value;
            }
        }

        return $named;
    }

    /** @param callable(int, KpiViewer): Response $work */
    private function run(Request $request, bool $changes, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for goals', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;
            if ($actor === null) {
                return Response::error('Goals need a person or a service account', 403);
            }
            if ($changes && ($user->type ?? null) === 'mcp') {
                throw GoalsRejectedException::forbidden('An agent can\'t change a goal. It can suggest one for a person to accept.');
            }

            return $work($tenantId, ($this->viewer)($request, $tenantId, $actor));
        } catch (GoalsRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[GoalsApiHandler] failed', $e);

            return Response::error('Something went wrong with the goals. Try again.', 500);
        }
    }
}
