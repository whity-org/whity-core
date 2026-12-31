<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

/**
 * A proposal, catalog or price-book change the workspace can't have as asked
 * (WHIT-1472). `clientMessage` is written for the person and safe to show;
 * `extra` may name the `field` or a `code` (`exists`, `published`, `cycle`,
 * `in_use`).
 */
final class ProposalsRejectedException extends \RuntimeException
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

    public static function conflict(string $message, string $code): self
    {
        return new self($message, 409, ['code' => $code]);
    }
}
