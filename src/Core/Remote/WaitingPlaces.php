<?php

declare(strict_types=1);

namespace Whity\Core\Remote;

use PDO;
use Whity\Core\Db\DbBool;

/**
 * How many callers of GET /remote/frames may wait for a frame at once
 * (WHIT-2079). Each one that waits holds a server worker, and an installation
 * has only a few, so the waiting ones must never be all of them.
 *
 * Computers wait all day and share `$computers` places. Phones wait while
 * somebody uses one, so there is one place more that only they can take.
 *
 * A place is a PostgreSQL advisory lock on the worker's own connection: shared
 * by all workers, and free again by itself when a worker ends. SQLite has one
 * process, so there is nothing to share.
 */
final class WaitingPlaces
{
    /** The computers that may wait at once, unless `REMOTE_WAITS` says otherwise. */
    public const COMPUTERS = 2;

    private const LOCK = 0x57485257; // 'WHRW'

    public function __construct(private readonly PDO $db, private readonly int $computers = self::COMPUTERS)
    {
    }

    /** @param array<string, mixed> $env */
    public static function fromEnv(PDO $db, array $env): self
    {
        $set = $env['REMOTE_WAITS'] ?? getenv('REMOTE_WAITS');

        return new self($db, is_numeric($set) ? max(0, (int) $set) : self::COMPUTERS);
    }

    /** @return (\Closure(): void)|null gives the place back; null when all are taken */
    public function take(RemoteCaller $caller): ?\Closure
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return static function (): void {
            };
        }
        $places = $this->computers + ($caller->isDesktop() ? 0 : 1);
        for ($place = 1; $place <= $places; $place++) {
            if ($this->ask('pg_try_advisory_lock', $place)) {
                return function () use ($place): void {
                    $this->ask('pg_advisory_unlock', $place);
                };
            }
        }

        return null;
    }

    /** @param 'pg_try_advisory_lock'|'pg_advisory_unlock' $function */
    private function ask(string $function, int $place): bool
    {
        $stmt = $this->db->prepare("SELECT {$function}(:lock, :place)");
        $stmt->bindValue(':lock', self::LOCK, PDO::PARAM_INT);
        $stmt->bindValue(':place', $place, PDO::PARAM_INT);
        $stmt->execute();

        return DbBool::of($stmt->fetchColumn());
    }
}
