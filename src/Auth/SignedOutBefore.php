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
        // profiles is a sanctioned GLOBAL identity table (ADR 0005 §1).
        $stmt = $db->prepare('SELECT signed_out_before FROM profiles WHERE id = ? LIMIT 1');
        $stmt->execute([$profileId]);
        $moment = $stmt->fetchColumn();

        return is_numeric($moment) && (!is_int($issuedAt) || $issuedAt <= (int) $moment);
    }
}
