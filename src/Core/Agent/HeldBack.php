<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

/**
 * Why an approval that waited before it goes did not go (WHIT-2154). All but the
 * last two wait for the person again, and a card carries the code as `cameBack`.
 */
final class HeldBack
{
    public const WORKSPACE_CLOSED = 'workspace_closed';
    public const PERSON_OUT       = 'person_out';
    public const AGENT_OFF        = 'agent_off';
    public const NOT_ALLOWED      = 'not_allowed';
    public const CHANGED          = 'changed';
    public const TOTAL            = 'total_mismatch';
    public const TOO_LATE         = 'too_late';
    /** An error in the checks, before anything ran. */
    public const NOT_CHECKED      = 'not_checked';
    /** The operation itself said no; its answer is the result. */
    public const REFUSED = 'refused';
    /** Cut off halfway. Never tried again. */
    public const UNKNOWN = 'unknown';
}
