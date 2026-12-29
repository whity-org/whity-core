<?php

declare(strict_types=1);

namespace Whity\Core\Assistant;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Goals\Kpis;
use Whity\Core\Goals\KpiView;
use Whity\Core\Goals\KpiViewer;
use Whity\Core\Inbox\InboxSourceRegistry;
use Whity\Core\Messaging\MessagesInboxSource;
use Whity\Core\RBAC\CorePermissions;

/**
 * Core's areas of the morning briefing ({@see Briefing}), each read from the
 * service that already owns the data, as the person: an area they may not
 * read answers null and is left out.
 *
 * Kept to counts and the one telling fact per line. Amounts are not sent: the
 * briefing may be summed up on a lock screen later, and the app opens the
 * record for the numbers.
 */
final class BriefingAreas
{
    /** How many rows a line carries, for the app to name a few. */
    private const ITEMS = 3;

    /**
     * @param Closure(int, int, string): bool                 $may        tenant, profile, permission
     * @param Closure(int): DateTimeZone                      $zone       the workspace's time zone
     * @param Closure(int, int): ?KpiViewer                   $kpiViewer  tenant, profile
     * @param Closure(): DateTimeImmutable|null               $clock
     * @return array<string, Closure(int, int): ?array<string, mixed>>
     */
    public static function core(
        Closure $may,
        Closure $zone,
        AgentProposalRepository $proposals,
        InboxSourceRegistry $inbox,
        ?Invoices $invoices,
        ?BookingRepository $bookings,
        ?Kpis $kpis,
        ?Closure $kpiViewer,
        ?Closure $clock = null,
        ?BranchAccess $branches = null,
    ): array {
        $now = static fn (): DateTimeImmutable => $clock !== null ? $clock() : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return array_filter([
            Briefing::APPROVALS => static function (int $tenantId, int $profileId) use ($proposals): array {
                $oldest = $proposals->oldestWaiting($tenantId, $profileId, 1);

                return [
                    'count' => $proposals->countWaiting($tenantId, $profileId),
                    'oldest_at' => isset($oldest[0]['created_at']) ? self::utc((string) $oldest[0]['created_at']) : null,
                ];
            },

            Briefing::WAITING => static function (int $tenantId, int $profileId) use ($inbox): array {
                $count = 0;
                foreach ($inbox->keys() as $key) {
                    if ($key === MessagesInboxSource::KEY) {
                        continue; // its own line: customers waiting
                    }
                    $source = $inbox->get($key);
                    if ($source !== null) {
                        $count += $source->count($tenantId, $profileId, true);
                    }
                }

                return ['count' => $count];
            },

            Briefing::OVERDUE_INVOICES => $invoices === null ? null : static function (int $tenantId, int $profileId) use ($may, $invoices, $now, $branches): ?array {
                if (!$may($tenantId, $profileId, CorePermissions::INVOICES_READ)) {
                    return null;
                }
                $rows = $invoices->list($tenantId, ['side' => 'sale', 'status' => 'overdue'], 200, 0, $branches?->scope($tenantId, $profileId, CorePermissions::INVOICES_READ));
                $today = $now()->format('Y-m-d');
                $oldest = 0;
                foreach ($rows as $row) {
                    if (is_string($row['due_date'] ?? null)) {
                        $oldest = max($oldest, Briefing::daysSince($row['due_date'], $today));
                    }
                }
                usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['due_date'], (string) $b['due_date']));

                return [
                    'count' => count($rows),
                    'oldest_days' => $oldest,
                    'items' => array_map(static fn (array $r): array => [
                        'id' => $r['id'],
                        'number' => $r['number'],
                        'customer' => $r['contact_name'],
                        'days' => is_string($r['due_date'] ?? null) ? Briefing::daysSince($r['due_date'], $today) : null,
                    ], array_slice($rows, 0, self::ITEMS)),
                ];
            },

            Briefing::APPOINTMENTS_TODAY => $bookings === null ? null : static function (int $tenantId, int $profileId) use ($may, $bookings, $zone, $now): ?array {
                if (!$may($tenantId, $profileId, CorePermissions::CALENDAR_READ)) {
                    return null;
                }
                $tz = $zone($tenantId);
                $start = $now()->setTimezone($tz)->setTime(0, 0);
                $rows = $bookings->list($tenantId, [], $start, $start->modify('+1 day'), BookingRepository::LIVE);
                $first = null;
                $unconfirmed = 0;
                foreach ($rows as $row) {
                    $at = self::utc((string) ($row['starts_at'] ?? ''));
                    if ($at !== null && ($first === null || $at < $first)) {
                        $first = $at;
                    }
                    if (($row['status'] ?? null) !== BookingRepository::STATUS_CONFIRMED) {
                        $unconfirmed++;
                    }
                }

                return ['count' => count($rows), 'first_at' => $first, 'unconfirmed' => $unconfirmed];
            },

            Briefing::CUSTOMERS_WAITING => static function (int $tenantId, int $profileId) use ($inbox): ?array {
                $source = $inbox->get(MessagesInboxSource::KEY);
                if ($source === null) {
                    return null;
                }

                return ['count' => $source->count($tenantId, $profileId, true)];
            },

            Briefing::GOALS_OFF_TRACK => $kpis === null || $kpiViewer === null ? null : static function (int $tenantId, int $profileId) use ($kpis, $kpiViewer): ?array {
                $viewer = $kpiViewer($tenantId, $profileId);
                if ($viewer === null || !$viewer->may(CorePermissions::GOALS_READ)) {
                    return null;
                }
                $missed = array_values(array_filter(
                    $kpis->list($tenantId, $viewer),
                    static fn (array $k): bool => ($k['verdict'] ?? null) === KpiView::MISSED,
                ));

                return [
                    'count' => count($missed),
                    'items' => array_map(static fn (array $k): array => ['id' => $k['id'], 'names' => $k['names'] ?? null], array_slice($missed, 0, self::ITEMS)),
                ];
            },
        ], static fn (?Closure $area): bool => $area !== null);
    }

    /** A stored time as ISO 8601 UTC, or null. */
    private static function utc(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Exception) {
            return null;
        }
    }
}
