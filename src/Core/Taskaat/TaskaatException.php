<?php

declare(strict_types=1);

namespace Whity\Core\Taskaat;

/**
 * A Taskaat connection or call failed in a way a person can act on. The message is plain words
 * for the person; the status is the HTTP status the API answers with. A state the screens show
 * in their own words carries a stable code, so they can label it in the reader's language.
 */
final class TaskaatException extends \RuntimeException
{
    /** Taskaat does not have the record tools yet (501): the screens show a translated note. */
    public const UPDATE_NEEDED = 'taskaat_update_needed';

    /** Taskaat gave no answer within TaskaatClient::TIMEOUT_SECONDS (504); a write may still have been made. */
    public const TIMED_OUT = 'taskaat_timeout';

    /** A label is not one of the board's (422); nothing was written. */
    public const UNKNOWN_LABEL = 'taskaat_unknown_label';

    /** A task to wait for isn't there, or the person can't open it (422); nothing was written. */
    public const LINK_NOT_FOUND = 'taskaat_link_not_found';

    /** A task was asked to wait for itself (422); nothing was written. */
    public const LINK_SELF = 'taskaat_link_self';

    /** The tasks would wait for each other (422); nothing was written. */
    public const LINK_CIRCLE = 'taskaat_link_circle';

    /** What "done" means was changed since it was read (409); nothing was written. */
    public const RULES_CHANGED = 'taskaat_rules_changed';

    /** Taskaat made the task but could not save its labels or who has it (502). */
    public const CREATED_INCOMPLETE = 'task_created_incomplete';

    public function __construct(
        public readonly string $clientMessage,
        public readonly int $status = 502,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($clientMessage);
    }
}
