<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Identity\InvitationService;

/**
 * What a person lets go of when they are no longer in a workspace, whichever
 * way it ends: they leave, they hand the workspace over and leave, or somebody
 * removes them. The caller owns the transaction and ends the memberships.
 *
 * Their keys, connected apps, lent rights and rights on single records are
 * refused from then on by themselves, because each asks for a membership. They
 * end here so that being added again later, with another role, brings none back.
 *
 * Their documents, messages, records and bookings stay under their name. So do
 * invitations they sent, which are the workspace's.
 */
final class MemberDeparture
{
    /** Conversations somebody still has to answer. */
    public const OPEN_CONVERSATIONS = "kind = 'customer' AND status <> 'closed'";

    public function __construct(
        private readonly PDO $db,
        private readonly ?AgentAssignmentRepository $agents = null,
    ) {
    }

    /** @return int how many customer conversations now wait for somebody */
    public function letGo(int $tenantId, int $profileId): int
    {
        $conversations = $this->unassignConversations($tenantId, $profileId);
        $this->leaveChats($tenantId, $profileId);
        $this->leaveCalendar($tenantId, $profileId);
        $agents = $this->agents ?? new AgentAssignmentRepository($this->db);
        foreach ($agents->activeForPerson($profileId, $tenantId) as $assignment) {
            $agents->revoke((int) $assignment['id'], $tenantId, $profileId);
        }
        $this->endKeys($tenantId, $profileId);
        $this->endGrants($tenantId, $profileId);
        $this->endInvitations($tenantId, $profileId);

        return $conversations;
    }

    /** API and report feed keys, and the AI apps they connected. */
    private function endKeys(int $tenantId, int $profileId): void
    {
        $who = [':t' => $tenantId, ':p' => $profileId, ':now' => gmdate('Y-m-d H:i:s')];
        foreach ([
            'UPDATE api_keys SET revoked_at = :now WHERE tenant_id = :t AND profile_id = :p AND revoked_at IS NULL',
            'UPDATE feed_keys SET revoked_at = :now WHERE tenant_id = :t AND profile_id = :p AND revoked_at IS NULL',
            'UPDATE mcp_connected_apps SET revoked_at = :now WHERE tenant_id = :t AND profile_id = :p AND revoked_at IS NULL',
        ] as $sql) {
            $this->db->prepare($sql)->execute($who);
        }
        $this->db->prepare(
            'INSERT INTO revoked_tokens (jti, expires_at)
             SELECT jti, expires_at FROM mcp_tokens WHERE tenant_id = :t AND profile_id = :p
             ON CONFLICT (jti) DO NOTHING'
        )->execute([':t' => $tenantId, ':p' => $profileId]);
    }

    /** Rights lent to them and by them, and rights they had on single records. */
    private function endGrants(int $tenantId, int $profileId): void
    {
        $this->db->prepare(
            "UPDATE permission_delegations SET revoked_at = :now
              WHERE tenant_id = :t AND revoked_at IS NULL
                AND ((grantee_type = 'profile' AND grantee_id = :p) OR grantor_profile_id = :p2)"
        )->execute([':now' => gmdate('Y-m-d H:i:s'), ':t' => $tenantId, ':p' => $profileId, ':p2' => $profileId]);
        $this->db->prepare('DELETE FROM resource_role_assignments WHERE tenant_id = :t AND profile_id = :p')
            ->execute([':t' => $tenantId, ':p' => $profileId]);
        RoleChecker::clearCache();
    }

    /**
     * An invitation still waiting at any of their confirmed addresses would let
     * them back in. Inviting them again is a new decision.
     */
    private function endInvitations(int $tenantId, int $profileId): void
    {
        $this->db->prepare(
            'UPDATE invitations
                SET status = :revoked, revoked_at = NOW(), updated_at = NOW()
              WHERE tenant_id = :t AND status IN (:pending, :not_sent)
                AND LOWER(email) IN (SELECT LOWER(pe.email) FROM profile_emails pe WHERE pe.profile_id = :p AND pe.verified = TRUE)'
        )->execute([
            ':revoked' => InvitationService::STATUS_REVOKED,
            ':t' => $tenantId,
            ':pending' => InvitationService::STATUS_PENDING,
            ':not_sent' => InvitationService::STATUS_NOT_SENT,
            ':p' => $profileId,
        ]);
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
}
