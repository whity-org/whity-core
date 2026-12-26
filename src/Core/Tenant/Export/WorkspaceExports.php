<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

use PDO;

/**
 * The copies of a workspace its owners asked for (WHIT-1367, MW.5): one at a
 * time, one a day, kept for a week.
 *
 * Times are UTC, compared as `Y-m-d H:i:s` text, which both engines order.
 */
final class WorkspaceExports
{
    public const WAITING = 'waiting';
    public const MAKING = 'making';
    public const READY = 'ready';
    public const FAILED = 'failed';
    public const EXPIRED = 'expired';

    public const FAILURE_NO_SPACE = 'no_space';
    public const FAILURE_ERROR = 'error';
    public const FAILURE_STOPPED = 'stopped';

    public const KEPT_DAYS = 7;

    /** A copy with no sign of life for this long is over: its worker is gone. */
    private const SILENT_HOURS = 3;

    private const COLUMNS = 'id, tenant_id, requested_by_profile_id, status, failure, storage_key, byte_size, record_count, file_count, missing_files, missing_plugins, created_at, finished_at, expires_at, downloaded_at';

    /** @param (\Closure(): int)|null $clock */
    public function __construct(private readonly PDO $db, private readonly ?\Closure $clock = null)
    {
    }

    /**
     * Ask for a copy.
     *
     * @return int its id
     * @throws ExportRefused
     */
    public function request(int $tenantId, int $profileId): int
    {
        $this->check($tenantId);
        $stmt = $this->db->prepare(
            "INSERT INTO workspace_exports (tenant_id, requested_by_profile_id, status, created_at)
             VALUES (:t, :p, 'waiting', :now)
             ON CONFLICT DO NOTHING RETURNING id"
        );
        $stmt->execute([':t' => $tenantId, ':p' => $profileId, ':now' => $this->at(0)]);
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($id === false) {
            // Somebody else asked in the same moment.
            throw new ExportRefused(ExportRefused::RUNNING);
        }

        return (int) $id;
    }

    /** @throws ExportRefused when none can be asked for now */
    public function check(int $tenantId): void
    {
        $last = $this->latest($tenantId);
        if ($last !== null && in_array($last['status'], [self::WAITING, self::MAKING], true)) {
            throw new ExportRefused(ExportRefused::RUNNING);
        }
        $next = $this->nextAllowedAt($tenantId);
        if ($next !== null) {
            throw new ExportRefused(ExportRefused::TOO_SOON, $next);
        }
    }

    /** When the next one may be asked for, or null for now. One that failed doesn't count. */
    public function nextAllowedAt(int $tenantId): ?string
    {
        $stmt = $this->db->prepare(
            "SELECT MAX(created_at) FROM workspace_exports
              WHERE tenant_id = :t AND status IN ('ready', 'expired') AND created_at > :since"
        );
        $stmt->execute([':t' => $tenantId, ':since' => $this->at(-86400)]);
        $last = $stmt->fetchColumn();

        return is_string($last) ? gmdate('Y-m-d H:i:s', (int) strtotime($last . ' UTC') + 86400) : null;
    }

    /** @return array<string, mixed>|null the newest */
    public function latest(int $tenantId): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM workspace_exports WHERE tenant_id = :t ORDER BY id DESC LIMIT 1');
        $stmt->execute([':t' => $tenantId]);

        return self::row($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed>|null */
    public function find(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM workspace_exports WHERE tenant_id = :t AND id = :id');
        $stmt->execute([':t' => $tenantId, ':id' => $id]);

        return self::row($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** Take it on. False when another worker has it, or it is over. */
    public function start(int $tenantId, int $id): bool
    {
        return $this->change($tenantId, $id, [self::WAITING], ['status' => self::MAKING, 'heartbeat_at' => $this->at(0)]);
    }

    public function alive(int $tenantId, int $id): void
    {
        $this->change($tenantId, $id, [self::MAKING], ['heartbeat_at' => $this->at(0)]);
    }

    /**
     * Where its file is about to be written, noted first: should its worker stop
     * on the way, {@see leftBehind()} still knows what to remove.
     */
    public function storingAt(int $tenantId, int $id, string $storageKey): bool
    {
        return $this->change($tenantId, $id, [self::MAKING], ['storage_key' => $storageKey, 'heartbeat_at' => $this->at(0)]);
    }

    /** False when it was given up in the meantime; the file is then nobody's. */
    public function finish(int $tenantId, int $id, string $storageKey, int $bytes, ExportResult $result): bool
    {
        return $this->change($tenantId, $id, [self::MAKING], [
            'status' => self::READY,
            'storage_key' => $storageKey,
            'byte_size' => $bytes,
            'record_count' => $result->records,
            'file_count' => $result->files,
            'missing_files' => json_encode(array_slice($result->missingFiles, 0, 200), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'missing_plugins' => json_encode($result->missingPlugins, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'finished_at' => $this->at(0),
            'expires_at' => $this->at(self::KEPT_DAYS * 86400),
        ]);
    }

    public function fail(int $tenantId, int $id, string $failure): bool
    {
        return $this->change($tenantId, $id, [self::WAITING, self::MAKING], ['status' => self::FAILED, 'failure' => $failure, 'finished_at' => $this->at(0)]);
    }

    /** Whether this was its first download. */
    public function downloaded(int $tenantId, int $id): bool
    {
        $stmt = $this->db->prepare('UPDATE workspace_exports SET downloaded_at = :now WHERE tenant_id = :t AND id = :id AND downloaded_at IS NULL');
        $stmt->execute([':now' => $this->at(0), ':t' => $tenantId, ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Whether its file may still be taken.
     *
     * @param array<string, mixed> $export
     */
    public function isThere(array $export): bool
    {
        return $export['status'] === self::READY && (string) $export['expires_at'] > $this->at(0);
    }

    /**
     * Copies past their week, in every workspace, for the hourly sweep.
     *
     * @return list<array{tenant_id: int, id: int, storage_key: string}>
     */
    public function past(): array
    {
        // @tenant-guard-ignore: the sweep looks across workspaces, and changes each row by its own tenant_id.
        $stmt = $this->db->prepare("SELECT tenant_id, id, storage_key FROM workspace_exports WHERE status = 'ready' AND expires_at <= :now ORDER BY id LIMIT 200");
        $stmt->execute([':now' => $this->at(0)]);

        return array_map(
            static fn (array $r): array => ['tenant_id' => (int) $r['tenant_id'], 'id' => (int) $r['id'], 'storage_key' => (string) $r['storage_key']],
            array_values($stmt->fetchAll(PDO::FETCH_ASSOC))
        );
    }

    /**
     * Files of copies that were never finished, in every workspace.
     *
     * @return list<array{tenant_id: int, id: int, storage_key: string}>
     */
    public function leftBehind(): array
    {
        // @tenant-guard-ignore: the sweep looks across workspaces, and changes each row by its own tenant_id.
        $stmt = $this->db->prepare("SELECT tenant_id, id, storage_key FROM workspace_exports WHERE status = 'failed' AND storage_key IS NOT NULL ORDER BY id LIMIT 200");
        $stmt->execute();

        return array_map(
            static fn (array $r): array => ['tenant_id' => (int) $r['tenant_id'], 'id' => (int) $r['id'], 'storage_key' => (string) $r['storage_key']],
            array_values($stmt->fetchAll(PDO::FETCH_ASSOC))
        );
    }

    /** A copy that failed has no file any more. */
    public function cleared(int $tenantId, int $id): void
    {
        $this->change($tenantId, $id, [self::FAILED], ['storage_key' => null]);
    }

    public function expire(int $tenantId, int $id): void
    {
        $this->change($tenantId, $id, [self::READY], ['status' => self::EXPIRED, 'storage_key' => null]);
    }

    /**
     * Give up on copies whose worker is gone, so the owner can ask again.
     *
     * @return list<array{tenant_id: int, id: int}>
     */
    public function giveUpOnSilent(): array
    {
        // @tenant-guard-ignore: the sweep looks across workspaces, and changes each row by its own tenant_id.
        $stmt = $this->db->prepare(
            "SELECT tenant_id, id FROM workspace_exports
              WHERE (status = 'making' AND heartbeat_at < :silent) OR (status = 'waiting' AND created_at < :day)"
        );
        $stmt->execute([':silent' => $this->at(-self::SILENT_HOURS * 3600), ':day' => $this->at(-86400)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($this->fail((int) $row['tenant_id'], (int) $row['id'], self::FAILURE_STOPPED)) {
                $out[] = ['tenant_id' => (int) $row['tenant_id'], 'id' => (int) $row['id']];
            }
        }

        return $out;
    }

    /**
     * @param list<string>                   $from
     * @param array<string, int|string|null> $set columns named by this class, never input
     */
    private function change(int $tenantId, int $id, array $from, array $set): bool
    {
        $assign = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($set)));
        $in = implode(', ', array_fill(0, count($from), '?'));
        $stmt = $this->db->prepare("UPDATE workspace_exports SET {$assign} WHERE tenant_id = ? AND id = ? AND status IN ({$in})");
        $stmt->execute([...array_values($set), $tenantId, $id, ...$from]);

        return $stmt->rowCount() > 0;
    }

    private function at(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', ($this->clock !== null ? ($this->clock)() : time()) + $seconds);
    }

    /** @return array<string, mixed>|null */
    private static function row(mixed $row): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        foreach (['id', 'tenant_id', 'requested_by_profile_id', 'byte_size', 'record_count', 'file_count'] as $column) {
            $row[$column] = $row[$column] === null ? null : (int) $row[$column];
        }
        foreach (['missing_files', 'missing_plugins'] as $column) {
            $list = json_decode((string) $row[$column], true);
            $row[$column] = is_array($list) ? $list : [];
        }

        return $row;
    }
}
