<?php

declare(strict_types=1);

namespace Whity\Database;

use PDO;
use PDOException;
use PDOStatement;
use Whity\Core\Http\Outcome;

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

    /** A statement failed in the open transaction, so it may keep nothing. */
    private bool $mayBeLost = false;

    /** @param array<int, mixed> $options */
    public function __construct(string $dsn, string $user, string $password, array $options, public readonly QueryLimits $limits)
    {
        $this->now = $limits;
        parent::__construct($dsn . $limits->dsnOptions(), $user, $password, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [WebStatement::class, [$this->note(...), $this->ran(...)]]);
    }

    public function note(PDOException $e): void
    {
        $this->mayBeLost = $this->mayBeLost || $this->inTransaction();
        QueryLimits::note($e, $this->inTransaction() ? $this->inTransaction ?? $this->now : $this->now);
    }

    /** A change outside a transaction stays (WHIT-2049). What isn't surely a read counts as one. */
    public function ran(string $sql): void
    {
        if ($this->inTransaction()
            || preg_match('/^\s*\(*\s*(SELECT|VALUES|SHOW|EXPLAIN|SET|RESET|DISCARD|BEGIN|START|ROLLBACK)\b/i', $sql) === 1
            || (preg_match('/^\s*WITH\b/i', $sql) === 1 && preg_match('/\b(INSERT|UPDATE|DELETE|MERGE)\b/i', $sql) !== 1)) {
            return;
        }
        Outcome::done();
    }

    public function exec(string $statement): int|false
    {
        try {
            $changed = parent::exec($statement);
            $this->ran($statement);

            return $changed;
        } catch (PDOException $e) {
            $this->note($e);
            throw $e;
        }
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        try {
            $rows = $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
            $this->ran($query);

            return $rows;
        } catch (PDOException $e) {
            $this->note($e);
            throw $e;
        }
    }

    public function beginTransaction(): bool
    {
        $this->inTransaction = null;
        $this->mayBeLost = false;

        return parent::beginTransaction();
    }

    /**
     * PostgreSQL answers the commit of a transaction it gave up with a rollback
     * and no error, so whoever caught the failed statement would go on as if it
     * were saved (#3446). That is an error here.
     */
    public function commit(): bool
    {
        if ($this->mayBeLost && $this->inTransaction()) {
            try {
                parent::exec('SELECT 1');
            } catch (PDOException $e) {
                parent::rollBack();
                throw $e;
            }
        }
        try {
            $kept = parent::commit();
            Outcome::done();

            return $kept;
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
