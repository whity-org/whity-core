<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Sdk\JobInterface;

/**
 * Deletes files attached to forms that were never sent, once an hour, WHERE THAT
 * WAS TURNED ON (WHIT-1913, {@see UnsentUploadsSwitch}); elsewhere it does nothing.
 * `form-uploads:sweep` runs the same pass by hand. What it may delete is decided by
 * {@see FormUploadRepository::sweepUnclaimed()}, and the payload can't widen it.
 */
final class FormUploadsSweepJob implements JobInterface
{
    public const NAME = 'core.forms.uploads-sweep';

    /** @param \Closure(): FormUploadSweeper $sweeper Built for each run, so it uses today's storage settings. */
    public function __construct(
        private readonly UnsentUploadsSwitch $switch,
        private readonly \Closure $sweeper,
    ) {
    }

    public function handle(array $payload): array
    {
        if (!$this->switch->on()) {
            return ['swept' => 0, 'unreachable' => 0];
        }

        return ($this->sweeper)()->sweep();
    }
}
