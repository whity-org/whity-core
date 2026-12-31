<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;

/**
 * Deals in search and ⌘K (WHIT-1451, design section 42 §10.3): the title,
 * the number and the company or contact's name. With the workspace's
 * own-deals-only switch on, a person without `deals:manage` finds only the
 * deals they own (CR.16), as everywhere else.
 */
final class DealsSearchSource extends RecordSource
{
    public function type(): string
    {
        return 'deal';
    }

    public function label(): array
    {
        return ['en' => 'Deals', 'ar' => 'الصفقات'];
    }

    public function permission(): string
    {
        return CorePermissions::DEALS_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        $where = 'd.tenant_id = :tenant_id AND d.archived_at IS NULL';
        $params = [':tenant_id' => $context->tenantId];
        if (!$context->can(CorePermissions::DEALS_MANAGE) && $this->ownDealsOnly($context->tenantId)) {
            $where .= ' AND (d.owner_profile_id = :viewer OR EXISTS (SELECT 1 FROM crm_activities va WHERE va.tenant_id = d.tenant_id
                AND va.deal_id = d.id AND va.assignee_profile_id = :viewer_assignee AND va.deleted_at IS NULL))';
            $params[':viewer'] = $context->profileId;
            $params[':viewer_assignee'] = $context->profileId;
        }

        $written = new SearchNotes('crm_activities', 'deal_id', 'n.deleted_at IS NULL');

        return new SearchableRecords(
            'deal',
            'crm_deals d
                  LEFT JOIN contacts c ON c.tenant_id = d.tenant_id AND c.id = d.contact_id
                  LEFT JOIN contacts co ON co.tenant_id = d.tenant_id AND co.id = d.company_id',
            'd.id',
            [
                'title'  => ['d.title', SearchableRecords::TITLE],
                'who'    => ['COALESCE(co.name, c.name)', SearchableRecords::SUBTITLE],
                'number' => ['d.number', SearchableRecords::SUBTITLE],
                'written' => [$written->all('d.id', 'd.tenant_id', $this->isPostgres()), SearchableRecords::INSIDE],
            ],
            $where,
            $params,
            static fn (array $row): SearchHit => new SearchHit(
                'deal',
                (string) $row['id'],
                (string) $row['title'],
                trim($row['number'] . (is_string($row['who']) && $row['who'] !== '' ? ' · ' . $row['who'] : '')),
                '/sales/deals/' . $row['id'],
            ),
            at: 'd.updated_at',
            states: ['open' => "d.status = 'open'", 'won' => "d.status = 'won'", 'lost' => "d.status = 'lost'"],
            links: ['who' => new SearchLink('contacts', 'name', 'id', ['d.contact_id', 'd.company_id'])],
            table: ['crm_deals', 'd'],
            notes: ['written' => $written],
        );
    }

    private function ownDealsOnly(int $tenantId): bool
    {
        $stmt = $this->db->prepare('SELECT value FROM tenant_settings WHERE tenant_id = :tenant_id AND setting_key = :key');
        $stmt->execute([':tenant_id' => $tenantId, ':key' => SettingsRegistry::CRM_OWN_DEALS_ONLY]);
        $value = $stmt->fetchColumn();

        return $value === 'true';
    }
}
