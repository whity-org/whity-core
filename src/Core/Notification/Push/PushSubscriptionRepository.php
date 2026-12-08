<?php

declare(strict_types=1);

namespace Whity\Core\Notification\Push;

use PDO;

/**
 * The devices people turned push notifications on for (WHIT-1073). Every
 * statement binds the tenant; the person's own calls bind the profile too.
 *
 * A device belongs to the session that turned it on (WHIT-1521): it is listed,
 * and so gets push, only while that session is live. {@see forgetSession()}
 * removes it when the session is revoked; {@see LIVE} covers the ways a session
 * ends without anyone revoking it.
 *
 * @phpstan-type Subscription array{
 *   id: int, tenant_id: int, profile_id: int, endpoint: string, p256dh: string, auth: string,
 *   user_agent: string, failures: int, last_success_at: string|null, last_failure_at: string|null, created_at: string
 * }
 */
final class PushSubscriptionRepository
{
    /** A person's devices in one workspace; past this the oldest goes. */
    public const MAX_PER_PERSON = 20;

    /**
     * The device's session has not been revoked, has not expired, and is not
     * from before a password change, a 2FA recovery or "log out others" (those
     * raise profiles.token_epoch). A device with no session is from before
     * WHIT-1521 and stays until the person next signs out.
     */
    // @tenant-guard-ignore: reads only the session a tenant-scoped device row points at; that session may since have switched to another workspace.
    private const LIVE = '(push_subscriptions.session_id IS NULL OR EXISTS (
        SELECT 1 FROM sessions s JOIN profiles p ON p.id = s.profile_id
         WHERE s.id = push_subscriptions.session_id AND s.revoked_at IS NULL AND s.expires_at > NOW()
           AND (s.token_epoch IS NULL OR s.token_epoch = p.token_epoch)))';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Store this browser for this person, or refresh it. The same browser
     * signing in as someone else in the same workspace moves to them: a shared
     * phone gets the notifications of whoever turned them on last, never both.
     *
     * @param string|null $accessJti The caller's access token id: the device lasts as long as its session.
     * @return int The row id.
     */
    public function upsert(int $tenantId, int $profileId, string $endpoint, string $p256dh, string $auth, string $userAgent, ?string $accessJti = null): int
    {
        $sessionId = $this->sessionIdOf($profileId, $accessJti);
        $this->deleteEnded($tenantId, $profileId);
        $hash = PushEndpoint::hash($endpoint);
        $userAgent = mb_substr($userAgent, 0, 512);

        $existing = $this->idForEndpoint($tenantId, $hash);
        if ($existing !== null) {
            $stmt = $this->db->prepare(
                'UPDATE push_subscriptions
                    SET profile_id = :profile_id, session_id = :session_id, endpoint = :endpoint, p256dh = :p256dh, auth = :auth,
                        user_agent = :user_agent, failures = 0, last_failure_at = NULL, updated_at = NOW()
                  WHERE id = :id AND tenant_id = :tenant_id'
            );
            $stmt->execute([
                ':profile_id' => $profileId, ':session_id' => $sessionId, ':endpoint' => $endpoint, ':p256dh' => $p256dh, ':auth' => $auth,
                ':user_agent' => $userAgent, ':id' => $existing, ':tenant_id' => $tenantId,
            ]);
            $this->trim($tenantId, $profileId);

            return $existing;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO push_subscriptions (tenant_id, profile_id, session_id, endpoint, endpoint_hash, p256dh, auth, user_agent)
             VALUES (:tenant_id, :profile_id, :session_id, :endpoint, :hash, :p256dh, :auth, :user_agent)
             ON CONFLICT (tenant_id, endpoint_hash) DO NOTHING'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId, ':profile_id' => $profileId, ':session_id' => $sessionId, ':endpoint' => $endpoint, ':hash' => $hash,
            ':p256dh' => $p256dh, ':auth' => $auth, ':user_agent' => $userAgent,
        ]);
        // A concurrent subscribe of the same browser may have won the insert.
        $id = $this->idForEndpoint($tenantId, $hash) ?? throw new \RuntimeException('Push subscription was not stored.');
        $this->trim($tenantId, $profileId);

        return $id;
    }

    /**
     * One person's devices whose session is live, newest first.
     *
     * @return list<Subscription>
     */
    public function listForProfile(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM push_subscriptions WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND ' . self::LIVE . ' ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return array_values(array_map(self::row(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return list<int> the people of this workspace with at least one device */
    public function profilesWithDevice(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT DISTINCT profile_id FROM push_subscriptions WHERE tenant_id = :tenant_id AND ' . self::LIVE);
        $stmt->execute([':tenant_id' => $tenantId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Whether this person has this browser on. */
    public function findForProfileByEndpoint(int $tenantId, int $profileId, string $endpoint): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM push_subscriptions WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND endpoint_hash = :hash AND ' . self::LIVE
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':hash' => PushEndpoint::hash($endpoint)]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** Remove one of the person's own devices. Returns whether it was theirs. */
    public function deleteForProfile(int $tenantId, int $profileId, int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM push_subscriptions WHERE id = :id AND tenant_id = :tenant_id AND profile_id = :profile_id');
        $stmt->execute([':id' => $id, ':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return $stmt->rowCount() === 1;
    }

    /** Remove a device the push service says is gone (404/410). */
    public function delete(int $tenantId, int $id): void
    {
        $stmt = $this->db->prepare('DELETE FROM push_subscriptions WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute([':id' => $id, ':tenant_id' => $tenantId]);
    }

    /**
     * A session ended: the devices it turned on go, in every workspace it was
     * used in, and so do the person's devices that have no session.
     */
    public function forgetSession(int $sessionId): void
    {
        // @tenant-guard-ignore: one session can have turned a device on in several workspaces; all of them end with it. The caller resolved the id under its own scope.
        $this->db->prepare(
            'DELETE FROM push_subscriptions
              WHERE session_id = :session_id
                 OR (session_id IS NULL AND profile_id = (SELECT profile_id FROM sessions WHERE id = :session_id))'
        )->execute([':session_id' => $sessionId]);
    }

    public function markSuccess(int $tenantId, int $id): void
    {
        $stmt = $this->db->prepare(
            'UPDATE push_subscriptions SET failures = 0, last_success_at = NOW() WHERE id = :id AND tenant_id = :tenant_id'
        );
        $stmt->execute([':id' => $id, ':tenant_id' => $tenantId]);
    }

    public function markFailure(int $tenantId, int $id): void
    {
        $stmt = $this->db->prepare(
            'UPDATE push_subscriptions SET failures = failures + 1, last_failure_at = NOW() WHERE id = :id AND tenant_id = :tenant_id'
        );
        $stmt->execute([':id' => $id, ':tenant_id' => $tenantId]);
    }

    /** The live session this access token is the current one of, if any. */
    private function sessionIdOf(int $profileId, ?string $accessJti): ?int
    {
        if ($accessJti === null || $accessJti === '') {
            return null;
        }
        // @tenant-guard-ignore: matched by the caller's own current jti, unique platform-wide, and their own profile.
        $stmt = $this->db->prepare('SELECT id FROM sessions WHERE access_jti = :jti AND profile_id = :profile_id AND revoked_at IS NULL');
        $stmt->execute([':jti' => $accessJti, ':profile_id' => $profileId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** Sweep the person's devices whose session ended without being revoked. */
    private function deleteEnded(int $tenantId, int $profileId): void
    {
        $stmt = $this->db->prepare(
            'DELETE FROM push_subscriptions WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND NOT ' . self::LIVE
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);
    }

    private function idForEndpoint(int $tenantId, string $hash): ?int
    {
        $stmt = $this->db->prepare('SELECT id FROM push_subscriptions WHERE tenant_id = :tenant_id AND endpoint_hash = :hash');
        $stmt->execute([':tenant_id' => $tenantId, ':hash' => $hash]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** Keep a person's newest MAX_PER_PERSON devices. */
    private function trim(int $tenantId, int $profileId): void
    {
        $rows = $this->listForProfile($tenantId, $profileId);
        foreach (array_slice($rows, self::MAX_PER_PERSON) as $old) {
            $this->delete($tenantId, $old['id']);
        }
    }

    /**
     * @param array<string, mixed> $r
     * @return Subscription
     */
    private static function row(array $r): array
    {
        return [
            'id'              => (int) $r['id'],
            'tenant_id'       => (int) $r['tenant_id'],
            'profile_id'      => (int) $r['profile_id'],
            'endpoint'        => (string) $r['endpoint'],
            'p256dh'          => (string) $r['p256dh'],
            'auth'            => (string) $r['auth'],
            'user_agent'      => (string) $r['user_agent'],
            'failures'        => (int) $r['failures'],
            'last_success_at' => $r['last_success_at'] !== null ? (string) $r['last_success_at'] : null,
            'last_failure_at' => $r['last_failure_at'] !== null ? (string) $r['last_failure_at'] : null,
            'created_at'      => (string) $r['created_at'],
        ];
    }
}
