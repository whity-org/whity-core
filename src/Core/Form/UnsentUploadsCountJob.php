<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\JobInterface;

/**
 * Counts the files attached to forms that were never sent, and writes the number
 * to the log (WHIT-1913). Queued once a day by `schedule:run`. It deletes nothing:
 * that is {@see FormUploadsSweepJob}, where it was turned on, and `form-uploads:sweep`.
 */
final class UnsentUploadsCountJob implements JobInterface
{
    public const NAME = 'core.forms.count_unsent_uploads';

    public function __construct(private readonly FormUploadRepository $uploads)
    {
    }

    public function handle(array $payload): array
    {
        $found = $this->uploads->countUnclaimed(FormUploadSweeper::DEFAULT_TTL_SECONDS);
        if ($found['files'] > 0) {
            ScrubbedErrorLog::write(sprintf(
                '[forms] %s%d files (%d bytes) were attached to forms that were never sent; %d more are kept for a draft. Nothing was deleted.',
                $found['complete'] ? '' : 'at least ',
                $found['files'],
                $found['bytes'],
                $found['held'],
            ));
        }

        return $found;
    }
}
