<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

/**
 * Why a gateway didn't do what it was asked (SDK 1.193). The reason matters:
 * after `refused` nothing moved and it can be asked again; after `unreachable`
 * nobody knows, so core keeps a refund as pending.
 *
 * The message is for the log. Name the operation and the HTTP status, never the
 * provider's answer: it can carry a key or a customer's details.
 */
final class PaymentGatewayException extends \RuntimeException implements \Whity\Sdk\SdkException
{
    public const REFUSED = 'refused';
    public const UNREACHABLE = 'unreachable';
    public const NOT_READY = 'not_ready';
    public const UNSUPPORTED = 'unsupported';
    public const UNVERIFIED = 'unverified';

    private function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** The provider said no. Nothing moved. */
    public static function refused(string $message, ?\Throwable $previous = null): self
    {
        return new self(self::REFUSED, $message, $previous);
    }

    /** No answer, or one that can't be read. It may have happened. */
    public static function unreachable(string $message, ?\Throwable $previous = null): self
    {
        return new self(self::UNREACHABLE, $message, $previous);
    }

    /** This workspace hasn't set it up, or its key was refused. Nothing moved. */
    public static function notReady(string $message, ?\Throwable $previous = null): self
    {
        return new self(self::NOT_READY, $message, $previous);
    }

    /** This gateway can't do that. Nothing moved. */
    public static function unsupported(string $message): self
    {
        return new self(self::UNSUPPORTED, $message);
    }

    /** A notification that isn't provably the provider's. */
    public static function unverified(string $message, ?\Throwable $previous = null): self
    {
        return new self(self::UNVERIFIED, $message, $previous);
    }

    /** Whether the money may have moved although we were told nothing. */
    public function mayHaveHappened(): bool
    {
        return $this->reason === self::UNREACHABLE;
    }
}
