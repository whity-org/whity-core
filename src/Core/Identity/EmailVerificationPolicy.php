<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

/**
 * Whether self-service registration must verify the owner's email before the
 * account is treated as fully provisioned (WC-235).
 *
 * Controlled by the EMAIL_VERIFICATION_ENFORCED environment flag, DISABLED by
 * default for the MVP. When disabled, registration marks the primary email
 * verified and sends nothing (current behaviour). When enabled, registration
 * marks the primary email UNVERIFIED and hands off to the configured
 * {@see EmailVerificationProvider}. Flipping this flag requires no code change.
 */
final class EmailVerificationPolicy
{
    /** Environment flag name (accepts "1" or "true", case-insensitive). */
    public const ENV_FLAG = 'EMAIL_VERIFICATION_ENFORCED';

    /**
     * True when the email-verification step must be enforced.
     *
     * #2658: defaults to true outside explicit local/development/testing
     * environments so self-registered emails are never written as verified=true
     * without proof of ownership in production/staging.
     */
    public static function isEnforced(): bool
    {
        $raw = $_ENV[self::ENV_FLAG] ?? getenv(self::ENV_FLAG);
        if (is_string($raw) && trim($raw) !== '') {
            $normalized = strtolower(trim($raw));

            return $normalized === '1' || $normalized === 'true';
        }

        $appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));

        return !in_array($appEnv, ['local', 'development', 'dev', 'testing'], true);
    }
}
