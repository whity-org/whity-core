<?php

declare(strict_types=1);

namespace Whity\Storage;

/**
 * Storage that can write and read a file larger than memory (WHIT-1367): an
 * export of a workspace can be many gigabytes, and `put()`/`get()` hold the
 * whole file. Both of core's drivers have it. It is apart from
 * {@see StorageDriverInterface} so a driver written elsewhere keeps working.
 */
interface StreamingStorage
{
    /**
     * Store everything left in $stream at $key. The file is there completely
     * or not at all; the caller closes the stream.
     *
     * @param resource $stream
     * @param array<string, mixed> $metadata As for {@see StorageDriverInterface::put()}.
     *
     * @throws StorageException On write failure.
     */
    public function putStream(string $key, $stream, array $metadata = []): void;

    /**
     * $length bytes from $offset, fewer at the end of the file, '' past it.
     *
     * @throws StorageException If the key does not exist or cannot be read.
     */
    public function readRange(string $key, int $offset, int $length): string;
}
