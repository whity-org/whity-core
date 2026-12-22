<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

use DateTimeImmutable;
use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\Interval;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\MembershipRepository;

/**
 * Leaving a workspace (WHIT-1366, design section 36, MW.4): what the person
 * still holds there, and letting go of all of it in one transaction.
 *
 * Their documents, messages and records stay with the workspace under their
 * name. A customer's booking is never cancelled or changed: a booking always
 * names somebody on the staff, so upcoming ones stay under the leaver's name in
 * the calendar, they can't be booked again, and the admins are told to give
 * those bookings to someone else.
 */
final class WorkspaceLeaving
{
    public const AUDIT_LEFT = 'workspace.left';

    /** Conversations somebody still has to answer. */
    private const OPEN_CONVERSATIONS = "kind = 'customer' AND status <> 'closed'";

    public function __construct(
        private readonly PDO $db,
        private readonly WorkspaceOwnership $ownership,
        private readonly ?AuditLogger $audit = null,
        private readonly ?HookManager $hooks = null,
        private readonly ?AgentAssignmentRepository $agents = null,
        private readonly ?LeavingNotifier $notifier = null,
    ) {
    }

    /**
     * What the dialog says before the person confirms.
     *
     * @return array{is_owner: bool, blocked: ?string, conversations: int, bookings: int, agents: int}
     */
    public function preview(int $tenantId, int $profileId): array
    {
        return [
            'is_owner'      => $this->ownership->owners()->isOwner($tenantId, $profileId),
            'blocked'       => $this->ownership->whyMayNotLeave($tenantId, $profileId),
            'conversations' => $this->openConversations($tenantId, $profileId),
            'bookings'      => $this->upcomingBookings($tenantId, $profileId),
            'agents'        => count($this->assignments($tenantId, $profileId)),
        ];
    }

    /**
     * Leave. The caller has checked that the person is in the workspace, and
     * that an owner confirmed it's them. The sessions there are ended by the
     * caller afterwards; without a membership they are refused anyway.
     *
     * @throws OwnershipException When they are its last owner, or its only admin when nobody owns it.
     */
    public function leave(int $tenantId, int $profileId): void
    {
        if ($this->db->inTransaction()) {
            throw new \LogicException('WorkspaceLeaving::leave() must own its transaction.');
        }
        $wasStaff = $this->ownership->isStaff($tenantId, $profileId);

        $this->db->beginTransaction();
        try {
            // Checked again under the lock on the owners.
            $wasOwner = $this->ownership->releaseLeavingOwner($tenantId, $profileId);
            $bookings = $this->upcomingBookings($tenantId, $profileId);
            $conversations = $this->unassignConversations($tenantId, $profileId);
            $this->leaveChats($tenantId, $profileId);
            $this->leaveCalendar($tenantId, $profileId);
            foreach ($this->assignments($tenantId, $profileId) as $assignment) {
                $this->agents?->revoke((int) $assignment['id'], $tenantId, $profileId);
            }
            $this->endMemberships($tenantId, $profileId);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        RoleChecker::clearCache();
        if ($wasOwner) {
            $this->ownership->announceLeftOwner($tenantId, $profileId);
        }
        $this->audit?->record(self::AUDIT_LEFT, [
            'tenant_id'     => $tenantId,
            'actor_user_id' => $profileId,
            'target_type'   => 'profile',
            'target_id'     => $profileId,
            'metadata'      => ['conversations_unassigned' => $conversations, 'bookings_left' => $bookings],
        ]);
        // A customer leaving is no work for the admins; it is in the audit log.
        if ($wasStaff) {
            $this->notifier?->left($tenantId, $profileId, $conversations, $bookings);
        }
    }

    private function openConversations(int $tenantId, int $profileId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM conversations WHERE tenant_id = :t AND assigned_profile_id = :p AND ' . self::OPEN_CONVERSATIONS
        );
        $stmt->execute([':t' => $tenantId, ':p' => $profileId]);

        return (int) $stmt->fetchColumn();
    }

    private function unassignConversations(int $tenantId, int $profileId): int
    {
        $stmt = $this->db->prepare(
            'UPDATE conversations SET assigned_profile_id = NULL, updated_at = NOW()
              WHERE tenant_id = :t AND assigned_profile_id = :p AND ' . self::OPEN_CONVERSATIONS
        );
        $stmt->execute([':t' => $tenantId, ':p' => $profileId]);

        return $stmt->rowCount();
    }

    /** Bookings still to come that they do, or do a part of. */
    private function upcomingBookings(int $tenantId, int $profileId): int
    {
        $live = "'" . implode("', '", BookingRepository::LIVE) . "'";
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM calendar_bookings b
              WHERE b.tenant_id = :t AND b.starts_at > :now AND b.status IN ({$live})
                AND (b.profile_id = :p OR EXISTS (
                    SELECT 1 FROM calendar_booking_services s
                     WHERE s.tenant_id = b.tenant_id AND s.booking_id = b.id AND s.profile_id = :p2))"
        );
        $stmt->execute([':t' => $tenantId, ':now' => Interval::toDb(new DateTimeImmutable()), ':p' => $profileId, ':p2' => $profileId]);

        return (int) $stmt->fetchColumn();
    }

    /** Out of every chat, with the agents working for them there. Nobody took them out, so coming back isn't barred. */
    private function leaveChats(int $tenantId, int $profileId): void
    {
        $this->db->prepare(
            'UPDATE chat_members SET removed_at = NOW()
              WHERE tenant_id = :t AND removed_at IS NULL AND (profile_id = :p OR works_for_profile_id = :p2)'
        )->execute([':t' => $tenantId, ':p' => $profileId, ':p2' => $profileId]);
    }

    /** Not bookable any more, and the private calendar link stops working. */
    private function leaveCalendar(int $tenantId, int $profileId): void
    {
        $who = [':t' => $tenantId, ':p' => $profileId];
        $this->db->prepare('DELETE FROM calendar_service_staff WHERE tenant_id = :t AND profile_id = :p')->execute($who);
        $this->db->prepare(
            'UPDATE calendar_staff SET bookable = FALSE, feed_token_hash = NULL, updated_at = NOW() WHERE tenant_id = :t AND profile_id = :p'
        )->execute($who);
    }

    private function endMemberships(int $tenantId, int $profileId): void
    {
        $stmt = $this->db->prepare('SELECT id FROM memberships WHERE tenant_id = :t AND profile_id = :p');
        $stmt->execute([':t' => $tenantId, ':p' => $profileId]);
        $memberships = new MembershipRepository($this->db, $this->hooks);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $membershipId) {
            $memberships->delete((int) $membershipId, $tenantId);
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function assignments(int $tenantId, int $profileId): array
    {
        return $this->agents?->activeForPerson($profileId, $tenantId) ?? [];
    }
}
