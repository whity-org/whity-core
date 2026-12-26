<?php

declare(strict_types=1);

namespace Whity\Database;

use PDO;
use PDOException;
use PDOStatement;

/**
 * The connection of the web workers (WHIT-2032). It opens with the limits of
 * {@see QueryLimits} and notes when Postgres stopped a statement because of
 * them. Many handlers catch their own database errors, so the exception itself
 * doesn't always reach the kernel; this note does.
 */
final class WebPdo extends PDO
{
    /** In force until it is lowered again; higher during a {@see LongWork}. */
    private QueryLimits $now;

    /** In force until the open transaction ends. */
    private ?QueryLimits $inTransaction = null;

    /** @param array<int, mixed> $options */
    public function __construct(string $dsn, string $user, string $password, array $options, public readonly QueryLimits $limits)
    {
        $this->now = $limits;
        parent::__construct($dsn . $limits->dsnOptions(), $user, $password, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [WebStatement::class, [$this->note(...)]]);
    }

    public function note(PDOException $e): void
    {
        QueryLimits::note($e, $this->inTransaction() ? $this->inTransaction ?? $this->now : $this->now);
    }

    public function exec(string $statement): int|false
    {
        try {
            return parent::exec($statement);
        } catch (PDOException $e) {
            $this->note($e);
            throw $e;
        }
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        try {
            return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
        } catch (PDOException $e) {
            $this->note($e);
            throw $e;
        }
    }

    public function beginTransaction(): bool
    {
        $this->inTransaction = null;

        return parent::beginTransaction();
    }

    public function commit(): bool
    {
        try {
            return parent::commit();
        } catch (PDOException $e) {
            $this->note($e);
            throw $e;
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withLimits(QueryLimits $limits, callable $work): mixed
    {
        if ($this->inTransaction()) {
            $this->raiseForTransaction($limits);

            return $work();
        }
        $before = $this->now;
        $this->set('SET', $limits);
        $this->now = $limits;
        try {
            return $work();
        } finally {
            $this->now = $before;
            try {
                $this->set('SET', $before);
            } catch (PDOException) {
                // The work left a failed transaction open, and Postgres takes nothing
                // more in it. The reset after the request ends the higher limits.
            }
        }
    }

    public function raiseForTransaction(QueryLimits $limits): void
    {
        $this->set('SET LOCAL', $limits);
        $this->inTransaction = $limits;
    }

    private function set(string $how, QueryLimits $limits): void
    {
        parent::exec("{$how} statement_timeout = {$limits->queryMs}; {$how} lock_timeout = {$limits->lockMs}");
    }
}
