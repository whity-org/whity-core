<?php

declare(strict_types=1);

namespace Whity\Core\Inbox;

use Whity\Sdk\Inbox\InboxItem;

/**
 * A source that also holds things the person keeps, but that wait for somebody
 * else for now (WHIT-2355). The Inbox shows them in a group of their own and
 * counts them nowhere: `list()` and `count()` leave them out.
 */
interface WaitsForOthers
{
    /** @return list<InboxItem> the first to be due first */
    public function withOthers(int $tenantId, int $profileId, int $limit): array;
}
