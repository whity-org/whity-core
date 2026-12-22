<?php

declare(strict_types=1);

namespace Whity\Core\Inbox;

/**
 * An inbox source of core that most people never have anything in: it is listed
 * only for those it says (WHIT-1744). A source without this is listed for all.
 */
interface ShownToSome
{
    public function isShownTo(int $tenantId, int $profileId): bool;
}
