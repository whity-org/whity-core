<?php

declare(strict_types=1);

namespace Whity\Sdk\Printing;

/** How a print is going (SDK 1.291). */
final class PrintStatus
{
    /** The computer has not taken it yet. After ten minutes it is {@see self::EXPIRED}, and never printed later. */
    public const WAITING = 'waiting';
    /** The computer took it. */
    public const SENDING = 'sending';
    /** The printer took it. Whether paper came out, nobody knows. */
    public const SENT = 'sent';
    /** It never reached the printer. */
    public const FAILED = 'failed';
    /** It may have printed: look at the printer before you print it again. */
    public const UNKNOWN = 'unknown';
    /** The computer was offline for too long. */
    public const EXPIRED = 'expired';
    /** Taken back, or the right to print was taken away meanwhile. */
    public const CANCELLED = 'cancelled';

    /**
     * @param string      $state   one of the constants
     * @param string|null $reason  a short code for why it ended without printing; null when someone else asked for it
     * @param string      $printer the name an admin gave the printer; empty when someone else asked for it
     * @param bool        $already whether this key had made this print before: nothing new was sent
     */
    public function __construct(
        public readonly string $state,
        public readonly ?string $reason,
        public readonly string $printer,
        public readonly bool $already = false,
    ) {
    }

    /** Whether it may still change by itself. */
    public function isOpen(): bool
    {
        return $this->state === self::WAITING || $this->state === self::SENDING;
    }
}
