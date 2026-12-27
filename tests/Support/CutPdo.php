<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;
use PDOStatement;

/**
 * The same connection, seen by a worker that is killed in the middle: `$before`
 * and `$after` hear of each statement and of a commit, and suspend the worker's
 * fiber where it is cut off. {@see self::killed()} is what PostgreSQL does then.
 */
final class CutPdo extends PDO
{
    /** @var ?\Closure(string): void */
    public ?\Closure $before = null;
    /** @var ?\Closure(string): void */
    public ?\Closure $after = null;

    public function __construct(private readonly PDO $real)
    {
    }

    /** The connection of a process that is gone: what it had not committed is undone. */
    public function killed(): void
    {
        $this->before = $this->after = null;
        if ($this->real->inTransaction()) {
            $this->real->rollBack();
        }
    }

    public function exec(string $statement): int|false
    {
        return $this->told($statement, fn (): int|false => $this->real->exec($statement));
    }

    /** @param array<int, mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return $this->real->prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return $this->real->query($query);
    }

    public function beginTransaction(): bool
    {
        return $this->real->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->told('COMMIT', fn (): bool => $this->real->commit());
    }

    public function rollBack(): bool
    {
        return $this->real->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->real->inTransaction();
    }

    public function getAttribute(int $attribute): mixed
    {
        return $this->real->getAttribute($attribute);
    }

    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return $this->real->quote($string, $type);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return $this->real->lastInsertId($name);
    }

    /**
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    private function told(string $what, \Closure $do): mixed
    {
        if ($this->before !== null) {
            ($this->before)($what);
        }
        $result = $do();
        if ($this->after !== null) {
            ($this->after)($what);
        }

        return $result;
    }
}
