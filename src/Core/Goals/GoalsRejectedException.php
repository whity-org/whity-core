<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

/**
 * A KPI, target or value the workspace can't have as asked (WHIT-1511).
 * `clientMessage` is written for the person and safe to show: it never holds
 * an amount. `extra` may name the `field`.
 */
final class GoalsRejectedException extends \RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly string $clientMessage,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($clientMessage);
    }

    public static function notFound(string $what = 'KPI'): self
    {
        return new self($what . ' not found', 404);
    }

    /**
     * @param string|null $code what a screen words the refusal by (#3480)
     * @param array<string, int|string> $values what those words need
     */
    public static function field(string $field, string $message, int $status = 422, ?string $code = null, array $values = []): self
    {
        return new self($message, $status, ['field' => $field] + ($code === null ? [] : ['code' => $code]) + $values);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, 403, ['code' => 'forbidden']);
    }
}
