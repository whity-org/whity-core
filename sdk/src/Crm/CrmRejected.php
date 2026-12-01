<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

use Whity\Sdk\SdkException;

/**
 * Something a caller of the sales pipeline's host services can fix (SDK
 * 1.179, WHIT-1451): a stage of another pipeline, a lost deal moved without
 * reopening, a person without the permission, a call made outside any
 * workspace.
 *
 * Branch on `reason`, which is stable; the message is for people. `status`
 * is what the matching route answers (403, 404, 409, 422) and `field` names
 * the input at fault when there is one.
 */
final class CrmRejected extends \RuntimeException implements SdkException
{
    /** The call runs in no workspace (a job or CLI with none set). */
    public const NO_WORKSPACE = 'no_workspace';
    /** The acting person is not in the workspace, lacks the permission, or can't see this deal. */
    public const FORBIDDEN = 'forbidden';
    /** No such deal, pipeline or stage in this workspace. */
    public const NOT_FOUND = 'not_found';
    /** An input that doesn't look right; see `field`. */
    public const INVALID = 'invalid';
    /** Not possible in its state: a closed deal moved, a stage with open deals archived. */
    public const CONFLICT = 'conflict';
    /** A `crm.deal.stage_changing` or `crm.deal.closing` listener refused it. */
    public const VETOED = 'vetoed';

    public function __construct(
        string $message,
        public readonly int $status = 422,
        public readonly ?string $field = null,
        public readonly string $reason = self::INVALID,
    ) {
        parent::__construct($message, $status);
    }
}
