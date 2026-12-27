<?php

declare(strict_types=1);

namespace Whity\Auth;

use PDO;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Log\ScrubbedErrorLog;

/**
 * Sign-ins stopped by a limit, for the activity log (WHIT-2159): one entry per
 * limit reached, with how many tries it refused and the time it covers, and
 * never one per refused try. The tries are counted in `sign_in_limits` while the
 * limit lasts; {@see SignInLimitsJob} writes the entry once it has ended.
 *
 * A limit is one window of one of {@see LoginThrottleService}'s counters, so its
 * end is read from that counter.
 */
final class SignInLimits
{
    public const ADDRESS = 'address';
    public const EMAIL = 'email';
    public const PROFILE = 'profile';

    /** The entry each kind of limit leaves. */
    private const ACTIONS = [
        self::ADDRESS => 'auth.login.address_limited',
        self::EMAIL => 'auth.login.email_limited',
        self::PROFILE => 'auth.login.profile_limited',
    ];

    /** A try refused in the limit's last second may still be on its way here. */
    private const SETTLE_SECONDS = 60;

    /** At most this many entries a run; the rest wait for the next one. */
    private const BATCH = 1000;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Count one refused try. The same single statement whoever it was, known or
     * not, and it never fails the answer the visitor gets.
     *
     * @param string      $counter the counter that is full, as the shared store names it
     * @param string|null $seen    the address, or the email address already masked
     */
    public function refused(string $kind, string $counter, ?string $seen = null, ?int $profileId = null): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO sign_in_limits (limit_key, ends_at, kind, seen, profile_id, refused, first_at, last_at)
                 SELECT store_key, expires_at, :kind, :seen, CAST(:profile_id AS INTEGER), 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
                   FROM shared_store WHERE store_key = :counter AND expires_at IS NOT NULL
                 ON CONFLICT (limit_key, ends_at) DO UPDATE SET
                    refused = sign_in_limits.refused + 1, last_at = CURRENT_TIMESTAMP'
            )->execute([
                ':kind' => $kind,
                ':seen' => $seen === null ? null : mb_substr($seen, 0, 255),
                ':profile_id' => $profileId,
                ':counter' => $counter,
            ]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[sign-in limits] could not count a refused try', $e);
        }
    }

    /**
     * Write the entries of the limits that have ended.
     *
     * @return int how many
     */
    public function writeEnded(AuditLoggerInterface $audit): int
    {
        $stmt = $this->db->prepare(
            'SELECT limit_key, ends_at FROM sign_in_limits WHERE ends_at <= :ended ORDER BY ends_at, limit_key LIMIT ' . self::BATCH
        );
        // The shared store writes its times this way, by the same clock.
        $stmt->execute([':ended' => date('Y-m-d H:i:s', time() - self::SETTLE_SECONDS)]);
        /** @var list<array{limit_key: string, ends_at: string}> $ended */
        $ended = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $written = 0;
        foreach ($ended as $limit) {
            $this->db->beginTransaction();
            try {
                // Whoever deletes the row writes its entry, so two workers can't both do it.
                $take = $this->db->prepare(
                    'DELETE FROM sign_in_limits WHERE limit_key = :limit_key AND ends_at = :ends_at
                     RETURNING kind, seen, profile_id, refused, first_at, last_at, ends_at'
                );
                $take->execute([':limit_key' => $limit['limit_key'], ':ends_at' => $limit['ends_at']]);
                $row = $take->fetch(PDO::FETCH_ASSOC);
                $take->closeCursor();
                if (is_array($row)) {
                    $this->write($audit, $row);
                    $written++;
                }
                $this->db->commit();
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $e;
            }
        }

        return $written;
    }

    /** @param array<string, mixed> $row */
    private function write(AuditLoggerInterface $audit, array $row): void
    {
        $kind = (string) $row['kind'];
        $profileId = $row['profile_id'] === null ? null : (int) $row['profile_id'];
        $seen = $row['seen'] === null ? null : (string) $row['seen'];
        $metadata = [
            'refused' => (int) $row['refused'],
            'first_refused_at' => self::time($row['first_at']),
            'last_refused_at' => self::time($row['last_at']),
            'limit_ended_at' => self::time($row['ends_at']),
        ];
        if ($kind !== self::PROFILE && $seen !== null) {
            $metadata[$kind] = $seen;
        }
        $audit->record(self::ACTIONS[$kind] ?? self::ACTIONS[self::ADDRESS], [
            'tenant_id' => 0,
            'actor_user_id' => null,
            'target_type' => $profileId === null ? null : 'user',
            'target_id' => $profileId,
            'metadata' => $metadata,
            // An IPv6 limit is on a whole network, which is not one address.
            'ip_address' => $kind === self::ADDRESS && $seen !== null && filter_var($seen, FILTER_VALIDATE_IP) !== false ? $seen : null,
        ]);
    }

    private static function time(mixed $stored): string
    {
        return substr((string) $stored, 0, 19);
    }
}
