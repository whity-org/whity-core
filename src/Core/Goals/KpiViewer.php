<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Core\RBAC\CorePermissions;

/**
 * Who is looking at the KPIs (WHIT-1511): their permissions as they are for
 * this call (an agent's and an API key's are narrower than the person's) and
 * the branches they reach.
 */
final class KpiViewer
{
    /**
     * @param \Closure(string): bool $may     whether they hold a permission
     * @param \Closure(int): bool    $reaches whether they reach a branch
     * @param bool $system another system, with an API key
     * @param (\Closure(string, ?int): bool)|null $reads whether they read a branch's numbers with a permission, or the
     *     whole company's for null; without it the permission alone decides
     */
    public function __construct(
        public readonly int $profileId,
        private readonly \Closure $may,
        private readonly \Closure $reaches,
        public readonly bool $system = false,
        private readonly ?\Closure $reads = null,
    ) {
    }

    public function may(string $permission): bool
    {
        return ($this->may)($permission);
    }

    /** Whether they may see the number a permission guards for a unit, or for the whole company with null. */
    public function reads(string $permission, ?int $ouId): bool
    {
        return $this->may($permission) && ($this->reads === null || ($this->reads)($permission, $ouId));
    }

    public function manages(): bool
    {
        return $this->may(CorePermissions::GOALS_MANAGE);
    }

    public function reaches(int $ouId): bool
    {
        return $this->manages() || ($this->reaches)($ouId);
    }
}
