<?php

declare(strict_types=1);

namespace Whity\Core\Realtime;

use Closure;
use PDO;
use Whity\Core\Hooks\HookManager;

/**
 * Whoever may not come in any more stops hearing live updates now, not when
 * their line's token runs out (WHIT-2091): suspended, removed, gone by their
 * own choice, or their whole account switched off.
 *
 * Losing one of several roles closes the line as well. The browser opens a new
 * one, with what they may still hear.
 */
final class AccessEnded
{
    /** @param Closure(): PDO $db */
    public function __construct(private readonly RealtimeHub $hub, private readonly Closure $db)
    {
    }

    public function subscribe(HookManager $hooks): void
    {
        foreach (['user.suspended' => 'id', 'user.deleted' => 'id', 'user.membership.removed' => 'profile_id'] as $event => $whose) {
            $hooks->listen($event, fn (array $who) => $this->hub->endLine((int) ($who['tenant_id'] ?? 0), (int) ($who[$whose] ?? 0)));
        }
        $hooks->listen('user.updated', function (array $who): void {
            if (($who['account_status'] ?? null) === 'inactive') {
                $this->everywhere((int) ($who['id'] ?? 0));
            }
        });
    }

    private function everywhere(int $profileId): void
    {
        // @tenant-guard-ignore: the account itself was switched off, so its lines close in every workspace it is in; only ids are read.
        $in = ($this->db)()->prepare('SELECT DISTINCT tenant_id FROM memberships WHERE profile_id = :p');
        $in->execute([':p' => $profileId]);
        foreach ($in->fetchAll(PDO::FETCH_COLUMN) as $tenantId) {
            $this->hub->endLine((int) $tenantId, $profileId);
        }
    }
}
