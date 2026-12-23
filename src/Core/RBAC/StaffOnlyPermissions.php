<?php

declare(strict_types=1);

namespace Whity\Core\RBAC;

use PDO;
use Whity\Core\Response;

/**
 * What no private role may open (WHIT-1778): the permissions an administrator
 * gives on purpose ({@see RoleGrantGuard::GIVEN_ON_PURPOSE}). A private role is
 * for people who don't work here, so it never has one, itself or through the
 * role it builds on, whichever came first and whoever asks.
 */
final class StaffOnlyPermissions
{
    public const REASON = 'private_role';

    public function __construct(private readonly PDO $db)
    {
    }

    /** The answer when a change would let a private role have one. */
    public static function refusal(): Response
    {
        return Response::error(
            'A role that can read visit records can\'t be private, or the base of a private one: private roles are for people who don\'t work here.',
            409,
            ['code' => self::REASON]
        );
    }

    /** Whether the role has one: its own, approved for a plugin, or through the roles it builds on. */
    public function has(int $roleId): bool
    {
        $seen = [];
        for ($id = $roleId; $id !== null && !isset($seen[$id]); $id = $this->parent($id)) {
            $seen[$id] = true;
            if ($this->own($id) !== [] || $this->approved($id)) {
                return true;
            }
        }

        return false;
    }

    /** Whether the role, or one that builds on it, is private. */
    public function reachesPrivate(int $roleId): bool
    {
        // @tenant-guard-ignore: one role by its key; the caller has checked it is theirs, or it is being seeded
        $stmt = $this->db->prepare('SELECT private_set_by FROM roles WHERE id = :id');
        $stmt->execute([':id' => $roleId]);

        return is_string($stmt->fetchColumn()) || array_filter(array_column($this->heirs($roleId), 'private')) !== [];
    }

    /**
     * Whether a change would leave a private role with one. False when it
     * brings neither, so an old mistake never blocks a rename.
     *
     * @param bool           $private     Whether the role is marked private afterwards.
     * @param list<int>|null $permissions The role's own permission ids afterwards; null when they stay.
     */
    public function wouldReachPrivate(int $roleId, bool $private, ?array $permissions): bool
    {
        // @tenant-guard-ignore: one role by its key, which the caller has checked is theirs
        $stmt = $this->db->prepare('SELECT private_set_by FROM roles WHERE id = :id');
        $stmt->execute([':id' => $roleId]);
        $wasPrivate = is_string($stmt->fetchColumn());
        $before = $this->own($roleId);
        $after = $permissions === null ? $before : $this->among($permissions);
        if (!($private && !$wasPrivate) && array_diff($after, $before) === []) {
            return false;
        }
        $parent = $this->parent($roleId);

        return ($after !== [] || $this->approved($roleId) || ($parent !== null && $this->has($parent)))
            && ($private || array_filter(array_column($this->heirs($roleId), 'private')) !== []);
    }

    /**
     * Which of these permission ids are such.
     *
     * @param list<int> $permissionIds
     * @return list<int>
     */
    public function among(array $permissionIds): array
    {
        $names = RoleGrantGuard::GIVEN_ON_PURPOSE;
        $stmt = $this->db->prepare('SELECT id FROM permissions WHERE name IN (' . implode(', ', array_fill(0, count($names), '?')) . ')');
        $stmt->execute($names);

        return array_values(array_intersect($permissionIds, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * The roles that build on this one, at any depth. Only a plugin's own seed
     * sets what a role builds on, so they are in its workspace, or global.
     *
     * @return list<array{id: int, name: string, private: bool}>
     */
    public function heirs(int $roleId): array
    {
        // @tenant-guard-ignore: follows the links of one role the caller has checked, or that is being seeded
        $stmt = $this->db->prepare('SELECT id, name, private_set_by FROM roles WHERE parent_id = :id');
        $found = [];
        $next = [$roleId];
        while ($next !== []) {
            $stmt->execute([':id' => array_shift($next)]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) $row['id'];
                if ($id !== $roleId && !isset($found[$id])) {
                    $found[$id] = ['id' => $id, 'name' => (string) $row['name'], 'private' => $row['private_set_by'] !== null];
                    $next[] = $id;
                }
            }
        }

        return array_values($found);
    }

    /** @return list<int> */
    private function own(int $roleId): array
    {
        $stmt = $this->db->prepare('SELECT permission_id FROM role_permissions WHERE role_id = :id');
        $stmt->execute([':id' => $roleId]);

        return $this->among(array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    /** Approved for a plugin's role in some workspace ({@see \Whity\Core\Plugin\PluginCoreGrants}). */
    private function approved(int $roleId): bool
    {
        $names = RoleGrantGuard::GIVEN_ON_PURPOSE;
        // @tenant-guard-ignore: a role shared by all workspaces is refused if it is approved in any of them
        $stmt = $this->db->prepare('SELECT 1 FROM plugin_core_grants WHERE role_id = ? AND permission IN (' . implode(', ', array_fill(0, count($names), '?')) . ')');
        $stmt->execute([$roleId, ...$names]);

        return $stmt->fetchColumn() !== false;
    }

    private function parent(int $roleId): ?int
    {
        // @tenant-guard-ignore: follows the link of one role the caller has checked, or that is being seeded
        $stmt = $this->db->prepare('SELECT parent_id FROM roles WHERE id = :id');
        $stmt->execute([':id' => $roleId]);
        $parent = $stmt->fetchColumn();

        return is_numeric($parent) ? (int) $parent : null;
    }
}
