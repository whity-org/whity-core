<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;

/**
 * Deals in search and ⌘K (WHIT-1451, design section 42 §10.3): the title,
 * the number and the company or contact's name. With the workspace's
 * own-deals-only switch on, a person without `deals:manage` finds only the
 * deals they own (CR.16), as everywhere else.
 */
final class DealsSearchSource implements SearchSource
{
    public function __construct(private readonly PDO $db)
    {
    }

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

    public function search(SearchContext $context, string $pattern, int $limit): array
    {
        $params = [':tenant_id' => $context->tenantId, ':pattern' => $pattern, ':pattern_number' => $pattern, ':pattern_contact' => $pattern];
        $own = '';
        if (!$context->can(CorePermissions::DEALS_MANAGE) && $this->ownDealsOnly($context->tenantId)) {
            $own = ' AND (d.owner_profile_id = :viewer OR EXISTS (SELECT 1 FROM crm_activities va WHERE va.tenant_id = d.tenant_id
                AND va.deal_id = d.id AND va.assignee_profile_id = :viewer_assignee AND va.deleted_at IS NULL))';
            $params[':viewer'] = $context->profileId;
            $params[':viewer_assignee'] = $context->profileId;
        }
        $sql = "SELECT d.id, d.title, d.number, COALESCE(co.name, c.name) AS who
                  FROM crm_deals d
                  LEFT JOIN contacts c ON c.tenant_id = d.tenant_id AND c.id = d.contact_id
                  LEFT JOIN contacts co ON co.tenant_id = d.tenant_id AND co.id = d.company_id
                 WHERE d.tenant_id = :tenant_id AND d.archived_at IS NULL{$own}
                   AND (LOWER(d.title) LIKE :pattern ESCAPE '\\' OR LOWER(d.number) LIKE :pattern_number ESCAPE '\\'
                        OR LOWER(COALESCE(co.name, c.name, '')) LIKE :pattern_contact ESCAPE '\\')
                 ORDER BY d.updated_at DESC, d.id DESC LIMIT :limit";

        return array_map(
            static fn (array $row): SearchHit => new SearchHit(
                'deal',
                (string) $row['id'],
                (string) $row['title'],
                trim($row['number'] . (is_string($row['who']) && $row['who'] !== '' ? ' · ' . $row['who'] : '')),
                '/sales/deals/' . $row['id'],
            ),
            CoreSearchSources::fetch($this->db, $sql, $params, $limit),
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
