<?php

declare(strict_types=1);

namespace Whity\Core\Settings;

use PDO;

/**
 * Runs a plugin's settings guard so it cannot write and cannot run long
 * (WHIT-2114).
 *
 * On PostgreSQL the call runs inside a READ ONLY transaction with a short
 * `statement_timeout`, rolled back afterwards: a write fails, and one slow
 * query is cut off by the database. On SQLite (tests, small installs)
 * `PRAGMA query_only` does the same for writes; there is no statement timeout.
 *
 * PHP itself cannot stop a guard that loops without the database: its time is
 * still measured after it returns, by {@see SettingsGuards}.
 *
 * If a transaction is already open (it should never be: settings are asked
 * before anything is written), the call runs as it is rather than nesting.
 */
final class GuardReadOnlyWindow
{
    public function __construct(private readonly PDO $pdo, private readonly int $timeoutMs = 2000)
    {
    }

    /**
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    public function run(\Closure $call): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $call();
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'pgsql') {
            $this->pdo->beginTransaction();
            try {
                $this->pdo->exec('SET TRANSACTION READ ONLY');
                $this->pdo->exec("SET LOCAL statement_timeout = '" . max(1, $this->timeoutMs) . "ms'");

                return $call();
            } finally {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            }
        }
        if ($driver === 'sqlite') {
            $this->pdo->exec('PRAGMA query_only = ON');
            try {
                return $call();
            } finally {
                $this->pdo->exec('PRAGMA query_only = OFF');
            }
        }

        return $call();
    }
}
