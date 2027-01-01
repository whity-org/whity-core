<?php

declare(strict_types=1);

namespace Whity\Core\Mail;

/**
 * Raised by {@see SmtpMailer} on a transport/protocol failure (connect, TLS,
 * auth, or an unexpected SMTP reply code). Delivery is best-effort: callers
 * (e.g. the email-verification flow) catch this and treat mail as non-critical.
 *
 * The message is safe to log; it never contains the password or the message body.
 */
class MailException extends \RuntimeException
{
    /** The words of each code, for {@see publicHint()}. */
    private const HINTS = [
        'mail_password_missing' => 'the password for this mail server is missing — enter it again, or remove the username if the server needs no sign-in',
        'mail_unreachable' => 'could not reach the mail server — check the host, port, and that outbound SMTP is allowed',
        'mail_encryption' => 'TLS negotiation failed — use SSL on port 465 or TLS on 587, and make sure the host matches its certificate',
        'mail_sign_in' => 'authentication failed — check the SMTP username and password',
        'mail_address' => 'the server rejected the sender or recipient address',
        'mail_connection_lost' => 'lost the connection to the mail server — check the host, port, and encryption',
        'mail_address_characters' => 'the from/recipient address contains invalid characters',
        'mail_rejected' => 'the mail server rejected the request',
    ];

    /**
     * A short, safe, operator-facing hint describing the likely cause, derived
     * from the (already-safe) exception message. Unlike the raw message it is a
     * curated, enumerated string — so it can be shown to the admin who triggered
     * a "send test" without leaking transport internals (WC-186). Defaults to a
     * generic line when the failure doesn't match a known category.
     */
    public function publicHint(): string
    {
        return self::HINTS[$this->publicCode()] ?? self::HINTS['mail_rejected'];
    }

    /** The same cause as a fixed code, so a screen can say it in the reader's language (#3480). */
    public function publicCode(): string
    {
        $m = $this->getMessage();

        return match (true) {
            str_contains($m, 'password is missing') => 'mail_password_missing',
            str_contains($m, 'connect failed') => 'mail_unreachable',
            str_contains($m, 'STARTTLS') => 'mail_encryption',
            // AUTH LOGIN ends by expecting 235; 535/534/530 are auth-rejection codes.
            str_contains($m, '(expected 235)')
            || str_contains($m, ' 535 ') || str_contains($m, ' 534 ') || str_contains($m, ' 530 ') => 'mail_sign_in',
            str_contains($m, '(expected 250/251)') || str_contains($m, '(expected 250)') => 'mail_address',
            str_contains($m, 'read failed') || str_contains($m, 'write failed') => 'mail_connection_lost',
            str_contains($m, 'line break') => 'mail_address_characters',
            default => 'mail_rejected',
        };
    }
}
