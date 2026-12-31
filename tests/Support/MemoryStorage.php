<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;
use Whity\Storage\StreamingStorage;

/** A storage kept in memory, that can stop answering or refuse one kind of work. */
final class MemoryStorage implements StorageDriverInterface, StreamingStorage
{
    /** @var array<string, string> */
    public array $files = [];

    public bool $down = false;

    /** How often it was asked anything. */
    public int $asked = 0;

    /** @param 'write'|'read'|'delete'|null $refuses */
    public function __construct(private readonly ?string $refuses = null)
    {
    }

    public function put(string $key, string $contents, array $metadata = []): void
    {
        $this->answer('write');
        $this->files[$key] = $contents;
    }

    public function putStream(string $key, $stream, array $metadata = []): void
    {
        $this->put($key, (string) stream_get_contents($stream), $metadata);
    }

    public function get(string $key): string
    {
        $this->answer('read');

        return $this->files[$key] ?? throw new StorageException('Key not found: ' . $key);
    }

    public function getStream(string $key): mixed
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new StorageException('No stream');
        }
        fwrite($stream, $this->get($key));
        rewind($stream);

        return $stream;
    }

    public function readRange(string $key, int $offset, int $length): string
    {
        return substr($this->get($key), $offset, $length);
    }

    public function delete(string $key): void
    {
        $this->answer('delete');
        unset($this->files[$key]);
    }

    public function exists(string $key): bool
    {
        $this->answer(null);

        return isset($this->files[$key]);
    }

    public function copy(string $source, string $destination): void
    {
        $this->put($destination, $this->get($source));
    }

    public function move(string $source, string $destination): void
    {
        $this->copy($source, $destination);
        $this->delete($source);
    }

    public function list(string $prefix): array
    {
        $this->answer(null);
        $keys = array_values(array_filter(array_map(strval(...), array_keys($this->files)), static fn (string $key): bool => str_starts_with($key, $prefix)));
        sort($keys, SORT_STRING);

        return $keys;
    }

    public function size(string $key): int
    {
        return strlen($this->get($key));
    }

    public function mimeType(string $key): string
    {
        $this->get($key);

        return 'text/plain';
    }

    public function lastModified(string $key): int
    {
        $this->get($key);

        return 1;
    }

    public function temporaryUrl(string $key, int $expiresInSeconds = 3600): string
    {
        return 'memory:' . $key;
    }

    public function publicUrl(string $key): string
    {
        return 'memory:' . $key;
    }

    private function answer(?string $work): void
    {
        $this->asked++;
        if ($this->down || ($work !== null && $work === $this->refuses)) {
            throw new StorageException('This storage does not answer');
        }
    }
}
