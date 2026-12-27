<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Queue\QueueService;

/** The parts of loyalty put together, the same in the web app and the workers: a change anywhere reaches the wallets. */
final class Loyalty
{
    private function __construct(
        public readonly LoyaltyPrograms $programs,
        public readonly LoyaltyAccounts $accounts,
        public readonly LoyaltyWallets $wallets,
    ) {
    }

    /**
     * @param \Closure(int): string $zone the workspace's time zone
     * @param (\Closure(): \DateTimeImmutable)|null $clock in UTC
     * @param HookManager|null $hooks tells plugins what each entry did (WHIT-1577)
     * @param (\Closure(int): bool)|null $asksName whether a reward needs the customer's name checked first (WHIT-1988); without it, it does
     */
    public static function of(InventoryDb $db, \Closure $zone, WalletIssuers $issuers, QueueService $queue, ?\Closure $clock = null, ?HookManager $hooks = null, ?\Closure $asksName = null): self
    {
        // The wallets read the programmes and the cards, and both of those tell the wallets.
        $later = new class () {
            public ?LoyaltyWallets $wallets = null;
        };
        $programs = new LoyaltyPrograms($db, static function (int $tenantId, int $programId) use ($later): void {
            $later->wallets?->programChanged($tenantId, $programId);
        });
        $accounts = new LoyaltyAccounts($db, $programs, $zone, $clock, static function (int $tenantId, int $accountId) use ($later): void {
            $later->wallets?->accountChanged($tenantId, $accountId);
        }, $hooks, $asksName);
        $later->wallets = $wallets = new LoyaltyWallets($db, $programs, $accounts, $issuers, $queue);

        return new self($programs, $accounts, $wallets);
    }
}
