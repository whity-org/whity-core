<?php

declare(strict_types=1);

namespace Whity\Sdk\Mail;

/**
 * An email your plugin sent with {@see TrackedEmails::send()} that
 * the other mail server gave back (SDK 1.285).
 *
 * It names the email by your own reference. The address, the subject and what
 * the other server wrote are never in it.
 *
 * Immutable value object.
 */
final class ReturnedEmail
{
    /** The address does not exist. */
    public const NO_ADDRESS = 'no_address';
    /** The mailbox is full. */
    public const MAILBOX_FULL = 'mailbox_full';
    /** The mailbox is there and takes no email. */
    public const MAILBOX_CLOSED = 'mailbox_closed';
    /** The email was too large for the other server. */
    public const TOO_LARGE = 'too_large';
    /** Anything else. Treat a code you don't know as this one. */
    public const NOT_DELIVERED = 'not_delivered';

    /**
     * @param int                $tenantId   The workspace that sent it.
     * @param string             $reference  What you gave when you sent it.
     * @param string             $reason     One of the codes above.
     * @param \DateTimeImmutable $returnedAt When Whity read the report, in UTC.
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly string $reference,
        public readonly string $reason,
        public readonly \DateTimeImmutable $returnedAt,
    ) {
    }
}
