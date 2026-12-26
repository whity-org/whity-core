<?php

declare(strict_types=1);

namespace Whity\Api;

use Closure;
use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Billing\WorkspacePause;
use Whity\Core\Billing\WorkspaceTrial;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Seat\SeatService;
use Whity\Core\Tenant\HandleRules;
use Whity\Core\Tenant\Handles;
use Whity\Core\Tenant\WorkspaceLifecycle;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Core\i18n\LocalizedTexts;
use Whity\Http\JsonBody;

/**
 * My workspaces (WHIT-1365, design section 36, MW.1 to MW.3, MW.8 and MW.9):
 *   GET   /api/v1/me/workspaces                → my workspaces, and what waits for my answer
 *   GET   /api/v1/me/workspaces/{workspaceId}  → one of them
 *   PATCH /api/v1/me/workspaces/{workspaceId}  → { name?, names?, nameLanguage?, handle? } (owners)
 *
 * About the PERSON, from whichever workspace they are signed in to. Each route
 * takes the workspace from its path and {@see WorkspaceFromPath} checks them
 * there. Owners, offers and invitations are the existing handlers
 * ({@see WorkspaceOwnersApiHandler}, {@see InvitationsApiHandler},
 * {@see InvitationAcceptHandler}) mounted under the same path; nothing about
 * them is written again here.
 *
 * None of this is offered to agents or API keys: it changes who owns and who
 * enters a workspace, which a person does themselves (section 5).
 */
final class MeWorkspacesApiHandler
{
    /** @param Closure(int): list<array<string, mixed>> $memberships The person's active memberships, one per workspace, as GET /api/me lists them. */
    public function __construct(
        private readonly PDO $db,
        private readonly WorkspaceFromPath $fromPath,
        private readonly Closure $memberships,
        private readonly WorkspaceOwnership $ownership,
        private readonly InvitationService $invitations,
        private readonly InvitationsApiHandler $inviting,
        private readonly TenantsApiHandler $tenants,
        private readonly Handles $handles,
        private readonly RoleChecker $roles,
        private readonly WorkspaceTrial $trial,
        private readonly WorkspacePause $pause,
        private readonly BrandingService $branding,
    ) {
    }

    public function list(Request $request): Response
    {
        $profileId = WorkspaceFromPath::person($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }

        return Response::json(['data' => [
            'workspaces'  => $this->describe($profileId, $this->mine($profileId)),
            'offers'      => $this->named(array_map([WorkspaceOwnersApiHandler::class, 'offerOut'], $this->ownership->openForPerson($profileId))),
            'invitations' => $this->named($this->invitations->waitingFor($profileId)),
        ]])->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $caller = $this->fromPath->see($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }

        return $this->one($caller[0], $caller[1]);
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $caller = $this->fromPath->enterAsOwner($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;

        $body = JsonBody::parsed($request);
        $changes = array_intersect_key($body, ['name' => true, 'names' => true, 'nameLanguage' => true]);
        if (array_key_exists('handle', $body)) {
            if (!is_string($body['handle']) || trim($body['handle']) === '') {
                return TenantsApiHandler::handleRefusal(HandleRules::TOO_SHORT);
            }
            $changes['slug'] = $body['handle'];
        }
        if ($changes === []) {
            return Response::error('Send a name or a handle to change', 422, ['code' => 'nothing_to_change']);
        }

        $result = $this->tenants->updateAsOwner($tenantId, $profileId, $changes);

        return $result->getStatusCode() === 200 ? $this->one($tenantId, $profileId) : $result;
    }

    private function one(int $tenantId, int $profileId): Response
    {
        $rows = array_values(array_filter(
            $this->mine($profileId),
            static fn (array $m): bool => (int) $m['tenant_id'] === $tenantId
        ));
        if ($rows === []) {
            return WorkspaceFromPath::notFound();
        }
        $workspace = $this->describe($profileId, $rows)[0];
        // Only what the page's forms need, and only for whoever may use them.
        $nextChange = $workspace['is_owner'] && !$workspace['handle_generated'] ? $this->handles->nextChangeAllowedAt($tenantId) : null;
        $workspace['handle_change_allowed_at'] = $nextChange?->format('Y-m-d\TH:i:s\Z');
        $workspace['invite_roles'] = $workspace['can_invite'] ? $this->inviting->rolesToOffer($profileId, $tenantId) : [];
        $workspace['invite_places'] = $workspace['can_invite'] ? $this->inviting->places($tenantId) : null;

        return Response::json(['data' => $workspace])->withHeaders(['Cache-Control' => 'no-store']);
    }

    /**
     * Each with its workspace's name in the other languages it has, so what
     * waits reads in the person's language like the list under it.
     *
     * @param list<array<string, mixed>> $waiting
     * @return list<array<string, mixed>>
     */
    private function named(array $waiting): array
    {
        $names = (new LocalizedTexts($this->db))->forTenants(array_map(static fn (array $w): int => (int) $w['tenant_id'], $waiting));

        return array_map(static fn (array $w): array => $w + ['workspace_names' => (object) ($names[(int) $w['tenant_id']] ?? [])], $waiting);
    }

    /**
     * The person's workspaces. The System workspace is the installation's, not
     * one of theirs, so it is never here.
     *
     * @return list<array<string, mixed>>
     */
    private function mine(int $profileId): array
    {
        return array_values(array_filter(
            ($this->memberships)($profileId),
            static fn (array $m): bool => (int) $m['tenant_id'] > 0
        ));
    }

    /**
     * @param list<array<string, mixed>> $memberships
     * @return list<array<string, mixed>>
     */
    private function describe(int $profileId, array $memberships): array
    {
        $staff = $this->staffCounts(array_map(static fn (array $m): int => (int) $m['tenant_id'], $memberships));
        $out = [];
        foreach ($memberships as $m) {
            $tenantId = (int) $m['tenant_id'];
            $isCustomer = $m['kind'] === 'customer';
            // A private person, such as a learner, sees no more of the business than a customer does (WHIT-1735).
            $isPrivate = PrivatePeople::includes($this->db, $profileId, $tenantId);
            $isOutside = $isCustomer || $isPrivate;
            // A paused one tells them only that, as its paused page does (WHIT-1751): it isn't theirs to get paid.
            $hidesOwners = $isPrivate && $this->pause->stateFor($tenantId) !== null;
            $handle = is_string($m['tenant_slug'] ?? null) ? $m['tenant_slug'] : null;
            [$logo, $logoDark] = $this->branding->squareLogo($tenantId);
            $lifecycle = (new WorkspaceLifecycle($this->db))->stateOf($tenantId);
            $out[] = [
                'id'               => $tenantId,
                'name'             => $m['tenant_name'],
                'name_language'    => $m['tenant_name_language'],
                'names'            => $m['tenant_names'],
                'handle'           => $handle,
                'handle_generated' => $handle === null || HandleRules::isGenerated($handle),
                'logo_url'         => $logo,
                'logo_dark_url'    => $logoDark,
                'kind'             => $isCustomer ? 'customer' : 'member',
                'role'             => $m['role'],
                'roles'            => $m['roles'],
                'is_owner'         => $m['is_owner'],
                // Names only: whom to ask, never an address.
                'owners'           => $hidesOwners ? [] : array_map(
                    static fn (array $o): array => ['profile_id' => $o['profile_id'], 'name' => $o['display_name']],
                    $this->ownership->owners()->list($tenantId)
                ),
                // The plan and the size of the staff are the business's own.
                'plan'             => $isOutside ? null : $this->planOf($tenantId),
                'staff_count'      => $isOutside ? null : ($staff[$tenantId] ?? 0),
                // Being deleted: when, unless an owner keeps it.
                'closes_at'        => $lifecycle['state'] === WorkspaceLifecycle::CLOSING && $lifecycle['purge_at'] !== null
                    ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($lifecycle['purge_at'] . ' UTC'))
                    : null,
                'can_invite'       => !$isOutside && $this->roles->hasPermissionForProfile($profileId, CorePermissions::USERS_WRITE, $tenantId),
            ];
        }

        return $out;
    }

    /** @return array{name: string, state: string, trial_ends_at: ?string}|null Null when nothing is billed here. */
    private function planOf(int $tenantId): ?array
    {
        $state = $this->trial->stateFor($tenantId);
        if ($state === null) {
            return null;
        }

        return [
            'name'          => $state['plan_name'],
            'state'         => $state['read_only'] ? 'read_only' : ($state['trial_ends_at'] !== null ? 'trial' : 'active'),
            'trial_ends_at' => $state['trial_ends_at'],
        ];
    }

    /**
     * @param list<int> $tenantIds
     * @return array<int, int> People on the staff, per workspace.
     */
    private function staffCounts(array $tenantIds): array
    {
        if ($tenantIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($tenantIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT m.tenant_id, COUNT(DISTINCT m.profile_id) AS people
               FROM memberships m
               JOIN profiles p ON p.id = m.profile_id
              WHERE m.tenant_id IN ({$in}) AND m.status = 'active' AND " . SeatService::STAFF_ONLY . '
              GROUP BY m.tenant_id'
        );
        $stmt->execute($tenantIds);
        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['tenant_id']] = (int) $row['people'];
        }

        return $counts;
    }
}
