<?php

declare(strict_types=1);

namespace Whity\Core\Document;

use PDO;

/**
 * The pictures and files that a document's or a saved block's content names
 * (WHIT-2041).
 *
 * Content names a file by its `document_source_files` row: a picture by the
 * row's address, a file block by its id. A row belongs to one document or one
 * saved block. Content taken over from another one (a copy, a paste, a saved
 * block) gets rows of its own here, pointing at the same stored file, so it
 * keeps its pictures when the first one is deleted or closed to its readers.
 *
 * Nobody gets a file this way that they could not open: each caller says which
 * rows may be taken over.
 */
final class DocumentContentFiles
{
    /** The columns of `document_source_files` that say whose a row is. */
    public const DOCUMENT = 'source_id';
    public const SAVED_BLOCK = 'saved_block_id';

    private const PLACE = [self::DOCUMENT => 'document-sources', self::SAVED_BLOCK => 'saved-blocks'];
    private const ADDRESS = '#^/api/(?:v1/)?(document-sources|saved-blocks)/(\d+)/files/(\d+)/content$#';
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * Everything that keeps content, with whose it is and who wrote it. A saved
     * block is its owner's; a shared document is also its last editor's.
     */
    private const CONTENT = [
        'document_sources' => 'SELECT t.id, t.id AS owner_id, t.page, t.blocks, t.scope, t.created_by AS author, t.updated_by AS editor
            FROM document_sources t WHERE t.tenant_id = :tenant_id',
        'document_source_versions' => 'SELECT t.id, t.source_id AS owner_id, t.page, t.blocks, d.scope, d.created_by AS author, t.published_by_profile_id AS editor
            FROM document_source_versions t JOIN document_sources d ON d.id = t.source_id AND d.tenant_id = t.tenant_id WHERE t.tenant_id = :tenant_id',
        'saved_blocks' => "SELECT t.id, t.id AS owner_id, NULL AS page, t.blocks, 'personal' AS scope, t.owner_profile_id AS author, NULL AS editor
            FROM saved_blocks t WHERE t.tenant_id = :tenant_id",
        'saved_block_versions' => "SELECT t.id, t.saved_block_id AS owner_id, NULL AS page, t.blocks, 'personal' AS scope, b.owner_profile_id AS author, NULL AS editor
            FROM saved_block_versions t JOIN saved_blocks b ON b.id = t.saved_block_id AND b.tenant_id = t.tenant_id WHERE t.tenant_id = :tenant_id",
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    /** @param self::DOCUMENT|self::SAVED_BLOCK $owner */
    public static function address(string $owner, int $ownerId, int $fileId): string
    {
        return '/api/v1/' . self::PLACE[$owner] . "/{$ownerId}/files/{$fileId}/content";
    }

    /**
     * The files this content names, by row id.
     *
     * @return list<int>
     */
    public static function namedIn(mixed $content): array
    {
        $ids = [];
        self::map($content, static function (int $fileId) use (&$ids): ?int {
            $ids[$fileId] = true;

            return null;
        }, static fn (int $fileId): string => '');

        return array_keys($ids);
    }

    /**
     * The content with every file it may take over made its own. One it may not
     * stays named as it was, and shows to those who can open it there.
     *
     * @template T
     * @param self::DOCUMENT|self::SAVED_BLOCK $owner
     * @param T $content
     * @param callable(array{id: int, source_id: int|null, saved_block_id: int|null, stored_file_id: int}): bool $mayTake
     * @return T
     */
    public function adopt(int $tenantId, string $owner, int $ownerId, mixed $content, callable $mayTake, ?int $profileId): mixed
    {
        return $this->rewrite(
            $owner,
            $ownerId,
            $content,
            fn (int $fileId, ?string $namedOwner, ?int $namedId): ?int => $this->own($tenantId, $owner, $ownerId, $fileId, $namedOwner, $namedId, $mayTake, $profileId),
        );
    }

    /**
     * Before a document is deleted: other content of the workspace that names
     * its files gets them as its own, when the people who wrote that content
     * could open the document.
     *
     * @param callable(int): bool $couldOpen whether this person can open the document
     */
    public function release(int $tenantId, int $sourceId, callable $couldOpen): void
    {
        $rows = $this->db->prepare('SELECT id FROM document_source_files WHERE tenant_id = :tenant_id AND source_id = :source_id');
        $rows->execute([':tenant_id' => $tenantId, ':source_id' => $sourceId]);
        $ids = array_map(intval(...), $rows->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            return;
        }
        $patterns = ['%/document-sources/' . $sourceId . '/files/%'];
        foreach ($ids as $id) {
            // PostgreSQL's JSONB writes a space after the colon.
            array_push($patterns, '%"fileId":"' . $id . '"%', '%"fileId": "' . $id . '"%');
        }
        $known = [];
        foreach ($this->naming($tenantId, $patterns) as [$table, $row]) {
            [$owner, $ownerId] = self::ownerOf($table, $row);
            $people = self::writers($row);
            if (($owner === self::DOCUMENT && $ownerId === $sourceId) || $people === []) {
                continue;
            }
            foreach ($people as $profileId) {
                if (!($known[$profileId] ??= $couldOpen($profileId))) {
                    continue 2;
                }
            }
            $this->store($tenantId, $table, $row, fn (mixed $content): mixed => $this->adopt(
                $tenantId,
                $owner,
                $ownerId,
                $content,
                static fn (array $file): bool => $file['source_id'] === $sourceId,
                $people[0],
            ));
        }
    }

    /**
     * Pictures whose document was deleted before copies had files of their own.
     * The stored file still says which document it was in, but not which address
     * it had. So a picture is given back only when that is certain: the content
     * left names exactly as many files of the document as it had, which puts
     * them in the same order; and only to content whose writers put it there.
     * Anything else keeps its file, and its gap.
     *
     * @return int how many contents were repaired
     */
    public function repair(): int
    {
        // @tenant-guard-ignore: runs once, in a migration, over every workspace; each file is then handled in its own.
        $stmt = $this->db->query("SELECT id, tenant_id, storage_key, created_by_profile_id FROM stored_files WHERE storage_key LIKE '%/document-sources/%' ORDER BY created_at, id");
        $files = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $file) {
            if (preg_match('#/document-sources/(\d+)/#', (string) $file['storage_key'], $m) === 1) {
                $files[(int) $file['tenant_id']][(int) $m[1]][] = [(int) $file['id'], (int) $file['created_by_profile_id']];
            }
        }
        $repaired = 0;
        $alive = $this->db->prepare('SELECT 1 FROM document_sources WHERE id = :id AND tenant_id = :tenant_id');
        foreach ($files as $tenantId => $documents) {
            foreach ($documents as $sourceId => $left) {
                $alive->execute([':id' => $sourceId, ':tenant_id' => $tenantId]);
                $exists = $alive->fetchColumn() !== false;
                $alive->closeCursor();
                if (!$exists) {
                    $repaired += $this->repairOne($tenantId, $sourceId, $left);
                }
            }
        }

        return $repaired;
    }

    /** @param list<array{0: int, 1: int}> $left the document's stored files, oldest first, each with who put it there */
    private function repairOne(int $tenantId, int $sourceId, array $left): int
    {
        $contents = $this->naming($tenantId, ['%/document-sources/' . $sourceId . '/files/%']);
        $named = [];
        foreach ($contents as [, $row]) {
            self::map([self::decode($row['page']), self::decode($row['blocks'])], static function (int $fileId, ?string $owner, ?int $ownerId) use (&$named, $sourceId): ?int {
                if ($owner === self::DOCUMENT && $ownerId === $sourceId) {
                    $named[$fileId] = true;
                }

                return null;
            }, static fn (int $fileId): string => '');
        }
        if (count($named) !== count($left)) {
            return 0;
        }
        ksort($named);
        $files = array_combine(array_keys($named), $left);
        $repaired = 0;
        foreach ($contents as [$table, $row]) {
            [$owner, $ownerId] = self::ownerOf($table, $row);
            $people = array_unique(self::writers($row));
            $repaired += (int) $this->store($tenantId, $table, $row, fn (mixed $content): mixed => $this->rewrite(
                $owner,
                $ownerId,
                $content,
                function (int $fileId, ?string $namedOwner, ?int $namedId) use ($files, $people, $sourceId, $tenantId, $owner, $ownerId): ?int {
                    [$storedFileId, $by] = $files[$fileId] ?? [0, 0];
                    if ($namedOwner !== self::DOCUMENT || $namedId !== $sourceId || $by === 0 || $people !== [$by]) {
                        return null;
                    }

                    return $this->copyOf($tenantId, $owner, $ownerId, $fileId) ?? $this->add($tenantId, $owner, $ownerId, $storedFileId, $fileId, $by);
                },
            ));
        }

        return $repaired;
    }

    /**
     * @param self::DOCUMENT|self::SAVED_BLOCK $owner
     * @param self::DOCUMENT|self::SAVED_BLOCK|null $namedOwner
     * @param callable(array{id: int, source_id: int|null, saved_block_id: int|null, stored_file_id: int}): bool $mayTake
     */
    private function own(int $tenantId, string $owner, int $ownerId, int $fileId, ?string $namedOwner, ?int $namedId, callable $mayTake, ?int $profileId): ?int
    {
        $stmt = $this->db->prepare('SELECT id, source_id, saved_block_id, stored_file_id FROM document_source_files WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute([':id' => $fileId, ':tenant_id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $file = is_array($row) && $row['stored_file_id'] !== null ? [
            'id' => (int) $row['id'],
            'source_id' => $row['source_id'] === null ? null : (int) $row['source_id'],
            'saved_block_id' => $row['saved_block_id'] === null ? null : (int) $row['saved_block_id'],
            'stored_file_id' => (int) $row['stored_file_id'],
        ] : null;
        if ($file !== null && $namedOwner !== null && $file[$namedOwner] !== $namedId) {
            return null;
        }
        if ($file !== null && $file[$owner] === $ownerId) {
            return $fileId;
        }
        // An editor that was open when this was copied still sends the first address.
        $copy = $this->copyOf($tenantId, $owner, $ownerId, $fileId);
        if ($copy !== null || $file === null || !$mayTake($file)) {
            return $copy;
        }
        $same = $this->db->prepare("SELECT MIN(id) FROM document_source_files WHERE tenant_id = :tenant_id AND {$owner} = :owner_id AND stored_file_id = :file");
        $same->execute([':tenant_id' => $tenantId, ':owner_id' => $ownerId, ':file' => $file['stored_file_id']]);
        $found = $same->fetchColumn();
        $same->closeCursor();

        return is_numeric($found) ? (int) $found : $this->add($tenantId, $owner, $ownerId, $file['stored_file_id'], $fileId, $profileId);
    }

    /** @param self::DOCUMENT|self::SAVED_BLOCK $owner */
    private function copyOf(int $tenantId, string $owner, int $ownerId, int $fileId): ?int
    {
        $stmt = $this->db->prepare("SELECT MIN(id) FROM document_source_files WHERE tenant_id = :tenant_id AND {$owner} = :owner_id AND copied_from = :id");
        $stmt->execute([':tenant_id' => $tenantId, ':owner_id' => $ownerId, ':id' => $fileId]);
        $found = $stmt->fetchColumn();
        $stmt->closeCursor();

        return is_numeric($found) ? (int) $found : null;
    }

    /** @param self::DOCUMENT|self::SAVED_BLOCK $owner */
    private function add(int $tenantId, string $owner, int $ownerId, int $storedFileId, int $copiedFrom, ?int $profileId): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO document_source_files (tenant_id, {$owner}, uploaded_by_profile_id, stored_file_id, copied_from, created_at)
             VALUES (:tenant_id, :owner_id, :by, :file, :copied_from, CURRENT_TIMESTAMP) RETURNING id"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':owner_id' => $ownerId, ':by' => $profileId, ':file' => $storedFileId, ':copied_from' => $copiedFrom]);
        $id = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $id;
    }

    /**
     * The contents of a workspace whose text matches one of these patterns.
     *
     * @param non-empty-list<string> $patterns
     * @return list<array{0: string, 1: array<string, mixed>}> the table and the row
     */
    private function naming(int $tenantId, array $patterns): array
    {
        $found = [];
        foreach (self::CONTENT as $table => $sql) {
            $columns = str_contains($sql, 't.page') ? ['t.page', 't.blocks'] : ['t.blocks'];
            $any = [];
            $params = [':tenant_id' => $tenantId];
            foreach ($columns as $column) {
                foreach ($patterns as $pattern) {
                    $name = ':p' . count($any);
                    $any[] = "CAST({$column} AS TEXT) LIKE {$name}";
                    $params[$name] = $pattern;
                }
            }
            $stmt = $this->db->prepare($sql . ' AND (' . implode(' OR ', $any) . ') ORDER BY t.id');
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $found[] = [$table, $row];
            }
        }

        return $found;
    }

    /**
     * Keep a content's page and blocks as `$change` returns them. Its version
     * stays the same: nobody edited it.
     *
     * @param array<string, mixed> $row
     * @param callable(mixed): mixed $change
     */
    private function store(int $tenantId, string $table, array $row, callable $change): bool
    {
        $changed = false;
        foreach (['page', 'blocks'] as $column) {
            $content = self::decode($row[$column]);
            if ($content === null) {
                continue;
            }
            $before = json_encode($content, self::JSON);
            $after = json_encode($change($content), self::JSON);
            if ($after !== $before) {
                $this->db->prepare("UPDATE {$table} SET {$column} = :content WHERE id = :id AND tenant_id = :tenant_id")
                    ->execute([':content' => $after, ':id' => (int) $row['id'], ':tenant_id' => $tenantId]);
                $changed = true;
            }
        }

        return $changed;
    }

    /** Objects stay objects, so an empty one is written back as it was. */
    private static function decode(mixed $json): mixed
    {
        return is_string($json) ? json_decode($json) : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: self::DOCUMENT|self::SAVED_BLOCK, 1: int}
     */
    private static function ownerOf(string $table, array $row): array
    {
        return [str_starts_with($table, 'saved_block') ? self::SAVED_BLOCK : self::DOCUMENT, (int) $row['owner_id']];
    }

    /**
     * @param array<string, mixed> $row
     * @return list<int>
     */
    private static function writers(array $row): array
    {
        $people = $row['scope'] === DocumentAccessPolicy::SCOPE_PERSONAL ? [$row['author']] : [$row['author'], $row['editor']];

        return array_values(array_map(intval(...), array_filter($people, static fn (mixed $id): bool => $id !== null)));
    }

    /**
     * @template T
     * @param self::DOCUMENT|self::SAVED_BLOCK $owner
     * @param T $content
     * @param callable(int, self::DOCUMENT|self::SAVED_BLOCK|null, int|null): (int|null) $own the content's own row for a file it names, or null to leave it
     * @return T
     */
    private function rewrite(string $owner, int $ownerId, mixed $content, callable $own): mixed
    {
        /** @var T $changed */
        $changed = self::map($content, $own, static fn (int $fileId): string => self::address($owner, $ownerId, $fileId));

        return $changed;
    }

    /**
     * @param callable(int, self::DOCUMENT|self::SAVED_BLOCK|null, int|null): (int|null) $own
     * @param callable(int): string $address
     */
    private static function map(mixed $value, callable $own, callable $address): mixed
    {
        if (is_string($value)) {
            if (preg_match(self::ADDRESS, $value, $m) !== 1) {
                return $value;
            }
            $id = $own((int) $m[3], $m[1] === self::PLACE[self::DOCUMENT] ? self::DOCUMENT : self::SAVED_BLOCK, (int) $m[2]);

            return $id === null ? $value : $address($id);
        }
        $object = $value instanceof \stdClass;
        if (!$object && !is_array($value)) {
            return $value;
        }
        $fields = $object ? get_object_vars($value) : $value;
        foreach ($fields as $key => $field) {
            $fields[$key] = self::map($field, $own, $address);
        }
        $fileId = $fields['fileId'] ?? null;
        if (($fields['type'] ?? null) === 'file' && is_string($fileId) && ctype_digit($fileId)) {
            $id = $own((int) $fileId, null, null);
            $fields['fileId'] = $id === null ? $fileId : (string) $id;
        }

        return $object ? (object) $fields : $fields;
    }
}
