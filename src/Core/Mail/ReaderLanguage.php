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

    /** A language a visitor's request names, or null when it is not one this server offers. */
    public static function offered(PDO $db, mixed $code): ?string
    {
        // 'ar' and 'ar-JO' are Arabic; any other word that begins so is not.
        $code = is_string($code) && preg_match('/\A[A-Za-z]{2}(-[A-Za-z0-9]{2,6})?\z/', $code) === 1 ? self::from($code) : null;
        if ($code === null) {
            return null;
        }
        $stmt = $db->prepare('SELECT 1 FROM languages WHERE code = :code AND enabled = true');
        $stmt->execute([':code' => $code]);

        return $stmt->fetchColumn() === false ? null : $code;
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
