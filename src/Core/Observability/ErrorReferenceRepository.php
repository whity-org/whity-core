<?php

declare(strict_types=1);

namespace Whity\Core\Observability;

use PDO;

/**
 * Which entry of the error list a reference belongs to (WHIT-1761).
 *
 * An entry keeps only its latest occurrence, so without this only the last
 * person to meet an error could be helped by the reference they were shown.
 * Holds the reference, the entry, the workspace and the time. No person.
 */
final class ErrorReferenceRepository
{
    /** Newest references kept for one entry, so an error storm can't fill the disk. */
    public const KEEP_PER_ENTRY = 1000;

    /** One insert in this many also removes what is over the cap, so a storm isn't slowed by it. */
    private const TRIM_EVERY = 50;

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $keep = self::KEEP_PER_ENTRY,
        private readonly int $trimEvery = self::TRIM_EVERY,
    ) {
    }

    public function add(int $groupId, string $reference, ?int $tenantId): void
    {
        $reference = self::normalise($reference);
        if ($reference === null) {
            return;
        }
        $this->pdo->prepare('INSERT INTO error_references (error_group_id, reference, tenant_id) VALUES (:group, :reference, :tenant)')
            ->execute([':group' => $groupId, ':reference' => $reference, ':tenant' => $tenantId]);
        if ((int) $this->pdo->lastInsertId() % $this->trimEvery !== 0) {
            return;
        }

        // @tenant-guard-ignore: the cap is per entry of the operator's list, whichever workspace met the error
        $trim = $this->pdo->prepare(
            'DELETE FROM error_references
              WHERE error_group_id = :group
                AND id <= (SELECT id FROM error_references WHERE error_group_id = :same ORDER BY id DESC LIMIT 1 OFFSET ' . $this->keep . ')'
        );
        $trim->execute([':group' => $groupId, ':same' => $groupId]);
    }

    /** The entry this reference was shown for. Forgives capitals, spaces and a missing dash. */
    public function groupId(string $typed): ?int
    {
        $reference = self::normalise($typed);
        if ($reference === null) {
            return null;
        }
        // @tenant-guard-ignore: read by the operator only (settings:manage in the system workspace), across every workspace
        $stmt = $this->pdo->prepare('SELECT error_group_id FROM error_references WHERE reference = :reference ORDER BY id DESC LIMIT 1');
        $stmt->execute([':reference' => $reference]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function pruneOlderThan(string $cutoff): int
    {
        // @tenant-guard-ignore: retention is one setting for the whole installation
        $stmt = $this->pdo->prepare('DELETE FROM error_references WHERE created_at < :cutoff');
        $stmt->execute([':cutoff' => $cutoff]);

        return $stmt->rowCount();
    }

    private static function normalise(string $typed): ?string
    {
        $hex = strtolower((string) preg_replace('/[\s\-]+/', '', $typed));

        return preg_match('/^[0-9a-f]{8}$/', $hex) === 1 ? substr($hex, 0, 4) . '-' . substr($hex, 4) : null;
    }
}
