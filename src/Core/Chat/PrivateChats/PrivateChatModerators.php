<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use Whity\Core\Chat\Lists\PrivateChatRule;

/**
 * Who handles what is reported anywhere in the workspace: its own staff who
 * hold `chat:moderate` (WHIT-1744, design section 51 §8). Never a private
 * person, whatever their role says.
 */
final class PrivateChatModerators
{
    /** So that when a report names one of them, another handles it. */
    public const NEEDED = 2;

    /** @param \Closure(int, int): bool $may (workspace, person) => whether they hold `chat:moderate` */
    public function __construct(private readonly PrivateChatRule $rule, private readonly \Closure $may)
    {
    }

    public function has(int $tenantId, int $profileId): bool
    {
        return $this->rule->isStaff($tenantId, $profileId) && ($this->may)($tenantId, $profileId);
    }

    /** Whether this many handle reports here. It counts for a connected app too, which may be what changes a role. */
    public function atLeast(int $tenantId, int $needed): bool
    {
        foreach ($this->rule->staffWhoeverAsks($tenantId) as $who) {
            if (($this->may)($tenantId, $who) && --$needed <= 0) {
                return true;
            }
        }

        return $needed <= 0;
    }

    /** @return list<int> */
    public function all(int $tenantId): array
    {
        return array_values(array_filter($this->rule->staff($tenantId), fn (int $who): bool => ($this->may)($tenantId, $who)));
    }
}
