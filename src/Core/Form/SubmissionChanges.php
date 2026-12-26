<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;

/**
 * Data-access for `form_submission_changes` (migration 511): what the sender of a
 * returned submission has changed and not sent yet (WHIT-2110).
 *
 * Two open pages can't overwrite each other without being told. A page writes when
 * nothing is kept yet, when it has seen the version that is kept, or when it was
 * itself the last to save. The write carries that condition; it isn't only checked
 * before it.
 *
 * Every statement binds the tenant, and every read and write the person as well.
 * Stateless apart from the injected handle, so worker-safe.
 */
final class SubmissionChanges
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Holds the submission until the transaction ends, so a save and a send (or a
     * withdrawal) of the same one come one after the other.
     */
    public function lock(int $tenantId, int $submissionId): void
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return;
        }
        $this->db->prepare('SELECT id FROM form_submissions WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE')
            ->execute([':tenant_id' => $tenantId, ':id' => $submissionId]);
    }

    /** @return array{data: array<string, mixed>, step: int|null, version: string, page: string, updated_at: string}|null */
    public function find(int $tenantId, int $profileId, int $submissionId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT data, step, version, page, updated_at FROM form_submission_changes
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND submission_id = :submission_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':submission_id' => $submissionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return null;
        }
        $data = json_decode((string) $row['data'], true);

        return [
            'data' => is_array($data) ? $data : [],
            'step' => $row['step'] === null ? null : (int) $row['step'],
            'version' => (string) $row['version'],
            'page' => (string) $row['page'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /** Whether this page knows what is kept now: it saved last, or it has seen that version. */
    public function known(int $tenantId, int $profileId, int $submissionId, string $page, ?string $seen): bool
    {
        $kept = $this->find($tenantId, $profileId, $submissionId);

        return $kept === null ? $seen === null : $kept['page'] === $page || $kept['version'] === $seen;
    }

    /**
     * @param array<string, mixed> $data
     * @return bool false when another page saved since: nothing was written
     */
    public function save(int $tenantId, int $profileId, int $submissionId, array $data, ?int $step, string $page, ?string $seen): bool
    {
        // It had something to go on from, and that is gone: thrown away, or sent, elsewhere.
        if ($seen !== null && $this->find($tenantId, $profileId, $submissionId) === null) {
            return false;
        }
        $stmt = $this->db->prepare(
            'INSERT INTO form_submission_changes (submission_id, tenant_id, profile_id, data, step, version, page, updated_at)
             VALUES (:submission_id, :tenant_id, :profile_id, :data, :step, :version, :page, NOW())
             ON CONFLICT (submission_id, profile_id)
             DO UPDATE SET data = excluded.data, step = excluded.step, version = excluded.version, page = excluded.page, updated_at = NOW()
              WHERE form_submission_changes.tenant_id = excluded.tenant_id
                AND (form_submission_changes.page = excluded.page OR form_submission_changes.version = :seen)'
        );
        $stmt->execute([
            ':submission_id' => $submissionId,
            ':tenant_id' => $tenantId,
            ':profile_id' => $profileId,
            ':data' => json_encode($data === [] ? new \stdClass() : $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':step' => $step,
            ':version' => bin2hex(random_bytes(16)),
            ':page' => $page,
            ':seen' => $seen,
        ]);

        return $stmt->rowCount() === 1;
    }

    /** Thrown away by this person. Somebody else who may change the submission keeps theirs. */
    public function deleteOwn(int $tenantId, int $profileId, int $submissionId): void
    {
        $this->db->prepare(
            'DELETE FROM form_submission_changes
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND submission_id = :submission_id'
        )->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':submission_id' => $submissionId]);
    }

    /** Sent or withdrawn: nobody has anything left to change. */
    public function delete(int $tenantId, int $submissionId): void
    {
        $this->db->prepare('DELETE FROM form_submission_changes WHERE tenant_id = :tenant_id AND submission_id = :submission_id')
            ->execute([':tenant_id' => $tenantId, ':submission_id' => $submissionId]);
    }
}
