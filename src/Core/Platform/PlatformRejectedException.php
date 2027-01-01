<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

/**
 * A change to a platform or a vendor that can't be made as asked (WHIT-1519).
 * `clientMessage` is written for the person and safe to show; `extra` may name
 * the `field`, and a `code` a screen words the refusal by, with the values
 * those words need (#3480). A plugin's objection (`vetoed`) comes in its own words.
 */
final class PlatformRejectedException extends \RuntimeException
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
        // Says what the sentence says and no more: a platform that isn't open reads as one that isn't there.
        return new self($what . ' not found', 404, ['code' => strtolower($what) . '_gone']);
    }

    /**
     * @param string|null $code what a screen words the refusal by (#3480)
     * @param array<string, int|string> $values what those words need
     */
    public static function field(string $field, string $message, int $status = 422, ?string $code = null, array $values = []): self
    {
        return new self($message, $status, ['field' => $field] + ($code === null ? [] : ['code' => $code]) + $values);
    }

    /** @param array<string, string|true> $values what the code's words need */
    public static function conflict(string $code, string $message, array $values = []): self
    {
        return new self($message, 409, ['code' => $code] + $values);
    }
}
