<?php

declare(strict_types=1);

namespace Whity\Core\Workspace\Templates;

use PDO;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;

/**
 * Whoever was invited in the guided setup as someone who serves customers can
 * be booked from the moment they join: on the calendar, with the hours and the
 * services of the person who set the workspace up. They, or whoever manages
 * the calendar, change both there.
 *
 * Listens to `user.membership.added`, which fires after the membership is
 * committed. The role is the one the setup remembered on its template run, so
 * nothing else that joins is touched.
 */
final class ServiceStaff
{
    /** The remembered role's key among what a template run made. */
    public const ROLE_KEY = 'serves-customers';

    public function __construct(
        private readonly PDO $db,
        private readonly HookManager $hooks,
    ) {
    }

    public function register(): void
    {
        $this->hooks->listen(Events::USER_MEMBERSHIP_ADDED, [$this, 'onMembershipAdded']);
    }

    /** Remember the role on the template's run. */
    public function remember(int $tenantId, string $templateKey, int $roleId): void
    {
        $runs = new TemplateRuns($this->db);
        $run = $runs->find($tenantId, $templateKey);
        if ($run !== null) {
            $runs->record($tenantId, $run['id'], 'role', self::ROLE_KEY, (string) $roleId, false);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function onMembershipAdded(array $payload): array
    {
        $int = static fn (string $key): int => is_int($payload[$key] ?? null) ? $payload[$key] : 0;
        try {
            $this->start($int('tenant_id'), $int('profile_id'), $int('role_id'));
        } catch (\Throwable $e) {
            // They joined all the same: the calendar can still be set by hand.
            ScrubbedErrorLog::failure('[workspace-templates] could not put someone who joined on the calendar', $e);
        }

        return $payload;
    }

    private function start(int $tenantId, int $profileId, int $roleId): void
    {
        if ($tenantId <= 0 || $profileId <= 0 || $roleId <= 0) {
            return;
        }
        $stmt = $this->db->prepare(
            "SELECT r.applied_by_profile_id FROM workspace_template_items i
               JOIN workspace_template_runs r ON r.id = i.run_id AND r.tenant_id = i.tenant_id
              WHERE i.tenant_id = ? AND i.kind = 'role' AND i.item_key = ? AND i.ref_id = ? AND i.removed_at IS NULL
              ORDER BY r.id DESC LIMIT 1"
        );
        $stmt->execute([$tenantId, self::ROLE_KEY, (string) $roleId]);
        $like = $stmt->fetchColumn();
        $like = is_numeric($like) ? (int) $like : 0;
        if ($like === 0 || $like === $profileId) {
            return;
        }

        $calendar = new CalendarRepository($this->db);
        $calendar->updateStaff($tenantId, $profileId, true, null);
        if ($calendar->hours($tenantId, $profileId) === []) {
            $calendar->replaceHours($tenantId, $profileId, $calendar->hours($tenantId, $like));
        }
        $services = new ServiceRepository($this->db);
        foreach ($services->list($tenantId, true) as $service) {
            $people = is_array($service['staff_profile_ids'] ?? null) ? array_values(array_filter($service['staff_profile_ids'], 'is_int')) : [];
            if (in_array($like, $people, true) && !in_array($profileId, $people, true)) {
                $services->replaceStaff($tenantId, is_numeric($service['id'] ?? null) ? (int) $service['id'] : 0, [...$people, $profileId]);
            }
        }
    }
}
