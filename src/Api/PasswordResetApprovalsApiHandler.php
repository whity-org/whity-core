<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\PasswordResetService;
use Whity\Core\Identity\RecoveryAccessRule;
use Whity\Core\Mail\AccountSecurityMailer;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\GatedApproval;
use Whity\Http\JsonBody;
use Whity\Http\PaginationParams;
use Whity\Core\Tenant\TenantContext;

/**
 * Pending self-service password-reset review API
 * (WC-password-reset-2fa-recovery), the approval branch of
 * `auth.password_reset_approval_required`:
 *  - GET  /api/v1/password-resets/pending        — list pending requests
 *  - POST /api/v1/password-resets/identity-check — start the approver's "confirm it's you" check
 *  - POST /api/v1/password-resets/{id}/approve    — apply the staged password, with the check's code
 *  - POST /api/v1/password-resets/{id}/reject     — discard the staged password
 *
 * TENANT-SCOPED to the REQUESTING USER'S OWN tenant — unlike
 * {@see RegistrationsApiHandler} (system-tenant-only, since a freshly
 * registered tenant has no admin of its own yet), the requester's account and
 * its tenant admin already exist here, so their own tenant's admin reviews it.
 * {@see PasswordResetService::listPendingForTenant()} /
 * {@see PasswordResetService::approveForTenant()} /
 * {@see PasswordResetService::rejectForTenant()} enforce this via a JOIN to
 * `memberships` — never trust a bare request id.
 *
 * BREAK-GLASS (WC-797 §4d): a caller acting in the SYSTEM tenant (id 0) and
 * holding `password_resets:approve` there reviews the queue across ALL tenants.
 * That is the exit from the state this feature can otherwise create — a tenant
 * with exactly one approver cannot approve that approver's own parked reset, and
 * before this the only way out was an operator writing SQL. The scope decision
 * lives entirely in the service, driven by the tenant on the authenticated
 * context, so a tenant administrator's reach is unchanged: holding the
 * permission in tenant N still only ever reaches tenant N.
 */
final class PasswordResetApprovalsApiHandler
{
    public function __construct(
        private readonly PasswordResetService $service,
        private readonly RoleChecker $roleChecker,
        private readonly AuditLogger $audit,
        // WHIT-1781: only for somebody with no access the approver doesn't have.
        private readonly RecoveryAccessRule $access,
        private readonly ?AccountSecurityMailer $mailer = null,
        // AG.1: applying someone's new password is a gated approval.
        private readonly ?GatedApproval $gate = null,
    ) {}

    /**
     * GET /api/v1/password-resets/pending — list requests awaiting approval
     * for profiles that hold an active membership in the caller's own tenant.
     */
    public function listPending(Request $request): Response
    {
        $ctx = $this->authorize($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        try {
            $p = PaginationParams::fromPath($request->getPath());
            $items = $this->service->listPendingForTenant($ctx['tenantId'], $p->perPage, $p->offset);

            return Response::json([
                'data' => $items,
                'pagination' => $p->meta($this->service->countPendingForTenant($ctx['tenantId'])),
            ], 200);
        } catch (\Throwable $e) {
            error_log('[password-reset-approvals] list failed: ' . $e->getMessage());

            return Response::error('Failed to list pending password-reset requests', 500);
        }
    }

    /**
     * POST /api/v1/password-resets/identity-check — `{ "request_id": <int> }`:
     * what the approver confirms with, and for an emailed code, send it.
     */
    public function identityCheck(Request $request): Response
    {
        $ctx = $this->authorize($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $body = JsonBody::parsed($request);
        $requestId = isset($body['request_id']) && is_numeric($body['request_id']) ? (int) $body['request_id'] : 0;
        if ($requestId <= 0) {
            return Response::error('A request_id is required', 422);
        }
        // Say no before a code is sent, not after it was typed.
        $refused = $this->refuseMoreAccess($ctx, $requestId);
        if ($refused !== null) {
            return $refused;
        }

        return GatedApprovalHttp::start($this->gate, $ctx['tenantId'], $ctx['userId'], GatedApproval::PASSWORD_RESET, (string) $requestId);
    }

    /**
     * POST /api/v1/password-resets/{id}/approve — `{ "code": "<code>" }`:
     * apply the staged password once the approver has confirmed it's them.
     *
     * @param array<string, mixed> $params
     */
    public function approve(Request $request, array $params = []): Response
    {
        $ctx = $this->authorize($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        $requestId = (int) ($params['id'] ?? 0);
        if ($requestId <= 0) {
            return Response::error('A valid request id is required', 422);
        }

        $refused = $this->refuseMoreAccess($ctx, $requestId);
        if ($refused !== null) {
            return $refused;
        }

        $method = GatedApprovalHttp::confirm($this->gate, $ctx['tenantId'], $ctx['userId'], GatedApproval::PASSWORD_RESET, (string) $requestId, JsonBody::parsed($request));
        if ($method instanceof Response) {
            return $method;
        }

        try {
            $result = $this->service->approveForTenant($requestId, $ctx['tenantId'], $ctx['userId']);
            if ($result === PasswordResetService::REFUSED_OWN_REQUEST) {
                // #2226: the approval exists so that somebody else checks it.
                return Response::error('You can\'t approve a password reset for your own account. Another admin has to.', 403, ['reason' => $result]);
            }
            if (!is_array($result)) {
                return Response::error('No pending password-reset request found for that id', 404, ['reason' => 'request_gone']);
            }

            $this->audit->record('auth.password_reset.approved', [
                'actor_user_id' => $ctx['userId'],
                'target_type'   => 'profile',
                'target_id'     => $result['profile_id'],
                'metadata'      => ['identity_check' => $method],
            ]);

            $this->mailer?->passwordResetApproved($result['profile_id'], $ctx['tenantId']);

            return Response::json(['data' => ['id' => $requestId, 'status' => 'approved']], 200);
        } catch (\Throwable $e) {
            error_log('[password-reset-approvals] approve failed: ' . $e->getMessage());

            return Response::error('Failed to approve the password-reset request', 500);
        }
    }

    /**
     * POST /api/v1/password-resets/{id}/reject — discard the staged password.
     *
     * @param array<string, mixed> $params
     */
    public function reject(Request $request, array $params = []): Response
    {
        $ctx = $this->authorize($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        $requestId = (int) ($params['id'] ?? 0);
        if ($requestId <= 0) {
            return Response::error('A valid request id is required', 422);
        }

        try {
            $result = $this->service->rejectForTenant($requestId, $ctx['tenantId']);
            if ($result === null) {
                return Response::error('No pending password-reset request found for that id', 404, ['reason' => 'request_gone']);
            }

            $this->audit->record('auth.password_reset.rejected', [
                'actor_user_id' => $ctx['userId'],
                'target_type'   => 'profile',
                'target_id'     => $result['profile_id'],
            ]);

            return Response::json(['data' => ['id' => $requestId, 'status' => 'rejected']], 200);
        } catch (\Throwable $e) {
            error_log('[password-reset-approvals] reject failed: ' . $e->getMessage());

            return Response::error('Failed to reject the password-reset request', 500);
        }
    }

    /** @param array{tenantId:int,userId:int} $ctx */
    private function refuseMoreAccess(array $ctx, int $requestId): ?Response
    {
        $personId = $this->service->awaitingProfile($requestId, $ctx['tenantId']);

        return $personId === null || $this->access->mayHelp($ctx['userId'], $ctx['tenantId'], $personId)
            ? null
            : RecoveryAccessRule::refusal();
    }

    /**
     * password_resets:approve gate, scoped to the caller's OWN tenant (never
     * system-tenant-restricted — unlike RegistrationsApiHandler).
     *
     * @return array{tenantId:int,userId:int}|Response
     */
    private function authorize(Request $request): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }

        $actor = $request->user;
        $userId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;

        if ($userId === null
            || !$this->roleChecker->hasPermissionForProfile($userId, CorePermissions::PASSWORD_RESETS_APPROVE, $tenantId)) {
            return Response::error('Insufficient permissions', 403, ['required' => CorePermissions::PASSWORD_RESETS_APPROVE]);
        }

        return ['tenantId' => $tenantId, 'userId' => $userId];
    }
}
