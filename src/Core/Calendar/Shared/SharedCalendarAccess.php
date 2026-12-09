<?php

declare(strict_types=1);

namespace Whity\Core\Calendar\Shared;

/**
 * What one person sees of the shared calendars and may post to (WHIT-1565,
 * design section 49 §3 and §6, SH.3 and SH.4). Worked out once per request.
 *
 * - The workspace calendar (`null`) is seen by everyone who may read the
 *   calendar.
 * - A unit's calendar is seen by the people in it or in a unit below it, and
 *   by the people whose reach includes it: the units in their reach and every
 *   unit above them. Reach is {@see \Whity\Core\Ou\OuReachResolver}'s: their
 *   active memberships' units and the units a role is granted to them at,
 *   each with everything beneath.
 * - `calendar:shared_manage` sees and posts everywhere.
 * - `calendar:unit_post` posts to the units in the person's reach.
 */
final class SharedCalendarAccess
{
    /**
     * @param array<int, true>      $sees
     * @param array<int, true>|null $posts null: every unit
     */
    private function __construct(
        public readonly bool $managesAll,
        private readonly array $sees,
        private readonly ?array $posts,
        public readonly bool $postsToWorkspace,
    ) {
    }

    /** @param list<int> $reach the units in the person's reach */
    public static function of(UnitTree $tree, array $reach, bool $managesAll, bool $unitPost): self
    {
        if ($managesAll) {
            return new self(true, array_fill_keys($tree->all(), true), null, true);
        }
        $inReach = array_values(array_filter($reach, $tree->has(...)));

        return new self(
            false,
            array_fill_keys($tree->withAncestors($inReach), true),
            $unitPost ? array_fill_keys($inReach, true) : [],
            false,
        );
    }

    /** Whether the calendar of this unit (null: the workspace's) is seen. */
    public function sees(?int $ouId): bool
    {
        return $ouId === null || $this->managesAll || isset($this->sees[$ouId]);
    }

    /** Whether the person may post to the calendar of this unit (null: the workspace's). */
    public function mayPost(?int $ouId): bool
    {
        if ($ouId === null) {
            return $this->postsToWorkspace;
        }

        return $this->posts === null ? isset($this->sees[$ouId]) : isset($this->posts[$ouId]);
    }

    /** Whether the person may post anywhere at all. */
    public function postsAnywhere(): bool
    {
        return $this->postsToWorkspace || $this->posts === null || $this->posts !== [];
    }

    /** @return list<int> the units whose calendars are seen */
    public function seenUnits(): array
    {
        return array_keys($this->sees);
    }
}
