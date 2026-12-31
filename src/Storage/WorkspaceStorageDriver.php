<?php

declare(strict_types=1);

namespace Whity\Storage;

use Whity\Core\Log\ScrubbedErrorLog;

/**
 * One workspace's files, wherever each of them is (issue 3473).
 *
 * A workspace can have files in several places: the installation's storage,
 * the storage of its own that it uses now, and ones it used earlier. New files
 * go to the place in use now, and that is written down with the file
 * ({@see StoredFilePlaces}). An existing file is read where it was written.
 *
 * A file nobody wrote a place down for (from before that was kept) is looked
 * for: first in the storage in use now, then in the earlier ones, the latest
 * first, and the installation's last. Where it was found is written down. A
 * place that doesn't answer stops the search with its error: going on could
 * open an older copy of the file and take it for the right one.
 *
 * With one place, everything goes straight to it, as before.
 *
 * Nothing here decides who may open a file. The place is only ever one of this
 * workspace's own, and the caller has already checked the person.
 */
final class WorkspaceStorageDriver implements StorageDriverInterface, StreamingStorage
{
    /** The installation's own storage, among the places. */
    public const INSTALLATION = 0;

    private readonly int $current;

    /**
     * @param non-empty-list<int> $places the connections, {@see self::INSTALLATION} for the installation's storage; the one in use now first, then in the order to look
     * @param \Closure(int): StorageDriverInterface $open opened when it is needed, so an earlier one that can't be opened doesn't stop new files
     */
    public function __construct(
        private readonly int $tenantId,
        private readonly array $places,
        private readonly \Closure $open,
        private readonly StoredFilePlaces $known,
    ) {
        $this->current = $places[0];
    }

    public function put(string $key, string $contents, array $metadata = []): void
    {
        $this->place($this->current)->put($key, $contents, $metadata);
        $this->note($key);
    }

    public function putStream(string $key, $stream, array $metadata = []): void
    {
        self::streaming($this->place($this->current))->putStream($key, $stream, $metadata);
        $this->note($key);
    }

    public function get(string $key): string
    {
        return $this->read($key, static fn (StorageDriverInterface $place): string => $place->get($key));
    }

    public function getStream(string $key): mixed
    {
        return $this->read($key, static fn (StorageDriverInterface $place): mixed => $place->getStream($key));
    }

    public function readRange(string $key, int $offset, int $length): string
    {
        return $this->read($key, static fn (StorageDriverInterface $place): string => self::streaming($place)->readRange($key, $offset, $length));
    }

    public function size(string $key): int
    {
        return $this->read($key, static fn (StorageDriverInterface $place): int => $place->size($key));
    }

    public function mimeType(string $key): string
    {
        return $this->read($key, static fn (StorageDriverInterface $place): string => $place->mimeType($key));
    }

    public function lastModified(string $key): int
    {
        return $this->read($key, static fn (StorageDriverInterface $place): int => $place->lastModified($key));
    }

    /** An address is made without asking the storage, so the file is looked for first. */
    public function temporaryUrl(string $key, int $expiresInSeconds = 3600): string
    {
        return $this->placeOf($key)->temporaryUrl($key, $expiresInSeconds);
    }

    public function publicUrl(string $key): string
    {
        return $this->placeOf($key)->publicUrl($key);
    }

    public function exists(string $key): bool
    {
        if ($this->hasOnePlace()) {
            return $this->place($this->current)->exists($key);
        }

        return $this->find($key) !== null;
    }

    /**
     * Whether a new file can't have this name: written down already, or there
     * in the storage in use now. Earlier places are not asked, so one that no
     * longer answers doesn't stop new files.
     */
    public function isTaken(string $key): bool
    {
        return (!$this->hasOnePlace() && $this->known->of($this->tenantId, $key) !== null)
            || $this->place($this->current)->exists($key);
    }

    /**
     * Gone from every place, so an older copy can't come back in its stead.
     * Where the file is must succeed. When that isn't known, every place must.
     */
    public function delete(string $key): void
    {
        $where = $this->hasOnePlace() ? $this->current : $this->known->of($this->tenantId, $key);
        $where = $where !== null && in_array($where, $this->places, true) ? $where : null;
        $failed = null;
        foreach ($this->places as $id) {
            try {
                $this->deleteFrom($this->place($id), $key);
            } catch (StorageException $e) {
                if ($where === null || $where === $id) {
                    $failed ??= $e;
                    continue;
                }
                ScrubbedErrorLog::failure('[storage] an earlier storage of workspace ' . $this->tenantId . ' did not answer while deleting a file', $e);
            }
        }
        if ($failed !== null) {
            throw $failed;
        }
        $this->known->forget($this->tenantId, $key);
    }

    public function copy(string $source, string $destination): void
    {
        $from = $this->hasOnePlace() ? $this->current : $this->find($source);
        if ($from === null || $from === $this->current) {
            $this->place($this->current)->copy($source, $destination);
            $this->note($destination);

            return;
        }
        $place = $this->place($from);
        $metadata = ['ContentType' => $place->mimeType($source)];
        if (!$this->place($this->current) instanceof StreamingStorage) {
            $this->put($destination, $place->get($source), $metadata);

            return;
        }
        $stream = $place->getStream($source);
        try {
            $this->putStream($destination, $stream, $metadata);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function move(string $source, string $destination): void
    {
        if ($this->hasOnePlace()) {
            $this->place($this->current)->move($source, $destination);
            $this->note($destination);
            $this->known->forget($this->tenantId, $source);

            return;
        }
        $this->copy($source, $destination);
        $this->delete($source);
    }

    public function list(string $prefix): array
    {
        $keys = [];
        foreach ($this->places as $id) {
            foreach ($this->place($id)->list($prefix) as $key) {
                $keys[$key] = $key;
            }
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * @template T
     * @param \Closure(StorageDriverInterface): T $do
     * @return T
     */
    private function read(string $key, \Closure $do): mixed
    {
        if ($this->hasOnePlace()) {
            return $do($this->place($this->current));
        }
        $where = $this->known->of($this->tenantId, $key);
        $first = $where !== null && in_array($where, $this->places, true) ? $where : $this->current;
        try {
            $result = $do($this->place($first));
        } catch (StorageException $e) {
            // Somewhere else only when this place says it has no such file: the
            // workspace may have moved its files itself, or never told where they are.
            $elsewhere = $this->has($first, $key) === false ? $this->look($key) : null;
            if ($elsewhere === null) {
                throw $e;
            }

            return $do($this->place($elsewhere));
        }
        if ($first !== $where) {
            $this->known->found($this->tenantId, $key, $first, $where);
        }

        return $result;
    }

    /** Null when the place doesn't say. */
    private function has(int $place, string $key): ?bool
    {
        try {
            return $this->place($place)->exists($key);
        } catch (StorageException) {
            return null;
        }
    }

    /**
     * The storage the file is in, or the one in use now when it is in none. For
     * a file read piece by piece: nothing is looked up again for each piece.
     */
    public function placeOf(string $key): StorageDriverInterface
    {
        // As before when the storage in use now doesn't say whether it has the file.
        $here = $this->hasOnePlace() || ($this->known->of($this->tenantId, $key) === null && $this->has($this->current, $key) === null);

        return $this->place($here ? $this->current : ($this->find($key) ?? $this->current));
    }

    private function find(string $key): ?int
    {
        $where = $this->known->of($this->tenantId, $key);

        return $where !== null && in_array($where, $this->places, true) && $this->place($where)->exists($key) ? $where : $this->look($key);
    }

    private function look(string $key): ?int
    {
        $was = $this->known->of($this->tenantId, $key);
        foreach ($this->places as $id) {
            if ($this->place($id)->exists($key)) {
                $this->known->found($this->tenantId, $key, $id, $was);

                return $id;
            }
        }

        return null;
    }

    private function note(string $key): void
    {
        $this->known->written($this->tenantId, $key, $this->current);
    }

    private function place(int $id): StorageDriverInterface
    {
        return ($this->open)($id);
    }

    /** A place that never had the file is no error, whatever that storage says about it. */
    private function deleteFrom(StorageDriverInterface $place, string $key): void
    {
        if ($this->hasOnePlace() || $place->exists($key)) {
            $place->delete($key);
        }
    }

    private function hasOnePlace(): bool
    {
        return count($this->places) === 1;
    }

    private static function streaming(StorageDriverInterface $place): StreamingStorage
    {
        if (!$place instanceof StreamingStorage) {
            throw new StorageException('This storage cannot hold a file larger than memory.');
        }

        return $place;
    }
}
