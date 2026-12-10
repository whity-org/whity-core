<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/**
 * Why a connector call didn't work (SDK 1.214). The message is shown to the
 * workspace's admins in the sync log, so write a sentence they can act on,
 * and never put a token, a key or a customer's details in it.
 */
final class ConnectorException extends \RuntimeException implements \Whity\Sdk\SdkException
{
    public const SIGN_IN = 'sign_in';
    public const RATE_LIMITED = 'rate_limited';
    public const TEMPORARY = 'temporary';
    public const REFUSED = 'refused';

    private function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $retryAfter = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** The grant or key was refused or withdrawn: someone has to sign in again. Nothing syncs until then. */
    public static function signInNeeded(string $message, ?\Throwable $previous = null): self
    {
        return new self(self::SIGN_IN, $message, 0, $previous);
    }

    /** The other side said wait (a 429): core puts the job back for `$seconds`. */
    public static function rateLimited(int $seconds, string $message = 'The other system asked Whity to slow down.'): self
    {
        return new self(self::RATE_LIMITED, $message, max(1, $seconds));
    }

    /** No answer, or a 5xx: core tries again later, waiting longer each time. */
    public static function temporary(string $message, ?\Throwable $previous = null): self
    {
        return new self(self::TEMPORARY, $message, 0, $previous);
    }

    /** This one record can't sync (a missing field, a duplicate the other side refuses). The rest go on. */
    public static function refused(string $message, ?\Throwable $previous = null): self
    {
        return new self(self::REFUSED, $message, 0, $previous);
    }
}
