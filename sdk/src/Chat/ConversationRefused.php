<?php

declare(strict_types=1);

namespace Whity\Sdk\Chat;

use Whity\Sdk\SdkException;

/**
 * Why {@see ObjectConversations} didn't do what a plugin asked (WHIT-1594).
 * Branch on `reason`, which is stable; the message is written for people.
 */
final class ConversationRefused extends \RuntimeException implements SdkException
{
    /** The call runs in no workspace. */
    public const NO_WORKSPACE = 'no_workspace';
    /** No such conversation on a thing in this workspace. */
    public const NOT_FOUND = 'not_found';
    /** Something given doesn't look right: a type, an id, a label or a role. */
    public const INVALID = 'invalid';
    /** The person isn't staff where they were said to be. */
    public const NOT_STAFF = 'not_staff';
    /** The conversation is closed: nobody new joins it. */
    public const CLOSED = 'closed';

    public function __construct(string $message, public readonly string $reason = self::INVALID)
    {
        parent::__construct($message);
    }
}
