<?php

declare(strict_types=1);

namespace Whity\Api;

use Closure;
use PDO;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\WorkspaceOwners;

/**
 * The workspace a /api/v1/me/workspaces/{workspaceId}/… route names, and the
 * person acting in it (WHIT-1365, design section 36, 4.3).
 *
 * These routes work without switching into the workspace, so none of the checks
 * made on the session's active workspace say anything about this one. This is
 * the one place that makes them again, for the workspace in the path:
 *
 *  - the person has an ACTIVE membership there. If not (suspended, invited, a
 *    stranger, or no such workspace) the answer is the same 404, so the route
 *    never tells anybody which workspace ids exist;
 *  - the workspace's two-step rule, past its deadline, applies to them;
 *  - the payment wall of THAT workspace.
 *
 * The System workspace has no owners and no place in My workspaces: 404 too.
 */
final class WorkspaceFromPath
{
    public const PARAM = 'workspaceId';

    /**
     * @param (Closure(Request, int, bool): (\Whity\Sdk\Http\Response|null))|null $wall The payment wall's answer for a workspace and a write.
     * @param (Closure(int, int): bool)|null $twoStepBlocks Whether that workspace's two-step rule refuses this person.
     */
    public function __construct(
        private readonly PDO $db,
        private readonly ?Closure $wall = null,
        private readonly ?Closure $twoStepBlocks = null,
        private readonly ?\Whity\Core\Tenant\WorkspaceLifecycle $lifecycle = null,
    ) {
    }

    /** The signed-in person, or null. */
    public static function person(Request $request): ?int
    {
        $actor = $request->user;

        return is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) && $actor->profile_id > 0
            ? $actor->profile_id
            : null;
    }

    /**
     * Only that the person is in the workspace: for what they may always see
     * about their own membership, paused workspace or not.
     *
     * @param array<string, string> $params
     * @return array{0: int, 1: int}|Response The workspace and the person.
     */
    public function see(Request $request, array $params): array|Response
    {
        $profileId = self::person($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }
        $tenantId = (int) ($params[self::PARAM] ?? 0);
        if ($tenantId <= 0 || !$this->isIn($tenantId, $profileId)) {
            return self::notFound();
        }

        return [$tenantId, $profileId];
    }

    /**
     * That the person may act there now, as they could after switching into it.
     * Nothing changes in a workspace that is closing (WHIT-1368), except what
     * the owners do about the deletion itself.
     *
     * @param array<string, string> $params
     * @return array{0: int, 1: int}|Response The workspace and the person.
     */
    public function enter(Request $request, array $params, bool $isWrite, bool $whileClosing = false): array|Response
    {
        $caller = $this->see($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $closing = $isWrite && !$whileClosing ? $this->lifecycle?->refusalFor($tenantId, $profileId) : null;
        if ($closing !== null) {
            return Response::error($closing['message'], 403, $closing['more']);
        }
        if ($this->twoStepBlocks !== null && ($this->twoStepBlocks)($profileId, $tenantId)) {
            return Response::error('This workspace needs two-step sign-in. Open it to set that up first.', 403, ['code' => 'two_step_required']);
        }

        $refused = $this->wall === null ? null : ($this->wall)($request, $tenantId, $isWrite);

        return $refused === null
            ? $caller
            : new Response($refused->getStatusCode(), $refused->getBody(), $refused->getHeaders());
    }

    /**
     * That the person owns it and may act there now.
     *
     * @param array<string, string> $params
     * @return array{0: int, 1: int}|Response The workspace and the person.
     */
    public function enterAsOwner(Request $request, array $params): array|Response
    {
        $caller = $this->enter($request, $params, true);
        if ($caller instanceof Response) {
            return $caller;
        }

        return (new WorkspaceOwners($this->db))->isOwner($caller[0], $caller[1])
            ? $caller
            : Response::error('Only an owner can do this', 403, ['code' => 'not_owner']);
    }

    public static function notFound(): Response
    {
        return Response::error('Workspace not found', 404, ['code' => 'not_found']);
    }

    private function isIn(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM memberships WHERE tenant_id = :t AND profile_id = :p AND status = 'active' LIMIT 1"
        );
        $stmt->execute([':t' => $tenantId, ':p' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }
}
