<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use Whity\Core\i18n\NumberForms;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\JobInterface;

/**
 * Tells a deal's owner, once, when the deal goes quiet (WHIT-1459, design
 * section 42 §10.3): open, and nothing has happened for longer than its
 * stage allows (as the deal page counts it). Any activity or stage change
 * after the notice starts the count again, and the next quiet spell is told
 * again. Internal: the scheduler queues it once a day, in every workspace.
 */
final class DealsQuietJob implements JobInterface
{
    public const NAME = 'core.crm.deals_quiet';

    /** At most this many notices in one run; the next day takes the rest. */
    private const LIMIT = 5000;

    /**
     * @param \Closure(): array{0: InventoryDb, 1: PipelineReports} $services built on the first run
     * @param \Closure(int, int, string, array{subject: string, subjectAr: string, body: string, bodyAr: string, url: string}): void $notify tenant, profile, kind, message
     */
    public function __construct(
        private readonly \Closure $services,
        private readonly \Closure $notify,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        [$db, $reports] = ($this->services)();

        return ['told' => self::sweep($db, $reports, $this->notify)];
    }

    /**
     * @param \Closure(int, int, string, array{subject: string, subjectAr: string, body: string, bodyAr: string, url: string}): void $notify
     */
    public static function sweep(InventoryDb $db, PipelineReports $reports, \Closure $notify, ?\DateTimeImmutable $now = null): int
    {
        $at = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        // @tenant-guard-ignore: the daily sweep looks for workspaces with open deals; each is then read and changed with its own tenant_id bound
        $tenants = $db->all("SELECT DISTINCT tenant_id FROM crm_deals WHERE status = 'open' AND archived_at IS NULL AND owner_profile_id IS NOT NULL");
        $told = 0;
        foreach ($tenants as $t) {
            $tenantId = (int) $t['tenant_id'];
            foreach ($reports->quietDeals($tenantId) as $deal) {
                if ($told >= self::LIMIT) {
                    return $told;
                }
                // Told already for this quiet spell: it started before the notice.
                if ($deal['owner_profile_id'] === null || ($deal['quiet_told_at'] !== null && $deal['quiet_told_at'] >= $deal['quiet_since'])) {
                    continue;
                }
                try {
                    $notify($tenantId, $deal['owner_profile_id'], 'crm.deal_quiet', [
                        'subject' => 'Gone quiet: ' . $deal['title'],
                        'subjectAr' => 'صفقة هادئة: ' . $deal['title'],
                        'body' => 'Nothing has happened for ' . $deal['quiet_days'] . ' days. Plan a next step, or mark it won or lost.',
                        'bodyAr' => NumberForms::fill('لم يحدث شيء منذ {days: one يوم واحد | two يومين | few # أيام | many # يومًا | other # يوم}. خطّط لخطوة تالية، أو سجّلها كصفقة تمت أو خسرت.', ['days' => $deal['quiet_days']], 'ar'),
                        'url' => '/sales/deals/' . $deal['id'],
                    ]);
                } catch (\Throwable $e) {
                    ScrubbedErrorLog::failure('[crm] going-quiet notice failed', $e);
                    continue;
                }
                $db->run(
                    'UPDATE crm_deals SET quiet_told_at = :at WHERE tenant_id = :tenant_id AND id = :id',
                    [':at' => $at, ':tenant_id' => $tenantId, ':id' => $deal['id']]
                );
                $told++;
            }
        }

        return $told;
    }
}
