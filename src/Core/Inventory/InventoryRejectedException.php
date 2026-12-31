<?php

declare(strict_types=1);

namespace Whity\Core\Inventory;

/**
 * Something the caller can fix in an inventory request (WHIT-1232). The
 * handler answers `clientMessage` with `status`; `extra` goes into the
 * error's details: the `field`, and a `code` a screen words in the reader's
 * language, with the numbers and names it needs (#3480). Never carries an
 * internal error.
 */
final class InventoryRejectedException extends \RuntimeException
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

    /** @param array<string, int|string> $more */
    public static function field(string $field, string $message, int $status = 422, ?string $code = null, array $more = []): self
    {
        return new self($message, $status, ['field' => $field] + ($code === null ? [] : ['code' => $code] + $more));
    }
}
