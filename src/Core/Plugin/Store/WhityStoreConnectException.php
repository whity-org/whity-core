<?php

declare(strict_types=1);

namespace Whity\Core\Plugin\Store;

/**
 * Connecting to a Whity store failed. The message is safe to show the operator; the HTTP status
 * says whose problem it is (422 something to fix here, 502 the store or Whity ID, 403 who).
 */
final class WhityStoreConnectException extends \RuntimeException
{
    /** @param string|null $why the fixed code a screen words it by (#3480) */
    public function __construct(string $message, public readonly int $status = 502, private readonly ?string $why = null)
    {
        parent::__construct($message);
    }

    /** What the operator is told: always one of this class's own fixed sentences. */
    public function clientMessage(): string
    {
        return $this->getMessage();
    }

    /** @return array<string, string> the `details` of the answer */
    public function details(): array
    {
        return $this->why === null ? [] : ['code' => $this->why];
    }
}
