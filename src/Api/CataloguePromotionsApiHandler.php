<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Catalogue\CatalogueRejectedException;
use Whity\Core\Catalogue\Listings;
use Whity\Core\Catalogue\Promotions;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Coupons and offers on what a workspace sells (WHIT-1520, design section 45
 * §6.2), for the people who keep them: reading on `promotions:read`, changing
 * on `promotions:write`. Ids from another workspace answer 404, never 403.
 *
 * `/api/promotions` is something else: the operator's promotions on plans.
 *
 * AGENTS: the routes are MCP tools in `core.catalogue`. No write declares an
 * undo, so whatever an agent changes is a proposal its person approves.
 */
final class CataloguePromotionsApiHandler
{
    public function __construct(private readonly Promotions $promotions)
    {
    }

    public function list(Request $request): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): Response {
            parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
            $q = $query + $_GET;
            $page = max(1, (int) ($q['page'] ?? 1));
            $perPage = min(Listings::MAX_PER_PAGE, max(1, (int) ($q['per_page'] ?? 50)));
            $found = $this->promotions->list($tenantId, $perPage, ($page - 1) * $perPage);

            return Response::json([
                'data' => $found['data'],
                'conditions' => $this->promotions->conditions($tenantId),
                'pagination' => ['page' => $page, 'perPage' => $perPage, 'total' => $found['total'], 'totalPages' => (int) ceil($found['total'] / $perPage)],
            ]);
        });
    }

    public function create(Request $request): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(
            ['data' => $this->promotions->create($tenantId, JsonBody::parsed($request), $actor)],
            201
        ));
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->promotions->show($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json([
            'data' => $this->promotions->update($tenantId, (int) $params['id'], JsonBody::parsed($request)),
        ]));
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($params): Response {
            $this->promotions->delete($tenantId, (int) $params['id']);

            return Response::json(['data' => ['deleted' => true]]);
        });
    }

    /** @param callable(int, ?int): Response $work the workspace and who asks */
    private function run(Request $request, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for promotions', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;

            return $work($tenantId, $actor);
        } catch (CatalogueRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[CataloguePromotionsApiHandler] failed', $e);

            return Response::error('Something went wrong with the promotions. Try again.', 500);
        }
    }
}
