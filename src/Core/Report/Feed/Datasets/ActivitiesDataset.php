<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\FeedDeletions;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Activities`: one row per CRM activity, a note, call, email, meeting or task
 * on a deal, contact or lead (WHIT-1554, design section 43 §4.2).
 *
 * Gated on `deals:read`, the permission of the timeline. With
 * `crm.own_deals_only` on, someone without `deals:manage` reads the activities
 * of the deals they see, and those assigned to them or written by them. The
 * body is not in the feed, only the subject. A deleted activity leaves the
 * dataset and is answered as deleted for 90 days ({@see FeedDeletions}).
 */
final class ActivitiesDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Activities';
    }

    public function entityType(): string
    {
        return 'Activity';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::DEALS_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Activities', 'ar' => 'الأنشطة'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Activity', 'النشاط', 'a.id'),
            FeedColumn::string('kind', 'Kind', 'النوع', 'a.kind', true),
            FeedColumn::string('subject', 'Subject', 'الموضوع'),
            FeedColumn::int('deal_id', 'Deal', 'الصفقة', 'a.deal_id', true),
            FeedColumn::int('contact_id', 'Contact', 'جهة الاتصال', 'a.contact_id', true),
            FeedColumn::int('lead_id', 'Lead', 'العميل المحتمل', 'a.lead_id', true),
            FeedColumn::string('outcome', 'Outcome', 'النتيجة', 'a.outcome', true),
            FeedColumn::string('direction', 'Direction (in or out)', 'الاتجاه (وارد أو صادر)', 'a.direction', true),
            FeedColumn::int('duration_minutes', 'Minutes', 'الدقائق'),
            FeedColumn::dateTime('occurred_at', 'Happened', 'وقت الحدوث', 'a.occurred_at', true),
            FeedColumn::dateTime('due_at', 'Due', 'موعد الاستحقاق', 'a.due_at', true),
            FeedColumn::dateTime('done_at', 'Done', 'وقت الإنجاز', 'a.done_at', true),
            FeedColumn::int('assignee_id', 'Assigned to', 'المكلّف', 'a.assignee_profile_id', true),
            FeedColumn::string('assignee_name', 'Assigned to (name)', 'المكلّف (الاسم)'),
            FeedColumn::int('created_by_id', 'Written by', 'كتبه', 'a.created_by_profile_id', true),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء', 'a.created_at', true),
            FeedColumn::changed('a.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT a.id AS __key, a.updated_at AS __changed, a.id, a.kind, a.subject, a.deal_id, a.contact_id, a.lead_id,
                       a.outcome, a.direction, a.duration_minutes, a.occurred_at, a.due_at, a.done_at,
                       a.assignee_profile_id, p.display_name AS assignee_name, a.created_by_profile_id, a.created_at
                  FROM crm_activities a
                  LEFT JOIN crm_deals d ON d.id = a.deal_id AND d.tenant_id = a.tenant_id
                  LEFT JOIN profiles p ON p.id = a.assignee_profile_id
                 WHERE a.tenant_id = :tenant_id AND a.deleted_at IS NULL';
    }

    protected function visibility(int $tenantId, int $callerId, callable $hasPermission): array
    {
        $viewer = CrmVisibility::viewer($this->pdo, $tenantId, $callerId, $hasPermission);
        if ($viewer->seesAll) {
            return ['', []];
        }
        [$deal, $params] = $viewer->where('d');

        return [
            ' AND (a.assignee_profile_id = :viewer_mine_a OR a.created_by_profile_id = :viewer_mine_b OR (d.id IS NOT NULL' . $deal . '))',
            $params + [':viewer_mine_a' => $callerId, ':viewer_mine_b' => $callerId],
        ];
    }

    protected function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'kind' => self::text($row['kind']),
            'subject' => self::text($row['subject']),
            'deal_id' => self::int($row['deal_id']),
            'contact_id' => self::int($row['contact_id']),
            'lead_id' => self::int($row['lead_id']),
            'outcome' => self::text($row['outcome']),
            'direction' => self::text($row['direction']),
            'duration_minutes' => self::int($row['duration_minutes']),
            'occurred_at' => self::timestamp($row['occurred_at']),
            'due_at' => self::timestamp($row['due_at']),
            'done_at' => self::timestamp($row['done_at']),
            'assignee_id' => self::int($row['assignee_profile_id']),
            'assignee_name' => self::text($row['assignee_name']),
            'created_by_id' => self::int($row['created_by_profile_id']),
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
