<?php

declare(strict_types=1);

namespace Whity\Database;

use Closure;
use PDOException;
use PDOStatement;

/** A prepared statement of {@see WebPdo}: it tells the connection what ran and when a limit stopped it. */
final class WebStatement extends PDOStatement
{
    /**
     * @param Closure(PDOException): void $note
     * @param Closure(string): void $ran
     */
    protected function __construct(private readonly Closure $note, private readonly Closure $ran)
    {
    }

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        try {
            $done = parent::execute($params);
            ($this->ran)($this->queryString);

            return $done;
        } catch (PDOException $e) {
            ($this->note)($e);
            throw $e;
        }
    }
}
