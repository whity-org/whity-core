<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\SubmissionRouteMoves;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Move forms already sent to another route (WHIT-1714).
 *
 *   POST /api/v1/forms/{id}/route-moves
 *
 * Shows what would happen unless `apply` is true, and `apply` moves only the
 * forms it names, so nothing moves that nobody looked at. Gated on
 * `forms:manage`, and on `forms:read` too because it lists what people sent.
 */
final class FormRouteMovesApiHandler
{
    /** How many forms one call looks at. */
    public const MAX = 100;

    public function __construct(
        private readonly FormRepository $forms,
        private readonly SubmissionRouteMoves $moves,
        private readonly RoleChecker $roleChecker,
    ) {
    }

    /** @param array<string, string> $params */
    public function move(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            $callerId = is_object($request->user) && is_int($request->user->profile_id ?? null) ? $request->user->profile_id : null;
            if ($tenantId === null || $callerId === null) {
                return Response::error('Unauthorized', 401);
            }
            if (!$this->roleChecker->hasPermissionForProfile($callerId, CorePermissions::FORMS_READ, $tenantId)) {
                return Response::error('Forbidden', 403);
            }
            $form = $this->forms->find($tenantId, (int) ($params['id'] ?? 0));
            if ($form === null) {
                return Response::error('Form not found', 404);
            }

            $body = JsonBody::parsed($request);
            $templateId = $body['route_template_id'] ?? $form['route_template_id'];
            if (!is_int($templateId) || $templateId < 1) {
                return Response::error("Choose the route to move to ('route_template_id')", 422);
            }
            $apply = $body['apply'] ?? false;
            if (!is_bool($apply)) {
                return Response::error("'apply' must be true or false", 422);
            }
            $ids = $body['submission_ids'] ?? null;
            if ($ids !== null && (!is_array($ids) || !array_is_list($ids) || array_filter($ids, static fn (mixed $id): bool => !is_int($id)) !== [])) {
                return Response::error("'submission_ids' must be a list of ids", 422);
            }
            if ($apply && ($ids === null || $ids === [])) {
                return Response::error('Name the forms to move', 422);
            }
            $ids = array_map(intval(...), $ids ?? $this->moves->openSubmissions($tenantId, (int) $form['id']));
            $left = 0;
            if (count($ids) > self::MAX) {
                if ($apply) {
                    return Response::error('Move at most ' . self::MAX . ' forms at a time', 422);
                }
                $left = count($ids) - self::MAX;
                $ids = array_slice($ids, 0, self::MAX);
            }

            return Response::json(['data' => [
                'applied' => $apply,
                'route_template_id' => $templateId,
                'items' => $this->moves->run($tenantId, (int) $form['id'], $templateId, $ids, $apply, $callerId),
                // Open forms past the first hundred: move these, then look again.
                'left' => $left,
            ]]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[FormRouteMovesApiHandler] moving forms failed', $e);

            return Response::error('Could not move the forms', 500);
        }
    }
}
