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
    /** How many were left when that was noted; null before they were listed. */
    public ?int $filesLeft = null;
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
    /**
     * Why it waits, for the Tenants page. `ahead`: its 14 days are not over, and it will wait then.
     *
     * @var ?array{since: int, ahead: bool, reasons: list<array{code: string, details: list<string>, more: int}>}
     */
    public ?array $waits = null;

    /** No more tables or files than this for one reason; the rest is a number. */
    private const DETAILS = 20;

    public static function of(PDO $db, int $tenantId): self
    {
        $stmt = $db->prepare('SELECT deletion_progress FROM tenants WHERE id = :t');
        $stmt->execute([':t' => $tenantId]);
        $kept = json_decode((string) $stmt->fetchColumn(), true);
        $kept = is_array($kept) ? $kept : [];

        $it = new self();
        $it->cleanAt = is_int($kept['cleanAt'] ?? null) ? $kept['cleanAt'] : null;
        $it->files = (int) ($kept['files'] ?? 0);
        $it->filesLeft = is_int($kept['filesLeft'] ?? null) ? $kept['filesLeft'] : null;
        $it->lookedAt = is_int($kept['lookedAt'] ?? null) ? $kept['lookedAt'] : null;
        $it->rows = is_array($kept['rows'] ?? null) ? array_map('intval', $kept['rows']) : [];
        $it->said = is_string($kept['said'] ?? null) ? $kept['said'] : null;
        $it->renewalStopped = ($kept['renewalStopped'] ?? false) === true;
        $it->reminded = ($kept['reminded'] ?? false) === true;
        $it->owners = is_array($kept['owners'] ?? null) ? array_values(array_map('intval', $kept['owners'])) : [];
        $it->language = ($kept['language'] ?? 'en') === 'ar' ? 'ar' : 'en';
        $it->told = (int) ($kept['told'] ?? 0);
        $it->waits = self::waitsIn($kept);

        return $it;
    }

    /**
     * Why it waits now. The date stays for as long as it goes on waiting, whatever for.
     *
     * @param list<DeletionWait> $reasons none: it doesn't
     * @return bool whether that is news
     */
    public function waitsFor(array $reasons, bool $ahead = false): bool
    {
        $was = $this->waits;
        $details = [];
        foreach ($reasons as $reason) {
            $details[$reason->code] = [...$details[$reason->code] ?? [], ...$reason->details];
        }
        $this->waits = null;
        if ($details !== []) {
            $this->waits = ['since' => $was !== null && $was['ahead'] === $ahead ? $was['since'] : time(), 'ahead' => $ahead, 'reasons' => []];
            foreach ($details as $code => $about) {
                $about = array_values(array_unique($about));
                $this->waits['reasons'][] = ['code' => $code, 'details' => array_slice($about, 0, self::DETAILS), 'more' => max(0, count($about) - self::DETAILS)];
            }
        }

        return $this->waits !== $was;
    }

    /**
     * Every deletion that waits, or will when its 14 days are over. For the
     * operator only: it reads all workspaces.
     *
     * @phpstan-impure
     * @return list<array{id: int, name: string, name_language: string, closes_at: ?string, waits: array{since: int, ahead: bool, reasons: list<array{code: string, details: list<string>, more: int}>}}>
     */
    public static function waiting(PDO $db): array
    {
        $stmt = $db->prepare("SELECT id, name, name_language, deletion_purge_at, deletion_progress FROM tenants
            WHERE id > 0 AND lifecycle IN ('closing', 'purging') AND deletion_progress IS NOT NULL ORDER BY deletion_purge_at, id");
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $kept = json_decode((string) $row['deletion_progress'], true);
            $waits = is_array($kept) ? self::waitsIn($kept) : null;
            if ($waits !== null) {
                $out[] = [
                    'id' => (int) $row['id'],
                    'name' => (string) $row['name'],
                    'name_language' => (string) ($row['name_language'] ?? '') ?: 'en',
                    'closes_at' => $row['deletion_purge_at'] === null ? null : (string) $row['deletion_purge_at'],
                    'waits' => $waits,
                ];
            }
        }

        return $out;
    }

    /**
     * @param array<mixed> $kept
     * @return ?array{since: int, ahead: bool, reasons: list<array{code: string, details: list<string>, more: int}>}
     */
    private static function waitsIn(array $kept): ?array
    {
        $waits = $kept['waits'] ?? null;
        if (!is_array($waits) || !is_int($waits['since'] ?? null) || !is_array($waits['reasons'] ?? null)) {
            return null;
        }
        $reasons = [];
        foreach ($waits['reasons'] as $reason) {
            if (is_array($reason) && in_array($reason['code'] ?? null, DeletionWait::SHOWN, true)) {
                $reasons[] = [
                    'code' => $reason['code'],
                    'details' => array_values(array_filter(is_array($reason['details'] ?? null) ? $reason['details'] : [], is_string(...))),
                    'more' => (int) ($reason['more'] ?? 0),
                ];
            }
        }

        return $reasons === [] ? null : ['since' => $waits['since'], 'ahead' => ($waits['ahead'] ?? false) === true, 'reasons' => $reasons];
    }

    public function save(PDO $db, int $tenantId): void
    {
        $db->prepare('UPDATE tenants SET deletion_progress = :p WHERE id = :t AND lifecycle <> \'active\'')
            ->execute([':p' => json_encode(get_object_vars($this), JSON_INVALID_UTF8_SUBSTITUTE), ':t' => $tenantId]);
    }
}
