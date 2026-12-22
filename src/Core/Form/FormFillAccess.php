<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;
use Whity\Api\MemberFormsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\RBAC\CorePermissions;

/**
 * Whether a signed-in person may fill in a form at all: they hold `forms:submit`, or
 * the form was opened to signed-in people and they are an active member. Asked by
 * the routes about their own unsent answers and their own version of a form, which
 * carry no permission of their own.
 */
final class FormFillAccess
{
    public function __construct(
        private readonly PDO $db,
        private readonly FormRepository $forms,
        private readonly RoleChecker $roles,
    ) {
    }

    /** @return array<string, mixed>|null The form, or null for every reason it isn't theirs to fill in. */
    public function form(int $tenantId, int $profileId, int $formId): ?array
    {
        $form = $this->forms->find($tenantId, $formId);
        if ($form === null || !FormStatus::acceptsSubmissions((string) ($form['status'] ?? ''))) {
            return null;
        }

        $mayFill = $this->mayFillAny($tenantId, $profileId)
            || (MemberFormsApiHandler::openToSignedIn($form) && $this->isActiveMember($tenantId, $profileId));

        return $mayFill ? $form : null;
    }

    public function mayFillAny(int $tenantId, int $profileId): bool
    {
        return $this->roles->hasPermissionForProfile($profileId, CorePermissions::FORMS_SUBMIT, $tenantId);
    }

    public function isActiveMember(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM memberships
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = :status
              LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':status' => 'active']);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }
}
