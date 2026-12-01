<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;

/**
 * Open leads in search and ⌘K (WHIT-1458, design section 42 §5): the name,
 * the company, the email and the mobile. Converted and not-a-fit leads stay
 * out: the contact and the deal they became are found instead. With the
 * workspace's own-deals-only switch on, a person without `deals:manage`
 * finds only the leads they own, as on the Leads list.
 */
final class LeadsSearchSource implements SearchSource
{
    public function __construct(private readonly PDO $db)
    {
    }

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

    public function search(SearchContext $context, string $pattern, int $limit): array
    {
        $params = [
            ':tenant_id' => $context->tenantId, ':pattern' => $pattern, ':pattern_company' => $pattern,
            ':pattern_email' => $pattern, ':pattern_mobile' => $pattern,
        ];
        $own = '';
        if (!$context->can(CorePermissions::DEALS_MANAGE) && $this->ownDealsOnly($context->tenantId)) {
            $own = ' AND l.owner_profile_id = :viewer';
            $params[':viewer'] = $context->profileId;
        }
        $sql = "SELECT l.id, l.name, l.company_name, l.interest
                  FROM crm_leads l
                 WHERE l.tenant_id = :tenant_id AND l.archived_at IS NULL AND l.status IN ('new', 'contacted'){$own}
                   AND (LOWER(l.name) LIKE :pattern ESCAPE '\\' OR LOWER(l.company_name) LIKE :pattern_company ESCAPE '\\'
                        OR LOWER(l.email) LIKE :pattern_email ESCAPE '\\' OR l.mobile LIKE :pattern_mobile ESCAPE '\\')
                 ORDER BY l.created_at DESC, l.id DESC LIMIT :limit";

        return array_map(
            static fn (array $row): SearchHit => new SearchHit(
                'lead',
                (string) $row['id'],
                (string) $row['name'],
                (string) ($row['company_name'] !== '' ? $row['company_name'] : mb_substr((string) $row['interest'], 0, 80)),
                '/sales/leads/' . $row['id'],
            ),
            CoreSearchSources::fetch($this->db, $sql, $params, $limit),
        );
    }

    private function ownDealsOnly(int $tenantId): bool
    {
        $stmt = $this->db->prepare('SELECT value FROM tenant_settings WHERE tenant_id = :tenant_id AND setting_key = :key');
        $stmt->execute([':tenant_id' => $tenantId, ':key' => SettingsRegistry::CRM_OWN_DEALS_ONLY]);

        return $stmt->fetchColumn() === 'true';
    }
}
