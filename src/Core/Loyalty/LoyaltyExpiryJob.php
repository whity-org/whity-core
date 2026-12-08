<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\JobInterface;

/**
 * Writes the stamps and points that ran out (WHIT-1522), once an hour. Nobody
 * can use them meanwhile: every change and every answer leaves them out already.
 */
final class LoyaltyExpiryJob implements JobInterface
{
    public const NAME = 'core.loyalty.expiry';
    private const PAGE = 500;

    public function __construct(private readonly LoyaltyAccounts $accounts)
    {
    }

    public function handle(array $payload): array
    {
        $done = ['accounts' => 0, 'points' => 0, 'failed' => 0];
        do {
            $due = $this->accounts->due(self::PAGE);
            foreach ($due as $account) {
                try {
                    $done['points'] += $this->accounts->expire($account['tenant_id'], $account['id']);
                    $done['accounts']++;
                } catch (\Throwable $e) {
                    // One account's failure doesn't keep the others waiting.
                    ScrubbedErrorLog::failure('[loyalty] account ' . $account['id'] . ' could not expire', $e);
                    $done['failed']++;
                }
            }
            // One that failed would come back on the next page: the next hour tries again.
        } while (count($due) === self::PAGE && $done['failed'] === 0);

        return $done;
    }
}
