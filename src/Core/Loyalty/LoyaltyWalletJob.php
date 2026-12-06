<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\JobInterface;
use Whity\Sdk\Loyalty\WalletPassException;

/**
 * Shows on the cards in customers' wallets what they have now (WHIT-1525).
 * Queued by {@see LoyaltyWallets}; tried again when a wallet didn't answer.
 */
final class LoyaltyWalletJob implements JobInterface
{
    public const NAME = 'core.loyalty.wallet';

    public function __construct(private readonly LoyaltyWallets $wallets)
    {
    }

    public function handle(array $payload): array
    {
        $tenantId = TenantContext::getTenantId() ?? 0;
        $programId = (int) ($payload['program_id'] ?? 0);
        if ($programId > 0) {
            return ['accounts' => $this->wallets->showProgram($tenantId, $programId, (int) ($payload['after'] ?? 0))];
        }
        try {
            $this->wallets->showAccount($tenantId, (int) ($payload['account_id'] ?? 0));
        } catch (WalletPassException $e) {
            if ($e->reason === WalletPassException::UNREACHABLE) {
                throw $e;
            }

            // Asking again won't help.
            return ['shown' => false, 'why' => $e->reason];
        } catch (LoyaltyRejectedException) {
            return ['shown' => false, 'why' => 'gone'];
        }

        return ['shown' => true];
    }
}
