<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Loyalty\WalletPass;
use Whity\Sdk\Loyalty\WalletPassException;
use Whity\Sdk\Loyalty\WalletPassIssuer;
use Whity\Sdk\Loyalty\WalletPlace;

/**
 * What every {@see WalletPassIssuer} promises (SDK 1.198). Extend it in your
 * plugin's tests with your issuer over a recorded or scripted wallet.
 */
abstract class WalletPassIssuerContractTestCase extends TestCase
{
    /** An issuer that {@see workspace()} has set up and {@see otherWorkspace()} has not. */
    abstract protected function issuer(): WalletPassIssuer;

    /** The balance the customer's card shows now; null when there is no valid card. */
    abstract protected function shownBalance(WalletPassIssuer $issuer, int $tenantId, string $passId, string $wallet): ?int;

    protected function workspace(): int
    {
        return 7;
    }

    protected function otherWorkspace(): int
    {
        return 8;
    }

    public function testItHasAKeyAndAName(): void
    {
        $issuer = $this->issuer();
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9-]{1,39}$/', $issuer->key());
        self::assertNotSame('', trim($issuer->label()['en'] ?? ''), 'a name in English');
        self::assertNotSame('', trim($issuer->label()['ar'] ?? ''), 'a name in Arabic');
    }

    public function testOnlyAWorkspaceThatSetItUpMakesCards(): void
    {
        $issuer = $this->issuer();
        $wallets = $issuer->wallets($this->workspace());
        self::assertNotSame([], $wallets);
        self::assertSame([], array_diff($wallets, [WalletPassIssuer::APPLE, WalletPassIssuer::GOOGLE]));
        self::assertSame([], $issuer->wallets($this->otherWorkspace()));
        try {
            $issuer->issue($this->pass(tenantId: $this->otherWorkspace()), $wallets[0]);
            self::fail('a workspace that has not set it up made a card');
        } catch (WalletPassException $e) {
            self::assertSame(WalletPassException::NOT_READY, $e->reason);
        }
    }

    public function testACustomerHasOneCardHoweverOftenItIsAskedFor(): void
    {
        $issuer = $this->issuer();
        foreach ($issuer->wallets($this->workspace()) as $wallet) {
            $link = $issuer->issue($this->pass(), $wallet);
            self::assertStringStartsWith('https://', $link);
            self::assertStringStartsWith('https://', $issuer->issue($this->pass(), $wallet));
            self::assertNotSame($link, $issuer->issue($this->pass(id: 'someone-else'), $wallet), 'each card has its own address');
            self::assertSame(3, $this->shownBalance($issuer, $this->workspace(), 'card-1', $wallet));
        }
    }

    public function testACardShowsTheLatestAndALateUpdateChangesNothing(): void
    {
        $issuer = $this->issuer();
        $issuer->update($this->pass(balance: 9, at: '2027-01-04 10:00:00'));
        foreach ($issuer->wallets($this->workspace()) as $wallet) {
            self::assertNull($this->shownBalance($issuer, $this->workspace(), 'card-1', $wallet), 'updating makes no card');
            $issuer->issue($this->pass(), $wallet);
            $issuer->issue($this->pass(id: 'someone-else'), $wallet);
        }
        $issuer->update($this->pass(balance: 5, at: '2027-01-04 12:00:00'));
        $issuer->update($this->pass(balance: 4, at: '2027-01-04 11:00:00'));
        foreach ($issuer->wallets($this->workspace()) as $wallet) {
            self::assertSame(5, $this->shownBalance($issuer, $this->workspace(), 'card-1', $wallet));
            self::assertSame(3, $this->shownBalance($issuer, $this->workspace(), 'someone-else', $wallet));
        }
    }

    public function testACardIsWithdrawn(): void
    {
        $issuer = $this->issuer();
        $issuer->withdraw($this->workspace(), 'never-made');
        foreach ($issuer->wallets($this->workspace()) as $wallet) {
            $issuer->issue($this->pass(), $wallet);
        }
        $issuer->withdraw($this->workspace(), 'card-1');
        foreach ($issuer->wallets($this->workspace()) as $wallet) {
            self::assertNull($this->shownBalance($issuer, $this->workspace(), 'card-1', $wallet));
        }
    }

    protected function pass(?int $tenantId = null, string $id = 'card-1', int $balance = 3, string $at = '2027-01-04 09:00:00'): WalletPass
    {
        return new WalletPass(
            tenantId: $tenantId ?? $this->workspace(),
            id: $id,
            programNames: ['en' => 'Coffee card', 'ar' => 'بطاقة القهوة'],
            kind: 'stamps',
            code: 'K7MQ2XNP',
            customerName: 'Emad Nasser',
            balance: $balance,
            asOf: new \DateTimeImmutable($at, new \DateTimeZone('UTC')),
            nextRewardNames: ['en' => 'A free coffee', 'ar' => 'قهوة مجانية'],
            nextRewardCost: 9,
            expiresOn: '2027-06-30',
            places: [new WalletPlace(['en' => 'Example Bakery', 'ar' => 'مخبز المثال'], 52.3702, 4.8952)],
        );
    }
}
