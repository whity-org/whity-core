<?php

declare(strict_types=1);

namespace Whity\Sdk\Time;

use Whity\Sdk\SdkException;

/**
 * Something a caller of the time log's host service can fix (SDK 1.185,
 * WHIT-1466): a closed code, a day already holding 24 hours, a person not in
 * the workspace, a call made outside any workspace.
 *
 * Branch on `reason`, which is stable; the message is for people. `status`
 * is what the matching route answers (403, 404, 409, 422) and `field` names
 * the input at fault when there is one.
 */
final class TimeRejected extends \RuntimeException implements SdkException
{
    /** The call runs in no workspace (a job or CLI with none set). */
    public const NO_WORKSPACE = 'no_workspace';
    /** The acting person is not in the workspace or lacks `time:log`. */
    public const FORBIDDEN = 'forbidden';
    /** No such entry or code in this workspace. */
    public const NOT_FOUND = 'not_found';
    /** An input that doesn't look right; see `field`. */
    public const INVALID = 'invalid';
    /** Not possible in its state: a closed code, a locked entry. */
    public const CONFLICT = 'conflict';

    public function __construct(
        string $message,
        public readonly int $status = 422,
        public readonly ?string $field = null,
        public readonly string $reason = self::INVALID,
    ) {
        parent::__construct($message, $status);
    }
}
