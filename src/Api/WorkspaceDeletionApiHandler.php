<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Tenant\Deletion\DeletionPreview;
use Whity\Core\Tenant\Deletion\DeletionProgress;
use Whity\Core\Tenant\Deletion\DeletionRefused;
use Whity\Core\Tenant\Deletion\DeletionWait;
use Whity\Core\Tenant\Deletion\WorkspaceDeletion;
use Whity\Core\Tenant\WorkspaceLifecycle;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Http\JsonBody;
use Whity\Storage\TenantStorageConfigRepository;

/**
 * Deleting a workspace, for the owners of the one the path names (WHIT-1368,
 * design section 36, MW.6):
 *
 *   GET    /api/v1/me/workspaces/{workspaceId}/deletion                → what goes, what stands in the way, or when it is deleted
 *   POST   /api/v1/me/workspaces/{workspaceId}/deletion/identity-check → { handle, without_copy }: start "Confirm it's you"
 *   POST   /api/v1/me/workspaces/{workspaceId}/deletion                → { handle, without_copy, code }: close it for 14 days
 *   DELETE /api/v1/me/workspaces/{workspaceId}/deletion                → keep it
 *
 * They pass the payment wall as reading does: a workspace nobody pays for any
 * more is one an owner may want to delete. No permission slug, so agents,
 * connected apps and API keys can't reach them.
 *
 * Keeping needs no identity check: it only puts back what was there.
 */
final class WorkspaceDeletionApiHandler
{
    /** @param \Closure(int): list<string> $pluginsWithoutCopy The plugins whose data "Download everything" can't hold. */
    public function __construct(
        private readonly PDO $db,
        private readonly WorkspaceFromPath $fromPath,
        private readonly WorkspaceDeletion $deletion,
        private readonly \Closure $pluginsWithoutCopy,
        private readonly ?GatedApproval $gate = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $caller = $this->owner($request, $params);

        return $caller instanceof Response ? $caller : $this->state($caller[0], 200);
    }

    /** @param array<string, string> $params */
    public function identityCheck(Request $request, array $params = []): Response
    {
        $caller = $this->owner($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }
        try {
            $this->check($caller[0], JsonBody::parsed($request));
        } catch (DeletionRefused $e) {
            return self::refused($e);
        }

        return GatedApprovalHttp::start($this->gate, $caller[0], $caller[1], GatedApproval::WORKSPACE_DELETION, (string) $caller[0]);
    }

    /** @param array<string, string> $params */
    public function start(Request $request, array $params = []): Response
    {
        $caller = $this->owner($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $body = JsonBody::parsed($request);
        try {
            $this->check($tenantId, $body);
            $method = GatedApprovalHttp::confirm($this->gate, $tenantId, $profileId, GatedApproval::WORKSPACE_DELETION, (string) $tenantId, $body);
            if ($method instanceof Response) {
                return $method;
            }
            $this->deletion->start($tenantId, $profileId, ['identity_check' => $method, 'without_copy' => !$this->deletion->hasCopy($tenantId)]);
        } catch (DeletionRefused $e) {
            return self::refused($e);
        }

        return $this->state($tenantId, 200);
    }

    /** @param array<string, string> $params */
    public function keep(Request $request, array $params = []): Response
    {
        $caller = $this->owner($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }
        try {
            $renewal = $this->deletion->keep($caller[0], $caller[1]);
        } catch (DeletionRefused $e) {
            return self::refused($e);
        }

        return Response::json(['data' => ['renewal' => $renewal]]);
    }

    /**
     * @param array<string, string> $params
     * @return array{0: int, 1: int}|Response the workspace and its owner
     */
    private function owner(Request $request, array $params): array|Response
    {
        $caller = $this->fromPath->enter($request, $params, false);
        if ($caller instanceof Response || (new WorkspaceOwners($this->db))->isOwner($caller[0], $caller[1])) {
            return $caller;
        }

        return Response::error('Only an owner can do this', 403, ['code' => 'not_owner']);
    }

    /** @param array<string, mixed> $body */
    private function check(int $tenantId, array $body): void
    {
        $this->deletion->check($tenantId, is_string($body['handle'] ?? null) ? $body['handle'] : '', ($body['without_copy'] ?? false) === true);
    }

    private function state(int $tenantId, int $status): Response
    {
        $stmt = $this->db->prepare(
            'SELECT t.lifecycle, t.deletion_requested_at, t.deletion_purge_at, p.display_name
               FROM tenants t LEFT JOIN profiles p ON p.id = t.deletion_requested_by_profile_id WHERE t.id = :id'
        );
        $stmt->execute([':id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $isClosing = is_array($row) && $row['lifecycle'] === WorkspaceLifecycle::CLOSING;
        $now = gmdate('Y-m-d H:i:s');
        $until = $isClosing ? (string) $row['deletion_purge_at'] : gmdate('Y-m-d H:i:s', time() + WorkspaceDeletion::DAYS * 86400);
        $preview = new DeletionPreview($this->db);

        return Response::json(['data' => [
            'available' => $this->deletion->isAvailable(),
            'closing' => $isClosing ? [
                'requested_by' => is_string($row['display_name']) ? $row['display_name'] : null,
                'requested_at' => self::utc((string) $row['deletion_requested_at']),
                'purge_at' => self::utc($until),
                // Its time has come, and something still stands in the way.
                'is_late' => $until <= gmdate('Y-m-d H:i:s', time() - 86400),
                'waits_for_subscription' => in_array(DeletionWait::SUBSCRIPTION, array_column(DeletionProgress::of($this->db, $tenantId)->waits['reasons'] ?? [], 'code'), true),
            ] : null,
            'days' => WorkspaceDeletion::DAYS,
            'backup_days' => $this->deletion->backupDays(),
            'type_to_confirm' => $this->deletion->typed($tenantId),
            'blocks' => $isClosing ? [] : $this->deletion->blocks($tenantId),
            'has_copy' => $this->deletion->hasCopy($tenantId),
            'counts' => $preview->counts($tenantId),
            'bookings' => $until > $now ? $preview->bookingsUntil($tenantId, $until) : ['count' => 0, 'first' => []],
            'plugins_without_copy' => ($this->pluginsWithoutCopy)($tenantId),
            'own_storage' => (new TenantStorageConfigRepository($this->db))->findForTenant($tenantId) !== null,
        ]], $status)->withHeaders(['Cache-Control' => 'no-store']);
    }

    private static function refused(DeletionRefused $e): Response
    {
        [$says, $status] = match ($e->reason) {
            DeletionRefused::NOT_AVAILABLE => ['Workspaces are not deleted here. Ask whoever runs this installation.', 403],
            DeletionRefused::BLOCKED => ['Something has to end first', 409],
            DeletionRefused::ALREADY_CLOSING => ['This workspace is closing already', 409],
            DeletionRefused::NOT_CLOSING => ['This workspace is not closing', 409],
            DeletionRefused::WRONG_HANDLE => ['Type the handle of the workspace to confirm', 422],
            DeletionRefused::BILLING_OFF => ['Its subscription can not be stopped from here at the moment, so nothing changed. Ask whoever runs this installation.', 409],
            DeletionRefused::COPY_FIRST => ['Download a copy first, or say that you need none', 422],
            default => ['The payment service did not stop the renewal, so nothing changed. Try again in a few minutes.', 503],
        };

        return Response::error($says, $status, ['code' => $e->reason] + ($e->blocks === [] ? [] : ['blocks' => $e->blocks]));
    }

    private static function utc(string $at): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($at . ' UTC'));
    }
}
