<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources;

/**
 * A "Bring in from…" import refused, with a sentence for the person
 * (WHIT-1585). `status` is the HTTP status: 404, 409 or 422.
 */
final class SourceImportRejectedException extends \RuntimeException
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
}
