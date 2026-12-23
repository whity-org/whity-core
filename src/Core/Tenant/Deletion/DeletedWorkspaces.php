<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use Whity\Storage\StorageDriverInterface;

/**
 * Which workspaces were deleted, and which their owners kept after all, written
 * down OUTSIDE the database (WHIT-1368).
 *
 * Restoring a backup brings a deleted workspace back. One small file per
 * workspace in the installation's own storage says it was deleted, so
 * `whity-cli workspace:purge --again` can delete it again before the site opens.
 *
 * The other way round, a backup from while a workspace was closing brings back a
 * request that an owner has taken back since. {@see self::addKept()} remembers
 * that request, so it is never carried out.
 *
 * It also says when the workspace was made: after a restore the database hands
 * out the same numbers again, and a NEW workspace must never be deleted because
 * an old one had its number.
 */
final class DeletedWorkspaces
{
    private const PREFIX = 'deleted-workspaces/';
    private const KEPT = 'kept-workspaces/';

    public function __construct(private readonly StorageDriverInterface $files)
    {
    }

    public function add(int $tenantId, string $createdAt): void
    {
        $key = self::PREFIX . $tenantId . '-' . hash('sha256', $createdAt) . '.json';
        if ($this->files->exists($key)) {
            return;
        }
        $this->files->put($key, (string) json_encode([
            'workspace' => $tenantId,
            'created_at' => $createdAt,
            'deleted_at' => gmdate('Y-m-d H:i:s'),
        ]));
    }

    /** An owner took back the request made at that time. A later request of theirs is another one. */
    public function addKept(int $tenantId, string $createdAt, string $requestedAt): void
    {
        $this->files->put(self::keptKey($tenantId, $createdAt, $requestedAt), (string) json_encode([
            'workspace' => $tenantId,
            'created_at' => $createdAt,
            'deletion_requested_at' => $requestedAt,
            'kept_at' => gmdate('Y-m-d H:i:s'),
        ]));
    }

    public function wasKept(int $tenantId, string $createdAt, string $requestedAt): bool
    {
        return $this->files->exists(self::keptKey($tenantId, $createdAt, $requestedAt));
    }

    private static function keptKey(int $tenantId, string $createdAt, string $requestedAt): string
    {
        return self::KEPT . $tenantId . '-' . hash('sha256', $createdAt . '|' . $requestedAt) . '.json';
    }

    /** @return list<array{workspace: int, created_at: string, deleted_at: string}> */
    public function all(): array
    {
        $out = [];
        foreach ($this->files->list(self::PREFIX) as $key) {
            $row = json_decode((string) $this->files->get($key), true);
            if (!is_array($row) || !is_int($row['workspace'] ?? null) || !is_string($row['created_at'] ?? null)) {
                throw new \RuntimeException('Unreadable entry in the list of deleted workspaces: ' . $key);
            }
            $out[] = ['workspace' => $row['workspace'], 'created_at' => $row['created_at'], 'deleted_at' => (string) ($row['deleted_at'] ?? '')];
        }

        return $out;
    }
}
