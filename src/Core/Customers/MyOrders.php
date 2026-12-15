<?php

declare(strict_types=1);

namespace Whity\Core\Customers;

use Whity\Core\CustomerArea\CustomerRecords;
use Whity\Core\Platform\InWorkspace;

/**
 * "My orders" across vendors (WHIT-1593, design section 45 §5.2, MK2): a
 * person's bookings and invoices from every workspace they are a customer of,
 * in one list. Orders of the marketplace (MK4) join it when they exist.
 *
 * Each workspace's records are read through {@see CustomerRecords}, in that
 * workspace and bound to the person's own contacts there: the same rows its
 * customer area shows, never more.
 */
final class MyOrders
{
    public function __construct(
        private readonly CustomerReach $reach,
        private readonly CustomerRecords $records,
    ) {
    }

    /**
     * @param 'upcoming'|'past' $when which bookings
     * @param ?int $platformId only the workspaces on this platform, one the person is a customer of
     * @return array{workspaces: list<array<string, mixed>>, bookings: list<array<string, mixed>>, invoices: list<array<string, mixed>>}
     */
    public function list(int $profileId, ?int $confinedTo, string $when, ?int $platformId, string $now): array
    {
        $workspaces = $this->reach->workspaces($profileId, $confinedTo);
        if ($platformId !== null) {
            if ($this->reach->platform($profileId, $confinedTo, $platformId) === null) {
                throw ConsentRejectedException::notFound();
            }
            $workspaces = array_values(array_filter($workspaces, static fn (array $ws): bool => $ws['platform_id'] === $platformId));
        }
        $bookings = [];
        $invoices = [];
        foreach ($workspaces as $ws) {
            $at = self::stamp($ws);
            InWorkspace::run($ws['id'], function () use ($ws, $at, $profileId, $when, $now, &$bookings, &$invoices): void {
                foreach ($this->records->bookings($ws['id'], $profileId, $when, $now) as $b) {
                    $bookings[] = ['workspace' => $at] + $b;
                }
                foreach ($this->records->bills($ws['id'], $profileId, 'invoice') as $bill) {
                    $invoices[] = ['workspace' => $at] + $bill;
                }
            });
        }
        usort($bookings, $when === 'upcoming'
            ? static fn (array $a, array $b): int => [$a['starts_at'], $a['workspace']['id'], $a['id']] <=> [$b['starts_at'], $b['workspace']['id'], $b['id']]
            : static fn (array $a, array $b): int => [$b['starts_at'], $b['workspace']['id'], $b['id']] <=> [$a['starts_at'], $a['workspace']['id'], $a['id']]);
        usort($invoices, static fn (array $a, array $b): int => [(string) $b['date'], $b['workspace']['id'], $b['id']] <=> [(string) $a['date'], $a['workspace']['id'], $a['id']]);

        return [
            'workspaces' => array_map(self::stamp(...), $workspaces),
            'bookings' => $bookings,
            'invoices' => $invoices,
        ];
    }

    /**
     * @param array{id: int, name: string, handle: string, area: bool, platform_id: ?int} $ws
     * @return array{id: int, name: string, handle: string, area: bool, platform_id: ?int}
     */
    private static function stamp(array $ws): array
    {
        return ['id' => $ws['id'], 'name' => $ws['name'], 'handle' => $ws['handle'], 'area' => $ws['area'], 'platform_id' => $ws['platform_id']];
    }
}
