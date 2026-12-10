<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

/**
 * The one canonical form of an email address in the identity layer (WHIT-1590).
 *
 * `profile_emails` holds one row per address across every workspace, and an
 * address is one account. `Foo@x.test` and `foo@x.test` are the same mailbox
 * for every provider people actually use, so they must be the same account:
 * every write stores {@see self::normalise()}, and every lookup that decides
 * "does this address already have an account?" compares with {@see self::MATCH},
 * which also finds a row an older release stored in another case.
 *
 * The database backs this with a unique index on LOWER(email) (migration 432).
 */
final class EmailAddress
{
    /**
     * SQL comparing `profile_emails.email` with one bound parameter, ignoring
     * case on both sides. Served by the LOWER(email) index of migration 432.
     */
    public const MATCH = 'LOWER(email) = LOWER(?)';

    /** Trimmed and lower-cased: the form every row is stored in. */
    public static function normalise(string $email): string
    {
        return strtolower(trim($email));
    }
}
