<?php

declare(strict_types=1);

namespace Whity\Core\Payments;

use Closure;
use Whity\Core\Money\Currency;
use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * Payments a person has to look at, in Waiting for you (WHIT-1518): one that
 * paid a different amount or came too late, a reservation about to run out (a
 * day before, design section 45 §7.2), and a refund nobody heard back about.
 * For whoever may act on them: `payments:write`.
 */
final class PaymentsInboxSource implements InboxSource
{
    public const KEY = 'payments';

    private const WHY = [
        'amount' => 'The customer paid a different amount than was asked for.',
        'currency' => 'The customer paid in another currency than was asked for.',
        'late' => 'It was paid too late to be used. Give it back, or agree on something else.',
        'hold' => 'The reserved money was let go before it was taken.',
        'refund' => 'A refund needs you to look at it.',
        'hold_ending' => 'The reserved money is let go within a day. Take it now, or release it.',
        'refund_pending' => 'The provider hasn\'t confirmed a refund.',
    ];

    /**
     * @param Closure(int, string, int): bool $hasPermission profile, permission, workspace
     */
    public function __construct(private readonly PaymentStore $store, private readonly Closure $hasPermission)
    {
    }

    public function label(): string
    {
        return 'Payments';
    }

    public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
    {
        return array_slice($this->items($tenantId, $profileId), $offset, $limit);
    }

    public function count(int $tenantId, int $profileId, bool $openOnly): int
    {
        return count($this->items($tenantId, $profileId));
    }

    /** @return list<InboxItem> */
    private function items(int $tenantId, int $profileId): array
    {
        if (!($this->hasPermission)($profileId, CorePermissions::PAYMENTS_WRITE, $tenantId)) {
            return [];
        }
        $items = [];
        foreach ($this->store->waiting($tenantId, gmdate('Y-m-d H:i:s', time() + 86400), gmdate('Y-m-d H:i:s', time() - 3600)) as $one) {
            $intent = $one['intent'];
            $amount = Currency::format($intent['amount_minor'], $intent['currency']);
            $items[] = new InboxItem(
                id: (string) $intent['id'],
                title: 'Payment of ' . $amount . ($one['customer'] !== '' ? ' from ' . $one['customer'] : ''),
                subtitle: self::WHY[$one['why']] ?? '',
                timestamp: $intent['updated_at'],
                status: 'waiting',
                resourceType: 'payment',
                resourceId: (string) $intent['id'],
                meta: [
                    'text' => 'payment_waiting',
                    'amount' => $amount,
                    'customer' => $one['customer'],
                    'reason' => $one['why'],
                    'url' => '/money/takings/' . $intent['id'],
                ],
            );
        }

        return $items;
    }
}
