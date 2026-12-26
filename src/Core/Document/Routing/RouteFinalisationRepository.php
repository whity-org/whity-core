<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;

/**
 * What the engine did when a route reached its finalise step (WHIT-921, #1725,
 * migration 234): one row per route.
 *
 * Not a trail entry. The trail records what PEOPLE did, and nobody acts at a
 * finalise step; this records the engine's own work: which version the final
 * document was made from (with its SHA-256), the document and the PDF it made,
 * and whether it is still waiting. `status` moves from `waiting` to `done` or
 * `failed`; a person may send a failed one back to `waiting` to try again.
 *
 * ONE ATTEMPT AT A TIME. {@see claim()} hands out a token, and only the attempt
 * holding the current token can finish the row ({@see complete()},
 * {@see release()}, {@see fail()}). An attempt that ran past its claim and was
 * overtaken finds its token gone and changes nothing.
 *
 * TENANT-OWNED. Every statement binds a literal `tenant_id` predicate.
 * Stateless apart from the injected handle — worker-safe.
 */
final class RouteFinalisationRepository
{
    public const WAITING = 'waiting';
    public const DONE = 'done';
    public const FAILED = 'failed';

    /** How long one attempt may hold the row before another may try (seconds). */
    public const CLAIM_SECONDS = 300;

    /** Advisory lock of an attempt that is still alive ('WHRF'), and the size of its second part. */
    private const HOLD = 0x57485246;
    private const HOLD_IDS = 2147483647;

    private const COLUMNS = 'id, tenant_id, route_id, step_id, subject_type, subject_id, template_id,
                             subject_version, content_hash, status, reason, document_id, artifact_id,
                             attempts, attempt_started_at, reached_at, finalised_at, tell_owed, number_owed';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Record that a route reached its finalise step, with the version it will be
     * made from. Two branches reaching it at once both succeed: the insert is
     * ignored when the row exists. A route that reaches it again (after a
     * send-back and a resubmit) updates the version while it is still waiting; a
     * finished one is left as it is.
     */
    public function reach(
        int $tenantId,
        int $routeId,
        int $stepId,
        string $subjectType,
        int $subjectId,
        ?int $templateId,
        ?int $subjectVersion,
        ?string $contentHash,
    ): void {
        $insert = $this->db->prepare(
            'INSERT INTO route_finalisations
                 (tenant_id, route_id, step_id, subject_type, subject_id, template_id,
                  subject_version, content_hash, status, attempts, reached_at)
             VALUES (:tenant_id, :route_id, :step_id, :subject_type, :subject_id, :template_id,
                     :version, :hash, :status, 0, NOW())
             ON CONFLICT (route_id) DO NOTHING'
        );
        $insert->execute([
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':step_id' => $stepId,
            ':subject_type' => $subjectType,
            ':subject_id' => $subjectId,
            ':template_id' => $templateId,
            ':version' => $subjectVersion,
            ':hash' => $contentHash,
            ':status' => self::WAITING,
        ]);
        if ($insert->rowCount() === 1) {
            return;
        }

        $update = $this->db->prepare(
            'UPDATE route_finalisations
                SET subject_version = :version, content_hash = :hash, template_id = :template_id,
                    artifact_id = NULL
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND status = :waiting'
        );
        $update->execute([
            ':version' => $subjectVersion,
            ':hash' => $contentHash,
            ':template_id' => $templateId,
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':waiting' => self::WAITING,
        ]);
    }

    /** @return array<string, mixed>|null */
    public function findForRoute(int $tenantId, int $routeId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM route_finalisations
              WHERE tenant_id = :tenant_id AND route_id = :route_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::normalize($row) : null;
    }

    /**
     * The finalisation that made (or is making) this document, or null: the
     * document page says why a route's final document has no PDF and offers
     * another try (WHIT-1370).
     *
     * @return array<string, mixed>|null
     */
    public function findForDocument(int $tenantId, int $documentId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM route_finalisations
              WHERE tenant_id = :tenant_id AND document_id = :document_id
              ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':document_id' => $documentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::normalize($row) : null;
    }

    /**
     * The newest finalisation on a subject, or null.
     *
     * @return array<string, mixed>|null
     */
    public function latestForSubject(int $tenantId, string $subjectType, int $subjectId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM route_finalisations
              WHERE tenant_id = :tenant_id AND subject_type = :subject_type AND subject_id = :subject_id
              ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':subject_type' => $subjectType, ':subject_id' => $subjectId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::normalize($row) : null;
    }

    /**
     * Hold a step while this process works on it, however slow the PDF is
     * (WHIT-2033). {@see self::CLAIM_SECONDS} alone would let a second attempt
     * start beside a slow first one. The lock lives in this process's database
     * session, so the database lets go of it when the process is gone. False
     * when another process is still on it.
     */
    public function hold(int $id): bool
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return true;
        }
        $stmt = $this->db->prepare('SELECT CASE WHEN pg_try_advisory_lock(:ns, :id) THEN 1 ELSE 0 END');
        $stmt->execute([':ns' => self::HOLD, ':id' => $id % self::HOLD_IDS]);

        return (int) $stmt->fetchColumn() === 1;
    }

    public function letGo(int $id): void
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $this->db->prepare('SELECT pg_advisory_unlock(:ns, :id)')->execute([':ns' => self::HOLD, ':id' => $id % self::HOLD_IDS]);
        }
    }

    /**
     * Take the row for one attempt, and return the token that attempt must
     * finish it with. Null when it is finished, or another attempt took it in
     * the last few minutes, so two attempts never render the same final
     * document twice.
     */
    public function claim(int $tenantId, int $id): ?string
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $stale = $now->modify('-' . self::CLAIM_SECONDS . ' seconds');
        $token = bin2hex(random_bytes(16));
        $stmt = $this->db->prepare(
            'UPDATE route_finalisations
                SET attempt_started_at = :now, attempts = attempts + 1, claim_token = :token
              WHERE id = :id AND tenant_id = :tenant_id AND status = :waiting
                AND (attempt_started_at IS NULL OR attempt_started_at < :stale)'
        );
        $stmt->execute([
            ':now' => $now->format('Y-m-d H:i:s'),
            ':token' => $token,
            ':id' => $id,
            ':tenant_id' => $tenantId,
            ':waiting' => self::WAITING,
            ':stale' => $stale->format('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() === 1 ? $token : null;
    }

    /** Let the next attempt take the row at once, recording why this one stopped. */
    public function release(int $tenantId, int $id, string $token, string $reason, ?int $documentId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE route_finalisations
                SET attempt_started_at = NULL, claim_token = NULL, reason = :reason,
                    document_id = COALESCE(:document_id, document_id)
              WHERE id = :id AND tenant_id = :tenant_id AND status = :waiting AND claim_token = :token'
        );
        $stmt->execute([
            ':reason' => $reason,
            ':document_id' => $documentId,
            ':id' => $id,
            ':tenant_id' => $tenantId,
            ':waiting' => self::WAITING,
            ':token' => $token,
        ]);
    }

    /** False when this attempt was overtaken and finished nothing. */
    public function complete(int $tenantId, int $id, string $token, int $documentId, int $artifactId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE route_finalisations
                SET status = :done, reason = NULL, document_id = :document_id, artifact_id = :artifact_id,
                    tell_owed = TRUE, finalised_at = NOW()
              WHERE id = :id AND tenant_id = :tenant_id AND status = :waiting AND claim_token = :token'
        );
        $stmt->execute([
            ':done' => self::DONE,
            ':document_id' => $documentId,
            ':artifact_id' => $artifactId,
            ':id' => $id,
            ':tenant_id' => $tenantId,
            ':waiting' => self::WAITING,
            ':token' => $token,
        ]);

        return $stmt->rowCount() === 1;
    }

    /** False when this attempt was overtaken and failed nothing. */
    public function fail(int $tenantId, int $id, string $token, string $reason, ?int $documentId, bool $tell = true): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE route_finalisations
                SET status = :failed, reason = :reason, document_id = COALESCE(:document_id, document_id),
                    ' . ($tell ? 'tell_owed = TRUE' : 'attempt_started_at = NULL, claim_token = NULL') . '
              WHERE id = :id AND tenant_id = :tenant_id AND status = :waiting AND claim_token = :token'
        );
        $stmt->execute([
            ':failed' => self::FAILED,
            ':reason' => $reason,
            ':document_id' => $documentId,
            ':id' => $id,
            ':tenant_id' => $tenantId,
            ':waiting' => self::WAITING,
            ':token' => $token,
        ]);

        return $stmt->rowCount() === 1;
    }

    /** The route ended before its final document was made (WHIT-2118): it no longer waits, and nobody makes it. */
    public function abandon(int $tenantId, int $routeId, string $reason): void
    {
        $stmt = $this->db->prepare(
            'UPDATE route_finalisations
                SET status = :failed, reason = :reason, attempt_started_at = NULL, claim_token = NULL
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND status = :waiting'
        );
        $stmt->execute([':failed' => self::FAILED, ':reason' => $reason, ':tenant_id' => $tenantId, ':route_id' => $routeId, ':waiting' => self::WAITING]);
    }

    /**
     * Somebody asked for another try: a failed or waiting row goes back to
     * waiting with its attempts counted from zero. A finished one is left as it
     * is. False when there was nothing to try again.
     */
    public function reopen(int $tenantId, int $routeId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE route_finalisations
                SET status = :waiting, reason = NULL, attempts = 0, attempt_started_at = NULL, claim_token = NULL,
                    tell_owed = FALSE
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND status <> :done'
        );
        $stmt->execute([
            ':waiting' => self::WAITING,
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':done' => self::DONE,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * This attempt's PDF is stored: called in the transaction that records the
     * artifact, so a next attempt never makes a second one. False when another
     * attempt has taken over.
     */
    public function made(int $tenantId, int $id, string $token, int $documentId, int $artifactId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE route_finalisations SET document_id = :document_id, artifact_id = :artifact_id
              WHERE id = :id AND tenant_id = :tenant_id AND status = :waiting AND claim_token = :token'
        );
        $stmt->execute([':document_id' => $documentId, ':artifact_id' => $artifactId, ':id' => $id, ':tenant_id' => $tenantId, ':waiting' => self::WAITING, ':token' => $token]);

        return $stmt->rowCount() === 1;
    }

    /** The document's number is about to be handed out and announced, or has been. */
    public function oweNumber(int $tenantId, int $id, bool $owed): void
    {
        $this->db->prepare('UPDATE route_finalisations SET number_owed = ' . ($owed ? 'TRUE' : 'FALSE') . ' WHERE id = :id AND tenant_id = :tenant_id')
            ->execute([':id' => $id, ':tenant_id' => $tenantId]);
    }

    /**
     * A finished step whose end was never told, because the process was gone
     * first: true for the one caller that tells it now.
     */
    public function claimTelling(int $tenantId, int $id): ?string
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $token = bin2hex(random_bytes(16));
        $stmt = $this->db->prepare(
            'UPDATE route_finalisations SET attempt_started_at = :now, claim_token = :token
              WHERE id = :id AND tenant_id = :tenant_id AND tell_owed = TRUE
                AND (attempt_started_at IS NULL OR attempt_started_at < :stale)'
        );
        $stmt->execute([
            ':now' => $now->format('Y-m-d H:i:s'),
            ':token' => $token,
            ':id' => $id,
            ':tenant_id' => $tenantId,
            ':stale' => $now->modify('-' . self::CLAIM_SECONDS . ' seconds')->format('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() === 1 ? $token : null;
    }

    /** Everybody who hears of the end has heard. */
    public function told(int $tenantId, int $id, string $token): void
    {
        $this->db->prepare(
            'UPDATE route_finalisations SET tell_owed = FALSE, attempt_started_at = NULL, claim_token = NULL
              WHERE id = :id AND tenant_id = :tenant_id AND claim_token = :token'
        )->execute([':id' => $id, ':tenant_id' => $tenantId, ':token' => $token]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalize(array $row): array
    {
        $int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;

        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'route_id' => (int) $row['route_id'],
            'step_id' => (int) $row['step_id'],
            'subject_type' => (string) $row['subject_type'],
            'subject_id' => (int) $row['subject_id'],
            'template_id' => $int($row['template_id']),
            'subject_version' => $int($row['subject_version']),
            'content_hash' => $row['content_hash'] !== null ? (string) $row['content_hash'] : null,
            'status' => (string) $row['status'],
            'reason' => $row['reason'] !== null ? (string) $row['reason'] : null,
            'document_id' => $int($row['document_id']),
            'artifact_id' => $int($row['artifact_id']),
            'attempts' => (int) $row['attempts'],
            'attempt_started_at' => $row['attempt_started_at'] !== null ? (string) $row['attempt_started_at'] : null,
            'tell_owed' => \Whity\Core\Db\DbBool::of($row['tell_owed']),
            'number_owed' => \Whity\Core\Db\DbBool::of($row['number_owed']),
            'reached_at' => (string) $row['reached_at'],
            'finalised_at' => $row['finalised_at'] !== null ? (string) $row['finalised_at'] : null,
        ];
    }
}
