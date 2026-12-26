<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Sdk\JobInterface;

/**
 * Deletes form attachments nobody submitted within a day (WHIT-1913). Queued
 * once an hour by `schedule:run`, so an install needs no cron line for it;
 * `form-uploads:sweep` runs the same pass by hand. What it may delete is decided
 * by {@see FormUploadRepository::sweepUnclaimed()}, and the payload can't widen it.
 */
final class FormUploadsSweepJob implements JobInterface
{
    public const NAME = 'core.forms.uploads-sweep';

    /** @param \Closure(): FormUploadSweeper $sweeper Built for each run, so it uses today's storage settings. */
    public function __construct(private readonly \Closure $sweeper)
    {
    }

    public function handle(array $payload): array
    {
        return ($this->sweeper)()->sweep();
    }
}
