<?php

declare(strict_types=1);

namespace Whity\Core\Remote;

use Closure;
use PDO;

/**
 * Pairings between a desktop and a phone, and the frames they send each other
 * through the workspace's core (whity-desktop ADR 0006, WHIT-1672).
 *
 * Core moves ciphertext and sees only who talks to whom, when and how much.
 * A pairing relays only while every one of these holds, checked on every call
 * by {@see self::LIVE}: the desktop's device is not revoked or expired, the
 * phone's sign-in session is live, the person is an active member of the
 * workspace, and the pairing is not past its time (pending: ten minutes from
 * creation; active: 90 days since it was last used). Rows that stop holding
 * are never returned and never relay, and are cleaned up where core has a hook
 * ({@see self::forgetSession()}, {@see self::forgetDevice()}) or as new rows
 * are written.
 */
final class RemoteRelay
{
    public const CODE_SECONDS = 120;
    public const CODE_MAX_FAILURES = 5;
    public const PENDING_SECONDS = 600;
    public const UNUSED_DAYS = 90;
    public const MAX_PAIRINGS_PER_DEVICE = 10;
    public const PUBLIC_KEY_MAX_BYTES = 4096;
    public const FRAME_MAX_BYTES = 262144;
    public const FRAME_KEEP_SECONDS = 300;
    public const FRAMES_PER_MINUTE = 120;
    public const PAGE = 100;
    public const PUSH_GAP_SECONDS = 30;
    private const SEEN_WRITE_SECONDS = 60;

    /**
     * Whether pairing `p` may still be listed and relay. Binds :tenant_id,
     * :now_device, :now_session, :pending_cut and :unused_cut ({@see self::liveParams()}).
     */
    private const LIVE = "p.tenant_id = :tenant_id
        AND EXISTS (SELECT 1 FROM devices d
                     WHERE d.id = p.device_id AND d.tenant_id = p.tenant_id AND d.profile_id = p.profile_id
                       AND d.expires_at > :now_device
                       AND NOT EXISTS (SELECT 1 FROM revoked_tokens r WHERE r.jti = d.jti))
        AND EXISTS (SELECT 1 FROM sessions s JOIN profiles pr ON pr.id = s.profile_id
                     WHERE s.id = p.session_id AND s.profile_id = p.profile_id
                       AND s.revoked_at IS NULL AND s.expires_at > :now_session
                       AND (s.token_epoch IS NULL OR s.token_epoch = pr.token_epoch))
        AND EXISTS (SELECT 1 FROM memberships m
                     WHERE m.profile_id = p.profile_id AND m.tenant_id = p.tenant_id
                       AND m.status = 'active' AND m.kind = 'member')
        AND ((p.status = 'pending' AND p.created_at > :pending_cut)
          OR (p.status = 'active' AND COALESCE(p.last_seen_at, p.confirmed_at, p.created_at) > :unused_cut))";

    private const COLUMNS = 'p.id, p.device_id, d2.name AS device_name, p.phone_name, p.phone_public_key, p.status,
        p.created_at, p.confirmed_at, p.last_seen_at, p.profile_id, p.session_id';

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @param (Closure(): int)|null $clock unix seconds; time() when null */
    public function __construct(private readonly PDO $db, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    // ── Callers ──────────────────────────────────────────────────────────

    /**
     * The desktop's device, when it is this person's in this workspace:
     * whether it may still act (not revoked, not expired) and its name.
     *
     * @return array{live: bool, name: string}|null
     */
    public function device(int $tenantId, int $profileId, int $deviceId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT d.name, d.expires_at,
                    CASE WHEN EXISTS (SELECT 1 FROM revoked_tokens r WHERE r.jti = d.jti) THEN 1 ELSE 0 END AS revoked
               FROM devices d WHERE d.id = :id AND d.profile_id = :pid AND d.tenant_id = :tenant_id'
        );
        $stmt->execute([':id' => $deviceId, ':pid' => $profileId, ':tenant_id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'live' => (int) $row['revoked'] === 0 && (string) $row['expires_at'] > $this->at(0),
            'name' => (string) $row['name'],
        ];
    }

    /** The live sign-in session the person's current access token belongs to. */
    public function session(int $profileId, string $accessJti): ?int
    {
        // @tenant-guard-ignore: matched by the caller's own current jti, unique platform-wide, and their own profile (as PushDeviceRepository::sessionFor).
        $stmt = $this->db->prepare(
            'SELECT s.id FROM sessions s JOIN profiles pr ON pr.id = s.profile_id
              WHERE s.access_jti = :jti AND s.profile_id = :pid AND s.revoked_at IS NULL AND s.expires_at > :now
                AND (s.token_epoch IS NULL OR s.token_epoch = pr.token_epoch)'
        );
        $stmt->execute([':jti' => $accessJti, ':pid' => $profileId, ':now' => $this->at(0)]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function isActiveMember(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :pid AND status = 'active' AND kind = 'member'"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':pid' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    // ── Pairing ──────────────────────────────────────────────────────────

    /**
     * The desktop's new one-time code (its hash), replacing any earlier one.
     *
     * @return string when it stops working, `Y-m-d H:i:s` UTC
     */
    public function storeCode(RemoteCaller $desktop, string $codeHash): string
    {
        $expires = $this->at(self::CODE_SECONDS);
        $this->db->prepare('DELETE FROM remote_pair_codes WHERE tenant_id = :tenant_id AND device_id = :device')
            ->execute([':tenant_id' => $desktop->tenantId, ':device' => $desktop->deviceId]);
        $this->db->prepare(
            'INSERT INTO remote_pair_codes (tenant_id, device_id, code_hash, failures, expires_at, created_at)
             VALUES (:tenant_id, :device, :hash, 0, :expires, :now)'
        )->execute([
            ':tenant_id' => $desktop->tenantId, ':device' => $desktop->deviceId, ':hash' => $codeHash,
            ':expires' => $expires, ':now' => $this->at(0),
        ]);
        $this->pruneDevice($desktop->tenantId, $desktop->deviceId);

        return $expires;
    }

    /**
     * A phone pairs with a desktop by the code from its QR.
     *
     * @return array{pairing?: array<string, mixed>, refused?: 'code'|'person'|'full'}
     */
    public function pair(RemoteCaller $phone, int $deviceId, string $code, string $phoneName, string $publicKey): array
    {
        $stmt = $this->db->prepare(
            'SELECT c.id, c.code_hash, d.profile_id, d.expires_at,
                    CASE WHEN EXISTS (SELECT 1 FROM revoked_tokens r WHERE r.jti = d.jti) THEN 1 ELSE 0 END AS revoked
               FROM remote_pair_codes c JOIN devices d ON d.id = c.device_id AND d.tenant_id = c.tenant_id
              WHERE c.tenant_id = :tenant_id AND c.device_id = :device
                AND c.used_at IS NULL AND c.expires_at > :now AND c.failures < :max'
        );
        $stmt->execute([':tenant_id' => $phone->tenantId, ':device' => $deviceId, ':now' => $this->at(0), ':max' => self::CODE_MAX_FAILURES]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['refused' => 'code'];
        }
        $codeId = (int) $row['id'];
        if (!hash_equals((string) $row['code_hash'], hash('sha256', $code))) {
            $this->failCode($phone->tenantId, $codeId);

            return ['refused' => 'code'];
        }
        if ((int) $row['profile_id'] !== $phone->profileId) {
            // Only the person the desktop works as pairs with it (ADR 0006, question 5).
            $this->failCode($phone->tenantId, $codeId);

            return ['refused' => 'person'];
        }
        if ((int) $row['revoked'] !== 0 || (string) $row['expires_at'] <= $this->at(0)) {
            return ['refused' => 'code'];
        }

        $this->pruneDevice($phone->tenantId, $deviceId);
        if (count($this->pairingsForDevice($phone->tenantId, $deviceId)) >= self::MAX_PAIRINGS_PER_DEVICE) {
            return ['refused' => 'full'];
        }

        $used = $this->db->prepare('UPDATE remote_pair_codes SET used_at = :now WHERE id = :id AND tenant_id = :tenant_id AND used_at IS NULL');
        $used->execute([':now' => $this->at(0), ':id' => $codeId, ':tenant_id' => $phone->tenantId]);
        if ($used->rowCount() !== 1) {
            return ['refused' => 'code'];
        }

        $id = self::uuid();
        $this->db->prepare(
            "INSERT INTO remote_pairings (id, tenant_id, device_id, profile_id, session_id, phone_name, phone_public_key, status, created_at)
             VALUES (:id, :tenant_id, :device, :pid, :sid, :name, :key, 'pending', :now)"
        )->execute([
            ':id' => $id, ':tenant_id' => $phone->tenantId, ':device' => $deviceId, ':pid' => $phone->profileId,
            ':sid' => $phone->sessionId, ':name' => $phoneName, ':key' => $publicKey, ':now' => $this->at(0),
        ]);

        $pairing = $this->find($phone, $id);

        return $pairing !== null ? ['pairing' => $pairing] : ['refused' => 'code'];
    }

    /** @return list<array<string, mixed>> the device's live pairings, oldest first */
    public function pairingsForDevice(int $tenantId, int $deviceId): array
    {
        return $this->select($tenantId, 'p.device_id = :party', $deviceId);
    }

    /** @return list<array<string, mixed>> the pairings made from this phone session, oldest first */
    public function pairingsForSession(int $tenantId, int $sessionId): array
    {
        return $this->select($tenantId, 'p.session_id = :party', $sessionId);
    }

    /** @return list<array<string, mixed>> */
    public function pairingsFor(RemoteCaller $caller): array
    {
        return $caller->isDesktop()
            ? $this->pairingsForDevice($caller->tenantId, $caller->deviceId)
            : $this->pairingsForSession($caller->tenantId, $caller->sessionId);
    }

    /** @return array<string, mixed>|null one live pairing the caller is a party of */
    public function find(RemoteCaller $caller, string $id): ?array
    {
        foreach ($this->pairingsFor($caller) as $pairing) {
            if ($pairing['id'] === $id) {
                return $pairing;
            }
        }

        return null;
    }

    /**
     * The person confirms the phone at the desktop: pending becomes active.
     *
     * @return array<string, mixed>|null the pairing, or null when it is not this desktop's or is gone
     */
    public function confirm(RemoteCaller $desktop, string $id): ?array
    {
        $pairing = $this->find($desktop, $id);
        if ($pairing === null) {
            return null;
        }
        if ($pairing['status'] === 'pending') {
            $this->db->prepare(
                "UPDATE remote_pairings SET status = 'active', confirmed_at = :now
                  WHERE id = :id AND tenant_id = :tenant_id AND device_id = :device AND status = 'pending'"
            )->execute([':now' => $this->at(0), ':id' => $id, ':tenant_id' => $desktop->tenantId, ':device' => $desktop->deviceId]);
        }

        return $this->find($desktop, $id);
    }

    /** Either party ends a pairing; its waiting frames go with it. */
    public function remove(RemoteCaller $caller, string $id): bool
    {
        $party = $caller->isDesktop() ? 'device_id' : 'session_id';
        $bind = [':id' => $id, ':tenant_id' => $caller->tenantId, ':party' => $caller->isDesktop() ? $caller->deviceId : $caller->sessionId];
        $this->db->prepare(
            "DELETE FROM remote_frames WHERE tenant_id = :frame_tenant AND pairing_id IN
                (SELECT id FROM remote_pairings WHERE id = :id AND tenant_id = :tenant_id AND {$party} = :party)"
        )->execute($bind + [':frame_tenant' => $caller->tenantId]);
        $stmt = $this->db->prepare("DELETE FROM remote_pairings WHERE id = :id AND tenant_id = :tenant_id AND {$party} = :party");
        $stmt->execute($bind);

        return $stmt->rowCount() > 0;
    }

    // ── Frames ───────────────────────────────────────────────────────────

    /**
     * Store a frame for the other party of an active pairing.
     *
     * @return array{seq?: int, pairing?: array<string, mixed>, refused?: 'missing'|'pending'|'busy', retry_after?: int}
     */
    public function post(RemoteCaller $caller, string $pairingId, string $frame): array
    {
        $pairing = $this->find($caller, $pairingId);
        if ($pairing === null) {
            return ['refused' => 'missing'];
        }
        if ($pairing['status'] !== 'active') {
            return ['refused' => 'pending'];
        }

        $to = $caller->otherSide();
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) AS n, MIN(created_at) AS oldest FROM remote_frames
              WHERE tenant_id = :tenant_id AND pairing_id = :pairing AND to_side = :to AND created_at > :since'
        );
        $stmt->execute([':tenant_id' => $caller->tenantId, ':pairing' => $pairingId, ':to' => $to, ':since' => $this->at(-60)]);
        $window = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($window) && (int) $window['n'] >= self::FRAMES_PER_MINUTE) {
            $oldest = strtotime((string) $window['oldest'] . ' UTC');
            $retry = $oldest !== false ? $oldest + 60 - ($this->clock)() : 60;

            return ['refused' => 'busy', 'retry_after' => max(1, min(60, $retry))];
        }

        $insert = $this->db->prepare(
            'INSERT INTO remote_frames (tenant_id, pairing_id, to_side, frame, created_at)
             VALUES (:tenant_id, :pairing, :to, :frame, :now) RETURNING id'
        );
        $insert->execute([':tenant_id' => $caller->tenantId, ':pairing' => $pairingId, ':to' => $to, ':frame' => $frame, ':now' => $this->at(0)]);
        $seq = (int) $insert->fetchColumn();

        // Last seen, written at most once a minute per pairing.
        $this->db->prepare(
            'UPDATE remote_pairings SET last_seen_at = :now
              WHERE id = :id AND tenant_id = :tenant_id AND (last_seen_at IS NULL OR last_seen_at < :stale)'
        )->execute([':now' => $this->at(0), ':id' => $pairingId, ':tenant_id' => $caller->tenantId, ':stale' => $this->at(-self::SEEN_WRITE_SECONDS)]);

        $this->db->prepare('DELETE FROM remote_frames WHERE tenant_id = :tenant_id AND created_at < :cut')
            ->execute([':tenant_id' => $caller->tenantId, ':cut' => $this->at(-self::FRAME_KEEP_SECONDS)]);

        return ['seq' => $seq, 'pairing' => $pairing];
    }

    /**
     * Frames waiting for the caller after `seq`, oldest first, from its live,
     * active pairings only.
     *
     * @return list<array{seq: int, pairing: string, frame: string, at: string}>
     */
    public function frames(RemoteCaller $caller, int $after): array
    {
        $party = $caller->isDesktop() ? 'p.device_id' : 'p.session_id';
        $stmt = $this->db->prepare(
            "SELECT f.id, f.pairing_id, f.frame, f.created_at
               FROM remote_frames f JOIN remote_pairings p ON p.id = f.pairing_id AND p.tenant_id = f.tenant_id
              WHERE f.tenant_id = :frame_tenant AND f.to_side = :to AND f.id > :after AND f.created_at > :keep
                AND {$party} = :party AND p.status = 'active' AND " . self::LIVE . '
              ORDER BY f.id LIMIT ' . self::PAGE
        );
        $stmt->execute([
            ':frame_tenant' => $caller->tenantId,
            ':to' => $caller->kind,
            ':after' => $after,
            ':keep' => $this->at(-self::FRAME_KEEP_SECONDS),
            ':party' => $caller->isDesktop() ? $caller->deviceId : $caller->sessionId,
        ] + $this->liveParams($caller->tenantId));

        return array_values(array_map(static fn (array $r): array => [
            'seq' => (int) $r['id'],
            'pairing' => (string) $r['pairing_id'],
            'frame' => (string) $r['frame'],
            'at' => self::iso((string) $r['created_at']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    // ── Push ─────────────────────────────────────────────────────────────

    /**
     * The desktop's active pairings that may get a wake-up push now, at most
     * one per pairing every {@see self::PUSH_GAP_SECONDS}. Each one returned is
     * marked as pushed.
     *
     * @return list<array<string, mixed>>
     */
    public function claimWakes(RemoteCaller $desktop): array
    {
        $claimed = [];
        foreach ($this->pairingsForDevice($desktop->tenantId, $desktop->deviceId) as $pairing) {
            if ($pairing['status'] !== 'active') {
                continue;
            }
            $stmt = $this->db->prepare(
                'UPDATE remote_pairings SET last_push_at = :now
                  WHERE id = :id AND tenant_id = :tenant_id AND device_id = :device
                    AND (last_push_at IS NULL OR last_push_at <= :gap)'
            );
            $stmt->execute([
                ':now' => $this->at(0), ':id' => $pairing['id'], ':tenant_id' => $desktop->tenantId,
                ':device' => $desktop->deviceId, ':gap' => $this->at(-self::PUSH_GAP_SECONDS),
            ]);
            if ($stmt->rowCount() === 1) {
                $claimed[] = $pairing;
            }
        }

        return $claimed;
    }

    // ── Cuts ─────────────────────────────────────────────────────────────

    /**
     * A sign-in session ended: the pairings made from it end at once. Tidying
     * only: {@see self::LIVE} already refuses an ended session, so a failure
     * here never keeps a pairing relaying, and never fails the sign-out.
     */
    public static function forgetSession(PDO $db, int $sessionId): void
    {
        try {
            // @tenant-guard-ignore: a session is one person's sign-in; every pairing made from it ends with it, whichever workspace it was in. The caller resolved the id under its own scope.
            $db->prepare('DELETE FROM remote_pairings WHERE session_id = :sid')->execute([':sid' => $sessionId]);
        } catch (\PDOException) {
            // LIVE refuses it anyway.
        }
    }

    /**
     * A device was revoked: its pairings and its pairing code end at once.
     * Tidying only, like {@see self::forgetSession()}: LIVE refuses a revoked device.
     */
    public static function forgetDevice(PDO $db, int $tenantId, int $deviceId): void
    {
        try {
            $db->prepare('DELETE FROM remote_pairings WHERE tenant_id = :tenant_id AND device_id = :device')
                ->execute([':tenant_id' => $tenantId, ':device' => $deviceId]);
            $db->prepare('DELETE FROM remote_pair_codes WHERE tenant_id = :tenant_id AND device_id = :device')
                ->execute([':tenant_id' => $tenantId, ':device' => $deviceId]);
        } catch (\PDOException) {
            // LIVE refuses it anyway.
        }
    }

    // ── Presenting ───────────────────────────────────────────────────────

    /**
     * The pairing as the API shows it.
     *
     * @param array<string, mixed> $pairing
     * @return array<string, mixed>
     */
    public static function present(array $pairing): array
    {
        return [
            'id' => $pairing['id'],
            'device_id' => $pairing['device_id'],
            'device_name' => $pairing['device_name'],
            'phone_name' => $pairing['phone_name'],
            'phone_public_key' => $pairing['phone_public_key'],
            'status' => $pairing['status'],
            'created_at' => self::iso((string) $pairing['created_at']),
            'confirmed_at' => is_string($pairing['confirmed_at'] ?? null) ? self::iso($pairing['confirmed_at']) : null,
            'last_seen_at' => is_string($pairing['last_seen_at'] ?? null) ? self::iso($pairing['last_seen_at']) : null,
            'expires_at' => self::iso((string) $pairing['expires_at']),
        ];
    }

    /** A stored UTC time as ISO-8601. */
    public static function iso(string $stored): string
    {
        $ts = strtotime($stored . ' UTC');

        return gmdate('c', $ts === false ? 0 : $ts);
    }

    // ── Inside ───────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function select(int $tenantId, string $partyClause, int $party): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . '
               FROM remote_pairings p JOIN devices d2 ON d2.id = p.device_id AND d2.tenant_id = p.tenant_id
              WHERE ' . $partyClause . ' AND ' . self::LIVE . '
              ORDER BY p.created_at, p.id'
        );
        $stmt->execute([':party' => $party] + $this->liveParams($tenantId));

        return array_values(array_map(function (array $r): array {
            $status = (string) $r['status'];
            $base = $status === 'pending'
                ? (string) $r['created_at']
                : (string) ($r['last_seen_at'] ?? $r['confirmed_at'] ?? $r['created_at']);
            $baseTs = strtotime($base . ' UTC');
            $expires = ($baseTs === false ? 0 : $baseTs) + ($status === 'pending' ? self::PENDING_SECONDS : self::UNUSED_DAYS * 86400);

            return [
                'id' => (string) $r['id'],
                'device_id' => (int) $r['device_id'],
                'device_name' => (string) $r['device_name'],
                'phone_name' => (string) $r['phone_name'],
                'phone_public_key' => (string) $r['phone_public_key'],
                'status' => $status,
                'created_at' => (string) $r['created_at'],
                'confirmed_at' => $r['confirmed_at'] !== null ? (string) $r['confirmed_at'] : null,
                'last_seen_at' => $r['last_seen_at'] !== null ? (string) $r['last_seen_at'] : null,
                'expires_at' => gmdate('Y-m-d H:i:s', $expires),
                'profile_id' => (int) $r['profile_id'],
                'session_id' => (int) $r['session_id'],
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array<string, int|string> */
    private function liveParams(int $tenantId): array
    {
        return [
            ':tenant_id' => $tenantId,
            ':now_device' => $this->at(0),
            ':now_session' => $this->at(0),
            ':pending_cut' => $this->at(-self::PENDING_SECONDS),
            ':unused_cut' => $this->at(-self::UNUSED_DAYS * 86400),
        ];
    }

    /** Pairings of this device past their time go, and so do its spent codes. */
    private function pruneDevice(int $tenantId, int $deviceId): void
    {
        $this->db->prepare(
            "DELETE FROM remote_pairings
              WHERE tenant_id = :tenant_id AND device_id = :device
                AND ((status = 'pending' AND created_at <= :pending_cut)
                  OR (status = 'active' AND COALESCE(last_seen_at, confirmed_at, created_at) <= :unused_cut))"
        )->execute([
            ':tenant_id' => $tenantId, ':device' => $deviceId,
            ':pending_cut' => $this->at(-self::PENDING_SECONDS), ':unused_cut' => $this->at(-self::UNUSED_DAYS * 86400),
        ]);
    }

    private function failCode(int $tenantId, int $codeId): void
    {
        $this->db->prepare('UPDATE remote_pair_codes SET failures = failures + 1 WHERE id = :id AND tenant_id = :tenant_id')
            ->execute([':id' => $codeId, ':tenant_id' => $tenantId]);
    }

    /** Now plus $seconds, as stored: `Y-m-d H:i:s` UTC. */
    private function at(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', ($this->clock)() + $seconds);
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);

        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }
}
