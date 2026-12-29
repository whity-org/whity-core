<?php

declare(strict_types=1);

namespace Whity\Core\Delegation;

/**
 * Where a person's delegated permissions hold (WHIT-2181): beside
 * {@see \Whity\Auth\DelegatedPermissionResolver}, which says only that they do.
 */
interface DelegationReach
{
    /**
     * @param array<int, int> $effectiveRoleIds
     * @param array<int, int> $inScopeOuIds
     * @return array<string, list<int|null>> permission => the units it was delegated for, null for the whole workspace
     */
    public function delegatedReachForUser(int $userId, int $tenantId, array $effectiveRoleIds, array $inScopeOuIds): array;
}
