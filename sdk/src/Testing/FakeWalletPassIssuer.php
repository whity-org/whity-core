<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Loyalty\WalletPass;
use Whity\Sdk\Loyalty\WalletPassException;
use Whity\Sdk\Loyalty\WalletPassIssuer;

/** A wallet kept in memory, for tests (SDK 1.198). */
final class FakeWalletPassIssuer implements WalletPassIssuer
{
    /** @var array<string, array{token: string, shows: WalletPass, valid: bool}> */
    private array $cards = [];

    /** @param array<int, list<string>> $wallets what each workspace has set up */
    public function __construct(private readonly array $wallets)
    {
    }

    public function key(): string
    {
        return 'fake-wallet';
    }

    public function label(): array
    {
        return ['en' => 'Test wallet', 'ar' => 'محفظة للتجربة'];
    }

    public function wallets(int $tenantId): array
    {
        return $this->wallets[$tenantId] ?? [];
    }

    public function issue(WalletPass $pass, string $wallet): string
    {
        if (!in_array($wallet, $this->wallets($pass->tenantId), true)) {
            throw WalletPassException::notReady("workspace {$pass->tenantId} has not set up {$wallet}");
        }
        $at = self::at($pass->tenantId, $pass->id, $wallet);
        $this->cards[$at] = ['token' => $this->cards[$at]['token'] ?? bin2hex(random_bytes(16)), 'shows' => $this->later($this->cards[$at]['shows'] ?? null, $pass), 'valid' => true];

        return "https://{$wallet}.wallet.example/" . $this->cards[$at]['token'];
    }

    public function update(WalletPass $pass): void
    {
        foreach ([self::APPLE, self::GOOGLE] as $wallet) {
            $at = self::at($pass->tenantId, $pass->id, $wallet);
            if (isset($this->cards[$at])) {
                $this->cards[$at]['shows'] = $this->later($this->cards[$at]['shows'], $pass);
            }
        }
    }

    public function withdraw(int $tenantId, string $passId): void
    {
        foreach ([self::APPLE, self::GOOGLE] as $wallet) {
            $at = self::at($tenantId, $passId, $wallet);
            if (isset($this->cards[$at])) {
                $this->cards[$at]['valid'] = false;
            }
        }
    }

    /** What the card in the customer's wallet shows; null when there is no valid one. */
    public function shown(int $tenantId, string $passId, string $wallet): ?WalletPass
    {
        $card = $this->cards[self::at($tenantId, $passId, $wallet)] ?? null;

        return $card !== null && $card['valid'] ? $card['shows'] : null;
    }

    private function later(?WalletPass $has, WalletPass $new): WalletPass
    {
        return $has !== null && $has->asOf > $new->asOf ? $has : $new;
    }

    private static function at(int $tenantId, string $passId, string $wallet): string
    {
        return $tenantId . "\n" . $passId . "\n" . $wallet;
    }
}
