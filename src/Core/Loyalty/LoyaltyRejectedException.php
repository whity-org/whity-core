<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

/**
 * Something loyalty can't do as asked (WHIT-1522). `clientMessage` is written
 * for the person and safe to show; `extra` may name the `field` or a `code`.
 */
final class LoyaltyRejectedException extends \RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly string $clientMessage,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($clientMessage);
    }

    public static function notFound(string $what): self
    {
        return new self($what . ' not found', 404);
    }

    /**
     * A value that can't be used, naming its field. The code and what its words
     * need let a screen say it in the reader's language (#3480).
     *
     * @param array<string, mixed> $values
     */
    public static function field(string $field, string $message, ?string $code = null, array $values = []): self
    {
        return new self($message, 422, ['field' => $field] + ($code === null ? [] : ['code' => $code]) + $values);
    }

    public static function conflict(string $code, string $message): self
    {
        return new self($message, 409, ['code' => $code]);
    }
}
