<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use PDO;
use Whity\Core\Identity\MemberStanding;
use Whity\Core\Tenant\WorkspaceLifecycle;

/**
 * Whether anything may still go for a person in a workspace, read when it is about
 * to (WHIT-2154): the workspace is open, and they still belong to it. What they may
 * do beyond that is their permissions', read right after.
 */
final class HeldStanding
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** Why not, as {@see HeldBack}, or null. */
    public function of(int $tenantId, int $profileId): ?string
    {
        if (!(new WorkspaceLifecycle($this->db))->isOpen($tenantId)) {
            return HeldBack::WORKSPACE_CLOSED;
        }

        return MemberStanding::mayAct($this->db, $tenantId, $profileId) ? null : HeldBack::PERSON_OUT;
    }
}
