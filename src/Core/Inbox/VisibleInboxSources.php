<?php

declare(strict_types=1);

namespace Whity\Core\Inbox;

use Throwable;
use Whity\Sdk\Inbox\InboxSource;

/**
 * The inbox sources one person has here: registered, not hidden with their page,
 * and shown to them (WHIT-1816).
 *
 * The list of sources, the merged list, and the waiting list with its counts all
 * ask this, so none of them can show or count an item another one leaves out.
 */
final class VisibleInboxSources
{
    /**
     * The page each core source's items open on (WHIT-1619). Hiding the page
     * takes its items out of the inbox; anything not named here always shows.
     */
    private const PAGE_OF_SOURCE = [
        'accounting_stock_cost' => 'money',
        'payments' => 'money',
        'crm' => 'sales',
        'proposals' => 'sales',
        'referrals' => 'sales',
        'platforms' => 'platform',
        'connections' => 'settings.connections',
        'webhooks' => 'settings.connections',
    ];

    public function __construct(
        private readonly InboxSourceRegistry $sources,
        /** @var (\Closure(): list<string>)|null The page ids hidden here (#2386). */
        private readonly ?\Closure $hiddenPages = null,
    ) {
    }

    /** @return array<string, InboxSource> by key, sorted */
    public function for(int $tenantId, int $profileId): array
    {
        $hidden = $this->hiddenPages === null ? [] : ($this->hiddenPages)();
        $visible = [];
        foreach ($this->sources->keys() as $key) {
            $source = $this->sources->get($key);
            if ($source === null || in_array(self::PAGE_OF_SOURCE[$key] ?? '', $hidden, true)) {
                continue;
            }
            if ($source instanceof ShownToSome && !self::isShown($key, $source, $tenantId, $profileId)) {
                continue;
            }
            $visible[$key] = $source;
        }

        return $visible;
    }

    /**
     * A source that can't say is kept: reading it then fails too, and the list
     * names it as unavailable instead of quietly leaving it out.
     */
    private static function isShown(string $key, ShownToSome $source, int $tenantId, int $profileId): bool
    {
        try {
            return $source->isShownTo($tenantId, $profileId);
        } catch (Throwable $e) {
            error_log("[VisibleInboxSources] inbox source {$key} failed: " . $e->getMessage());

            return true;
        }
    }
}
