<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

/**
 * A learning request that can't be done, with the plain-words message the
 * caller may see and its HTTP status: 404 for something not theirs or not in
 * this workspace, 409 for a conflict, 422 for anything else (design 57).
 */
final class LearningRefused extends \RuntimeException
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

    public static function field(string $field, string $message): self
    {
        return new self($message, 422, ['field' => $field]);
    }

    /** @param array<string, mixed> $extra */
    public static function conflict(string $message, array $extra = []): self
    {
        return new self($message, 409, $extra);
    }
}
