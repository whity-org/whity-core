<?php

declare(strict_types=1);

namespace Whity\Api;

use Closure;
use Whity\Auth\LeavingSession;
use Whity\Auth\SessionService;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Tenant\OwnershipException;
use Whity\Core\Tenant\WorkspaceLeaving;
use Whity\Http\JsonBody;

/**
 * Leaving one of my workspaces (WHIT-1366, design section 36, MW.4):
 *
 *  - GET  /api/me/workspaces/{workspaceId}/leave                 what I still hold there, and whether I may leave;
 *  - POST /api/me/workspaces/{workspaceId}/leave/identity-check  for an owner: "Confirm it's you" first;
 *  - POST /api/me/workspaces/{workspaceId}/leave                 leave. An owner sends `code`.
 *
 * The workspace is the one the path names, and leaving is always allowed to
 * somebody in it: a workspace paused for payment, or one asking for two-step
 * sign-in, can't hold a person. Only the last owner stays.
 */
final class LeaveWorkspaceApiHandler
{
    /**
     * @param Closure(Request, int): LeavingSession $sessionOf What becomes of the caller's own session when they leave that workspace.
     * @param (Closure(int): bool)|null $welcome Opens the "no workspace yet" page to somebody who has none left; false when they must sign in again.
     */
    public function __construct(
        private readonly WorkspaceFromPath $fromPath,
        private readonly WorkspaceLeaving $leaving,
        private readonly SessionService $sessions,
        private readonly Closure $sessionOf,
        private readonly ?GatedApproval $gate,
        private readonly ?Closure $welcome = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function preview(Request $request, array $params = []): Response
    {
        $caller = $this->fromPath->see($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }

        return Response::json(['data' => $this->leaving->preview($caller[0], $caller[1])])
            ->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** @param array<string, string> $params */
    public function identityCheck(Request $request, array $params = []): Response
    {
        $caller = $this->fromPath->see($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $held = $this->leaving->preview($tenantId, $profileId);
        if (!$held['is_owner']) {
            return self::refused(OwnershipException::NOT_OWNER);
        }
        if ($held['blocked'] !== null) {
            return self::refused($held['blocked']);
        }

        return GatedApprovalHttp::start($this->gate, $tenantId, $profileId, GatedApproval::WORKSPACE_OWNERSHIP, self::subject($tenantId, $profileId));
    }

    /** @param array<string, string> $params */
    public function leave(Request $request, array $params = []): Response
    {
        $caller = $this->fromPath->see($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $held = $this->leaving->preview($tenantId, $profileId);
        if ($held['blocked'] !== null) {
            return self::refused($held['blocked']);
        }
        // Read now: the caller's own token stops working once they have left.
        $session = ($this->sessionOf)($request, $tenantId);
        if ($session->mustSwitchFirst) {
            return Response::error('Switch to another workspace first', 409, ['code' => 'switch_first']);
        }
        if ($held['is_owner']) {
            $method = GatedApprovalHttp::confirm($this->gate, $tenantId, $profileId, GatedApproval::WORKSPACE_OWNERSHIP, self::subject($tenantId, $profileId), JsonBody::parsed($request));
            if ($method instanceof Response) {
                return $method;
            }
        }

        try {
            $this->leaving->leave($tenantId, $profileId);
        } catch (OwnershipException $e) {
            return self::refused($e->reason);
        }

        // The caller's session moves on first, so ending the rest leaves it be.
        $next = $session->moveOn();
        $this->sessions->revokeAllExcept($profileId, $tenantId, '');
        $noneLeft = $session->isHere && $next === null;

        return Response::json(['data' => [
            // The workspace the caller's session is in now, when it had to move.
            'moved_to'   => $next,
            'signed_out' => $noneLeft,
            'welcome'    => $noneLeft && $this->welcome !== null && ($this->welcome)($profileId),
        ]])->withHeaders(['Cache-Control' => 'no-store']);
    }

    public static function subject(int $tenantId, int $profileId): string
    {
        return 'leave-' . $tenantId . '-' . $profileId;
    }

    private static function refused(string $reason): Response
    {
        $words = [
            OwnershipException::NOT_OWNER  => 'Only an owner confirms it is them before leaving',
            OwnershipException::LAST_OWNER => 'You are the only owner. Hand the workspace over first',
            OwnershipException::LAST_ADMIN => 'You are the only admin. Make someone else an admin first',
        ];

        return Response::error($words[$reason] ?? 'Not possible', (new OwnershipException($reason))->status(), ['code' => $reason]);
    }
}
