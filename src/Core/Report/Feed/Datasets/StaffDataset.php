<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Staff`: the workspace's people by name, the dimension the other datasets'
 * `owner_id`, `staff_id` and `assignee_id` point at (WHIT-1554, design section
 * 43 §4.2, DF.10). The key is the person's profile id; the name is the only
 * thing about them in the feed: no email, phone, pay or anything personal.
 *
 * Gated on `users:read`, the permission of the people list. Members only:
 * customers are never staff.
 */
final class StaffDataset extends SqlFeedDataset
{
    private const CHANGED = 'CASE WHEN m.created_at > p.updated_at THEN m.created_at ELSE p.updated_at END';

    public function entitySet(): string
    {
        return 'Staff';
    }

    public function entityType(): string
    {
        return 'StaffMember';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::USERS_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Staff', 'ar' => 'الموظفون'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Person', 'الشخص', 'p.id'),
            FeedColumn::string('name', 'Name', 'الاسم'),
            FeedColumn::string('status', 'Status', 'الحالة', 'm.status', true),
            FeedColumn::branch('branch_id', 'Branch', 'الفرع', 'm.ou_id'),
            FeedColumn::dateTime('joined_at', 'Joined', 'وقت الانضمام'),
            FeedColumn::changed(self::CHANGED),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return "SELECT p.id AS __key, " . self::CHANGED . " AS __changed, p.id, p.display_name, m.status, m.ou_id, m.created_at
                  FROM memberships m
                  JOIN profiles p ON p.id = m.profile_id
                 WHERE m.tenant_id = :tenant_id AND m.kind = 'member'";
    }

    protected function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => self::text($row['display_name']),
            'status' => self::text($row['status']),
            'branch_id' => self::int($row['ou_id']),
            'joined_at' => self::timestamp($row['created_at']),
        ];
    }
}
