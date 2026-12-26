<?php

declare(strict_types=1);

namespace Whity\Database;

use Whity\Core\Log\ScrubbedErrorLog;

/**
 * How long one database statement of a web request may run, and how long it may
 * wait for a lock (WHIT-2032).
 *
 * PHP's own 30 seconds can't end a page that waits for the database, so a few
 * stuck pages could hold every worker. Postgres keeps these limits instead. They
 * are part of how the web connection is opened ({@see Database::connectForWeb()}),
 * so a rollback, the reset between requests and a reconnect all come back to
 * them. The command line, the workers and migrations use another connection and
 * never see them.
 */
final class QueryLimits
{
    public const QUERY_SETTING = 'WEB_QUERY_TIMEOUT';
    public const LOCK_SETTING = 'WEB_LOCK_TIMEOUT';
    public const QUERY_DEFAULT_MS = 25_000;
    public const LOCK_DEFAULT_MS = 5_000;

    private const TOO_LONG = '57014';
    private const LOCKED = '55P03';

    /** What the limits stopped in this request, if anything. */
    private static ?QueryStopped $stopped = null;

    /** @param int $queryMs 0 = no limit. @param int $lockMs 0 = no limit. */
    public function __construct(public readonly int $queryMs, public readonly int $lockMs)
    {
    }

    /** @param array<array-key, mixed> $env */
    public static function fromEnv(array $env): self
    {
        return new self(
            self::milliseconds(self::QUERY_SETTING, $env[self::QUERY_SETTING] ?? getenv(self::QUERY_SETTING), self::QUERY_DEFAULT_MS),
            self::milliseconds(self::LOCK_SETTING, $env[self::LOCK_SETTING] ?? getenv(self::LOCK_SETTING), self::LOCK_DEFAULT_MS),
        );
    }

    /** `25s`, `500ms`, `2min` or `25` (seconds). A value that can't be read keeps the default: a typing mistake must not stop Whity. */
    private static function milliseconds(string $name, mixed $value, int $default): int
    {
        $value = is_scalar($value) && $value !== false ? trim((string) $value) : '';
        if ($value === '') {
            return $default;
        }
        if (preg_match('/^(\d{1,7})\s*(ms|s|min)?$/', $value, $m) !== 1) {
            ScrubbedErrorLog::write("[QueryLimits] {$name} must be a time such as 25s, 500ms or 2min, or 0 for no limit. The default is used.");

            return $default;
        }

        return (int) $m[1] * match ($m[2] ?? 's') {
            'ms' => 1,
            'min' => 60_000,
            default => 1_000,
        };
    }

    /** The part of the DSN that sets both when the connection opens. */
    public function dsnOptions(): string
    {
        return ";options='-c statement_timeout={$this->queryMs} -c lock_timeout={$this->lockMs}'";
    }

    /**
     * Give one named piece of work its own, higher limits. A connection without
     * limits (the command line, a job) just runs it.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function during(\PDO $pdo, LongWork $kind, callable $work): mixed
    {
        return $pdo instanceof WebPdo ? $pdo->withLimits($pdo->limits->raisedFor($kind), $work) : $work();
    }

    /** The same for the transaction that is open now: the higher limits end when it does. */
    public static function duringTransaction(\PDO $pdo, LongWork $kind): void
    {
        if ($pdo instanceof WebPdo && $pdo->inTransaction()) {
            $pdo->raiseForTransaction($pdo->limits->raisedFor($kind));
        }
    }

    /** Never lower than the settings, and a limit that is switched off stays off. */
    private function raisedFor(LongWork $kind): self
    {
        return new self(
            $this->queryMs === 0 ? 0 : max($this->queryMs, $kind->queryMs()),
            $this->lockMs === 0 ? 0 : max($this->lockMs, $kind->lockMs()),
        );
    }

    /** Keep in mind that Postgres stopped a statement because of a limit. */
    public static function note(\PDOException $e, self $limits): void
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());
        if ($state === self::TOO_LONG) {
            self::$stopped = new QueryStopped(false, $limits->queryMs);
        } elseif ($state === self::LOCKED) {
            self::$stopped = new QueryStopped(true, $limits->lockMs);
        }
    }

    /** The same without forgetting it, for a call inside a request (an AI app's tool). */
    public static function stopped(): ?QueryStopped
    {
        return self::$stopped;
    }

    /** What was stopped since the last call; the kernel asks before and after each request. */
    public static function takeStopped(): ?QueryStopped
    {
        $stopped = self::$stopped;
        self::$stopped = null;

        return $stopped;
    }
}
