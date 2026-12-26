<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Document\Print\WorkspaceName;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Platform\InWorkspace;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Security\PublicToken;
use Whity\Core\Tenant\WorkspaceFounder;
use Whity\Core\Tenant\WorkspaceLifecycle;
use Whity\Core\Tenant\WorkspaceOwnership;

/**
 * Issues and consumes tenant invitations (WHIT-417 / #797 item 3) — the path by
 * which a tenant administrator onboards somebody without an operator typing a
 * password into a form.
 *
 * Token handling is {@see PasswordResetService}'s, unchanged:
 * `PublicToken::make(32)` (256-bit), only the `sha256()` digest persisted,
 * lookup by an indexed equality on that digest under `UNIQUE(token_hash)` — so
 * the raw token is never compared in PHP and there is no comparison to time.
 * Single use is a status-guarded UPDATE whose `rowCount()` decides the winner
 * of a concurrent double-accept.
 *
 * THE CASE THIS EXISTS FOR
 * ------------------------
 * The invitee may already have a profile, in another tenant. `profile_emails.email`
 * is globally UNIQUE (ADR 0005 §2), so accepting resolves through
 * {@see ProfileProvisioner} and produces a MEMBERSHIP, never a second identity —
 * a duplicate profile would split that person's credential and token epoch
 * across two rows, so a password change or a forced logout would reach only one
 * of them. It follows that an existing profile is never asked for a password,
 * and one supplied anyway is ignored rather than applied: joining a workspace is
 * not a credential change.
 *
 * WHAT IS DELIBERATELY NOT OBSERVABLE
 * -----------------------------------
 * Whether an address already has an account is visible ONLY to the holder of a
 * valid token (who has proven control of that mailbox by receiving the mail) —
 * never to the administrator who issued the invitation, and never in a list
 * response. {@see self::listForTenant()} therefore returns no profile id and no
 * account-existence flag, and {@see self::invite()} performs the same work
 * whether or not the address is known: no profile is created at invite time, so
 * there is no bcrypt cost to distinguish the two paths by.
 *
 * `invitations` is TENANT-OWNED — every administrator-facing statement binds a
 * parameterised `tenant_id`. The two token-driven statements cannot: they run on
 * a PUBLIC endpoint where there is no tenant context and the token itself is the
 * authority, so they carry an explicit guard annotation.
 */
final class InvitationService
{
    /**
     * Default invitation lifetime, in days.
     *
     * Far longer than a password reset's hour, because the two are answers to
     * different questions: a reset is a recovery the requester is waiting on,
     * an invitation is an onboarding decision the invitee may not act on until
     * they are back at a desk. Overridable per tenant — see
     * {@see \Whity\Core\Settings\SettingsRegistry::INVITATION_TTL_DAYS}.
     */
    public const DEFAULT_TTL_DAYS = 7;

    /** Bounds an operator-supplied TTL is clamped to. */
    public const MIN_TTL_DAYS = 1;
    public const MAX_TTL_DAYS = 90;

    /** Raw-token entropy in bytes (256-bit → 64 hex chars). */
    private const TOKEN_BYTES = 32;

    /** Row states. `expired` is DERIVED from expires_at, never stored. */
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_SUPERSEDED = 'superseded';
    /** The invited person said no, in My workspaces (WHIT-1365). */
    public const STATUS_DECLINED = 'declined';
    /**
     * A customer's team invitation that was NOT sent (#1872): kept so the
     * inviter's own list looks the same whether or not it went out. It has no
     * live token, is never accepted, and staff lists leave it out.
     */
    public const STATUS_NOT_SENT = 'not_sent';

    /** {@see self::invite()} outcomes. */
    public const INVITE_CREATED = 'created';
    public const INVITE_ALREADY_MEMBER = 'already_member';
    /**
     * {@see self::inviteCustomer()}: nothing sent, and the caller is told the
     * same as for a sent one, so a customer can't learn who is here (#1872).
     */
    public const INVITE_NOT_SENT = 'not_sent';

    /** {@see self::inviteFirstOwner()} refusals. */
    public const INVITE_HAS_OWNER = 'has_owner';
    public const INVITE_NOT_OPEN = 'not_open';

    /** `invitations.ownership` (migration 510): makes the first owner of a workspace that has none. */
    public const OWNERSHIP_FIRST = 'first';
    public const FIRST_OWNER_DAYS = 7;

    /** `invitations.kind` (migration 266). */
    public const KIND_MEMBER = 'member';
    public const KIND_CUSTOMER = 'customer';

    /** Most bytes of plugin annotations kept on one customer invitation (#1872). */
    public const MAX_ANNOTATIONS_BYTES = 4096;

    /** {@see self::whyNot()}: what became of a link that no longer works. */
    public const LINK_UNKNOWN = 'invitation_unknown';
    public const LINK_USED = 'invitation_used';
    public const LINK_EXPIRED = 'invitation_expired';
    public const LINK_REPLACED = 'invitation_replaced';
    public const LINK_WITHDRAWN = 'invitation_withdrawn';
    /** The link is good and the workspace no longer lets it in. */
    public const LINK_CLOSED = 'invitation_closed';

    /** {@see self::accept()} outcomes. */
    public const ACCEPT_INVALID = 'invalid';
    public const ACCEPT_PASSWORD_REQUIRED = 'password_required';
    public const ACCEPT_JOINED = 'joined';
    public const ACCEPT_ALREADY_MEMBER = 'already_member';
    public const ACCEPT_SUSPENDED = 'suspended';
    public const ACCEPT_SEAT_LIMIT = 'seat_limit';
    /** The account that would become the owner is switched off (WHIT-2100). */
    public const ACCEPT_ACCOUNT_OFF = 'account_off';

    /**
     * In a staff invitation's annotations: what the inviter calls them. Only a
     * suggestion: the person's own word wins (WHIT-1980).
     */
    private const INVITEE_NAME = 'invitee_name';

    /**
     * In a staff invitation's annotations: the inviter confirmed it's them for
     * a role that opens visit records (WHIT-1780).
     */
    private const CONFIRMED = 'given_on_purpose';

    private ?\Whity\Core\Seat\SeatService $seats = null;

    private ?RoleChecker $roles = null;

    private ?WorkspaceOwnership $ownership = null;

    /**
     * @param HookManager|null $hooks Optional; announces the membership an
     *        accepted invitation creates or completes (#889). Null-tolerant so
     *        the service stays constructible in tests and CLI contexts, where
     *        no hook manager exists and an invitation must still be acceptable.
     */
    public function __construct(
        private readonly PDO $db,
        private readonly ProfileProvisioner $profiles,
        private readonly ?HookManager $hooks = null,
    ) {}

    public function useSeats(\Whity\Core\Seat\SeatService $seats): void
    {
        $this->seats = $seats;
    }

    /** Whose rights {@see self::inviterMayStillGive()} reads when an invitation is accepted. */
    public function useRoles(RoleChecker $roles): void
    {
        $this->roles = $roles;
    }

    /** Who makes the invited person an owner. Without it such an invitation is refused. */
    public function useOwnership(WorkspaceOwnership $ownership): void
    {
        $this->ownership = $ownership;
    }

    /**
     * Invite the first owner of a workspace that has none (WHIT-2100). For the
     * setup command on the server only: no route, API key or agent tool calls it.
     *
     * An earlier one, to whatever address, stops working. Somebody who is here
     * already may be invited too: they become the owner.
     *
     * @param string $email Already validated and lowercased by the caller.
     * @return array{result: string, id: int, token: string, replaced: bool} The raw
     *         token is for the email and nothing else.
     */
    public function inviteFirstOwner(int $tenantId, string $email): array
    {
        if ($this->db->inTransaction()) {
            throw new \LogicException('InvitationService::inviteFirstOwner() must own its transaction.');
        }
        $refused = static fn (string $why): array => ['result' => $why, 'id' => 0, 'token' => '', 'replaced' => false];
        $roleId = (new WorkspaceFounder($this->db))->ownerRoleId();
        if ($this->ownership === null || $roleId === null || $tenantId === 0) {
            return $refused(self::INVITE_NOT_OPEN);
        }
        $rawToken = PublicToken::make(self::TOKEN_BYTES);

        $this->db->beginTransaction();
        try {
            // The invitation first and the workspace after it, as accepting does:
            // the other way round the two could wait for each other for ever.
            $replaced = $this->endFirstOwnerInvitations($tenantId);
            $this->ownership->owners()->lockWorkspace($tenantId);
            $refusal = match (true) {
                !(new WorkspaceLifecycle($this->db))->isOpen($tenantId) => self::INVITE_NOT_OPEN,
                $this->ownership->owners()->hasOwners($tenantId) => self::INVITE_HAS_OWNER,
                default => null,
            };
            if ($refusal !== null) {
                $this->db->rollBack();

                return $refused($refusal);
            }
            // One made by a second run of the command while this one waited.
            $replaced = $this->endFirstOwnerInvitations($tenantId) || $replaced;
            $this->supersedeOutstanding($tenantId, $email);
            $this->db->prepare(
                'INSERT INTO invitations (tenant_id, email, role_id, token_hash, status, ownership, expires_at, created_at, updated_at)
                 VALUES (:tenant_id, :email, :role_id, :hash, :status, :ownership, :expires_at, NOW(), NOW())'
            )->execute([
                ':tenant_id' => $tenantId,
                ':email' => $email,
                ':role_id' => $roleId,
                ':hash' => PublicToken::hash($rawToken),
                ':status' => self::STATUS_PENDING,
                ':ownership' => self::OWNERSHIP_FIRST,
                ':expires_at' => gmdate('Y-m-d H:i:s', time() + self::FIRST_OWNER_DAYS * 86400),
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->db->commit();

            return ['result' => self::INVITE_CREATED, 'id' => $id, 'token' => $rawToken, 'replaced' => $replaced];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * What became of the last invitation to be this workspace's first owner.
     *
     * @return array{id: int, email: string, status: string, expires_at: string, accepted_at: ?string, account_off: bool}|null
     *         `status` is `expired` for an open one past its date; `account_off`
     *         when that address's account is switched off, so it can't accept.
     */
    public function lastFirstOwnerInvitation(int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, email, status, expires_at, accepted_at FROM invitations
              WHERE tenant_id = :tenant_id AND ownership = :ownership ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':ownership' => self::OWNERSHIP_FIRST]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $expired = $row['status'] === self::STATUS_PENDING && (string) $row['expires_at'] <= gmdate('Y-m-d H:i:s');

        return [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'status' => $expired ? 'expired' : (string) $row['status'],
            'expires_at' => (string) $row['expires_at'],
            'accepted_at' => $row['accepted_at'] !== null ? (string) $row['accepted_at'] : null,
            'account_off' => $this->switchedOff(['ownership' => self::OWNERSHIP_FIRST, 'email' => $row['email']]) !== null,
        ];
    }

    private function endFirstOwnerInvitations(int $tenantId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE invitations SET status = :superseded, updated_at = NOW()
              WHERE tenant_id = :tenant_id AND ownership = :ownership AND status = :pending'
        );
        $stmt->execute([':superseded' => self::STATUS_SUPERSEDED, ':tenant_id' => $tenantId, ':ownership' => self::OWNERSHIP_FIRST, ':pending' => self::STATUS_PENDING]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Whether an invitation that brings ownership could still make this person
     * an owner; true for every other one.
     *
     * @param array<string, mixed> $invitation
     */
    private function ownershipStillOpen(array $invitation): bool
    {
        return ($invitation['ownership'] ?? null) === null
            || ($invitation['ownership'] === self::OWNERSHIP_FIRST && $this->ownership !== null
                && !$this->ownership->owners()->hasOwners((int) $invitation['tenant_id']));
    }

    /**
     * Who an open invitation to be the first owner can't make one, because their
     * account is switched off; null for every other link.
     *
     * @return array{tenant_id: int, profile_id: int}|null
     */
    public function accountOff(string $rawToken): ?array
    {
        $row = $this->findLiveByToken($rawToken);
        $profileId = $row === null || !$this->ownershipStillOpen($row) ? null : $this->switchedOff($row);

        return $row === null || $profileId === null ? null : ['tenant_id' => (int) $row['tenant_id'], 'profile_id' => $profileId];
    }

    /** @param array<string, mixed> $invitation */
    private function switchedOff(array $invitation): ?int
    {
        $profileId = ($invitation['ownership'] ?? null) === null ? null : $this->profileIdForEmail((string) $invitation['email']);

        return $profileId === null || $this->isActiveAccount($profileId) ? null : $profileId;
    }

    /**
     * Invite an address into a tenant, superseding any invitation already
     * outstanding for it there.
     *
     * Refused when the address already holds an ACTIVE membership in this
     * tenant — that is a clear "they are already here", not a duplicate row.
     * A membership left in `invited` or `suspended` does NOT block the
     * invitation: an `invited` row is exactly what accepting completes, and a
     * `suspended` one is refused later by {@see self::accept()}, so a
     * suspension cannot be bypassed by re-inviting.
     *
     * @param string $email Already validated and lowercased by the caller.
     * @return array{result: string, id: int, token: string} The RAW token is
     *         returned once, for the mail, and is never persisted. On refusal
     *         `id` is 0 and `token` is empty: callers branch on `result`, never
     *         on whether a key happens to be there.
     */
    public function invite(
        int $tenantId,
        string $email,
        int $roleId,
        ?int $ouId = null,
        ?int $invitedByProfileId = null,
        int $ttlDays = self::DEFAULT_TTL_DAYS,
        bool $confirmed = false,
        ?string $inviteeName = null,
    ): array {
        $notes = ($confirmed ? [self::CONFIRMED => true] : []) + ($inviteeName !== null ? [self::INVITEE_NAME => $inviteeName] : []);
        $rawToken = PublicToken::make(self::TOKEN_BYTES);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $this->clampTtlDays($ttlDays) * 86400);

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }

        try {
            $profileId = $this->profileIdForEmail($email);
            if ($profileId !== null && $this->membershipStatuses($profileId, $tenantId)['active']) {
                if ($ownTx) {
                    $this->db->commit();
                }

                return ['result' => self::INVITE_ALREADY_MEMBER, 'id' => 0, 'token' => ''];
            }

            $this->supersedeOutstanding($tenantId, $email);

            $this->db->prepare(
                'INSERT INTO invitations
                     (tenant_id, email, role_id, ou_id, token_hash, status, invited_by, annotations,
                      expires_at, created_at, updated_at)
                 VALUES (:tenant_id, :email, :role_id, :ou_id, :hash, :status, :invited_by, :annotations,
                         :expires_at, NOW(), NOW())'
            )->execute([
                ':tenant_id' => $tenantId,
                ':email' => $email,
                ':role_id' => $roleId,
                ':ou_id' => $ouId,
                ':hash' => PublicToken::hash($rawToken),
                ':status' => self::STATUS_PENDING,
                ':invited_by' => $invitedByProfileId,
                ':annotations' => $notes === [] ? null : json_encode($notes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ':expires_at' => $expiresAt,
            ]);
            $id = (int) $this->db->lastInsertId();

            if ($ownTx) {
                $this->db->commit();
            }

            return ['result' => self::INVITE_CREATED, 'id' => $id, 'token' => $rawToken];
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Staff invite one of the workspace's contacts to their customer account
     * (WHIT-1428, design section 41 Q4, CA.6). Works whatever the public
     * sign-up mode: staff decided. Accepting makes a customer membership with
     * `$roleId` and links the contact to the person.
     *
     * An earlier invitation for the same contact is replaced (a resend). A
     * person who already has an active membership here is not invited:
     * `already_member` tells staff to link the contact instead.
     *
     * @return array{result: string, id: int, token: string}
     */
    public function inviteContact(
        int $tenantId,
        int $contactId,
        string $email,
        int $roleId,
        int $inviterProfileId,
        int $ttlDays = self::DEFAULT_TTL_DAYS,
    ): array {
        $rawToken = PublicToken::make(self::TOKEN_BYTES);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $this->clampTtlDays($ttlDays) * 86400);

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }

        try {
            $profileId = $this->profileIdForEmail($email);
            if ($profileId !== null && $this->membershipStatuses($profileId, $tenantId)['active']) {
                if ($ownTx) {
                    $this->db->commit();
                }

                return ['result' => self::INVITE_ALREADY_MEMBER, 'id' => 0, 'token' => ''];
            }

            $this->db->prepare(
                'UPDATE invitations
                    SET status = :superseded, updated_at = NOW()
                  WHERE tenant_id = :tenant_id AND contact_id = :contact_id AND status = :pending'
            )->execute([
                ':superseded' => self::STATUS_SUPERSEDED,
                ':tenant_id' => $tenantId,
                ':contact_id' => $contactId,
                ':pending' => self::STATUS_PENDING,
            ]);

            $this->db->prepare(
                'INSERT INTO invitations
                     (tenant_id, email, role_id, ou_id, token_hash, status, invited_by, kind, contact_id,
                      expires_at, created_at, updated_at)
                 VALUES (:tenant_id, :email, :role_id, NULL, :hash, :status, :invited_by, :kind, :contact_id,
                         :expires_at, NOW(), NOW())'
            )->execute([
                ':tenant_id' => $tenantId,
                ':email' => $email,
                ':role_id' => $roleId,
                ':hash' => PublicToken::hash($rawToken),
                ':status' => self::STATUS_PENDING,
                ':invited_by' => $inviterProfileId,
                ':kind' => self::KIND_CUSTOMER,
                ':contact_id' => $contactId,
                ':expires_at' => $expiresAt,
            ]);
            $id = (int) $this->db->lastInsertId();

            if ($ownTx) {
                $this->db->commit();
            }

            return ['result' => self::INVITE_CREATED, 'id' => $id, 'token' => $rawToken];
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * A customer invites a colleague into their own role, as a customer (#1872).
     *
     * The caller (the customer API) has already checked that customer invites
     * are on, that the inviter is a customer here, and chosen the role: the
     * inviter's own. What this decides is whether sending would step on anyone,
     * and it answers the same for every refusal, because a customer cannot list
     * the workspace's people and must not learn from this who is here. Nothing
     * is sent when the address:
     *  - already holds any membership here (active, staged or suspended);
     *  - was turned away from this workspace's sign-up;
     *  - has a pending invitation somebody else sent, so a customer can never
     *    cancel an admin's invitation or another customer's by inviting over it.
     * An invitation this same inviter sent is replaced (a resend).
     *
     * @param array<string, mixed> $annotations What plugins attached, kept as JSON
     *        and handed back when the invitation is accepted.
     * @return array{result: string, id: int, token: string}
     */
    public function inviteCustomer(
        int $tenantId,
        string $email,
        int $roleId,
        int $inviterProfileId,
        array $annotations = [],
        int $ttlDays = self::DEFAULT_TTL_DAYS,
    ): array {
        $notSent = ['result' => self::INVITE_NOT_SENT, 'id' => 0, 'token' => ''];
        $rawToken = PublicToken::make(self::TOKEN_BYTES);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $this->clampTtlDays($ttlDays) * 86400);

        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }

        try {
            $profileId = $this->profileIdForEmail($email);
            $statuses = $profileId === null
                ? ['active' => false, 'invited' => false, 'suspended' => false]
                : $this->membershipStatuses($profileId, $tenantId);

            if (in_array(true, $statuses, true)
                || $this->wasTurnedAway($tenantId, $email)
                || $this->hasPendingFromSomeoneElse($tenantId, $email, $inviterProfileId)
            ) {
                // The inviter's own list must look the same as for a sent one.
                $this->recordNotSent($tenantId, $email, $roleId, $inviterProfileId, $expiresAt);
                if ($ownTx) {
                    $this->db->commit();
                }

                return $notSent;
            }

            // Only this inviter's own earlier invitation is replaced: never an
            // admin's or another customer's, expired or not.
            $this->db->prepare(
                'UPDATE invitations
                    SET status = :superseded, updated_at = NOW()
                  WHERE tenant_id = :tenant_id AND email = :email AND status IN (:pending, :not_sent)
                    AND kind = :kind AND invited_by = :inviter'
            )->execute([
                ':superseded' => self::STATUS_SUPERSEDED,
                ':tenant_id' => $tenantId,
                ':email' => $email,
                ':pending' => self::STATUS_PENDING,
                ':not_sent' => self::STATUS_NOT_SENT,
                ':kind' => self::KIND_CUSTOMER,
                ':inviter' => $inviterProfileId,
            ]);

            $this->db->prepare(
                'INSERT INTO invitations
                     (tenant_id, email, role_id, ou_id, token_hash, status, invited_by, kind, annotations,
                      expires_at, created_at, updated_at)
                 VALUES (:tenant_id, :email, :role_id, NULL, :hash, :status, :invited_by, :kind, :annotations,
                         :expires_at, NOW(), NOW())'
            )->execute([
                ':tenant_id' => $tenantId,
                ':email' => $email,
                ':role_id' => $roleId,
                ':hash' => PublicToken::hash($rawToken),
                ':status' => self::STATUS_PENDING,
                ':invited_by' => $inviterProfileId,
                ':kind' => self::KIND_CUSTOMER,
                ':annotations' => $annotations === [] ? null : (string) json_encode($annotations),
                ':expires_at' => $expiresAt,
            ]);
            $id = (int) $this->db->lastInsertId();

            if ($ownTx) {
                $this->db->commit();
            }

            return ['result' => self::INVITE_CREATED, 'id' => $id, 'token' => $rawToken];
        } catch (\PDOException $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            // Lost a race with an admin (or another customer) inviting the same
            // address: one pending invitation per address is the index's rule.
            // Theirs stands; this one is not sent.
            if (in_array((string) $e->getCode(), ['23505', '23000'], true)) {
                return $notSent;
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Invite somebody a plugin's list names to a customer's account (WHIT-1749,
     * design section 51 §11). The caller has checked the workspace's switch, the
     * manager, the limits and the role. This never replaces an invitation
     * somebody else sent, and invites nobody who belongs here in any way.
     *
     * @param array<string, mixed> $annotations handed back when it is accepted
     * @return array{result: string, id: int, token: string} `created` or `not_sent`
     */
    public function inviteFromList(int $tenantId, int $listId, string $email, int $roleId, int $inviterProfileId, array $annotations, int $ttlDays): array
    {
        $email = EmailAddress::normalise($email);
        $notSent = ['result' => self::INVITE_NOT_SENT, 'id' => 0, 'token' => ''];
        $profileId = $this->profileIdForEmail($email);
        if (($profileId !== null && in_array(true, $this->membershipStatuses($profileId, $tenantId), true)) || $this->wasTurnedAway($tenantId, $email)) {
            return $notSent;
        }
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }
        try {
            // This list's own earlier one, or another list's that ran out.
            $this->db->prepare(
                'UPDATE invitations SET status = :superseded, updated_at = NOW()
                  WHERE tenant_id = :tenant_id AND LOWER(email) = :email AND status = :pending AND chat_list_id IS NOT NULL
                    AND (chat_list_id = :list OR expires_at <= :now)'
            )->execute([
                ':superseded' => self::STATUS_SUPERSEDED,
                ':tenant_id' => $tenantId,
                ':email' => $email,
                ':pending' => self::STATUS_PENDING,
                ':list' => $listId,
                ':now' => gmdate('Y-m-d H:i:s'),
            ]);
            $rawToken = PublicToken::make(self::TOKEN_BYTES);
            $stmt = $this->db->prepare('SELECT 1 FROM invitations WHERE tenant_id = :tenant_id AND LOWER(email) = :email AND status = :pending LIMIT 1');
            $stmt->execute([':tenant_id' => $tenantId, ':email' => $email, ':pending' => self::STATUS_PENDING]);
            if ($stmt->fetchColumn() !== false) {
                // An administrator's, a customer's or another list's: it stays, and one is enough.
                if ($ownTx) {
                    $this->db->rollBack();
                }

                return $notSent;
            }
            $stmt = $this->db->prepare(
                'INSERT INTO invitations
                     (tenant_id, email, role_id, ou_id, token_hash, status, invited_by, kind, annotations, chat_list_id, expires_at, created_at, updated_at)
                 VALUES (:tenant_id, :email, :role_id, NULL, :hash, :status, :invited_by, :kind, :annotations, :list, :expires_at, NOW(), NOW())
                 ON CONFLICT DO NOTHING RETURNING id'
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':email' => $email,
                ':role_id' => $roleId,
                ':hash' => PublicToken::hash($rawToken),
                ':status' => self::STATUS_PENDING,
                ':invited_by' => $inviterProfileId,
                ':kind' => self::KIND_CUSTOMER,
                ':annotations' => json_encode($annotations, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ':list' => $listId,
                ':expires_at' => gmdate('Y-m-d H:i:s', time() + $this->clampTtlDays($ttlDays) * 86400),
            ]);
            $id = $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($ownTx) {
                $this->db->commit();
            }

            return $id === false ? $notSent : ['result' => self::INVITE_CREATED, 'id' => (int) $id, 'token' => $rawToken];
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** The email of a list's invitation didn't go: nobody has its link, so it stands for nothing. */
    public function neverSent(int $invitationId, int $tenantId): void
    {
        $this->db->prepare(
            'UPDATE invitations SET status = :superseded, updated_at = NOW()
              WHERE id = :id AND tenant_id = :tenant_id AND status = :pending AND chat_list_id IS NOT NULL'
        )->execute([':superseded' => self::STATUS_SUPERSEDED, ':id' => $invitationId, ':tenant_id' => $tenantId, ':pending' => self::STATUS_PENDING]);
    }

    /**
     * What became of a link that doesn't work, for the person who holds it.
     *
     * Safe to say plainly: the token is 256 random bits that were mailed to one
     * address, so nobody finds one by trying. One that was never sent is
     * unknown, and says no more than that.
     *
     * @return self::LINK_*
     */
    public function whyNot(string $rawToken): string
    {
        // @tenant-guard-ignore: reached from the PUBLIC accept page like findLiveByToken(): the 256-bit token is the authority, and only what became of it comes out
        $stmt = $this->db->prepare('SELECT status, expires_at FROM invitations WHERE token_hash = :hash LIMIT 1');
        $stmt->execute([':hash' => PublicToken::hash($rawToken)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($rawToken === '' || $row === false) {
            return self::LINK_UNKNOWN;
        }

        return match ((string) $row['status']) {
            self::STATUS_ACCEPTED => self::LINK_USED,
            self::STATUS_SUPERSEDED => self::LINK_REPLACED,
            self::STATUS_REVOKED, self::STATUS_DECLINED => self::LINK_WITHDRAWN,
            self::STATUS_PENDING => (string) $row['expires_at'] <= gmdate('Y-m-d H:i:s') ? self::LINK_EXPIRED : self::LINK_CLOSED,
            default => self::LINK_UNKNOWN,
        };
    }

    /**
     * The invitations one customer sent here, newest first: only what they
     * typed and what became of it.
     *
     * @return list<array{id: int, email: string, status: string, expires_at: string, created_at: string}>
     */
    public function listSentBy(int $tenantId, int $inviterProfileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, email, status, expires_at, created_at FROM invitations
              WHERE tenant_id = :tenant_id AND invited_by = :inviter AND kind = :kind
              ORDER BY created_at DESC, id DESC
              LIMIT 200'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':inviter' => $inviterProfileId, ':kind' => self::KIND_CUSTOMER]);

        $now = gmdate('Y-m-d H:i:s');
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $status = (string) $row['status'];
            if ($status === self::STATUS_NOT_SENT) {
                // Indistinguishable from a sent one, to the person who sent it.
                $status = self::STATUS_PENDING;
            }
            if ($status === self::STATUS_DECLINED) {
                // Closed, without telling a customer that a colleague said no.
                $status = self::STATUS_REVOKED;
            }
            if ($status === self::STATUS_PENDING && (string) $row['expires_at'] <= $now) {
                $status = 'expired';
            }
            $items[] = [
                'id' => (int) $row['id'],
                'email' => (string) $row['email'],
                'status' => $status,
                'expires_at' => (string) $row['expires_at'],
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $items;
    }

    /** Withdraw a pending invitation, only when this customer sent it. */
    public function revokeSentBy(int $invitationId, int $tenantId, int $inviterProfileId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE invitations
                SET status = :revoked, revoked_at = NOW(), updated_at = NOW()
              WHERE id = :id AND tenant_id = :tenant_id AND invited_by = :inviter
                AND kind = :kind AND status IN (:pending, :not_sent)'
        );
        $stmt->execute([
            ':revoked' => self::STATUS_REVOKED,
            ':id' => $invitationId,
            ':tenant_id' => $tenantId,
            ':inviter' => $inviterProfileId,
            ':kind' => self::KIND_CUSTOMER,
            ':pending' => self::STATUS_PENDING,
            ':not_sent' => self::STATUS_NOT_SENT,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Re-issue an outstanding invitation: same recipient and role, a NEW token
     * and a fresh expiry, and the previous link dead.
     *
     * Deliberately not "send the same link again". A resend is normally
     * triggered because the first mail went astray, and a link that may already
     * be in an unknown inbox is exactly the one that should stop working.
     *
     * @return array{id: int, email: string, token: string}|null null when the
     *         invitation is not this tenant's, or is no longer pending.
     */
    public function resend(int $invitationId, int $tenantId, int $ttlDays = self::DEFAULT_TTL_DAYS): ?array
    {
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }

        try {
            $stmt = $this->db->prepare(
                // One from a plugin's list has its own limits and its own email (WHIT-1749).
                // One that makes an owner is only ever sent by the setup command (WHIT-2100).
                'SELECT id, email FROM invitations
                  WHERE id = :id AND tenant_id = :tenant_id AND status = :status AND chat_list_id IS NULL AND ownership IS NULL
                  LIMIT 1'
            );
            $stmt->execute([':id' => $invitationId, ':tenant_id' => $tenantId, ':status' => self::STATUS_PENDING]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row === false) {
                if ($ownTx) {
                    $this->db->commit();
                }

                return null;
            }

            $rawToken = PublicToken::make(self::TOKEN_BYTES);
            $update = $this->db->prepare(
                'UPDATE invitations
                    SET token_hash = :hash, expires_at = :expires_at, link_shown = FALSE, updated_at = NOW()
                  WHERE id = :id AND tenant_id = :tenant_id AND status = :status'
            );
            $update->execute([
                ':hash' => PublicToken::hash($rawToken),
                ':expires_at' => gmdate('Y-m-d H:i:s', time() + $this->clampTtlDays($ttlDays) * 86400),
                ':id' => $invitationId,
                ':tenant_id' => $tenantId,
                ':status' => self::STATUS_PENDING,
            ]);

            if ($update->rowCount() === 0) {
                // Lost a race with a concurrent revoke/accept.
                if ($ownTx) {
                    $this->db->rollBack();
                }

                return null;
            }

            if ($ownTx) {
                $this->db->commit();
            }

            return ['id' => $invitationId, 'email' => (string) $row['email'], 'token' => $rawToken];
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * A staff invitation still open here (expired ones too), for sending it
     * again or correcting its address; null for any other, such as one that
     * makes an owner (WHIT-2100).
     *
     * @return array{email: string, role_id: int, ou_id: int|null, name: string|null}|null
     */
    public function openStaffInvitation(int $invitationId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT email, role_id, ou_id, annotations FROM invitations
              WHERE id = :id AND tenant_id = :tenant_id AND status = :status AND kind = :kind AND chat_list_id IS NULL AND ownership IS NULL
              LIMIT 1'
        );
        $stmt->execute([':id' => $invitationId, ':tenant_id' => $tenantId, ':status' => self::STATUS_PENDING, ':kind' => self::KIND_MEMBER]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $name = $this->decodeAnnotations($row['annotations'] ?? null)[self::INVITEE_NAME] ?? null;

        return [
            'email' => (string) $row['email'],
            'role_id' => (int) $row['role_id'],
            'ou_id' => $row['ou_id'] !== null ? (int) $row['ou_id'] : null,
            'name' => is_string($name) ? $name : null,
        ];
    }

    /**
     * Withdraw an outstanding invitation. The token stops working immediately.
     *
     * @return bool False when the invitation is not this tenant's, or was
     *         already accepted/revoked — a cross-tenant revoke touches no rows.
     */
    public function revoke(int $invitationId, int $tenantId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE invitations
                SET status = :revoked, revoked_at = NOW(), updated_at = NOW()
              WHERE id = :id AND tenant_id = :tenant_id AND status = :pending'
        );
        $stmt->execute([
            ':revoked' => self::STATUS_REVOKED,
            ':id' => $invitationId,
            ':tenant_id' => $tenantId,
            ':pending' => self::STATUS_PENDING,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Withdraw what still waits here for this person, at any of their confirmed
     * addresses: somebody taken out of a workspace doesn't come back with a link
     * sent before. Inviting them again is a new decision.
     */
    public function revokeWaitingFor(int $profileId, int $tenantId): int
    {
        $stmt = $this->db->prepare(
            'UPDATE invitations
                SET status = :revoked, revoked_at = NOW(), updated_at = NOW()
              WHERE tenant_id = :tenant_id AND status IN (:pending, :not_sent)
                AND LOWER(email) IN (SELECT LOWER(pe.email) FROM profile_emails pe WHERE pe.profile_id = :profile_id AND pe.verified = TRUE)'
        );
        $stmt->execute([
            ':revoked' => self::STATUS_REVOKED,
            ':tenant_id' => $tenantId,
            ':pending' => self::STATUS_PENDING,
            ':not_sent' => self::STATUS_NOT_SENT,
            ':profile_id' => $profileId,
        ]);

        return $stmt->rowCount();
    }

    /**
     * The invitations a tenant administrator can see, newest first.
     *
     * Carries NO profile id and no account-existence flag: a tenant
     * administrator can type any address into the invite form, so echoing back
     * whether it already has an account would make this list an enumeration
     * oracle over the whole platform. A `pending` row past its expiry is
     * reported as `expired` here rather than in every caller.
     *
     * @return list<array{id: int, email: string, role_id: int, role_name: string, ou_id: int|null,
     *                    status: string, expires_at: string, created_at: string, invited_by: int|null, kind: string, makes_owner: bool}>
     */
    public function listForTenant(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT i.id, i.email, i.role_id, i.ou_id, i.status, i.expires_at, i.created_at, i.invited_by,
                    i.kind, i.ownership, r.name AS role_name
               FROM invitations i
               LEFT JOIN roles r ON r.id = i.role_id AND (r.tenant_id IS NULL OR r.tenant_id = i.tenant_id)
              WHERE i.tenant_id = :tenant_id AND i.status <> :not_sent'
            // An invited private person is an email address and a role (WHIT-1735).
            . (\Whity\Core\Privacy\PrivatePeople::areLeftOut() ? ' AND r.private_set_by IS NULL' : '') . '
              ORDER BY i.created_at DESC, i.id DESC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':not_sent' => self::STATUS_NOT_SENT]);

        $now = gmdate('Y-m-d H:i:s');
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $status = (string) $row['status'];
            $expiresAt = (string) $row['expires_at'];
            if ($status === self::STATUS_PENDING && $expiresAt <= $now) {
                $status = 'expired';
            }

            $items[] = [
                'id' => (int) $row['id'],
                'email' => (string) $row['email'],
                'role_id' => (int) $row['role_id'],
                'role_name' => (string) ($row['role_name'] ?? ''),
                'ou_id' => $row['ou_id'] !== null ? (int) $row['ou_id'] : null,
                'status' => $status,
                'expires_at' => $expiresAt,
                'created_at' => (string) $row['created_at'],
                'invited_by' => $row['invited_by'] !== null ? (int) $row['invited_by'] : null,
                // `customer` when a customer invited a colleague (#1872).
                'kind' => (string) ($row['kind'] ?? self::KIND_MEMBER),
                // Sent from the server's setup command: it can be cancelled here, not sent again.
                'makes_owner' => ($row['ownership'] ?? null) !== null,
            ];
        }

        return $items;
    }

    /**
     * What to call the person until they say: the invited contact's name
     * (WHIT-1534), the name a plugin's list gave (WHIT-1749), or the one the
     * inviter typed. Null when nobody named them.
     *
     * @param array<string, mixed> $invitation
     */
    private function suggestedName(array $invitation): ?string
    {
        $notes = $this->decodeAnnotations($invitation['annotations'] ?? null);
        if (($invitation['kind'] ?? self::KIND_MEMBER) !== self::KIND_CUSTOMER) {
            return is_string($notes[self::INVITEE_NAME] ?? null) ? $notes[self::INVITEE_NAME] : null;
        }

        return ($invitation['contact_id'] ?? null) !== null
            ? $this->contactName((int) $invitation['tenant_id'], (int) $invitation['contact_id'])
            : self::nameOnList($invitation, $notes);
    }

    /** WHIT-1534: the name on the invited contact in this workspace, or null. */
    private function contactName(int $tenantId, int $contactId): ?string
    {
        $stmt = $this->db->prepare('SELECT name FROM contacts WHERE tenant_id = ? AND id = ?');
        $stmt->execute([$tenantId, $contactId]);
        $name = trim((string) ($stmt->fetchColumn() ?: ''));

        return $name === '' ? null : $name;
    }

    /**
     * What the invitee is shown before they accept, without consuming anything.
     *
     * `requires_password` is the one fact this reveals that the administrator's
     * list does not: whether the address already has an account. That is safe
     * HERE and only here — the caller holds a valid single-use token, which is
     * the same proof of mailbox control a password-reset link demands.
     *
     * @return array{tenant_id: int, tenant_name: string, tenant_names: array<string, string>, email: string, requires_password: bool, profile_id: int|null, invitee_id: int|null, existing_account: bool, suggested_name: string|null, inviter_name: string|null, role_name: string|null, customer_account: bool, customer_area_path: string|null, for_chats: bool, makes_owner: bool}|null
     *         null for an unknown, expired, revoked, superseded or already-used
     *         token; {@see self::whyNot()} says which.
     */
    public function preview(string $rawToken): ?array
    {
        $row = $this->findLiveByToken($rawToken);
        if ($row === null
            || !$this->inviterMayStillGive($row)
            || !$this->ownershipStillOpen($row)
            || $this->switchedOff($row) !== null
            || ($row['chat_list_id'] !== null && !$this->customerLinkWorks($row))
        ) {
            return null;
        }

        $profileId = $this->profileIdForEmail((string) $row['email']);
        $needsPassword = $this->needsPassword($row, $profileId);

        return [
            'tenant_id' => (int) $row['tenant_id'],
            'tenant_name' => (string) ($row['tenant_name'] ?? ''),
            // The same name in each language the workspace gave, for the page's reader.
            'tenant_names' => (new WorkspaceName($this->db))->all((int) $row['tenant_id']),
            'email' => (string) $row['email'],
            'requires_password' => $needsPassword,
            // WHIT-1980: what they may be called, for the name field; theirs to change.
            // The name they go by in another workspace comes before this inviter's
            // word, which would otherwise replace it there too.
            'profile_id' => $profileId,
            // Whoever has shown they hold the address: one an administrator typed
            // is not enough, not even for that administrator's own workspace.
            'invitee_id' => $this->profiles->provenOwner((string) $row['email']),
            // Said only to somebody the link was emailed to.
            'existing_account' => $profileId !== null && !$this->linkWasShown($row),
            'suggested_name' => $needsPassword
                ? ($profileId !== null ? (new ChosenName($this->db))->real($profileId) : null) ?? $this->suggestedName($row)
                : null,
            // TplAuthInvite: who invited you, to what, as which role.
            'inviter_name' => isset($row['inviter_name']) && $row['inviter_name'] !== '' ? (string) $row['inviter_name'] : null,
            'role_name' => isset($row['role_name']) ? (string) $row['role_name'] : null,
            // WHIT-1428: an invitation to a customer's account, from a contact.
            // WHIT-1749: or from a plugin's list.
            'customer_account' => ($isAccount = ($row['kind'] ?? self::KIND_MEMBER) === self::KIND_CUSTOMER && (($row['contact_id'] ?? null) !== null || ($row['chat_list_id'] ?? null) !== null)),
            // Where the new customer lands: their account's Home.
            'customer_area_path' => $isAccount && is_string($row['tenant_slug'] ?? null) && $row['tenant_slug'] !== '' ? '/@' . $row['tenant_slug'] . '/home' : null,
            // WHIT-1749: from a plugin's list for private chats, so the page speaks of messages.
            'for_chats' => $row['chat_list_id'] !== null,
            'makes_owner' => ($row['ownership'] ?? null) !== null,
        ];
    }

    /**
     * Consume an invitation token: resolve the address to a profile (creating
     * one only when there is none) and grant the membership it carries.
     *
     * @param string|null $passwordHash An ALREADY-HASHED password, used only
     *        when the address has no profile yet. The service never sees a
     *        plaintext password and never rewrites an existing credential.
     * @param string|null $language The language the invitee accepted in, kept
     *        for the account this makes; an existing account keeps its own.
     * @param string|null $name What the person says they are called, already
     *        cleaned ({@see ChosenName::clean()}); only for an account this link
     *        makes or gives its password.
     * @return array{result: string, tenant_id: int|null, profile_id: int|null, enter_as?: string, password_kept?: true}
     *         `enter_as` is the address of an account this very link has just
     *         made, when the link was emailed: the one case where whoever holds
     *         it may be signed in without a sign-in page (WHIT-1980).
     *         `password_required` leaves the invitation untouched so the
     *         invitee can simply try again; every other non-success outcome is
     *         reported as `invalid`.
     */
    public function accept(string $rawToken, ?string $passwordHash, ?string $language = null, ?string $name = null): array
    {
        return $this->consume(fn (): ?array => $this->findLiveByToken($rawToken), $passwordHash, null, $language, $name);
    }

    /**
     * Start a new account in the language its person was invited in. Without it
     * the account has none, and what the server words for them (a card on their
     * Home, an email) is in the default language until they choose one.
     * A language they already chose, or one that is not on offer, changes nothing.
     */
    public function startLanguage(int $profileId, ?string $code): void
    {
        (new StartLanguage($this->db))->set($profileId, $code);
    }

    /**
     * Accept an invitation as the signed-in person it was sent to (WHIT-1365).
     *
     * The proof here is the same one the emailed link stands for: the address
     * is one this account has CONFIRMED. Everything after that is
     * {@see self::accept()}'s own path, so a suspension, the staff limit and
     * the rules on customers' invitations hold exactly as they do for the link.
     *
     * @return array{result: string, tenant_id: int|null, profile_id: int|null}
     */
    public function acceptAsPerson(int $invitationId, int $profileId): array
    {
        return $this->consume(fn (): ?array => $this->findLiveForPerson($invitationId, $profileId), null, $profileId);
    }

    /**
     * @param \Closure(): (array<string, mixed>|null) $find The live invitation, read inside the transaction.
     * @param int|null $onlyProfileId When set, the invitation is only ever accepted for this person.
     * @return array{result: string, tenant_id: int|null, profile_id: int|null, enter_as?: string, password_kept?: true}
     */
    private function consume(\Closure $find, ?string $passwordHash, ?int $onlyProfileId, ?string $language = null, ?string $name = null): array
    {
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }

        try {
            $invitation = $find();
            // Two clicks at once: the second waits here for the first, and then
            // finds the link used, before anything is made for it (WHIT-1980).
            if ($invitation === null || !$this->holdLive((int) $invitation['id'], (int) $invitation['tenant_id']) || !$this->inviterMayStillGive($invitation)) {
                return $this->finish($ownTx, ['result' => self::ACCEPT_INVALID, 'tenant_id' => null, 'profile_id' => null]);
            }

            $tenantId = (int) $invitation['tenant_id'];
            $makesOwner = ($invitation['ownership'] ?? null) !== null;
            if ($makesOwner) {
                // Nobody else becomes its first owner while this one is decided.
                $this->ownership?->owners()->lockWorkspace($tenantId);
                if (!$this->ownershipStillOpen($invitation)) {
                    return $this->finish($ownTx, ['result' => self::ACCEPT_INVALID, 'tenant_id' => null, 'profile_id' => null]);
                }
            }
            $email = (string) $invitation['email'];
            $profileId = $this->profileIdForEmail($email);
            if ($onlyProfileId !== null && ($profileId !== $onlyProfileId || $this->profiles->provenOwner($email, $tenantId) !== $onlyProfileId)) {
                return $this->finish($ownTx, ['result' => self::ACCEPT_INVALID, 'tenant_id' => null, 'profile_id' => null]);
            }
            if ($makesOwner && $profileId !== null && $this->ownership?->owners()->lockAccount($profileId) !== true) {
                // Nobody could sign in as this owner, and the workspace would
                // count as having one. Nothing has been written: the link works
                // again once the account is switched on.
                return $this->finish($ownTx, ['result' => self::ACCEPT_ACCOUNT_OFF, 'tenant_id' => $tenantId, 'profile_id' => $profileId]);
            }
            $isCustomer = ($invitation['kind'] ?? self::KIND_MEMBER) === self::KIND_CUSTOMER;
            // WHIT-1428: staff invited this contact to their account. Staff
            // decided, so the rules for customers inviting colleagues (#1872)
            // and an earlier turned-away sign-up don't apply.
            $contactId = isset($invitation['contact_id']) ? (int) $invitation['contact_id'] : null;
            $byStaff = $isCustomer && $contactId !== null;

            if ($profileId === null && $isCustomer && !$byStaff && ($this->wasTurnedAway($tenantId, $email) || !$this->customerLinkWorks($invitation))) {
                // Refused before an account is made that nobody asked for (WHIT-1749).
                return $this->finish($ownTx, ['result' => self::ACCEPT_INVALID, 'tenant_id' => null, 'profile_id' => null]);
            }

            $newPassword = $onlyProfileId === null && $profileId !== null && $this->needsPassword($invitation, $profileId);
            if (($profileId === null || $newPassword) && ($passwordHash === null || $passwordHash === '')) {
                // Nothing has been written yet, so the invitation survives and
                // the invitee can retry with a password.
                return $this->finish($ownTx, [
                    'result' => self::ACCEPT_PASSWORD_REQUIRED,
                    'tenant_id' => $tenantId,
                    'profile_id' => null,
                ]);
            }

            $made = false;
            if ($profileId === null) {
                try {
                    // WHIT-1534: an invited contact's new account carries the
                    // contact's name, not the part of their address before the @.
                    // WHIT-1749: somebody on a list, the name the plugin gave.
                    $profileId = $this->profiles->findOrCreate($email, (string) $passwordHash, $this->suggestedName($invitation), $this->linkWasShown($invitation) ? $tenantId : null, $this->linkWasShown($invitation) ? null : ProfileProvisioner::SHOWN_BY_LINK);
                    $made = $this->hasPassword($profileId, (string) $passwordHash);
                    if ($made) {
                        $this->startLanguage($profileId, $language);
                        $given = $name ?? ChosenName::clean($this->suggestedName($invitation));
                        if ($given !== null) {
                            (new ChosenName($this->db))->set($profileId, $given, $name !== null ? ChosenName::BY_PERSON : ChosenName::BY_INVITER);
                        }
                    }
                } catch (UnconfirmedEmailClaimException) {
                    // #2245: the address is another account's unconfirmed sign-in
                    // address. Nothing was written; the invitation stays as it is.
                    return $this->finish($ownTx, ['result' => self::ACCEPT_INVALID, 'tenant_id' => null, 'profile_id' => null]);
                }
            }

            if ($onlyProfileId === null && !$this->linkWasShown($invitation)) {
                $this->profiles->addressShown($profileId, $email, ProfileProvisioner::SHOWN_BY_LINK);
            }
            if ($newPassword) {
                // Somebody else typed this account, and what they could sign in
                // with has just ended: the person chooses their own password.
                (new AuthMethod($this->db))->setPasswordHash($profileId, (string) $passwordHash);
                if ($name !== null) {
                    (new ChosenName($this->db))->set($profileId, $name, ChosenName::BY_PERSON);
                }
            }

            $statuses = $this->membershipStatuses($profileId, $tenantId);

            // Set by whichever branch actually grants access, and dispatched
            // only after the transaction commits (#889).
            $granted = null;

            if ($statuses['active'] && !($makesOwner && $statuses['suspended'])) {
                // Already here — burn the invitation so the link cannot be
                // replayed, but add nothing.
                $outcome = self::ACCEPT_ALREADY_MEMBER;
            } elseif ($isCustomer && (
                $statuses['invited']
                || (!$byStaff && $this->wasTurnedAway($tenantId, $email))
                || !$byStaff && !$this->customerLinkWorks($invitation)
            )) {
                // A customer's invitation never completes a membership an admin
                // staged, never lets in somebody the workspace's sign-up turned
                // away, and stops working once customer invites are off or the
                // inviter can no longer invite (#1872). The link stays as it is.
                return $this->finish($ownTx, ['result' => self::ACCEPT_INVALID, 'tenant_id' => null, 'profile_id' => null]);
            } elseif ($statuses['suspended']) {
                // A suspension is an administrator's decision; an invitation
                // is not a way around it. The invitation stays live so it can
                // be used if the suspension is lifted.
                return $this->finish($ownTx, [
                    'result' => self::ACCEPT_SUSPENDED,
                    'tenant_id' => $tenantId,
                    'profile_id' => $profileId,
                ]);
            } elseif ($statuses['invited']) {
                // Completing a membership somebody already staged through
                // POST /api/users is precisely what accepting means.
                $this->db->prepare(
                    'UPDATE memberships
                        SET status = :active
                      WHERE profile_id = :profile_id AND tenant_id = :tenant_id AND status = :invited'
                )->execute([
                    ':active' => MembershipRepository::STATUS_ACTIVE,
                    ':profile_id' => $profileId,
                    ':tenant_id' => $tenantId,
                    ':invited' => MembershipRepository::STATUS_INVITED,
                ]);
                // The row existed already, so THIS is the moment access begins —
                // a staged `invited` row grants nothing. The trail records the
                // completion, not the staging (#889).
                $granted = $this->membershipGrantPayload($profileId, $tenantId);
                $outcome = self::ACCEPT_JOINED;
            } else {
                // #2663: lock the tenant row and enforce `members.max` when accepting
                // a staff invitation. Burn the invitation row first (inside this
                // transaction) so a legitimately reserved invitation does not count
                // against itself; roll back if the workspace is still over its cap.
                if (!$isCustomer && $this->seats !== null) {
                    $this->seats->lockTenant($tenantId);
                    $preBurn = $this->db->prepare(
                        'UPDATE invitations
                            SET status = :accepted, accepted_at = NOW(), updated_at = NOW()
                          WHERE id = :id AND tenant_id = :tenant_id AND status = :pending'
                    );
                    $preBurn->execute([
                        ':accepted' => self::STATUS_ACCEPTED,
                        ':id' => (int) $invitation['id'],
                        ':tenant_id' => $tenantId,
                        ':pending' => self::STATUS_PENDING,
                    ]);
                    if ($preBurn->rowCount() === 0) {
                        if ($ownTx && $this->db->inTransaction()) {
                            $this->db->rollBack();
                        }

                        return ['result' => self::ACCEPT_INVALID, 'tenant_id' => null, 'profile_id' => null];
                    }
                    $alreadyBurned = true;
                    if (!$this->seats->decide($tenantId, $profileId)->allowed) {
                        if ($ownTx && $this->db->inTransaction()) {
                            $this->db->rollBack();
                        }

                        return ['result' => self::ACCEPT_SEAT_LIMIT, 'tenant_id' => $tenantId, 'profile_id' => $profileId];
                    }
                }

                // A customer's invitation makes a customer, never staff (#1872).
                $this->db->prepare(
                    'INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, kind, created_at)
                     VALUES (:profile_id, :tenant_id, :role_id, :ou_id, :status, :kind, NOW())'
                )->execute([
                    ':profile_id' => $profileId,
                    ':tenant_id' => $tenantId,
                    ':role_id' => (int) $invitation['role_id'],
                    ':ou_id' => $isCustomer || $invitation['ou_id'] === null ? null : (int) $invitation['ou_id'],
                    ':status' => MembershipRepository::STATUS_ACTIVE,
                    ':kind' => $isCustomer ? self::KIND_CUSTOMER : self::KIND_MEMBER,
                ]);
                $granted = $this->membershipGrantPayload($profileId, $tenantId);
                $outcome = self::ACCEPT_JOINED;
            }

            // Single use. The status guard is what makes a concurrent second
            // accept a safe no-op rather than a second membership.
            if (!($alreadyBurned ?? false)) {
                $burn = $this->db->prepare(
                    'UPDATE invitations
                        SET status = :accepted, accepted_at = NOW(), updated_at = NOW()
                      WHERE id = :id AND tenant_id = :tenant_id AND status = :pending'
                );
                $burn->execute([
                    ':accepted' => self::STATUS_ACCEPTED,
                    ':id' => (int) $invitation['id'],
                    ':tenant_id' => $tenantId,
                    ':pending' => self::STATUS_PENDING,
                ]);

                if ($burn->rowCount() === 0) {
                    if ($ownTx && $this->db->inTransaction()) {
                        $this->db->rollBack();
                    }

                    return ['result' => self::ACCEPT_INVALID, 'tenant_id' => null, 'profile_id' => null];
                }
            }

            if ($makesOwner) {
                $this->ownership?->takeFirst($tenantId, $profileId, (int) $invitation['role_id']);
                if ($granted !== null) {
                    // A place kept for them may have had another role until now.
                    $granted = $this->membershipGrantPayload($profileId, $tenantId);
                }
            }

            // WHIT-1428: the contact the invitation named is now this person,
            // so their bookings and bills show in their account at once. Never
            // over a contact already linked to someone else, never to somebody
            // on the staff, and not while a changed address waits for a colleague
            // or once the contact has another address than the one invited.
            if ($byStaff && (new \Whity\Core\Contacts\ContactLinks($this->db))->mayLinkByAddress($tenantId, $profileId)) {
                $this->db->prepare(
                    'UPDATE contacts SET profile_id = :profile_id, updated_at = NOW()
                      WHERE id = :id AND tenant_id = :tenant_id AND (profile_id IS NULL OR profile_id = :same)
                        AND link_waits_since IS NULL AND LOWER(email) = LOWER(:email)'
                )->execute([':profile_id' => $profileId, ':id' => $contactId, ':tenant_id' => $tenantId, ':same' => $profileId, ':email' => (string) $invitation['email']]);
            }

            $result = $this->finish($ownTx, [
                'result' => $outcome,
                'tenant_id' => $tenantId,
                'profile_id' => $profileId,
            ] + ($made && !$this->linkWasShown($invitation) ? ['enter_as' => $email] : [])
                // The page asked for a password, and meanwhile the account got one elsewhere.
                + (!$made && !$newPassword && (string) $passwordHash !== '' && !$this->hasPassword($profileId, '') ? ['password_kept' => true] : []));

            // AFTER the commit, never inside it. An audit row is a claim that
            // something happened; dispatched from inside a transaction that can
            // still roll back — the burn-guard below returns ACCEPT_INVALID on a
            // concurrent double-accept — the trail would assert a grant the
            // database then discarded, and an append-only trail has no way to
            // take it back.
            if ($makesOwner) {
                $this->ownership?->announceFirst($tenantId, $profileId, (int) $invitation['id']);
            }
            if ($granted !== null) {
                if ($isCustomer) {
                    $granted['kind'] = self::KIND_CUSTOMER;
                    $granted['invited_by'] = $invitation['invited_by'] !== null ? (int) $invitation['invited_by'] : null;
                }
                $this->announce('user.membership.added', $granted);
                if ($isCustomer) {
                    // The same event a sign-up raises, so a plugin hears of every
                    // customer joining in one place; `via` says how, and the
                    // inviter and annotations let it bind the newcomer (#1872).
                    // Told inside the workspace: the link is opened with no session,
                    // and a plugin that notes who joined asks core for more
                    // (WHIT-1749).
                    InWorkspace::run($tenantId, fn () => $this->announce('membership.customer_joined', [
                        'tenant_id' => $tenantId,
                        'profile_id' => $profileId,
                        'membership_id' => $granted['membership_id'],
                        'role_id' => $granted['role_id'],
                        'role_name' => $granted['role_name'],
                        'via' => 'invitation',
                        'approved_by' => null,
                        'invitation_id' => (int) $invitation['id'],
                        'invited_by' => $granted['invited_by'],
                        'annotations' => $this->decodeAnnotations($invitation['annotations'] ?? null),
                    ]));
                }
            }

            return $result;
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * The link of this invitation was handed to the inviter instead of emailed,
     * so opening it says nothing about who holds the address.
     */
    public function markLinkShown(int $tenantId, string $rawToken): void
    {
        $this->db->prepare('UPDATE invitations SET link_shown = TRUE WHERE token_hash = :hash AND tenant_id = :tenant_id')
            ->execute([':hash' => PublicToken::hash($rawToken), ':tenant_id' => $tenantId]);
    }

    /** @param array<string, mixed> $invitation */
    private function linkWasShown(array $invitation): bool
    {
        return \Whity\Core\Db\DbBool::of($invitation['link_shown'] ?? false);
    }

    /**
     * Whether whoever opens the emailed link chooses a password: somebody new, or
     * somebody whose account another workspace's administrator made for an
     * address its owner has not shown they hold until now.
     *
     * @param array<string, mixed> $invitation
     */
    private function needsPassword(array $invitation, ?int $profileId): bool
    {
        if ($profileId === null) {
            return true;
        }

        return !$this->linkWasShown($invitation)
            && $this->profiles->provenOwner((string) $invitation['email']) === null;
    }

    // ── internals ────────────────────────────────────────────────────────────

    /**
     * Whether an invitation into visit records (WHIT-1780) could be sent today:
     * the role still opens them, the inviter confirmed it's them or reads them
     * too, and still has every right it took. Also for a role that came to open
     * them after the invitation was sent. Any other invitation is untouched.
     *
     * @param array<string, mixed> $invitation
     */
    private function inviterMayStillGive(array $invitation): bool
    {
        // Nobody here invited the first owner: whoever runs the server did (WHIT-2100).
        if (($invitation['ownership'] ?? null) === self::OWNERSHIP_FIRST) {
            return true;
        }
        $confirmed = ($invitation['kind'] ?? self::KIND_MEMBER) !== self::KIND_CUSTOMER
            && ($this->decodeAnnotations($invitation['annotations'] ?? null)[self::CONFIRMED] ?? false) === true;
        if ($this->roles === null) {
            return !$confirmed;
        }
        $tenantId = (int) $invitation['tenant_id'];
        $roleId = (int) $invitation['role_id'];
        $ouId = isset($invitation['ou_id']) ? (int) $invitation['ou_id'] : null;
        $roleOpens = array_intersect(RoleGrantGuard::GIVEN_ON_PURPOSE, $this->roles->getEffectivePermissionsForRole($roleId, $tenantId)) !== [];
        $ouOpens = $ouId !== null && array_intersect(RoleGrantGuard::GIVEN_ON_PURPOSE, $this->roles->getEffectivePermissionsForOu($ouId, $tenantId)) !== [];
        if (!$roleOpens && !$ouOpens) {
            return !$confirmed;
        }
        $inviter = isset($invitation['invited_by']) ? (int) $invitation['invited_by'] : null;
        if ($inviter === null || ($confirmed && !$roleOpens) || !$this->isActiveAccount($inviter)
            || !$this->roles->hasPermissionForProfile($inviter, CorePermissions::USERS_WRITE, $tenantId)) {
            return false;
        }
        $guard = new RoleGrantGuard($this->roles);

        return ($confirmed ? $guard->afterConfirming() : $guard)->roleNotHeld($inviter, $tenantId, $roleId) === []
            && ($ouId === null || $guard->ouNotHeld($inviter, $tenantId, $ouId) === []);
    }

    private function isActiveAccount(int $profileId): bool
    {
        $stmt = $this->db->prepare('SELECT status FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);

        return $stmt->fetchColumn() === 'active';
    }

    /** @return array<string, mixed> */
    private function decodeAnnotations(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Whether this account carries exactly the hash this request made. Every hash
     * has its own salt, so it is true only of the account just made here, and not
     * of one another workspace's invitation made for the same address meanwhile.
     */
    private function hasPassword(int $profileId, string $hash): bool
    {
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare('SELECT password_hash FROM profiles WHERE id = ?');
        $stmt->execute([$profileId]);

        return hash_equals($hash, (string) $stmt->fetchColumn());
    }

    /**
     * Take the row lock on a live invitation. False when somebody else used it
     * while we waited. The status stays as it is: a refusal further on leaves
     * the invitation standing.
     */
    private function holdLive(int $invitationId, int $tenantId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE invitations SET updated_at = updated_at WHERE id = :id AND tenant_id = :tenant_id AND status = :pending'
        );
        $stmt->execute([':id' => $invitationId, ':tenant_id' => $tenantId, ':pending' => self::STATUS_PENDING]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Commit (when we opened the transaction) and hand the outcome back.
     *
     * @param array{result: string, tenant_id: int|null, profile_id: int|null, enter_as?: string, password_kept?: true} $outcome
     * @return array{result: string, tenant_id: int|null, profile_id: int|null, enter_as?: string, password_kept?: true}
     */
    private function finish(bool $ownTx, array $outcome): array
    {
        if ($ownTx && $this->db->inTransaction()) {
            $this->db->commit();
        }

        return $outcome;
    }

    /**
     * The live invitation a raw token names, with its tenant's display name.
     *
     * The lookup is an indexed equality on the sha256 digest under
     * `UNIQUE(token_hash)` — the same shape as {@see PasswordResetService::confirm()},
     * so the raw token is never compared in PHP.
     *
     * @return array<string, mixed>|null
     */
    private function findLiveByToken(string $rawToken): ?array
    {
        if ($rawToken === '') {
            return null;
        }

        // Reached from the PUBLIC accept endpoint, which has no tenant context by construction — the 256-bit single-use token is the authority, and the row's own tenant_id is what the membership is then created in
        $stmt = $this->db->prepare(
            'SELECT i.id, i.tenant_id, i.email, i.role_id, i.ou_id, i.kind, i.annotations, i.invited_by, i.contact_id, i.chat_list_id, i.link_shown, i.ownership,
                    t.name AS tenant_name, t.slug AS tenant_slug,
                    p.display_name AS inviter_name, r.name AS role_name
               FROM invitations i
               LEFT JOIN tenants t ON t.id = i.tenant_id
               LEFT JOIN profiles p ON p.id = i.invited_by
               LEFT JOIN roles r ON r.id = i.role_id AND (r.tenant_id IS NULL OR r.tenant_id = i.tenant_id)
              WHERE i.token_hash = :hash AND i.status = :pending AND i.expires_at > :now
                AND ' . \Whity\Core\Tenant\WorkspaceLifecycle::open('i.tenant_id') . '
              LIMIT 1'
        );
        $stmt->execute([
            ':hash' => PublicToken::hash($rawToken),
            ':pending' => self::STATUS_PENDING,
            ':now' => gmdate('Y-m-d H:i:s'),
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /**
     * The invitations waiting for a signed-in person, in any workspace, newest
     * first (WHIT-1365).
     *
     * Only for addresses this account has CONFIRMED: an address somebody merely
     * added to their account is a claim (#2245), and showing what was sent to it
     * would tell them about another person's invitations. An invitation that
     * accepting would refuse anyway is left out, as is one for a workspace they
     * are already in. The System workspace's, and one that makes an owner, are
     * only ever accepted from the emailed link.
     *
     * @return list<array{id: int, tenant_id: int, workspace_name: string, email: string, role_name: ?string,
     *     inviter_name: ?string, kind: string, expires_at: string, created_at: string}>
     */
    public function waitingFor(int $profileId): array
    {
        $out = [];
        foreach ($this->confirmedAddresses($profileId) as $address) {
            // The person's OWN invitations across workspaces, found only by an address their account has confirmed (WHIT-1365)
            $stmt = $this->db->prepare(
                'SELECT i.id, i.tenant_id, i.email, i.role_id, i.ou_id, i.kind, i.annotations, i.contact_id, i.chat_list_id, i.invited_by, i.expires_at, i.created_at,
                        t.name AS tenant_name, p.display_name AS inviter_name, r.name AS role_name
                   FROM invitations i
                   JOIN tenants t ON t.id = i.tenant_id
                   LEFT JOIN profiles p ON p.id = i.invited_by
                   LEFT JOIN roles r ON r.id = i.role_id AND (r.tenant_id IS NULL OR r.tenant_id = i.tenant_id)
                  WHERE LOWER(i.email) = :email AND i.status = :pending AND i.expires_at > :now AND i.tenant_id <> 0 AND i.ownership IS NULL
                    AND ' . \Whity\Core\Tenant\WorkspaceLifecycle::open('i.tenant_id') . '
                  ORDER BY i.created_at DESC, i.id DESC
                  LIMIT 50'
            );
            $stmt->execute([
                ':email' => EmailAddress::normalise($address),
                ':pending' => self::STATUS_PENDING,
                ':now' => gmdate('Y-m-d H:i:s'),
            ]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!$this->couldAccept($row, $profileId)) {
                    continue;
                }
                $out[(int) $row['id']] = [
                    'id' => (int) $row['id'],
                    'tenant_id' => (int) $row['tenant_id'],
                    'workspace_name' => (string) $row['tenant_name'],
                    'email' => (string) $row['email'],
                    'role_name' => $row['role_name'] !== null ? (string) $row['role_name'] : null,
                    'inviter_name' => $row['inviter_name'] !== null && $row['inviter_name'] !== '' ? (string) $row['inviter_name'] : null,
                    'kind' => (string) $row['kind'] === self::KIND_CUSTOMER ? self::KIND_CUSTOMER : self::KIND_MEMBER,
                    'expires_at' => (string) $row['expires_at'],
                    'created_at' => (string) $row['created_at'],
                ];
            }
        }
        krsort($out);

        return array_values($out);
    }

    /**
     * The invited person says no. The emailed link stops working too, and the
     * workspace's list shows it as declined; they can be invited again.
     *
     * @return int|null The workspace it was for; null when there is no such
     *         invitation waiting for this person.
     */
    public function declineAsPerson(int $invitationId, int $profileId): ?int
    {
        $invitation = $this->findLiveForPerson($invitationId, $profileId);
        if ($invitation === null) {
            return null;
        }
        $tenantId = (int) $invitation['tenant_id'];
        $stmt = $this->db->prepare(
            'UPDATE invitations SET status = :declined, updated_at = NOW()
              WHERE id = :id AND tenant_id = :tenant_id AND status = :pending'
        );
        $stmt->execute([
            ':declined' => self::STATUS_DECLINED,
            ':id' => $invitationId,
            ':tenant_id' => $tenantId,
            ':pending' => self::STATUS_PENDING,
        ]);

        return $stmt->rowCount() > 0 ? $tenantId : null;
    }

    /**
     * A live invitation, only when it was sent to an address this person has
     * confirmed. Anybody else gets null, the same as for one that never existed.
     *
     * @return array<string, mixed>|null
     */
    private function findLiveForPerson(int $invitationId, int $profileId): ?array
    {
        // The person's OWN invitation from any workspace; returned only when its address is one their account has confirmed (WHIT-1365)
        $stmt = $this->db->prepare(
            'SELECT i.id, i.tenant_id, i.email, i.role_id, i.ou_id, i.kind, i.annotations, i.invited_by, i.contact_id, i.chat_list_id, i.link_shown, i.ownership
               FROM invitations i
              WHERE i.id = :id AND i.status = :pending AND i.expires_at > :now AND i.tenant_id <> 0 AND i.ownership IS NULL
                AND ' . \Whity\Core\Tenant\WorkspaceLifecycle::open('i.tenant_id') . '
              LIMIT 1'
        );
        $stmt->execute([':id' => $invitationId, ':pending' => self::STATUS_PENDING, ':now' => gmdate('Y-m-d H:i:s')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false && $this->profiles->provenOwner((string) $row['email'], (int) $row['tenant_id']) === $profileId ? $row : null;
    }

    /** @return list<string> The addresses this person has shown they hold. */
    private function confirmedAddresses(int $profileId): array
    {
        $stmt = $this->db->prepare('SELECT email FROM profile_emails WHERE profile_id = :p ORDER BY id');
        $stmt->execute([':p' => $profileId]);
        $confirmed = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            if ($this->profiles->provenOwner((string) $email) === $profileId) {
                $confirmed[] = (string) $email;
            }
        }

        return $confirmed;
    }

    /**
     * Whether accepting would let this person in, as {@see self::consume()}
     * decides it, leaving the staff limit to the moment they accept.
     *
     * @param array<string, mixed> $row
     */
    private function couldAccept(array $row, int $profileId): bool
    {
        $tenantId = (int) $row['tenant_id'];
        $statuses = $this->membershipStatuses($profileId, $tenantId);
        if ($statuses['active'] || $statuses['suspended'] || !$this->inviterMayStillGive($row)) {
            return false;
        }
        if ((string) $row['kind'] !== self::KIND_CUSTOMER) {
            return true;
        }
        if ($statuses['invited']) {
            return false;
        }

        return $row['contact_id'] !== null
            || (!$this->wasTurnedAway($tenantId, (string) $row['email'])
                && $this->customerLinkWorks($row));
    }

    /**
     * Whether a customer's invitation that no contact stands behind still lets
     * somebody in: one from a plugin's list (WHIT-1749), or a customer's own.
     *
     * @param array<string, mixed> $row
     */
    private function customerLinkWorks(array $row): bool
    {
        $tenantId = (int) $row['tenant_id'];
        $roleId = (int) $row['role_id'];

        return ($row['chat_list_id'] ?? null) !== null
            ? \Whity\Core\Chat\Invites\ChatListInvites::linkWorks($this->db, $tenantId, (int) $row['chat_list_id'], $roleId)
            : $this->customerInviteStillValid($tenantId, $roleId, $row['invited_by'] !== null ? (int) $row['invited_by'] : null);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $annotations
     */
    private static function nameOnList(array $row, array $annotations): ?string
    {
        $name = ($row['chat_list_id'] ?? null) !== null && is_array($annotations['chat_list'] ?? null) ? ($annotations['chat_list']['name'] ?? null) : null;

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * Retire any invitation still outstanding for this address in this tenant.
     *
     * Marked `superseded` rather than deleted so an administrator can still see
     * that an earlier invitation was sent, and distinguish it from one they
     * revoked on purpose.
     */
    private function supersedeOutstanding(int $tenantId, string $email): void
    {
        $this->db->prepare(
            'UPDATE invitations
                SET status = :superseded, updated_at = NOW()
              WHERE tenant_id = :tenant_id AND email = :email AND status = :pending'
        )->execute([
            ':superseded' => self::STATUS_SUPERSEDED,
            ':tenant_id' => $tenantId,
            ':email' => $email,
            ':pending' => self::STATUS_PENDING,
        ]);
    }

    /** The row that stands for a team invitation that was not sent; its token is never mailed. */
    private function recordNotSent(int $tenantId, string $email, int $roleId, int $inviterProfileId, string $expiresAt): void
    {
        $this->db->prepare(
            'INSERT INTO invitations
                 (tenant_id, email, role_id, ou_id, token_hash, status, invited_by, kind, expires_at, created_at, updated_at)
             VALUES (:tenant_id, :email, :role_id, NULL, :hash, :status, :invited_by, :kind, :expires_at, NOW(), NOW())'
        )->execute([
            ':tenant_id' => $tenantId,
            ':email' => $email,
            ':role_id' => $roleId,
            ':hash' => PublicToken::hash(PublicToken::make(self::TOKEN_BYTES)),
            ':status' => self::STATUS_NOT_SENT,
            ':invited_by' => $inviterProfileId,
            ':kind' => self::KIND_CUSTOMER,
            ':expires_at' => $expiresAt,
        ]);
    }

    /**
     * Whether a customer's team invitation may still let someone in (#1872):
     * customer invites are still on, the inviter is still only a customer here
     * with an active membership in the invitation's role, and that role is
     * still customer-safe. Checked when the invitation is accepted, so turning
     * the setting off, suspending or removing the inviter, or giving the role an
     * admin permission stops links already sent.
     */
    private function customerInviteStillValid(int $tenantId, int $roleId, ?int $inviterProfileId): bool
    {
        if ($inviterProfileId === null) {
            return false;
        }
        if (!(new \Whity\Core\Signup\WorkspaceSignupSettings($this->db))->get($tenantId)['customer_invites']) {
            return false;
        }

        $stmt = $this->db->prepare(
            'SELECT kind, role_id FROM memberships
              WHERE profile_id = :pid AND tenant_id = :tid AND status = :active'
        );
        $stmt->execute([':pid' => $inviterProfileId, ':tid' => $tenantId, ':active' => MembershipRepository::STATUS_ACTIVE]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return false;
        }
        foreach ($rows as $row) {
            if ($row['kind'] !== self::KIND_CUSTOMER || (int) $row['role_id'] !== $roleId) {
                return false;
            }
        }

        return CustomerSafeRole::make($this->db)->isCustomerSafe($roleId, $tenantId);
    }

    /**
     * How many places a customer's team invitations take (WHIT-1043): the ones
     * accepted, and the ones still open, sent or quietly not sent alike, so
     * the count says nothing about who is already here. Withdrawn, superseded
     * and expired ones free their place.
     */
    public function customerInvitesUsed(int $tenantId, int $inviterProfileId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM invitations
              WHERE tenant_id = :tenant_id AND invited_by = :inviter AND kind = :kind
                AND (status = :accepted OR (status IN (:pending, :not_sent) AND expires_at > :now))'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':inviter' => $inviterProfileId,
            ':kind' => self::KIND_CUSTOMER,
            ':accepted' => self::STATUS_ACCEPTED,
            ':pending' => self::STATUS_PENDING,
            ':not_sent' => self::STATUS_NOT_SENT,
            ':now' => gmdate('Y-m-d H:i:s'),
        ]);

        return (int) $stmt->fetchColumn();
    }

    /** Whether this workspace's sign-up turned the address away (#1872). */
    private function wasTurnedAway(int $tenantId, string $email): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM customer_signups
              WHERE tenant_id = :tenant_id AND email = :email AND status = :rejected
              LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':email' => $email, ':rejected' => 'rejected']);

        return $stmt->fetchColumn() !== false;
    }

    /** Whether a live invitation for the address was sent by anyone but this customer. */
    private function hasPendingFromSomeoneElse(int $tenantId, string $email, int $inviterProfileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM invitations
              WHERE tenant_id = :tenant_id AND email = :email AND status = :pending
                AND (kind <> :kind OR invited_by IS NULL OR invited_by <> :inviter)
              LIMIT 1'
        );
        // Expired ones too: an admin can still resend an expired invitation.
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':email' => $email,
            ':pending' => self::STATUS_PENDING,
            ':kind' => self::KIND_CUSTOMER,
            ':inviter' => $inviterProfileId,
        ]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The profile owning an address through a CONFIRMED row, or null (#2245).
     * An unconfirmed row is a claim anyone can make, never an owner.
     */
    private function profileIdForEmail(string $email): ?int
    {
        return $this->profiles->verifiedOwner($email);
    }

    /**
     * Which membership states a profile holds in a tenant.
     *
     * All of them, rather than "the" membership row: since migration 094 a
     * profile may hold more than one membership per tenant, so a `LIMIT 1`
     * would answer differently between runs.
     *
     * @return array{active: bool, invited: bool, suspended: bool}
     */
    private function membershipStatuses(int $profileId, int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT status FROM memberships WHERE profile_id = :profile_id AND tenant_id = :tenant_id'
        );
        $stmt->execute([':profile_id' => $profileId, ':tenant_id' => $tenantId]);
        $statuses = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return [
            'active' => in_array(MembershipRepository::STATUS_ACTIVE, $statuses, true),
            'invited' => in_array(MembershipRepository::STATUS_INVITED, $statuses, true),
            'suspended' => in_array(MembershipRepository::STATUS_SUSPENDED, $statuses, true),
        ];
    }

    /** Keep an operator-supplied lifetime inside something defensible. */
    private function clampTtlDays(int $ttlDays): int
    {
        return max(self::MIN_TTL_DAYS, min(self::MAX_TTL_DAYS, $ttlDays));
    }

    /**
     * The `user.membership.added` payload for the ACTIVE membership an accepted
     * invitation just produced (#889).
     *
     * Read back from the table rather than assembled from the invitation, and
     * deliberately so: the completion branch updates a row that was staged
     * earlier, possibly with a different role than this invitation names, and
     * the trail must record the authority the person actually ended up with —
     * not the one the paperwork asked for.
     *
     * The role NAME is captured beside the id because `memberships.role_id` is
     * `ON DELETE CASCADE`: deleting a role removes every membership holding it
     * with no per-row signal, after which a bare id is a pointer into a table
     * that no longer has the row.
     *
     * @return array<string, mixed>|null Null when the row cannot be re-read, in
     *         which case nothing is announced — a payload that had to guess at
     *         what was granted is worse than a known silence.
     */
    private function membershipGrantPayload(int $profileId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT m.id, m.role_id, m.ou_id, m.status, r.name AS role_name
               FROM memberships m
               LEFT JOIN roles r ON r.id = m.role_id
              WHERE m.profile_id = :profile_id AND m.tenant_id = :tenant_id
                AND m.status = :active
              LIMIT 1'
        );
        $stmt->execute([
            ':profile_id' => $profileId,
            ':tenant_id' => $tenantId,
            ':active' => MembershipRepository::STATUS_ACTIVE,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'profile_id'    => $profileId,
            'tenant_id'     => $tenantId,
            'membership_id' => (int) $row['id'],
            'role_id'       => isset($row['role_id']) ? (int) $row['role_id'] : null,
            'role_name'     => isset($row['role_name']) ? (string) $row['role_name'] : null,
            'ou_id'         => isset($row['ou_id']) ? (int) $row['ou_id'] : null,
            'status'        => isset($row['status']) ? (string) $row['status'] : null,
            'via'           => 'invitation',
        ];
    }

    /**
     * Dispatch a membership lifecycle event when a hook manager is wired.
     *
     * Fail-soft: accepting an invitation must not fail because a listener threw.
     * The audit writer swallows its own errors already, but a PLUGIN listening
     * on the same event makes no such promise, and a person who clicked a valid
     * invitation link must not be left outside the tenant by someone else's bug.
     *
     * @param array<string, mixed> $payload
     */
    private function announce(string $event, array $payload): void
    {
        if ($this->hooks === null) {
            return;
        }

        try {
            $this->hooks->dispatch($event, $payload);
        } catch (\Throwable) {
            // Intentionally swallowed; see the method docblock.
        }
    }
}
