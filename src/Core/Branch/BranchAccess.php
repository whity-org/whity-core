<?php

declare(strict_types=1);

namespace Whity\Core\Branch;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Ou\OuSubtree;

/**
 * Which branches a person may read with a permission (WHIT-2181): the one
 * place money and stock ask.
 *
 * A permission from a membership's own role is held for the whole workspace;
 * one from a role assigned to a unit, or delegated for a unit, is held there
 * and in every unit below it ({@see RoleChecker::getPermissionReach()}).
 *
 * - Held for the whole workspace: everything, or exactly the branch asked for.
 * - Held for some units: those and the units below them. Another branch is
 *   refused, and no branch named means all of theirs.
 * - Held for units that together are every unit of the workspace (a role on
 *   the one unit at the top): the whole company, as above.
 * - Nobody, or not held: nothing.
 */
final class BranchAccess
{
    /**
     * @param \Closure(int, int, string): list<int|null> $reach profile, workspace, permission: the units it is held at, null for the whole workspace
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly \Closure $reach,
    ) {
    }

    public static function from(PDO $pdo, RoleChecker $roles): self
    {
        return new self($pdo, $roles->getPermissionReach(...));
    }

    /**
     * What the person reads when they ask for `$ouId`, or for no branch.
     *
     * @throws BranchRefusedException the branch is not one of theirs
     */
    public function scope(int $tenantId, ?int $profileId, string $permission, ?int $ouId = null): BranchScope
    {
        $units = $this->units($tenantId, $profileId, $permission);
        $branches = $units === null ? null : $this->covered($tenantId, $units);
        if ($units === null || $branches === null) {
            return BranchScope::branch($ouId);
        }
        if ($ouId === null) {
            return BranchScope::only($branches, null, count($units) === 1 ? $units[0] : null);
        }
        if (!isset($branches[$ouId])) {
            throw BranchRefusedException::branch();
        }

        return BranchScope::only([$ouId => $branches[$ouId]], $ouId, $ouId);
    }

    /** Whether the person reads the whole company with this permission. */
    public function seesAll(int $tenantId, ?int $profileId, string $permission): bool
    {
        $units = $this->units($tenantId, $profileId, $permission);

        return $units === null || $this->covered($tenantId, $units) === null;
    }

    /** Whether the person reads a branch, or the whole company with null. */
    public function reads(int $tenantId, ?int $profileId, string $permission, ?int $ouId): bool
    {
        if ($ouId === null) {
            return $this->seesAll($tenantId, $profileId, $permission);
        }
        try {
            $this->scope($tenantId, $profileId, $permission, $ouId);

            return true;
        } catch (BranchRefusedException) {
            return false;
        }
    }

    /**
     * For a page that has no meaning for part of the company, such as closing
     * the year.
     *
     * @throws BranchRefusedException
     */
    public function requireAll(int $tenantId, ?int $profileId, string $permission): void
    {
        if (!$this->seesAll($tenantId, $profileId, $permission)) {
            throw BranchRefusedException::wholeCompany();
        }
    }

    /** @return list<int>|null the units the permission is held at; null for the whole workspace */
    private function units(int $tenantId, ?int $profileId, string $permission): ?array
    {
        $reach = $profileId === null ? [] : ($this->reach)($profileId, $tenantId, $permission);

        return in_array(null, $reach, true) ? null : array_values(array_filter($reach, 'is_int'));
    }

    /**
     * @param list<int> $units
     * @return array<int, string>|null the units and every unit below them, by name; null when that is every unit there is
     */
    private function covered(int $tenantId, array $units): ?array
    {
        if ($units === []) {
            return [];
        }
        $covered = array_fill_keys(OuSubtree::descendantIds($this->pdo, $tenantId, $units), true);
        $stmt = $this->pdo->prepare('SELECT id, name FROM organizational_units WHERE tenant_id = :tenant_id ORDER BY name, id');
        $stmt->execute([':tenant_id' => $tenantId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            if (isset($covered[(int) $row['id']])) {
                $out[(int) $row['id']] = (string) $row['name'];
            }
        }

        return $out !== [] && count($out) === count($rows) ? null : $out;
    }
}
