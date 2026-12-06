<?php

declare(strict_types=1);

namespace Whity\Sdk\States;

use Whity\Sdk\SdkException;

/**
 * A step that can't be taken (SDK 1.195, WHIT-1520). Branch on `reason`,
 * which is stable; the message is for people. `status` is what the matching
 * route answers.
 */
final class StateRejected extends \RuntimeException implements SdkException
{
    /** The call runs in no workspace. */
    public const NO_WORKSPACE = 'no_workspace';
    /** Core has no states for this kind of record. */
    public const UNKNOWN_SUBJECT = 'unknown_subject';
    /** No such record in this workspace. */
    public const NOT_FOUND = 'not_found';
    /** There is no such step from the state it is in. */
    public const NO_SUCH_STEP = 'no_such_step';
    /** This person, or a job without one, may not take it. */
    public const FORBIDDEN = 'forbidden';
    /** The step needs a few words why, or they are too long. */
    public const NEEDS_REASON = 'needs_reason';
    /** A rule of the record refused it, such as a window that closed. */
    public const GUARDED = 'guarded';
    /** A listener to `<event>.transitioning` refused it. */
    public const VETOED = 'vetoed';
    /** Someone else changed the state in between; read it again. */
    public const CONFLICT = 'conflict';

    /** The message: written for people and safe to show them, never what broke inside. */
    public readonly string $clientMessage;

    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $reason,
    ) {
        parent::__construct($message, $status);
        $this->clientMessage = $message;
    }
}
