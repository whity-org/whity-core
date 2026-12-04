<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/**
 * Why a card wasn't made or changed (SDK 1.199). The message is for the log: name
 * the operation and the HTTP status, never the wallet's answer, which can carry
 * a key or a customer's details.
 */
final class WalletPassException extends \RuntimeException implements \Whity\Sdk\SdkException
{
    public const NOT_READY = 'not_ready';
    public const REFUSED = 'refused';
    public const UNREACHABLE = 'unreachable';

    private function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** This workspace hasn't set up this wallet, or its certificate or key was refused. */
    public static function notReady(string $message, ?\Throwable $previous = null): self
    {
        return new self(self::NOT_READY, $message, $previous);
    }

    /** The wallet said no. Asking again won't help. */
    public static function refused(string $message, ?\Throwable $previous = null): self
    {
        return new self(self::REFUSED, $message, $previous);
    }

    /** No answer, or one that can't be read. Ask again later. */
    public static function unreachable(string $message, ?\Throwable $previous = null): self
    {
        return new self(self::UNREACHABLE, $message, $previous);
    }
}
