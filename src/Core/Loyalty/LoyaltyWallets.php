<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Queue\QueueService;
use Whity\Sdk\Loyalty\WalletPass;
use Whity\Sdk\Loyalty\WalletPassException;

/**
 * Loyalty cards in a phone's wallet (WHIT-1525, design section 45 §11, MK.29).
 * The customer adds one in their area; after that it shows what they have.
 *
 * A change only queues a job, so a slow or failing wallet never holds up the
 * counter. The job reads the customer's balance when it runs, so whatever the
 * order jobs finish in, the latest read wins ({@see WalletPass::$asOf}).
 *
 * An ended programme's cards are marked as no longer valid. When it is made
 * live again, a customer adds the card again.
 */
final class LoyaltyWallets
{
    private const PAGE = 200;

    public function __construct(
        private readonly InventoryDb $db,
        private readonly LoyaltyPrograms $programs,
        private readonly LoyaltyAccounts $accounts,
        private readonly WalletIssuers $issuers,
        private readonly QueueService $queue,
    ) {
    }

    /** @return list<string> the wallets a customer of this workspace can add their card to */
    public function wallets(int $tenantId): array
    {
        return array_keys($this->issuers->forWallets($tenantId));
    }

    /**
     * Where the customer adds their card.
     *
     * @throws WalletPassException
     */
    public function link(int $tenantId, int $accountId, string $wallet): string
    {
        $issuer = $this->issuers->forWallets($tenantId)[$wallet] ?? throw WalletPassException::notReady("workspace {$tenantId} has no {$wallet} wallet");
        $link = $issuer->issue($this->pass($tenantId, $accountId), $wallet);
        if (!str_starts_with($link, 'https://')) {
            throw WalletPassException::refused("{$issuer->key()} answered no https address");
        }

        return $link;
    }

    // ── when something changes ───────────────────────────────────────────

    /** What a customer has changed: their cards show it soon. */
    public function accountChanged(int $tenantId, int $accountId): void
    {
        $this->later($tenantId, ['account_id' => $accountId]);
    }

    /** A programme's name, rewards, levels or state changed: so do all its cards. */
    public function programChanged(int $tenantId, int $programId): void
    {
        $this->later($tenantId, ['program_id' => $programId, 'after' => 0]);
    }

    /** @param array<string, int> $payload */
    private function later(int $tenantId, array $payload): void
    {
        if ($this->issuers->on($tenantId) === []) {
            return;
        }
        try {
            // No idempotency key: a job that is already running may have read the
            // balance before this change.
            $this->queue->dispatch(LoyaltyWalletJob::NAME, $payload, ['tenant_id' => $tenantId, 'max_attempts' => 8]);
        } catch (\Throwable $e) {
            // The stamps are given. The card catches up at the next change.
            ScrubbedErrorLog::failure('[loyalty] a wallet card update could not be queued', $e);
        }
    }

    // ── the job ──────────────────────────────────────────────────────────

    /** @throws \Throwable the first failure, after every issuer was told */
    public function showAccount(int $tenantId, int $accountId): void
    {
        $issuers = $this->issuers->forWallets($tenantId);
        if ($issuers === []) {
            return;
        }
        $failed = null;
        $account = $this->accounts->get($tenantId, $accountId);
        $ended = $this->programs->get($tenantId, $account['program_id'])['status'] === 'ended';
        foreach (self::once($issuers) as $issuer) {
            try {
                $ended ? $issuer->withdraw($tenantId, self::passId($accountId)) : $issuer->update($this->pass($tenantId, $accountId));
            } catch (\Throwable $e) {
                $failed ??= $e;
            }
        }
        if ($failed !== null) {
            throw $failed;
        }
    }

    /** A page of a programme's customers, each with a job of their own; then the next page. */
    public function showProgram(int $tenantId, int $programId, int $after): int
    {
        if ($this->issuers->forWallets($tenantId) === []) {
            return 0;
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->db->all(
            'SELECT id FROM loy_accounts WHERE tenant_id = :tenant_id AND program_id = :program_id AND id > :after ORDER BY id LIMIT :limit',
            [':tenant_id' => $tenantId, ':program_id' => $programId, ':after' => $after, ':limit' => self::PAGE]
        ));
        foreach ($ids as $id) {
            $this->later($tenantId, ['account_id' => $id]);
        }
        if (count($ids) === self::PAGE) {
            $this->later($tenantId, ['program_id' => $programId, 'after' => $ids[self::PAGE - 1]]);
        }

        return count($ids);
    }

    // ── what the card shows ──────────────────────────────────────────────

    private function pass(int $tenantId, int $accountId): WalletPass
    {
        // Before reading: a change in between has a job of its own, with a later time.
        $asOf = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $account = $this->accounts->get($tenantId, $accountId);
        $program = $this->programs->get($tenantId, $account['program_id']);
        $rewards = $this->programs->rewards($tenantId, $program['id']);
        $next = null;
        foreach ($rewards as $reward) {
            if ($reward['cost'] > $account['balance']) {
                $next = $reward;
                break;
            }
        }
        $next ??= $rewards === [] ? null : $rewards[count($rewards) - 1];

        return new WalletPass(
            tenantId: $tenantId,
            id: self::passId($accountId),
            programNames: $program['names'],
            kind: $program['kind'] === 'stamps' ? 'stamps' : 'points',
            code: $account['code'],
            customerName: $account['contact']['name'],
            balance: $account['balance'],
            asOf: $asOf,
            tierNames: $account['tier']['names'] ?? null,
            nextRewardNames: $next['names'] ?? null,
            nextRewardCost: $next['cost'] ?? null,
            expiresOn: $account['expires_next']['on'] ?? null,
            programId: 'program-' . $program['id'],
        );
    }

    /** It goes to the wallet, so it is not the customer's code. */
    private static function passId(int $accountId): string
    {
        return 'loyalty-' . $accountId;
    }

    /**
     * One plugin often has both wallets, and update() is for all its cards.
     *
     * @param array<string, \Whity\Sdk\Loyalty\WalletPassIssuer> $issuers
     * @return array<string, \Whity\Sdk\Loyalty\WalletPassIssuer>
     */
    private static function once(array $issuers): array
    {
        $once = [];
        foreach ($issuers as $issuer) {
            $once[$issuer->key()] = $issuer;
        }

        return $once;
    }
}
