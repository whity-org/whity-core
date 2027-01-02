<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\ChosenName;
use Whity\Core\Identity\InvitationMailer;
use Whity\Core\Identity\InvitationNote;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\RateLimit\RateLimited;
use Whity\Core\RateLimit\RateLimitRule;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * The tenant administrator's invitation surface (WHIT-417 / #797 item 3):
 *   GET    /api/v1/invitations              — who is still pending
 *   POST   /api/v1/invitations              — invite an address
 *   POST   /api/v1/invitations/{id}/resend  — new token, new expiry, old link dead
 *   DELETE /api/v1/invitations/{id}         — withdraw
 *
 * PERMISSION: `users:write` (and `users:read` to list), NOT a new
 * `invitations:manage`. Inviting somebody is user administration — it is the
 * same decision as POST /api/users, reached without typing a password — and
 * every role that can already add users can already do this by other means.
 * A dedicated permission would have to be granted by a migration, which reaches
 * the `admin` role and no other: a deployment that had built a custom
 * "User manager" role would find invitations silently missing from it, and
 * would have no way to tell that from the feature not existing.
 *
 * WHAT THIS ENDPOINT REFUSES TO REVEAL. A tenant administrator may type any
 * address into the invite form, including one belonging to a person who has
 * never heard of this tenant. So neither the response to POST nor any row in
 * GET says whether that address already has an account anywhere on the
 * platform: the same 201 comes back either way, no profile is created at invite
 * time (so there is no bcrypt cost to time the two paths apart), and
 * {@see InvitationService::listForTenant()} carries no profile id. The one
 * refusal that IS specific — "already a member here" — reveals nothing, because
 * the caller can already list their own tenant's users.
 *
 * WHETHER THE EMAIL WENT. Create and resend answer with `delivery`: `sent`,
 * `off` or `failed`. The accept `link` comes back ONLY with `off`. The link is
 * also the proof that somebody controls the mailbox, so handing it over while
 * email works would let an administrator open an account in another person's
 * address. With email off that proof does not exist, and without the link
 * nobody could accept at all. A `failed` send never carries it.
 */
final class InvitationsApiHandler
{
    public function __construct(
        private readonly PDO $db,
        private readonly InvitationService $service,
        private readonly RoleChecker $roleChecker,
        private readonly AuditLogger $audit,
        private readonly SharedStoreInterface $store,
        private readonly SettingsService $settings,
        private readonly ?InvitationMailer $mailer = null,
    ) {}

    /** @var \Whity\Core\Seat\SeatService|null WHIT-1156: the plan's staff limit, asked before each invitation */
    private ?\Whity\Core\Seat\SeatService $seats = null;

    public function useSeats(\Whity\Core\Seat\SeatService $seats): void
    {
        $this->seats = $seats;
    }

    /** The rule for which roles and units an invitation may name. */
    private ?RoleGrantGuard $grantGuard = null;

    /** WHIT-1780: another rule than the ordinary one, for one confirmed act. */
    public function useGrantGuard(RoleGrantGuard $guard): void
    {
        $this->grantGuard = $guard;
    }

    /** WHIT-1365: the workspace named in the path of /api/me/workspaces/{workspaceId}/…. */
    private ?WorkspaceFromPath $fromPath = null;

    public function useWorkspaceFromPath(WorkspaceFromPath $fromPath): void
    {
        $this->fromPath = $fromPath;
    }

    /**
     * GET /api/v1/invitations — the pending (and recently closed) invitations
     * for the caller's own tenant.
     */
    public function list(Request $request): Response
    {
        $ctx = $this->authorize($request, CorePermissions::USERS_READ);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        try {
            return Response::json([
                'data' => $this->service->listForTenant($ctx['tenantId']),
                'places' => $this->places($ctx['tenantId']),
            ], 200);
        } catch (\Throwable $e) {
            error_log('[invitations] list failed: ' . $e->getMessage());

            return Response::error('Failed to list invitations', 500);
        }
    }

    /**
     * How many people the plan includes and how many places are used; null when nothing is limited.
     *
     * @return array{limit: int, used: int}|null
     */
    public function places(int $tenantId): ?array
    {
        return $this->seats?->places($tenantId);
    }

    /**
     * POST /api/v1/invitations — invite an address into the caller's tenant.
     *
     * 201 whether or not the address already has an account; 409 only when it
     * already holds an ACTIVE membership HERE, which the caller can see anyway.
     *
     * Also POST /api/v1/me/workspaces/{workspaceId}/invitations (WHIT-1365):
     * the same rules and limits, in the workspace the path names.
     *
     * `only_new` refuses an address with an invitation waiting here, instead of
     * replacing it: a list never emails anybody twice (WHIT-2019).
     *
     * `replaces` names an open staff invitation sent to a wrong address: it is
     * taken back and its role, unit and name go to the new one (WHIT-2018).
     *
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params = []): Response
    {
        [$response, $send] = $this->prepare($request, $params);
        if ($send === null) {
            return $response;
        }

        return Response::json(['data' => $send() + (array) (json_decode($response->getBody(), true)['data'] ?? [])], 201);
    }

    /** The operation that makes a customer staff, as an assistant calls it. */
    private const MAKE_STAFF = 'post_api_users_id_make_staff';

    /** The most addresses one list may hold. */
    private const LIST_MAX = 50;

    /**
     * POST /api/v1/invitations/check — what is known in this workspace about
     * each address of a list, before anything is sent (WHIT-2019). The addresses
     * are neither stored nor logged, and sending asks everything again. An address
     * with an account elsewhere is `new`, like one nobody has: see
     * {@see self::list()}. Also /api/v1/me/workspaces/{workspaceId}/invitations/check.
     *
     * @param array<string, string> $params
     */
    public function check(Request $request, array $params = []): Response
    {
        $ctx = $this->authorize($request, CorePermissions::USERS_WRITE, $params);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $emails = JsonBody::parsed($request)['emails'] ?? null;
        if (!is_array($emails) || $emails === [] || count($emails) > self::LIST_MAX || array_filter($emails, 'is_string') !== $emails) {
            return Response::error('Send between 1 and ' . self::LIST_MAX . ' email addresses', 422, ['field' => 'emails']);
        }
        $limited = $this->countCheck(RateLimits::invitationChecksPerPerson(), 'invite:check:actor:' . $ctx['userId']);
        if ($limited !== null) {
            return $limited;
        }

        try {
            $people = [];
            foreach ($emails as $email) {
                $email = strtolower(trim($email));
                $people[] = ['email' => $email, 'state' => match (true) {
                    $this->service->isActiveMember($ctx['tenantId'], $email) => 'member',
                    $this->service->isInvited($ctx['tenantId'], $email) => 'invited',
                    default => 'new',
                }];
            }
            $places = $this->places($ctx['tenantId']);

            return Response::json(['data' => [
                'people' => $people,
                'places' => $places === null ? null : $places + ['blocks' => $this->seats?->enforcementMode($ctx['tenantId']) === \Whity\Core\Seat\SeatService::MODE_BLOCK],
            ]])->withHeaders(['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[invitations] check failed', $e);

            return Response::error('Failed to check the list', 500);
        }
    }

    /**
     * {@see self::create()} without the email, for a caller with more to write
     * in the same transaction: they send it once that is committed, so nobody
     * gets a link to an invitation that was never saved (WHIT-1780).
     *
     * @param array<string, mixed> $params
     * @return array{0: Response, 1: (\Closure(): array{delivery: string, link?: string})|null} null when refused.
     */
    public function prepare(Request $request, array $params = [], bool $confirmed = false): array
    {
        $asked = $this->asked($request, $params);
        if ($asked instanceof Response) {
            return [$asked, null];
        }
        ['ctx' => $ctx, 'email' => $email, 'name' => $name, 'note' => $note, 'roleId' => $roleId, 'ouId' => $ouId,
            'onlyNew' => $onlyNew, 'replaces' => $replaces, 'old' => $old, 'elsewhere' => $elsewhere] = $asked;

        $throttled = $this->throttle($ctx['tenantId'], $ctx['userId']);
        if ($throttled instanceof Response) {
            return [$throttled, null];
        }

        $ttlDays = $this->ttlDays($ctx['tenantId']);

        // WHIT-1156 / #2663: lock the tenant row on PostgreSQL while checking
        // `members.max` and inserting the invitation so concurrent calls cannot
        // race past the seat cap.
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }
        try {
            $this->seats?->lockTenant($ctx['tenantId']);
            // First, so the place it held is free for the right address.
            if ($old !== null && !$this->service->revoke($replaces, $ctx['tenantId'])) {
                if ($ownTx && $this->db->inTransaction()) {
                    $this->db->rollBack();
                }

                return [$this->gone(), null];
            }
            $inTheWay = $this->inTheWay($ctx, $email, $roleId, $onlyNew, $elsewhere);
            if ($inTheWay !== null) {
                // Nothing was sent, so a wrong address isn't taken back either.
                if ($ownTx && $this->db->inTransaction()) {
                    $this->db->rollBack();
                }

                return [$inTheWay, null];
            }
            $seat = $this->seats?->decide($ctx['tenantId'], null, $email);
            if ($seat !== null && !$seat->allowed) {
                if ($ownTx && $this->db->inTransaction()) {
                    $this->db->rollBack();
                }

                return [$this->noPlace($seat), null];
            }

            $result = $this->service->invite($ctx['tenantId'], $email, $roleId, $ouId, $ctx['userId'], $ttlDays, $confirmed, $name, $note);
            if ($ownTx && $this->db->inTransaction()) {
                // Nothing was sent, so a wrong address isn't taken back either.
                $result['result'] === InvitationService::INVITE_ALREADY_MEMBER ? $this->db->rollBack() : $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log('[invitations] create failed: ' . $e->getMessage());

            return [Response::error('Failed to create the invitation', 500), null];
        }

        if ($result['result'] === InvitationService::INVITE_ALREADY_MEMBER) {
            return [$this->alreadyHere($ctx, $email, $roleId, $elsewhere), null];
        }

        if ($old !== null) {
            $this->audit->record('tenant.invitation.revoked', [
                'tenant_id' => $ctx['tenantId'],
                'actor_user_id' => $ctx['userId'],
                'target_type' => 'invitation',
                'target_id' => $replaces,
            ]);
        }

        $this->audit->record('tenant.invitation.created', [
            'tenant_id' => $ctx['tenantId'],
            'actor_user_id' => $ctx['userId'],
            'target_type' => 'invitation',
            'target_id' => $result['id'],
        ]);

        $row = $this->rowFor($result['id'], $ctx['tenantId']);
        if ($seat !== null && $seat->atLimit) {
            $row['seats'] = [
                'limit' => $seat->limit,
                'used' => $seat->used + 1,
                'message' => "Your workspace's plan includes {$seat->limit} staff, and this invitation goes past it. "
                    . 'Move the workspace to a larger plan on Billing to stay within it.',
            ];
        }

        return [
            Response::json(['data' => $row], 201),
            fn (): array => $this->dispatchMail($email, $ctx['tenantId'], $result['token'], $ttlDays),
        ];
    }

    /**
     * Why {@see self::create()} would refuse this now, or null. Nothing is
     * written and nobody is emailed: it is asked before a person is asked to
     * approve an invitation that could not be sent (WHIT-2341). Sending asks
     * everything again.
     *
     * @param array<string, mixed> $params
     */
    public function refusal(Request $request, array $params = []): ?Response
    {
        $asked = $this->asked($request, $params);
        if ($asked instanceof Response) {
            return $asked;
        }
        // It says what is known about an address, so there is an end to it.
        $limited = $this->countCheck(RateLimits::invitationAsksPerPerson(), 'invite:ask:actor:' . $asked['ctx']['userId']);
        if ($limited !== null) {
            return $limited;
        }
        $inTheWay = $this->inTheWay($asked['ctx'], $asked['email'], $asked['roleId'], $asked['onlyNew'] && $asked['old'] === null, $asked['elsewhere']);
        if ($inTheWay !== null) {
            return $inTheWay;
        }
        // The place an invitation being corrected holds is free for the right address.
        $seat = $asked['old'] === null ? $this->seats?->decide($asked['ctx']['tenantId'], null, $asked['email']) : null;

        return $seat !== null && !$seat->allowed ? $this->noPlace($seat) : null;
    }

    /** One more address somebody asked about, or the answer when they asked about too many. */
    private function countCheck(RateLimitRule $rule, string $key): ?Response
    {
        if ($rule->blocked($this->store, $key) !== null) {
            return RateLimited::response($this->store->ttl($key));
        }
        $rule->record($this->store, $key);

        return null;
    }

    /**
     * What is known here about the address that an invitation can't get past, or null.
     *
     * @param array{tenantId: int, userId: int} $ctx
     */
    private function inTheWay(array $ctx, string $email, int $roleId, bool $onlyNew, bool $elsewhere): ?Response
    {
        $tenantId = $ctx['tenantId'];
        if ($this->service->isActiveMember($tenantId, $email)) {
            return $this->alreadyHere($ctx, $email, $roleId, $elsewhere);
        }
        if ($onlyNew && $this->service->isInvited($tenantId, $email)) {
            return Response::error('That address already has an invitation waiting', 409, ['code' => 'already_invited']);
        }
        if ($this->service->isSuspended($tenantId, $email)) {
            return $this->service->wasTurnedDown($tenantId, $email)
                ? Response::error('This person\'s registration was turned down, so an invitation would not let them in', 409, ['code' => 'turned_down'])
                : Response::error('This person\'s access to this workspace is suspended, so an invitation would not let them in', 409, ['code' => 'suspended']);
        }

        return null;
    }

    /**
     * They are in this workspace already. A customer is not invited as staff but
     * made staff, so that is named as the next step with the role that was asked
     * for (WHIT-2341). Who somebody is here is told only to those who may see the
     * people here; anybody else gets the same answer for a customer and for staff.
     *
     * @param array{tenantId: int, userId: int} $ctx
     */
    private function alreadyHere(array $ctx, string $email, int $roleId, bool $elsewhere): Response
    {
        $customer = $this->roleChecker->hasPermissionForProfile($ctx['userId'], CorePermissions::USERS_READ, $ctx['tenantId'])
            ? $this->service->customerHere($ctx['tenantId'], $email)
            : null;
        // A connected app is not told apart who is a private person here either.
        if ($customer === null || PrivatePeople::hides($this->db, $customer, $ctx['tenantId'])) {
            return Response::error('That address is already an active member of this tenant', 409, ['code' => 'already_member']);
        }

        return Response::error(
            'This person is already in this workspace as a customer, so nothing was sent. Make them staff with this role instead.',
            409,
            ['code' => 'already_customer', 'kind' => 'customer']
            // Make staff acts on the workspace that is open, so for another one it is only said.
            + ($elsewhere ? [] : ['next' => ['operation' => self::MAKE_STAFF, 'arguments' => ['id' => $customer, 'role_id' => $roleId]]]),
        );
    }

    /**
     * Who asks, and what for, once all of it is known to make sense.
     *
     * @param array<string, mixed> $params
     * @return Response|array{ctx: array{tenantId: int, userId: int}, email: string, name: ?string, note: ?string, roleId: int, ouId: ?int, onlyNew: bool, replaces: mixed, old: array<string, mixed>|null, elsewhere: bool}
     */
    private function asked(Request $request, array $params): Response|array
    {
        $ctx = $this->authorize($request, CorePermissions::USERS_WRITE, $params);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        $body = JsonBody::parsed($request);
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 255) {
            return Response::error('A valid email address is required', 422, ['field' => 'email']);
        }

        $onlyNew = ($body['only_new'] ?? false) === true;
        $replaces = $body['replaces'] ?? null;
        $old = null;
        if ($replaces !== null) {
            $old = is_int($replaces) ? $this->service->openStaffInvitation($replaces, $ctx['tenantId']) : null;
            if ($old === null) {
                return $this->gone();
            }
            // The same checks as for a new one: what they may not give, they may not pass on.
            $body = ['role_id' => $old['role_id'], 'ou_id' => $old['ou_id'], 'name' => $body['name'] ?? $old['name'], 'note' => $body['note'] ?? $old['note']];
        }

        // WHIT-1980: optional, and only a suggestion; the person's own word wins.
        $name = null;
        if (is_string($body['name'] ?? null) ? trim($body['name']) !== '' : ($body['name'] ?? null) !== null) {
            $name = ChosenName::clean($body['name']);
            if ($name === null) {
                return Response::error('Enter a name of up to ' . ChosenName::MAX_LENGTH . ' characters', 422, ['field' => 'name']);
            }
        }

        // WHIT-2025: what they will be asked to do; it goes into the email.
        $note = null;
        if (is_string($body['note'] ?? null) ? trim($body['note']) !== '' : ($body['note'] ?? null) !== null) {
            $note = InvitationNote::clean($body['note']);
            if ($note === null) {
                return Response::error('Use plain words, up to ' . InvitationNote::MAX_LENGTH . ' characters, with no web or email address', 422, ['field' => 'note']);
            }
        }

        $roleRef = $body['role_id'] ?? $body['role'] ?? null;
        $roleId = $this->resolveRoleId($roleRef, $ctx['tenantId']);
        if ($roleId === null) {
            return Response::error('That role does not exist in this tenant', 422, ['field' => 'role_id']);
        }
        // #2235: an invitation hands out its role on accept, so the inviter must
        // hold it. The default role is the workspace's choice, not the caller's.
        if ($roleRef !== null && $roleRef !== '') {
            $missing = ($this->grantGuard ?? new RoleGrantGuard($this->roleChecker))->roleNotHeld($ctx['userId'], $ctx['tenantId'], $roleId);
            if ($missing !== []) {
                return RoleGrantGuard::refusal($missing);
            }
        }

        $ouId = $this->resolveOuId($body['ou_id'] ?? null, $ctx['tenantId']);
        if ($ouId === false) {
            return Response::error('That organizational unit does not exist in this tenant', 422, ['field' => 'ou_id']);
        }
        // #2514: accepting an invitation places the invitee into its OU, inheriting
        // every role on that OU chain, so the inviter must hold those permissions.
        if ($ouId !== null) {
            $missing = ($this->grantGuard ?? new RoleGrantGuard($this->roleChecker))->ouNotHeld($ctx['userId'], $ctx['tenantId'], $ouId);
            if ($missing !== []) {
                return RoleGrantGuard::refusal($missing, 'This organizational unit has permissions you do not hold');
            }
        }

        return [
            'ctx' => $ctx, 'email' => $email, 'name' => $name, 'note' => $note, 'roleId' => $roleId, 'ouId' => $ouId,
            'onlyNew' => $onlyNew, 'replaces' => $replaces, 'old' => $old,
            'elsewhere' => isset($params[WorkspaceFromPath::PARAM]),
        ];
    }

    /**
     * POST /api/v1/invitations/{id}/resend — mint a fresh token and mail it.
     *
     * @param array<string, mixed> $params
     */
    public function resend(Request $request, array $params = []): Response
    {
        $ctx = $this->authorize($request, CorePermissions::USERS_WRITE);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return Response::error('A valid invitation id is required', 422);
        }

        $throttled = $this->throttle($ctx['tenantId'], $ctx['userId']);
        if ($throttled instanceof Response) {
            return $throttled;
        }

        $ttlDays = $this->ttlDays($ctx['tenantId']);

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }
        try {
            // An expired one gave its place up, so it needs one again (WHIT-2018).
            // A customer's holds none.
            $this->seats?->lockTenant($ctx['tenantId']);
            if ($this->service->isClosed($id, $ctx['tenantId'])) {
                if ($ownTx) {
                    $this->db->rollBack();
                }

                return Response::error('Whoever sent this invitation may no longer give its role. Take it back and invite them again', 409, ['code' => 'invitation_closed']);
            }
            $open = $this->service->openStaffInvitation($id, $ctx['tenantId']);
            $seat = $open === null ? null : $this->seats?->decide($ctx['tenantId'], null, $open['email']);
            if ($seat !== null && !$seat->allowed) {
                if ($ownTx) {
                    $this->db->rollBack();
                }

                return $this->noPlace($seat);
            }
            $result = $this->service->resend($id, $ctx['tenantId'], $ttlDays);
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log('[invitations] resend failed: ' . $e->getMessage());

            return Response::error('Failed to resend the invitation', 500);
        }

        if ($result === null) {
            return Response::error('No pending invitation found for that id', 404, ['code' => 'invitation_gone']);
        }

        $this->audit->record('tenant.invitation.resent', [
            'tenant_id' => $ctx['tenantId'],
            'actor_user_id' => $ctx['userId'],
            'target_type' => 'invitation',
            'target_id' => $id,
        ]);

        $delivery = $this->dispatchMail($result['email'], $ctx['tenantId'], $result['token'], $ttlDays);

        return Response::json(['data' => $this->rowFor($id, $ctx['tenantId']) + $delivery], 200);
    }

    /** Whether invitations are emailed at all here. */
    public function canEmail(): bool
    {
        return $this->mailer !== null && $this->mailer->canSend();
    }

    /**
     * Send one pending invitation again for somebody who may not manage
     * invitations but may remind this one person (WHIT-1863). WHO THAT IS, AND
     * WHICH INVITATION, IS THE CALLER'S TO CHECK. The same limits, link and email
     * as {@see self::resend()}, and the answer says nothing about the invitation.
     * Ask {@see self::canEmail()} first: the old link stops working either way.
     */
    public function remind(int $tenantId, int $actorId, int $invitationId): Response
    {
        $throttled = $this->throttle($tenantId, $actorId);
        if ($throttled instanceof Response) {
            return $throttled;
        }
        $ttlDays = $this->ttlDays($tenantId);
        $result = $this->service->isClosed($invitationId, $tenantId) ? null : $this->service->resend($invitationId, $tenantId, $ttlDays);
        if ($result === null) {
            return Response::error('This invitation is no longer waiting.', 409);
        }
        $this->audit->record('tenant.invitation.resent', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $actorId,
            'target_type' => 'invitation',
            'target_id' => $invitationId,
        ]);

        return $this->dispatchMail($result['email'], $tenantId, $result['token'], $ttlDays)['delivery'] === InvitationMailer::FAILED
            ? Response::error('The email could not be sent. Tell an administrator.', 502)
            : Response::json(['data' => ['ok' => true]]);
    }

    /**
     * DELETE /api/v1/invitations/{id} — withdraw an outstanding invitation.
     *
     * @param array<string, mixed> $params
     */
    public function revoke(Request $request, array $params = []): Response
    {
        $ctx = $this->authorize($request, CorePermissions::USERS_WRITE);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return Response::error('A valid invitation id is required', 422);
        }

        try {
            $revoked = $this->service->revoke($id, $ctx['tenantId']);
        } catch (\Throwable $e) {
            error_log('[invitations] revoke failed: ' . $e->getMessage());

            return Response::error('Failed to revoke the invitation', 500);
        }

        if (!$revoked) {
            return Response::error('No pending invitation found for that id', 404, ['code' => 'invitation_gone']);
        }

        $this->audit->record('tenant.invitation.revoked', [
            'tenant_id' => $ctx['tenantId'],
            'actor_user_id' => $ctx['userId'],
            'target_type' => 'invitation',
            'target_id' => $id,
        ]);

        return Response::json(['data' => ['id' => $id, 'status' => InvitationService::STATUS_REVOKED]], 200);
    }

    // ── internals ────────────────────────────────────────────────────────────

    private function gone(): Response
    {
        return Response::error('That invitation is no longer open', 409, ['code' => 'invitation_gone']);
    }

    private function noPlace(\Whity\Core\Seat\SeatDecision $seat): Response
    {
        return Response::error(
            "Your workspace's plan includes {$seat->limit} staff, and all of them are taken. "
            . 'To invite more people, move the workspace to a larger plan on Billing. Nobody already here is removed.',
            409,
            ['code' => 'seat_limit', 'limit' => $seat->limit, 'used' => $seat->used],
        );
    }

    /**
     * `users:*` gate, scoped to the caller's own tenant. Mirrors
     * {@see PasswordResetApprovalsApiHandler::authorize()} — the route already
     * declares the permission; re-checking here is the defence in depth the
     * platform applies everywhere.
     *
     * @param array<string, string> $params
     * @return array{tenantId: int, userId: int}|Response
     */
    private function authorize(Request $request, string $permission, array $params = []): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        if (isset($params[WorkspaceFromPath::PARAM])) {
            $named = $this->fromPath?->enter($request, $params, true) ?? WorkspaceFromPath::notFound();
            if ($named instanceof Response) {
                return $named;
            }
            $tenantId = $named[0];
            // The page offers a private person no "Invite people"; the route agrees (WHIT-1735).
            if (PrivatePeople::includes($this->db, $named[1], $tenantId)) {
                return Response::error('You can\'t invite people to this workspace', 403, ['code' => 'not_allowed']);
            }
        }
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }

        $actor = $request->user;
        $userId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;

        if ($userId === null || !$this->roleChecker->hasPermissionForProfile($userId, $permission, $tenantId)) {
            return Response::error('Insufficient permissions', 403, ['required' => $permission]);
        }

        return ['tenantId' => $tenantId, 'userId' => $userId];
    }

    /**
     * The roles this person may invite somebody into here (WHIT-1365): the ones
     * the workspace may assign and whose permissions they hold themselves, so
     * the form never offers a choice {@see self::create()} refuses.
     *
     * @return list<array{id: int, name: string}>
     */
    public function rolesToOffer(int $profileId, int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, name FROM roles WHERE tenant_id IS NULL OR tenant_id = :tenant_id ORDER BY name, id'
        );
        $stmt->execute([':tenant_id' => $tenantId]);
        $guard = new RoleGrantGuard($this->roleChecker);
        $roles = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($guard->roleNotHeld($profileId, $tenantId, (int) $row['id']) === []) {
                $roles[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            }
        }

        return $roles;
    }

    /**
     * Per-tenant and per-actor ceilings on issuing invitations.
     *
     * The threat is not a stranger — the caller is already an authenticated
     * administrator — it is that a stolen administrator session turns this
     * endpoint into a mail cannon sending from the deployment's own domain.
     * Counted BEFORE any work, exactly like the public throttles, so the
     * ceiling does not depend on the outcome.
     */
    private function throttle(int $tenantId, int $actorId): ?Response
    {
        $tenantKey = 'invite:issue:tenant:' . $tenantId;
        $actorKey = 'invite:issue:actor:' . $actorId;

        $tenantRule = RateLimits::invitationsPerWorkspace();
        $actorRule = RateLimits::invitationsPerPerson();
        if ($tenantRule->blocked($this->store, $tenantKey) !== null
            || $actorRule->blocked($this->store, $actorKey) !== null
        ) {
            return RateLimited::response(max($this->store->ttl($tenantKey), $this->store->ttl($actorKey)));
        }

        $tenantRule->record($this->store, $tenantKey);
        $actorRule->record($this->store, $actorKey);

        return null;
    }

    /**
     * The tenant's invitation lifetime, falling back to the global default and
     * then to the service's own — the per-tenant ?? global ?? registry-default
     * chain the platform uses for every tunable.
     */
    private function ttlDays(int $tenantId): int
    {
        try {
            $effective = $this->settings->effective($tenantId);
            $raw = (string) ($effective[SettingsRegistry::INVITATION_TTL_DAYS] ?? '');
        } catch (\Throwable) {
            $raw = '';
        }

        return preg_match('/^\d+$/', $raw) === 1
            ? (int) $raw
            : InvitationService::DEFAULT_TTL_DAYS;
    }

    /**
     * Resolve a role reference (numeric id or name) to a role this tenant may
     * actually assign: its own, or a platform-global one.
     *
     * Absent means the global `user` role, matching POST /api/users.
     */
    private function resolveRoleId(mixed $roleRef, int $tenantId): ?int
    {
        if ($roleRef === null || $roleRef === '') {
            $roleRef = 'user';
        }

        if (is_int($roleRef) || (is_string($roleRef) && preg_match('/^\d+$/', $roleRef) === 1)) {
            $stmt = $this->db->prepare(
                'SELECT id FROM roles
                  WHERE id = :id AND (tenant_id IS NULL OR tenant_id = :tenant_id)
                  LIMIT 1'
            );
            $stmt->execute([':id' => (int) $roleRef, ':tenant_id' => $tenantId]);
        } elseif (is_string($roleRef)) {
            $stmt = $this->db->prepare(
                'SELECT id FROM roles
                  WHERE name = :name AND (tenant_id IS NULL OR tenant_id = :tenant_id)
                  ORDER BY tenant_id DESC
                  LIMIT 1'
            );
            $stmt->execute([':name' => $roleRef, ':tenant_id' => $tenantId]);
        } else {
            return null;
        }

        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /**
     * Resolve an optional OU reference within this tenant.
     *
     * @return int|null|false null when none was asked for, false when the OU is
     *         unknown or belongs to another tenant.
     */
    private function resolveOuId(mixed $ouRef, int $tenantId): int|null|false
    {
        if ($ouRef === null || $ouRef === '') {
            return null;
        }
        if (!is_int($ouRef) && !(is_string($ouRef) && preg_match('/^\d+$/', $ouRef) === 1)) {
            return false;
        }

        $stmt = $this->db->prepare(
            'SELECT id FROM organizational_units WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute([':id' => (int) $ouRef, ':tenant_id' => $tenantId]);
        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : false;
    }

    /**
     * The public shape of one invitation, re-read through the tenant-scoped
     * list so a create/resend response can never describe a row the caller
     * would not be allowed to see.
     *
     * @return array<string, mixed>
     */
    private function rowFor(int $id, int $tenantId): array
    {
        foreach ($this->service->listForTenant($tenantId) as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        return ['id' => $id];
    }

    /**
     * Send the email and say what happened. A failure never fails the request:
     * the invitation is saved either way and can be resent.
     *
     * @return array{delivery: string, link?: string}
     */
    private function dispatchMail(string $email, int $tenantId, string $token, int $ttlDays): array
    {
        if ($this->mailer === null || $token === '') {
            return ['delivery' => InvitationMailer::OFF];
        }

        try {
            $delivery = $this->mailer->sendInvitation($email, $tenantId, $token, $ttlDays);
        } catch (\Throwable $e) {
            error_log('[invitations] mail dispatch failed: ' . $e->getMessage());

            return ['delivery' => InvitationMailer::FAILED];
        }

        if ($delivery === InvitationMailer::OFF) {
            $this->service->markLinkShown($tenantId, $token);
        }

        return $delivery === InvitationMailer::OFF
            ? ['delivery' => $delivery, 'link' => $this->mailer->buildLink($token)]
            : ['delivery' => $delivery];
    }
}
