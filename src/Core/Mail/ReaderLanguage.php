<?php

declare(strict_types=1);

namespace Whity\Core\Mail;

use PDO;

/**
 * The language a person chose for themselves: 'ar', 'en', or null when they
 * never did. An email to them is in it, else in the workspace's
 * ({@see BrandedEmailSender::language()}).
 */
final class ReaderLanguage
{
    public static function of(PDO $db, int $profileId): ?string
    {
        $stmt = $db->prepare('SELECT language_code FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);

        return self::from($stmt->fetchColumn());
    }

    /** @param mixed $code `profiles.language_code` */
    public static function from(mixed $code): ?string
    {
        $code = is_string($code) ? strtolower(trim($code)) : '';

        return match (true) {
            str_starts_with($code, 'ar') => 'ar',
            str_starts_with($code, 'en') => 'en',
            default => null,
        };
    }
}
