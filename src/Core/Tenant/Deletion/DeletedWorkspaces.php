<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use Whity\Storage\StorageDriverInterface;

/**
 * Which workspaces were deleted, kept OUTSIDE the database (WHIT-1368).
 *
 * Restoring a backup brings a deleted workspace back. One small file per
 * workspace in the installation's own storage says it was deleted, so
 * `whity-cli workspace:purge --again` can delete it again before the site opens.
 *
 * It also says when the workspace was made: after a restore the database hands
 * out the same numbers again, and a NEW workspace must never be deleted because
 * an old one had its number.
 */
final class DeletedWorkspaces
{
    private const PREFIX = 'deleted-workspaces/';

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
