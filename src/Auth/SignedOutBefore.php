<?php

declare(strict_types=1);

namespace Whity\Auth;

use PDO;

/**
 * Whether a token was made at or before the moment its person was signed out
 * everywhere (`profiles.signed_out_before`, WHIT-2128). {@see TokenValidator}
 * asks it with the epoch, in one query; this is for tokens it doesn't see: the
 * steps of a sign-in, and an AI app's token from Whity ID.
 */
final class SignedOutBefore
{
    /** @param mixed $issuedAt the token's `iat`; one without is refused once there is a moment */
    public static function refuses(PDO $db, int $profileId, mixed $issuedAt): bool
    {
        return self::isBefore($db, 'signed_out_before', $profileId, $issuedAt);
    }

    /**
     * The same for a token Whity ID made: its `iat` is by Whity ID's clock, so
     * it is held against the moment as Whity ID gave it.
     *
     * @param mixed $issuedAt the token's `iat`
     */
    public static function refusesIssuers(PDO $db, int $profileId, mixed $issuedAt): bool
    {
        return self::isBefore($db, 'signed_out_before_issuer', $profileId, $issuedAt);
    }

    /** @param 'signed_out_before'|'signed_out_before_issuer' $column */
    private static function isBefore(PDO $db, string $column, int $profileId, mixed $issuedAt): bool
    {
        // profiles is a sanctioned GLOBAL identity table (ADR 0005 §1).
        $stmt = $db->prepare('SELECT ' . $column . ' FROM profiles WHERE id = ? LIMIT 1');
        $stmt->execute([$profileId]);
        $moment = $stmt->fetchColumn();

        return is_numeric($moment) && (!is_int($issuedAt) || $issuedAt <= (int) $moment);
    }
}
