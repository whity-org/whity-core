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
    /** code => what it means. The web app has the same codes under `messages.returned.*`. */
    public const REASONS = [
        'returned.no_address' => 'The email came back: this address does not exist.',
        'returned.mailbox_full' => 'The email came back: the mailbox is full.',
        'returned.mailbox_closed' => 'The email came back: this mailbox takes no email.',
        'returned.too_large' => 'The email came back: it was too large.',
        'returned.not_delivered' => 'The email came back: the other mail server could not deliver it.',
    ];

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

    /**
     * Why, as the code kept on the message. A screen says it in the reader's
     * language; the server's own text can hold anything, so it is never kept.
     */
    public function reason(): string
    {
        return match (true) {
            preg_match('/^5\.1\.(1|2|3|6|10)$/', $this->status) === 1 => 'returned.no_address',
            preg_match('/^[45]\.2\.2$/', $this->status) === 1 => 'returned.mailbox_full',
            preg_match('/^5\.2\.1$/', $this->status) === 1 => 'returned.mailbox_closed',
            preg_match('/^[45]\.3\.4$|^[45]\.2\.3$/', $this->status) === 1 => 'returned.too_large',
            default => 'returned.not_delivered',
        };
    }

    /** The same reason as a plugin hears it ({@see \Whity\Sdk\Mail\ReturnedEmail}). */
    public function code(): string
    {
        return substr($this->reason(), strlen('returned.'));
    }

    /** The English sentence of a kept code, for whoever reads the API; null when it is not one of ours. */
    public static function sentence(?string $reason): ?string
    {
        return self::REASONS[$reason ?? ''] ?? null;
    }
}
