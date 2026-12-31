<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\RBAC\CorePermissions;

/**
 * People with an active membership in the tenant, by name and primary email.
 * `users:read`, as `GET /api/users`.
 */
final class PeopleSearchSource extends RecordSource
{
    public function type(): string
    {
        return 'person';
    }

    public function label(): array
    {
        return ['en' => 'People', 'ar' => 'الأشخاص'];
    }

    public function permission(): string
    {
        return CorePermissions::USERS_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        return new SearchableRecords(
            'person',
            'memberships m
                  JOIN profiles p ON p.id = m.profile_id
                  LEFT JOIN profile_emails pe ON pe.profile_id = p.id AND pe.is_primary = true',
            'p.id',
            [
                'display_name' => ['p.display_name', SearchableRecords::TITLE],
                'email'        => ['COALESCE(m.contact_email, pe.email)', SearchableRecords::SUBTITLE],
            ],
            "m.tenant_id = :tenant_id AND m.is_primary AND m.status = 'active'" . PrivatePeople::leaveOut('m.profile_id', 'm.tenant_id'),
            [':tenant_id' => $context->tenantId],
            static function (array $row): SearchHit {
                $name  = trim((string) ($row['display_name'] ?? ''));
                $email = isset($row['email']) ? (string) $row['email'] : null;

                return new SearchHit(
                    'person',
                    (string) $row['id'],
                    $name !== '' ? $name : (string) $email,
                    $name !== '' ? $email : null,
                    '/admin/users/' . (int) $row['id'],
                );
            },
        );
    }
}
