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
 * somebody uses one, so there is one place more that only they can take. A
 * person waits with one computer and one phone at most, so nobody takes all
 * the places. However `REMOTE_WAITS` is set, one worker never waits.
 *
 * A place is a PostgreSQL advisory lock on the worker's own connection: shared
 * by all workers, and free again by itself when a worker ends. SQLite has one
 * process, so there is nothing to share.
 */
final class WaitingPlaces
{
    /** The computers that may wait at once, unless `REMOTE_WAITS` says otherwise. */
    public const COMPUTERS = 2;

    /** What the Caddyfile starts when `FRANKENPHP_WORKERS` is not set. */
    private const WORKERS = 8;

    private const PLACE = 0x57485257; // 'WHRW'
    private const PERSONS_COMPUTER = self::PLACE + 1;
    private const PERSONS_PHONE = self::PLACE + 2;

    /** @param int $computers places for computers; below 0, phones have none either */
    public function __construct(private readonly PDO $db, private readonly int $computers = self::COMPUTERS)
    {
    }

    /** @param array<string, mixed> $env */
    public static function fromEnv(PDO $db, array $env): self
    {
        $number = static function (string $name, int $unset) use ($env): int {
            $set = $env[$name] ?? getenv($name);

            return is_numeric($set) ? max(0, (int) $set) : $unset;
        };
        // One worker for the phone's own place, and one that never waits.
        $most = $number('FRANKENPHP_WORKERS', self::WORKERS) - 2;

        return new self($db, min($number('REMOTE_WAITS', self::COMPUTERS), $most));
    }

    /**
     * @return (\Closure(): void)|null gives the place back; null when all are taken
     * @phpstan-impure
     */
    public function take(RemoteCaller $caller): ?\Closure
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return static function (): void {
            };
        }
        $person = $caller->isDesktop() ? self::PERSONS_COMPUTER : self::PERSONS_PHONE;
        if (!$this->ask('pg_try_advisory_lock', $person, $caller->profileId)) {
            return null;
        }
        $places = $this->computers + ($caller->isDesktop() ? 0 : 1);
        for ($place = 1; $place <= $places; $place++) {
            if ($this->ask('pg_try_advisory_lock', self::PLACE, $place)) {
                return function () use ($place, $person, $caller): void {
                    $this->ask('pg_advisory_unlock', self::PLACE, $place);
                    $this->ask('pg_advisory_unlock', $person, $caller->profileId);
                };
            }
        }
        $this->ask('pg_advisory_unlock', $person, $caller->profileId);

        return null;
    }

    /** @param 'pg_try_advisory_lock'|'pg_advisory_unlock' $function */
    private function ask(string $function, int $lock, int $of): bool
    {
        $stmt = $this->db->prepare("SELECT {$function}(:lock, :of)");
        $stmt->bindValue(':lock', $lock, PDO::PARAM_INT);
        $stmt->bindValue(':of', $of, PDO::PARAM_INT);
        $stmt->execute();

        return DbBool::of($stmt->fetchColumn());
    }
}
