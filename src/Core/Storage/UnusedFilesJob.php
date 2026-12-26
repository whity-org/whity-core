<?php

declare(strict_types=1);

namespace Whity\Core\Storage;

use Whity\Sdk\JobInterface;

/** Deletes the files of documents and forms deleted 30 days ago (WHIT-2041). Queued once a day by `schedule:run`. */
final class UnusedFilesJob implements JobInterface
{
    public const NAME = 'core.storage.delete_unused_files';

    /** @param \Closure(): UnusedFiles $files built when the job runs: it needs each workspace's storage */
    public function __construct(private readonly \Closure $files)
    {
    }

    public function handle(array $payload): array
    {
        return ($this->files)()->clean(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }
}
