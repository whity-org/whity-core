<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;

/**
 * Data-access for `form_uploads` (migration 133) — the staging record for a file
 * attached to a `file` answer.
 *
 * THREE MAIN OPERATIONS, AND THE MIDDLE ONE IS THE SECURITY BOUNDARY
 * -------------------------------------------------------------
 *   {@see self::record()} — an upload happened; here is where the bytes went.
 *   {@see self::claim()}  — this submission is spending that upload. THE CHECK.
 *   {@see self::sweepUnclaimed()} — nobody ever spent these; forget them.
 *
 * There is deliberately no `find()` and no `listForForm()`. Every read anybody
 * needs is one of the three above, and a general lookup by storage key is the
 * exact shape that would let a future caller resolve a key WITHOUT the tenant
 * and form predicates that make the claim safe. Migration 133's docblock spells
 * out what goes wrong then. An absent method cannot be misused.
 *
 * THE CLAIM IS ONE STATEMENT ON PURPOSE
 * --------------------------------------
 * `UPDATE … WHERE tenant_id = ? AND form_id = ? AND storage_key = ? AND
 * uploaded_by … AND claimed_at IS NULL`, and `rowCount()` IS the verdict. A
 * SELECT-then-UPDATE would let two concurrent submissions both see the same
 * unclaimed row and both attach the same object. The database decides once, and
 * the losing caller is told the file could not be found — which is true: there
 * is no longer an unspent upload at that address.
 *
 * TENANT-OWNED. Every statement binds a literal `tenant_id` predicate — the CI
 * tenant-predicate guard reads this source — except {@see self::sweepUnclaimed()},
 * which is cross-tenant by design and carries the annotated exception.
 */
final class FormUploadRepository
{
    /** {@see countUnclaimed()} stops after this many pages. */
    private const COUNT_PAGE = 1000;
    private const COUNT_PAGES = 100;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Record one completed upload and return its id.
     *
     * Called AFTER the bytes are in storage, never before: a row written first
     * would claim an object that does not exist, and a submission arriving in
     * the window between the two would attach an address with nothing at it.
     * The reverse failure — bytes with no row — is the orphan the sweep exists
     * to clean up, and is the one worth having.
     *
     * @param array{form_id: int, storage_key: string, content_type: string,
     *              byte_size: int, checksum_sha256: string,
     *              client_filename?: ?string, uploaded_by_profile_id?: ?int} $rec
     */
    public function record(int $tenantId, array $rec): int
    {
        // WHIT-1159: the file's own row in the one file store.
        $storedFileId = \Whity\Core\Storage\StoredFiles::remember(
            $this->db,
            $tenantId,
            \Whity\Core\Storage\StoredFiles::FORM_UPLOAD,
            $rec,
            $rec['client_filename'] ?? null,
            $rec['uploaded_by_profile_id'] ?? null,
        );
        $stmt = $this->db->prepare(
            'INSERT INTO form_uploads
                 (tenant_id, form_id, uploaded_by_profile_id, stored_file_id, created_at)
             VALUES (:tenant_id, :form_id, :uploaded_by_profile_id, :stored_file_id, NOW())'
        );
        $stmt->execute([
            ':tenant_id'              => $tenantId,
            ':form_id'                => $rec['form_id'],
            ':uploaded_by_profile_id' => $rec['uploaded_by_profile_id'] ?? null,
            ':stored_file_id'         => $storedFileId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * What was attached to one submission. Bound to the tenant as well as the id, so a
     * submission id alone can't reach another workspace's files.
     *
     * @return list<array{id: int, storage_key: string, content_type: string,
     *                    byte_size: int, client_filename: ?string, replaces_id: ?int}>
     */
    public function forSubmission(int $tenantId, int $submissionId): array
    {
        $stmt = $this->db->prepare(
            'SELECT u.id, f.storage_key, f.content_type, f.byte_size, f.filename AS client_filename, u.replaces_id
               FROM form_uploads u
               JOIN stored_files f ON f.id = u.stored_file_id AND f.tenant_id = u.tenant_id
              WHERE u.tenant_id = :tenant_id AND u.submission_id = :submission_id
              ORDER BY u.id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':submission_id' => $submissionId]);

        $files = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $files[] = [
                'id' => (int) $row['id'],
                'storage_key' => (string) $row['storage_key'],
                'content_type' => (string) $row['content_type'],
                'byte_size' => (int) $row['byte_size'],
                'client_filename' => isset($row['client_filename']) ? (string) $row['client_filename'] : null,
                'replaces_id' => $row['replaces_id'] === null ? null : (int) $row['replaces_id'],
            ];
        }

        return $files;
    }

    /**
     * Note beside a file that it took the place of an earlier one of the same submission
     * (WHIT-2337). The first note stands, and a file of another submission gets none.
     */
    public function tookThePlaceOf(int $tenantId, int $submissionId, string $storageKey, int $earlierId): void
    {
        $this->db->prepare(
            'UPDATE form_uploads
                SET replaces_id = :earlier
              WHERE tenant_id = :tenant_id
                AND submission_id = :submission_id
                AND replaces_id IS NULL
                AND id <> :not_itself
                AND stored_file_id = (SELECT f.id FROM stored_files f WHERE f.tenant_id = :file_tenant AND f.storage_key = :storage_key)
                AND EXISTS (SELECT 1 FROM form_uploads e
                             WHERE e.id = :earlier_id AND e.tenant_id = :earlier_tenant AND e.submission_id = :earlier_submission)'
        )->execute([
            ':earlier' => $earlierId,
            ':tenant_id' => $tenantId,
            ':submission_id' => $submissionId,
            ':not_itself' => $earlierId,
            ':file_tenant' => $tenantId,
            ':storage_key' => $storageKey,
            ':earlier_id' => $earlierId,
            ':earlier_tenant' => $tenantId,
            ':earlier_submission' => $submissionId,
        ]);
    }

    /**
     * Spend one upload against one submission, and describe what was spent.
     *
     * Returns null for EVERY reason the answer is not a live upload of this
     * caller's on this form: no such key, a key belonging to another tenant, a
     * key minted for a different form, a key somebody else uploaded, and a key
     * already attached to an earlier submission. One null for all of them, on
     * purpose — a caller who could tell "wrong tenant" from "already used" could
     * ask this method which keys exist elsewhere.
     *
     * The uploader predicate is written as two branches rather than one
     * `IS NOT DISTINCT FROM`: that operator is PostgreSQL's and SQLite does not
     * have it, and a predicate that silently degrades on the engine the unit
     * shard runs on is a check that is only enforced in one of the two places it
     * is tested.
     *
     * @return array{id: int, storage_key: string, content_type: string,
     *               byte_size: int, checksum_sha256: string,
     *               client_filename: ?string}|null
     */
    public function claim(
        int $tenantId,
        int $formId,
        string $storageKey,
        ?int $uploaderProfileId,
        int $submissionId,
    ): ?array {
        $uploaderPredicate = $uploaderProfileId === null
            ? 'uploaded_by_profile_id IS NULL'
            : 'uploaded_by_profile_id = :uploaded_by';

        // The key names a file in the one file store (WHIT-1159); the upload
        // points at that file. No file, no upload to claim.
        $file = $this->db->prepare('SELECT id FROM stored_files WHERE tenant_id = :tenant_id AND storage_key = :storage_key');
        $file->execute([':tenant_id' => $tenantId, ':storage_key' => $storageKey]);
        $storedFileId = $file->fetchColumn();
        $file->closeCursor();
        if ($storedFileId === false) {
            return null;
        }

        $params = [
            ':tenant_id'      => $tenantId,
            ':form_id'        => $formId,
            ':stored_file_id' => (int) $storedFileId,
            ':submission_id'  => $submissionId,
        ];
        if ($uploaderProfileId !== null) {
            $params[':uploaded_by'] = $uploaderProfileId;
        }

        $stmt = $this->db->prepare(
            'UPDATE form_uploads
                SET claimed_at = NOW(), submission_id = :submission_id
              WHERE tenant_id = :tenant_id
                AND form_id = :form_id
                AND stored_file_id = :stored_file_id
                AND ' . $uploaderPredicate . '
                AND claimed_at IS NULL'
        );
        $stmt->execute($params);

        if ($stmt->rowCount() !== 1) {
            return null;
        }

        // Read back INSIDE the caller's transaction, after the claim has already
        // succeeded. The row's own metadata — not the request's — is what goes
        // onto the artifact: a byte size or checksum taken from the submitting
        // client would be a number the client chose, and the whole point of the
        // checksum is that it was computed by the server over the bytes it
        // actually stored.
        $read = $this->db->prepare(
            'SELECT u.id, f.storage_key, f.content_type, f.byte_size, f.checksum_sha256, f.filename AS client_filename
               FROM form_uploads u
               JOIN stored_files f ON f.id = u.stored_file_id AND f.tenant_id = u.tenant_id
              WHERE u.tenant_id = :tenant_id AND u.stored_file_id = :stored_file_id'
        );
        $read->execute([':tenant_id' => $tenantId, ':stored_file_id' => (int) $storedFileId]);
        $row = $read->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'id'              => (int) $row['id'],
            'storage_key'     => (string) $row['storage_key'],
            'content_type'    => (string) $row['content_type'],
            'byte_size'       => (int) $row['byte_size'],
            'checksum_sha256' => (string) $row['checksum_sha256'],
            'client_filename' => $row['client_filename'] !== null ? (string) $row['client_filename'] : null,
        ];
    }

    /**
     * This person's unclaimed uploads on this form, among `$storageKeys`, keyed by
     * storage key (WHIT-1684). What a draft may hold: a key that is somebody
     * else's, another form's, already submitted or swept is simply absent, and
     * the caller can't tell which, so a draft can't be used to learn about
     * another person's files. Nothing is claimed.
     *
     * @param list<string> $storageKeys
     * @return array<string, array{filename: ?string, byte_size: int, content_type: string}>
     */
    public function ownUnclaimed(int $tenantId, int $formId, int $profileId, array $storageKeys): array
    {
        $storageKeys = array_values(array_unique(array_filter($storageKeys, static fn (string $key): bool => $key !== '')));
        if ($storageKeys === []) {
            return [];
        }

        $placeholders = [];
        $params = [':tenant_id' => $tenantId, ':form_id' => $formId, ':profile_id' => $profileId];
        foreach ($storageKeys as $index => $key) {
            $placeholders[] = ':key' . $index;
            $params[':key' . $index] = $key;
        }

        $stmt = $this->db->prepare(
            'SELECT f.storage_key, f.filename, f.byte_size, f.content_type
               FROM form_uploads u
               JOIN stored_files f ON f.id = u.stored_file_id AND f.tenant_id = u.tenant_id
              WHERE u.tenant_id = :tenant_id
                AND u.form_id = :form_id
                AND u.uploaded_by_profile_id = :profile_id
                AND u.claimed_at IS NULL
                AND f.storage_key IN (' . implode(', ', $placeholders) . ')'
        );
        $stmt->execute($params);

        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[(string) $row['storage_key']] = [
                'filename' => $row['filename'] !== null ? (string) $row['filename'] : null,
                'byte_size' => (int) $row['byte_size'],
                'content_type' => (string) $row['content_type'],
            ];
        }

        return $found;
    }

    /**
     * The unclaimed upload with this id, for a request that is the same one sent again
     * ({@see UploadRetries}): same workspace, form, uploader and bytes, or nothing.
     *
     * @return array{storage_key: string, content_type: string, byte_size: int, checksum_sha256: string, filename: ?string}|null
     */
    public function sentAgain(int $tenantId, int $formId, ?int $profileId, int $id, string $checksum): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT f.storage_key, f.content_type, f.byte_size, f.checksum_sha256, f.filename
               FROM form_uploads u
               JOIN stored_files f ON f.id = u.stored_file_id AND f.tenant_id = u.tenant_id
              WHERE u.tenant_id = :tenant_id
                AND u.form_id = :form_id
                AND u.id = :id
                AND ' . ($profileId === null ? 'u.uploaded_by_profile_id IS NULL' : 'u.uploaded_by_profile_id = :profile_id') . '
                AND u.claimed_at IS NULL
                AND f.checksum_sha256 = :checksum'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_id' => $formId, ':id' => $id, ':checksum' => $checksum]
            + ($profileId === null ? [] : [':profile_id' => $profileId]));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return !is_array($row) ? null : [
            'storage_key' => (string) $row['storage_key'],
            'content_type' => (string) $row['content_type'],
            'byte_size' => (int) $row['byte_size'],
            'checksum_sha256' => (string) $row['checksum_sha256'],
            'filename' => $row['filename'] !== null ? (string) $row['filename'] : null,
        ];
    }

    /** How many failures in a row end a pass. */
    private const SWEEP_GIVES_UP_AFTER = 20;

    /**
     * Delete every upload nobody ever submitted, older than the TTL, row and file
     * together, and say how many went and how many could not go.
     *
     * THE FILE IS DELETED INSIDE THE ROW'S OWN TRANSACTION (WHIT-1913). The row's
     * delete, which re-asserts `claimed_at IS NULL`, comes first and locks it, so
     * a submission claiming it at that moment waits and is then told the file is
     * not there. `$deleteFile` runs next, and when it throws, the row comes back
     * and a later pass tries again. So neither can happen: a claimable row whose
     * bytes were swept, or bytes left behind that no row names.
     *
     * A DRAFT HOLDS ITS FILES (WHIT-1684). An upload its uploader's draft of the
     * same form still names is kept while that draft was saved within
     * `$draftTtlSeconds`. Once the draft is deleted, sent, stops naming the file,
     * or goes untouched past that, the upload is an ordinary orphan again and a
     * later pass removes it. The check is made in PHP against the draft's answers,
     * so it reads the same on every database.
     *
     * A LIMIT, AND NO FIXED ORDER. A pass deletes at most `$limit` of what
     * {@see countUnclaimed()} counts. In a fixed order, uploads whose file can't be
     * deleted would come first every time and could keep the ones behind them for
     * ever. After many failures in a row the storage is taken
     * to be down and the pass ends.
     *
     * @param \Closure(string $storageKey): void $deleteFile Must throw when the file is not deleted.
     * @return array{swept: int, unreachable: int}
     */
    public function sweepUnclaimed(\Closure $deleteFile, int $olderThanSeconds, int $limit = 500, ?int $draftTtlSeconds = null): array
    {
        [$cutoff, $draftCutoff] = $this->cutoffs($olderThanSeconds, $draftTtlSeconds ?? FormUploadSweeper::DRAFT_TTL_SECONDS);
        $limit = max(1, $limit);

        $due = [];
        foreach ($this->unclaimed($cutoff, $draftCutoff, self::COUNT_PAGE, self::COUNT_PAGES) as $upload) {
            if (!$upload['held']) {
                $due[] = $upload;
            }
        }
        if ($due !== []) {
            // Said before anything goes, on every pass that has work.
            \Whity\Core\Log\ScrubbedErrorLog::write(sprintf(
                '[form-uploads] about to delete %d of %d file(s) older than %d hour(s) that no submitted form or current draft uses',
                min($limit, count($due)),
                count($due),
                intdiv(max(0, $olderThanSeconds), 3600),
            ));
        }
        shuffle($due);

        // @tenant-guard-ignore: retention sweep — same cross-tenant job as the
        // SELECT in {@see unclaimed()}, one row at a time by primary key.
        $delete = $this->db->prepare(
            'DELETE FROM form_uploads WHERE id = :id AND claimed_at IS NULL'
        );

        $swept = 0;
        $unreachable = 0;
        $inARow = 0;
        foreach ($due as $upload) {
            if ($swept >= $limit || $inARow >= self::SWEEP_GIVES_UP_AFTER) {
                break;
            }

            $this->db->beginTransaction();
            try {
                $delete->execute([':id' => $upload['id']]);
                // Submitted since it was read, or a draft names it since: not ours to delete.
                if ($delete->rowCount() !== 1 || $this->isHeld($upload, $draftCutoff)) {
                    $this->db->rollBack();
                    continue;
                }
                // WHIT-1159: an unclaimed upload's file goes from the one store
                // too. Nothing else shares its key: claiming is what would.
                \Whity\Core\Storage\StoredFiles::forget($this->db, $upload['tenant_id'], $upload['storage_key']);
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }

            try {
                $deleteFile($upload['storage_key']);
            } catch (\Throwable $e) {
                $this->db->rollBack();
                if ($unreachable === 0) {
                    // The first one only: a storage that is down says the same for each.
                    \Whity\Core\Log\ScrubbedErrorLog::failure("[form-uploads] could not delete the file of upload {$upload['id']}", $e);
                }
                $unreachable++;
                $inARow++;
                continue;
            }
            $this->db->commit();
            $swept++;
            $inARow = 0;
        }

        return ['swept' => $swept, 'unreachable' => $unreachable];
    }

    /**
     * How old an upload and a draft must be, on the database's own clock
     * (WHIT-1913): NOW() wrote both columns, without a time zone. PHP's clock can
     * be in another zone, and hours apart would delete a file before its day is over.
     *
     * @return array{0: string, 1: string}
     */
    private function cutoffs(int $olderThanSeconds, int $draftTtlSeconds): array
    {
        $statement = $this->db->query('SELECT CAST(NOW() AS VARCHAR(19))');
        $now = $statement === false ? false : $statement->fetchColumn();
        if (!is_string($now)) {
            throw new \RuntimeException('The database did not say what time it is.');
        }
        $before = static fn (int $seconds): string => (new \DateTimeImmutable(substr($now, 0, 19), new \DateTimeZone('UTC')))
            ->modify('-' . max(0, $seconds) . ' seconds')->format('Y-m-d H:i:s');

        return [$before($olderThanSeconds), $before($draftTtlSeconds)];
    }

    /** @param array{tenant_id: int, form_id: int, profile_id: int|null, storage_key: string, ...} $upload */
    private function isHeld(array $upload, string $draftCutoff): bool
    {
        $fresh = [];

        return $upload['profile_id'] !== null
            && in_array($upload['storage_key'], $this->heldByDraft($fresh, $upload['tenant_id'], $upload['form_id'], $upload['profile_id'], $draftCutoff), true);
    }

    /**
     * What {@see sweepUnclaimed()} would delete if it ran until nothing was left,
     * and what it would keep because a draft or saved changes still name it
     * (WHIT-1913). Reads only.
     *
     * @return array{files: int, bytes: int, held: int, complete: bool} `complete` is false past 100,000 uploads
     */
    public function countUnclaimed(int $olderThanSeconds): array
    {
        $found = ['files' => 0, 'bytes' => 0, 'held' => 0, 'complete' => true];
        $seen = 0;
        [$cutoff, $draftCutoff] = $this->cutoffs($olderThanSeconds, FormUploadSweeper::DRAFT_TTL_SECONDS);
        $uploads = $this->unclaimed(
            $cutoff,
            $draftCutoff,
            self::COUNT_PAGE,
            self::COUNT_PAGES + 1,
        );
        foreach ($uploads as $upload) {
            if (++$seen > self::COUNT_PAGE * self::COUNT_PAGES) {
                $found['complete'] = false;
                break;
            }
            if ($upload['held']) {
                $found['held']++;
                continue;
            }
            $found['files']++;
            $found['bytes'] += $upload['byte_size'];
        }

        return $found;
    }

    /**
     * Uploads nobody sent, from before the cutoff, oldest first; `held` is one a
     * live draft or saved changes of its uploader still name.
     *
     * @return \Generator<int, array{id: int, tenant_id: int, form_id: int, profile_id: int|null, storage_key: string, byte_size: int, held: bool}>
     */
    private function unclaimed(string $cutoff, string $draftCutoff, int $limit, int $pages): \Generator
    {
        // A retention sweep, and deliberately cross-tenant: an operator job with
        // no tenant context (no session, no request). Narrowing it to one tenant
        // would mean either enumerating tenants here or leaving every tenant but
        // one accumulating orphaned objects forever.
        //
        // What makes it safe is the predicate itself. `claimed_at IS NULL AND
        // created_at < cutoff` selects an upload nobody submitted, from before
        // the TTL, and {@see heldByDraft()} spares the ones a live draft names.
        // (No guard tag: the stored_files join matches on tenant_id, which the
        // scanner counts; the sweep is still cross-tenant.)
        $select = $this->db->prepare(
            'SELECT u.id, u.tenant_id, u.form_id, u.uploaded_by_profile_id, f.storage_key, f.byte_size FROM form_uploads u
               JOIN stored_files f ON f.id = u.stored_file_id AND f.tenant_id = u.tenant_id
              WHERE u.claimed_at IS NULL AND u.created_at < :cutoff AND u.id > :after
              ORDER BY u.id ASC
              LIMIT ' . $limit
        );

        $after = 0;
        /** @var array<string, list<string>> $draftKeys */
        $draftKeys = [];
        for ($page = 0; $page < $pages; $page++) {
            $select->execute([':cutoff' => $cutoff, ':after' => $after]);
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $after = (int) $row['id'];
                $key = (string) $row['storage_key'];
                yield [
                    'id' => $after,
                    'tenant_id' => (int) $row['tenant_id'],
                    'form_id' => (int) $row['form_id'],
                    'profile_id' => $row['uploaded_by_profile_id'] !== null ? (int) $row['uploaded_by_profile_id'] : null,
                    'storage_key' => $key,
                    'byte_size' => (int) $row['byte_size'],
                    'held' => $row['uploaded_by_profile_id'] !== null && in_array($key, $this->heldByDraft(
                        $draftKeys,
                        (int) $row['tenant_id'],
                        (int) $row['form_id'],
                        (int) $row['uploaded_by_profile_id'],
                        $draftCutoff,
                    ), true),
                ];
            }

            if (count($rows) < $limit) {
                break;
            }
        }
    }

    /**
     * Every string a person's live draft of a form holds, read once per pass.
     *
     * @param array<string, list<string>> $cache
     * @return list<string>
     */
    private function heldByDraft(array &$cache, int $tenantId, int $formId, int $profileId, string $draftCutoff): array
    {
        $cacheKey = $tenantId . ':' . $formId . ':' . $profileId;
        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $stmt = $this->db->prepare(
            // WHIT-2110: changes to a returned submission hold their files for as long as they are kept.
            'SELECT data FROM form_drafts
              WHERE tenant_id = :tenant_id AND form_id = :form_id AND profile_id = :profile_id
                AND updated_at >= :draft_cutoff
             UNION ALL
             SELECT c.data FROM form_submission_changes c
               JOIN form_submissions s ON s.id = c.submission_id AND s.tenant_id = c.tenant_id
              WHERE c.tenant_id = :changes_tenant_id AND s.form_id = :changes_form_id AND c.profile_id = :changes_profile_id'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':form_id' => $formId,
            ':profile_id' => $profileId,
            ':draft_cutoff' => $draftCutoff,
            ':changes_tenant_id' => $tenantId,
            ':changes_form_id' => $formId,
            ':changes_profile_id' => $profileId,
        ]);
        $decoded = array_map(static fn (mixed $data): mixed => json_decode((string) $data, true), $stmt->fetchAll(PDO::FETCH_COLUMN));

        $strings = [];
        array_walk_recursive($decoded, static function (mixed $value) use (&$strings): void {
            if (is_string($value) && $value !== '') {
                $strings[] = $value;
            }
        });

        return $cache[$cacheKey] = $strings;
    }
}
