<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;

/**
 * Open leads in search and ⌘K (WHIT-1458, design section 42 §5): the name,
 * the company, the email and the mobile. Converted and not-a-fit leads stay
 * out: the contact and the deal they became are found instead. With the
 * workspace's own-deals-only switch on, a person without `deals:manage`
 * finds only the leads they own, as on the Leads list.
 */
final class LeadsSearchSource extends RecordSource
{
    public function type(): string
    {
        return 'lead';
    }

    public function label(): array
    {
        return ['en' => 'Leads', 'ar' => 'العملاء المحتملون'];
    }

    public function permission(): string
    {
        return CorePermissions::LEADS_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        $where = "l.tenant_id = :tenant_id AND l.archived_at IS NULL AND l.status IN ('new', 'contacted')";
        $params = [':tenant_id' => $context->tenantId];
        if (!$context->can(CorePermissions::DEALS_MANAGE) && $this->ownDealsOnly($context->tenantId)) {
            $where .= ' AND l.owner_profile_id = :viewer';
            $params[':viewer'] = $context->profileId;
        }

        $written = new SearchNotes('crm_activities', 'lead_id', 'n.deleted_at IS NULL');

        return new SearchableRecords(
            'lead',
            'crm_leads l',
            'l.id',
            [
                'name'         => ['l.name', SearchableRecords::TITLE],
                'company_name' => ['l.company_name', SearchableRecords::SUBTITLE],
                'interest'     => ['l.interest', SearchableRecords::DETAIL],
                'email'        => ['l.email', SearchableRecords::DETAIL],
                'mobile'       => ['l.mobile', SearchableRecords::DETAIL],
                'written' => [$written->all('l.id', 'l.tenant_id', $this->isPostgres()), SearchableRecords::INSIDE],
            ],
            $where,
            $params,
            static fn (array $row): SearchHit => new SearchHit(
                'lead',
                (string) $row['id'],
                (string) $row['name'],
                (string) ($row['company_name'] !== '' ? $row['company_name'] : mb_substr((string) $row['interest'], 0, 80)),
                '/sales/leads/' . $row['id'],
            ),
            at: 'l.created_at',
            states: ['open' => 'l.id IS NOT NULL'],
            table: ['crm_leads', 'l'],
            notes: ['written' => $written],
        );
    }

    private function ownDealsOnly(int $tenantId): bool
    {
        $stmt = $this->db->prepare('SELECT value FROM tenant_settings WHERE tenant_id = :tenant_id AND setting_key = :key');
        $stmt->execute([':tenant_id' => $tenantId, ':key' => SettingsRegistry::CRM_OWN_DEALS_ONLY]);

        return $stmt->fetchColumn() === 'true';
    }
}
