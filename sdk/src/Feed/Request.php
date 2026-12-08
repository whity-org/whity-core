<?php

declare(strict_types=1);

namespace Whity\Sdk\Feed;

/**
 * What core asks a plugin's feed dataset for (SDK 1.203, WHIT-1554, design
 * section 43 §5.2–5.3): one page of rows, for one person in one workspace.
 *
 * - `workspaceId`: the workspace of the feed key. Read that workspace's rows
 *   and no other's; core sets the same workspace as the call's.
 * - `profileId`: the person the key belongs to. Core has already checked
 *   their permission for the dataset; narrow further here if your own screens
 *   do (a person who sees only their own records).
 * - `conditions`: ANDed together.
 * - `byChange`: order by `updated_at`, then `id`; otherwise by `id`.
 * - `afterId`, `afterChange`: start after this row (keyset paging); with
 *   `byChange`, after (`afterChange`, `afterId`), otherwise after `afterId`.
 * - `limit`: return at most this many rows. Core asks one more than a page
 *   to know whether another page follows.
 */
final class Request
{
    /** @param list<Condition> $conditions */
    public function __construct(
        public readonly int $workspaceId,
        public readonly int $profileId,
        public readonly array $conditions = [],
        public readonly bool $byChange = false,
        public readonly ?int $afterId = null,
        public readonly ?string $afterChange = null,
        public readonly int $limit = 5000,
    ) {
    }

    /**
     * Whether a row is one this request asks for: it meets every condition
     * and comes after the cursor. For datasets kept in memory; a database
     * query puts the same in its WHERE.
     *
     * @param array<string, mixed> $row with `id`, `updated_at` (UTC `Y-m-d H:i:s`) and `deleted`
     */
    public function wants(array $row): bool
    {
        foreach ($this->conditions as $condition) {
            $value = $condition->field === 'deleted' ? (bool) ($row['deleted'] ?? false) : ($row[$condition->field] ?? null);
            if (!$condition->matches($value)) {
                return false;
            }
        }
        $id = (int) ($row['id'] ?? 0);
        if ($this->byChange && $this->afterChange !== null) {
            $changed = (string) ($row['updated_at'] ?? '');

            return $changed > $this->afterChange || ($changed === $this->afterChange && $id > (int) $this->afterId);
        }

        return $this->afterId === null || $id > $this->afterId;
    }
}
