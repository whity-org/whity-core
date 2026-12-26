<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

/**
 * What the inviter will ask of the invited person, in the inviter's own words
 * (WHIT-2025). It goes to somebody outside the workspace, in an email from this
 * server, so it is short plain text and holds no web address: nobody can use an
 * invitation to send links to strangers.
 */
final class InvitationNote
{
    public const MAX_LENGTH = 300;

    /** One paragraph, or null when nothing is left, it is too long or it holds a web or email address. */
    public static function clean(mixed $raw): ?string
    {
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        $line = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $raw);
        // The joiners some languages need stay; every other invisible character goes.
        $note = trim((string) preg_replace('/(?![\x{200C}\x{200D}])\p{C}/u', '', $line));

        return $note !== '' && mb_strlen($note) <= self::MAX_LENGTH && !self::hasAddress($note) ? $note : null;
    }

    /**
     * A name somebody chose, safe to print in that email: "example.com" becomes
     * "example. com", so no email program makes a link of it.
     */
    public static function unlinked(string $name): string
    {
        return (string) preg_replace(['~://~', '~\.(?=\p{L}{2})~u'], [' ', '. '], $name);
    }

    /** What an email program would make a link of: "https://…", "example.com", "name@example.com". */
    private static function hasAddress(string $note): bool
    {
        return preg_match('~://|[\p{L}\p{N}-]\.\p{L}{2,}~u', $note) === 1;
    }
}
