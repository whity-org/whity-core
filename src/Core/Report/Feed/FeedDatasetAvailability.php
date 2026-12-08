<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

/**
 * A feed dataset that exists in some workspaces only: a plugin's, while the
 * plugin is on there (WHIT-1554). One that is off is not in the service
 * document or `$metadata`, and answers 404 like one that does not exist.
 */
interface FeedDatasetAvailability
{
    public function availableIn(int $tenantId): bool;
}
