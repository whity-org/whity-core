<?php

declare(strict_types=1);

namespace Whity\Sdk\Calendar;

/**
 * Why {@see WorkspaceCalendar} wrote nothing (SDK 1.282). `reason` is one of
 * the constants below and stable; the message is for logs.
 */
final class CalendarRefused extends \RuntimeException implements \Whity\Sdk\SdkException
{
    /** The person has not switched the sync on, is not active staff here, or may no longer see or change their calendar. */
    public const FORBIDDEN = 'forbidden';
    /** No such item on this person's calendar. */
    public const NOT_FOUND = 'not_found';
    /** Somebody changed the item in Whity since you read it: read it again. */
    public const CHANGED = 'changed';
    /** The item is not the person's own event (a booking, a meeting, time off, or somebody else's event). */
    public const NOT_CHANGEABLE = 'not_changeable';
    /** A value core can't keep: a bad reference, or times out of order or longer than a year. */
    public const INVALID = 'invalid';

    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
