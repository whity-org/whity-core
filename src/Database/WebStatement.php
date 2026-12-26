<?php

declare(strict_types=1);

namespace Whity\Database;

use Closure;
use PDOException;
use PDOStatement;

/** A prepared statement of {@see WebPdo}: it tells the connection when a limit stopped it. */
final class WebStatement extends PDOStatement
{
    /** @param Closure(PDOException): void $note */
    protected function __construct(private readonly Closure $note)
    {
    }

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        try {
            return parent::execute($params);
        } catch (PDOException $e) {
            ($this->note)($e);
            throw $e;
        }
    }
}
