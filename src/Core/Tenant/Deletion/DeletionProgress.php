<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use PDO;

/**
 * What a deletion has to remember between two runs (WHIT-1368), in the
 * workspace's own row: `tenants.deletion_progress`, cleared at the end.
 */
final class DeletionProgress
{
    /** When the first look found nothing left. */
    public ?int $cleanAt = null;
    public int $files = 0;
    /** When somebody first looked at it after its date. */
    public ?int $lookedAt = null;
    /** @var array<string, int> table => rows deleted */
    public array $rows = [];
    /** What the operator was last told, so they are told once. */
    public ?string $said = null;
    /** Whity stopped a subscription from renewing, so keeping the workspace starts it again. */
    public bool $renewalStopped = false;
    public bool $reminded = false;
    /** @var list<int> its owners, for the last email: by then they are not in it any more */
    public array $owners = [];
    public string $language = 'en';
    /** The last booking whose customer was told. */
    public int $told = 0;

    public static function of(PDO $db, int $tenantId): self
    {
        $stmt = $db->prepare('SELECT deletion_progress FROM tenants WHERE id = :t');
        $stmt->execute([':t' => $tenantId]);
        $kept = json_decode((string) $stmt->fetchColumn(), true);
        $kept = is_array($kept) ? $kept : [];

        $it = new self();
        $it->cleanAt = is_int($kept['cleanAt'] ?? null) ? $kept['cleanAt'] : null;
        $it->files = (int) ($kept['files'] ?? 0);
        $it->lookedAt = is_int($kept['lookedAt'] ?? null) ? $kept['lookedAt'] : null;
        $it->rows = is_array($kept['rows'] ?? null) ? array_map('intval', $kept['rows']) : [];
        $it->said = is_string($kept['said'] ?? null) ? $kept['said'] : null;
        $it->renewalStopped = ($kept['renewalStopped'] ?? false) === true;
        $it->reminded = ($kept['reminded'] ?? false) === true;
        $it->owners = is_array($kept['owners'] ?? null) ? array_values(array_map('intval', $kept['owners'])) : [];
        $it->language = ($kept['language'] ?? 'en') === 'ar' ? 'ar' : 'en';
        $it->told = (int) ($kept['told'] ?? 0);

        return $it;
    }

    public function save(PDO $db, int $tenantId): void
    {
        $db->prepare('UPDATE tenants SET deletion_progress = :p WHERE id = :t')
            ->execute([':p' => json_encode(get_object_vars($this)), ':t' => $tenantId]);
    }
}
