<?php

declare(strict_types=1);

namespace Whity\Sdk\Proposals;

use Whity\Sdk\SdkException;

/**
 * Something a caller of the proposals host services can fix (SDK 1.186,
 * WHIT-1472). Branch on `reason`, which is stable; the message is for people.
 * `status` is what the matching route answers and `field` names the input at
 * fault when there is one.
 */
final class ProposalsRejected extends \RuntimeException implements SdkException
{
    /** The call runs in no workspace (a job or CLI with none set). */
    public const NO_WORKSPACE = 'no_workspace';
    /** The acting person is not in the workspace or lacks the permission (SDK 1.187). */
    public const FORBIDDEN = 'forbidden';
    /** No such catalog, version, entry or proposal in this workspace. */
    public const NOT_FOUND = 'not_found';
    /** An input that doesn't look right; see `field`. */
    public const INVALID = 'invalid';
    /** Not possible in its state. */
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
