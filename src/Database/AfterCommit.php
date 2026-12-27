<?php

declare(strict_types=1);

namespace Whity\Database;

use Closure;
use PDO;
use WeakMap;

/**
 * Holds what must not happen before the caller's work is saved, such as telling
 * people about a route (WHIT-2056). A transaction opened with
 * {@see self::transaction()} runs what {@see self::run()} was given once it has
 * committed, in order, and drops it when it rolls back. Outside one, or inside
 * a transaction somebody opened by hand, `run()` runs it at once.
 */
final class AfterCommit
{
    /** @var WeakMap<PDO, list<Closure>>|null what waits, by connection */
    private static ?WeakMap $waiting = null;

    /**
     * Runs the work in a transaction, or in the one already open.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function transaction(PDO $pdo, callable $work): mixed
    {
        if ($pdo->inTransaction()) {
            return $work();
        }
        $waiting = self::waiting();
        $pdo->beginTransaction();
        $waiting[$pdo] = [];
        try {
            $result = $work();
            $pdo->commit();
            $held = $waiting[$pdo];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            unset($waiting[$pdo]);
        }
        foreach ($held as $each) {
            $each();
        }

        return $result;
    }

    public static function run(PDO $pdo, Closure $what): void
    {
        $waiting = self::waiting();
        if (!isset($waiting[$pdo])) {
            $what();

            return;
        }
        $held = $waiting[$pdo];
        $held[] = $what;
        $waiting[$pdo] = $held;
    }

    /** @return WeakMap<PDO, list<Closure>> */
    private static function waiting(): WeakMap
    {
        return self::$waiting ??= new WeakMap();
    }
}
