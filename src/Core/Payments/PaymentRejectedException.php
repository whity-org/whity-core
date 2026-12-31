<?php

declare(strict_types=1);

namespace Whity\Core\Payments;

/**
 * Something a person can act on in a payment request (WHIT-1518). The handler
 * answers `clientMessage` with `status`; `extra` goes into the error's details
 * (`field`, `code`). Never carries what a provider said.
 */
final class PaymentRejectedException extends \RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly string $clientMessage,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($clientMessage);
    }

    public static function notFound(): self
    {
        return new self('Payment not found', 404);
    }

    public static function field(string $field, string $message): self
    {
        return new self($message, 422, ['field' => $field]);
    }

    public static function coded(string $code, string $message, int $status = 409): self
    {
        return new self($message, $status, ['code' => $code]);
    }

    /**
     * The same refusal with `why`, a fixed word a screen turns into the reader's
     * language (#3480), and what that sentence names. `code` stays as it was.
     *
     * @param array<string, string|int> $names
     */
    public function because(string $why, array $names = []): self
    {
        return new self($this->clientMessage, $this->status, $this->extra + ['why' => $why] + $names);
    }
}
