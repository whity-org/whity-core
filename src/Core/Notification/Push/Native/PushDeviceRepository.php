<?php

declare(strict_types=1);

namespace Whity\Core\Notification\Push\Native;

use PDO;

/**
 * The phone app's push tokens (`push_devices`, migration 437, WHIT-1594).
 *
 * A token is the person's, across workspaces: every statement here is bound
 * to the person's own profile id, and registering also binds the session it
 * came from, so signing out of the app removes it.
 */
final class PushDeviceRepository
{
    public const PROVIDERS = ['fcm', 'apns'];
    public const PLATFORMS = ['android', 'ios'];

    /** A person keeps at most this many phones; the oldest goes when another is added. */
    public const MAX_PER_PERSON = 10;

    /**
     * Whether the device's session is still alive (or it was registered without
     * one): not revoked, not expired, and not from before a password change, a
     * two-step recovery or "log out others" (those raise profiles.token_epoch).
     */
    // @tenant-guard-ignore: the device's own session by id; a phone's token is the person's, across workspaces.
    private const LIVE = '(d.session_id IS NULL OR EXISTS (SELECT 1 FROM sessions s JOIN profiles p ON p.id = s.profile_id
         WHERE s.id = d.session_id AND s.revoked_at IS NULL AND s.expires_at > :now_live
           AND (s.token_epoch IS NULL OR s.token_epoch = p.token_epoch)))';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Register the token for this person and session. The same token again
     * (the app started again, or another person signed in on the phone) moves
     * to them: a phone shows one person's pushes at a time.
     *
     * @return int the device's id
     */
    public function register(int $profileId, ?int $sessionId, string $provider, string $platform, string $token, string $appId, string $deviceName, string $appVersion): int
    {
        $hash = hash('sha256', $token);
        $this->db->prepare('DELETE FROM push_devices WHERE provider = :provider AND token_hash = :hash AND profile_id <> :pid')
            ->execute([':provider' => $provider, ':hash' => $hash, ':pid' => $profileId]);
        $stmt = $this->db->prepare(
            'UPDATE push_devices SET session_id = :sid, platform = :platform, token = :token, app_id = :app, device_name = :name, app_version = :version,
                    failures = 0, updated_at = NOW()
              WHERE provider = :provider AND token_hash = :hash AND profile_id = :pid
              RETURNING id'
        );
        $stmt->bindValue(':sid', $sessionId, $sessionId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':platform', $platform);
        $stmt->bindValue(':token', $token);
        $stmt->bindValue(':app', $appId);
        $stmt->bindValue(':name', $deviceName);
        $stmt->bindValue(':version', $appVersion);
        $stmt->bindValue(':provider', $provider);
        $stmt->bindValue(':hash', $hash);
        $stmt->bindValue(':pid', $profileId, PDO::PARAM_INT);
        $stmt->execute();
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO push_devices (profile_id, session_id, provider, platform, app_id, token, token_hash, device_name, app_version, created_at, updated_at)
             VALUES (:pid, :sid, :provider, :platform, :app, :token, :hash, :name, :version, NOW(), NOW())
             RETURNING id'
        );
        $stmt->bindValue(':pid', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':sid', $sessionId, $sessionId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':provider', $provider);
        $stmt->bindValue(':platform', $platform);
        $stmt->bindValue(':app', $appId);
        $stmt->bindValue(':token', $token);
        $stmt->bindValue(':hash', $hash);
        $stmt->bindValue(':name', $deviceName);
        $stmt->bindValue(':version', $appVersion);
        $stmt->execute();
        $id = (int) $stmt->fetchColumn();
        $this->keepNewest($profileId);

        return $id;
    }

    /**
     * The person's live devices, newest first.
     *
     * @return list<array{id: int, provider: string, platform: string, app_id: string, token: string, device_name: string, app_version: string, failures: int, created_at: string, last_success_at: string|null}>
     */
    public function forPerson(int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT d.id, d.provider, d.platform, d.app_id, d.token, d.device_name, d.app_version, d.failures, d.created_at, d.last_success_at
               FROM push_devices d WHERE d.profile_id = :pid AND ' . self::LIVE . ' ORDER BY d.id DESC'
        );
        $stmt->execute([':pid' => $profileId, ':now_live' => gmdate('Y-m-d H:i:s')]);

        return self::rows($stmt);
    }

    /**
     * The person's live devices registered from one session, newest first.
     *
     * @return list<array{id: int, provider: string, platform: string, app_id: string, token: string, device_name: string, app_version: string, failures: int, created_at: string, last_success_at: string|null}>
     */
    public function forSession(int $profileId, int $sessionId): array
    {
        $stmt = $this->db->prepare(
            'SELECT d.id, d.provider, d.platform, d.app_id, d.token, d.device_name, d.app_version, d.failures, d.created_at, d.last_success_at
               FROM push_devices d WHERE d.profile_id = :pid AND d.session_id = :sid AND ' . self::LIVE . ' ORDER BY d.id DESC'
        );
        $stmt->execute([':pid' => $profileId, ':sid' => $sessionId, ':now_live' => gmdate('Y-m-d H:i:s')]);

        return self::rows($stmt);
    }

    /** @return list<array{id: int, provider: string, platform: string, app_id: string, token: string, device_name: string, app_version: string, failures: int, created_at: string, last_success_at: string|null}> */
    private static function rows(\PDOStatement $stmt): array
    {
        return array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'provider' => (string) $r['provider'],
            'platform' => (string) $r['platform'],
            'app_id' => (string) $r['app_id'],
            'token' => (string) $r['token'],
            'device_name' => (string) $r['device_name'],
            'app_version' => (string) $r['app_version'],
            'failures' => (int) $r['failures'],
            'created_at' => (string) $r['created_at'],
            'last_success_at' => $r['last_success_at'] !== null ? (string) $r['last_success_at'] : null,
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** The session the caller's own access token belongs to, if it is live. */
    public function sessionFor(int $profileId, string $accessJti): ?int
    {
        // @tenant-guard-ignore: matched by the caller's own current jti, unique platform-wide, and their own profile.
        $stmt = $this->db->prepare('SELECT id FROM sessions WHERE access_jti = :jti AND profile_id = :pid AND revoked_at IS NULL');
        $stmt->execute([':jti' => $accessJti, ':pid' => $profileId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function hasAny(int $profileId): bool
    {
        return $this->forPerson($profileId) !== [];
    }

    /** The person removes one of their own devices. */
    public function remove(int $profileId, int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM push_devices WHERE id = :id AND profile_id = :pid');
        $stmt->execute([':id' => $id, ':pid' => $profileId]);

        return $stmt->rowCount() > 0;
    }

    /** The app signs out on this phone: its token, by what the phone has. */
    public function removeToken(int $profileId, string $provider, string $token): bool
    {
        $stmt = $this->db->prepare('DELETE FROM push_devices WHERE provider = :provider AND token_hash = :hash AND profile_id = :pid');
        $stmt->execute([':provider' => $provider, ':hash' => hash('sha256', $token), ':pid' => $profileId]);

        return $stmt->rowCount() > 0;
    }

    /** The provider said the token is gone. */
    public function delete(int $profileId, int $id): void
    {
        $this->db->prepare('DELETE FROM push_devices WHERE id = :id AND profile_id = :pid')->execute([':id' => $id, ':pid' => $profileId]);
    }

    public function markSuccess(int $profileId, int $id): void
    {
        $this->db->prepare('UPDATE push_devices SET failures = 0, last_success_at = NOW() WHERE id = :id AND profile_id = :pid')
            ->execute([':id' => $id, ':pid' => $profileId]);
    }

    public function markFailure(int $profileId, int $id): void
    {
        $this->db->prepare('UPDATE push_devices SET failures = failures + 1, last_failure_at = NOW() WHERE id = :id AND profile_id = :pid')
            ->execute([':id' => $id, ':pid' => $profileId]);
    }

    private function keepNewest(int $profileId): void
    {
        $stmt = $this->db->prepare('SELECT id FROM push_devices WHERE profile_id = :pid ORDER BY id DESC');
        $stmt->execute([':pid' => $profileId]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        foreach (array_slice($ids, self::MAX_PER_PERSON) as $old) {
            $this->delete($profileId, $old);
        }
    }
}
