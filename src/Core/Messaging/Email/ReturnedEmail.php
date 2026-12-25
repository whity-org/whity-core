<?php

declare(strict_types=1);

namespace Whity\Core\Messaging\Email;

/**
 * What a delivery report (RFC 3464, `multipart/report;
 * report-type=delivery-status`) says about one email we sent.
 *
 * A mail server may accept an email and find out later that it can't deliver
 * it. The report then names the original by its Message-ID, which is how
 * {@see EmailChannel} finds the message again.
 */
final class ReturnedEmail
{
    /**
     * @param string $messageId The original's Message-ID, `<...>` included.
     * @param bool   $final     False while the server is still trying, or when it only confirms.
     * @param string $status    The enhanced status code ("5.1.1"), or '' when there is none.
     */
    public function __construct(
        public readonly string $messageId,
        public readonly bool $final,
        public readonly string $status,
    ) {
    }

    /** Why, in plain words. The server's own text can hold anything, so it is never shown. */
    public function reason(): string
    {
        return match (true) {
            preg_match('/^5\.1\.(1|2|3|6|10)$/', $this->status) === 1 => 'The email came back: this address does not exist.',
            preg_match('/^[45]\.2\.2$/', $this->status) === 1 => 'The email came back: the mailbox is full.',
            preg_match('/^5\.2\.1$/', $this->status) === 1 => 'The email came back: this mailbox takes no email.',
            preg_match('/^[45]\.3\.4$|^[45]\.2\.3$/', $this->status) === 1 => 'The email came back: it was too large.',
            default => 'The email came back: the other mail server could not deliver it.',
        };
    }
}
