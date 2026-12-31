<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Closure;
use PDO;
use Whity\Database\QueryLimits;
use Whity\Database\WebPdo;

/**
 * Keeps one slow search from holding up the server for everybody else
 * (WHIT-2300): it gets so long and gives what it found by then, and it stops
 * when the person has typed on and nobody waits for its answer any more.
 */
final class SearchPace
{
    /** After this no further step begins. */
    public const TOTAL_MS = 2_000;

    /** PostgreSQL stops a single query after this. */
    public const QUERY_MS = 1_000;

    /** An ordinary search is over before it is worth asking. */
    private const ASK_AFTER_MS = 100;

    private readonly int $started;
    private bool $over = false;
    private bool $missed = false;

    /** @param (Closure(): bool)|null $dropped whether a newer search has taken this one's place */
    public function __construct(private readonly PDO $db, private readonly ?Closure $dropped = null, private readonly int $totalMs = self::TOTAL_MS)
    {
        $this->started = hrtime(true);
    }

    /**
     * @template T
     * @param callable(): T $search
     * @return T
     */
    public function during(callable $search): mixed
    {
        // Inside somebody's transaction the lower limit would stay for the rest of it.
        if (!$this->db instanceof WebPdo || $this->db->inTransaction()) {
            return $search();
        }
        $own = $this->db->limits;

        return $this->db->withLimits(new QueryLimits($own->queryMs === 0 ? self::QUERY_MS : min($own->queryMs, self::QUERY_MS), $own->lockMs), $search);
    }

    /** Whether there is time for another step, and somebody waiting for it. */
    public function goesOn(): bool
    {
        if ($this->over) {
            return false;
        }
        $ms = intdiv(hrtime(true) - $this->started, 1_000_000);
        $this->over = $ms >= $this->totalMs || ($ms >= self::ASK_AFTER_MS && $this->dropped !== null && ($this->dropped)());

        return !$this->over;
    }

    /** A step ended in an error. When it was the time limit, what is found isn't everything; the other steps still go on. */
    public function failed(): void
    {
        $this->missed = $this->missed || QueryLimits::stopped() !== null;
    }

    public function isCutShort(): bool
    {
        return $this->over || $this->missed;
    }
}
