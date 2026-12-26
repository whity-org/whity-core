<?php

declare(strict_types=1);

namespace Whity\Core\Audit;

use Whity\Http\Validation\Field;

/**
 * An email address as the audit log may keep it (WHIT-2067). The log is sealed,
 * so nothing in it can be taken out later: a person who is known is written as
 * their id, and an address that belongs to nobody as `a…@example.com`, enough to
 * see that one was tried again and again.
 */
final class AuditAddress
{
    /** Null for anything that isn't an address: people type other things in that field. */
    public static function masked(string $email): ?string
    {
        $email = trim($email);
        if (!Field::isEmail($email, anyScript: true)) {
            return null;
        }
        $at = (int) strrpos($email, '@');

        return mb_substr($email, 0, 1) . '…' . substr($email, $at);
    }
}
