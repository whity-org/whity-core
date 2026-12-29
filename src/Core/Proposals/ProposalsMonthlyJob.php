<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Platform\InWorkspace;
use Whity\Sdk\JobInterface;

/**
 * Looks again, once a month, at what proposals are priced with (WHIT-1484,
 * design section 44 §7.3, §8, register PQ.13, PQ.14): the hourly rate from the
 * last six months, when it has moved more than 5% from the approved one, and
 * default hours that finished projects keep missing. Both only wait for a
 * person, in Waiting for you. Internal: the scheduler queues it on the fifth,
 * when last month's costs and hours have had time to come in.
 */
final class ProposalsMonthlyJob implements JobInterface
{
    public const NAME = 'core.proposals.monthly';
    private const MOVED_PERCENT = 5;

    /** @param \Closure(): array{0: InventoryDb, 1: Rates, 2: RateWorking, 3: Calibration} $services built on the first run */
    public function __construct(private readonly \Closure $services)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        return self::sweep(...($this->services)());
    }

    /** @return array{rates: int, hours: int} how many now wait for a person */
    public static function sweep(InventoryDb $db, Rates $rates, RateWorking $working, Calibration $calibration): array
    {
        $done = ['rates' => 0, 'hours' => 0];
        // Every workspace's catalogs with an approved rate; each is then worked out with its own tenant_id bound
        foreach ($db->all("SELECT r.tenant_id, r.catalog_id FROM prop_rates r JOIN prop_catalogs c ON c.tenant_id = r.tenant_id AND c.id = r.catalog_id WHERE r.status = 'approved' AND c.archived_at IS NULL AND c.rate_margin_bp IS NOT NULL ORDER BY r.id") as $r) {
            try {
                // In the catalog's own workspace, so its proposed rate is announced there.
                $done['rates'] += InWorkspace::run((int) $r['tenant_id'], static fn (): bool => self::rate($rates, $working, (int) $r['tenant_id'], (int) $r['catalog_id'])) ? 1 : 0;
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[proposals] the monthly rate could not be worked out', $e);
            }
        }
        // @tenant-guard-ignore: the monthly sweep looks for workspaces with accepted options; each is then read with its own tenant_id bound
        foreach ($db->all('SELECT DISTINCT tenant_id FROM time_codes WHERE proposal_item_id IS NOT NULL AND closed_at IS NOT NULL ORDER BY tenant_id') as $r) {
            try {
                $done['hours'] += $calibration->suggest((int) $r['tenant_id']);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[proposals] the monthly hour suggestions failed', $e);
            }
        }

        return $done;
    }

    private static function rate(Rates $rates, RateWorking $working, int $tenantId, int $catalogId): bool
    {
        $work = $working->work($tenantId, $catalogId);
        $current = $rates->current($tenantId, $catalogId);
        // Too few hours to trust, or nothing to work with: a person looks at it on the rate page.
        if ($current === null || $work['rate_minor'] === null || $work['few_hours']) {
            return false;
        }
        if (abs($work['rate_minor'] - $current['rate_minor']) * 100 <= self::MOVED_PERCENT * $current['rate_minor'] || $rates->lookedAt($tenantId, $catalogId, $work['period_to'])) {
            return false;
        }
        $rates->propose($tenantId, $catalogId, $work, '');

        return true;
    }
}
