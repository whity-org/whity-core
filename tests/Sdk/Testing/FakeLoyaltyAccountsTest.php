<?php

declare(strict_types=1);

namespace Tests\Sdk\Testing;

use PHPUnit\Framework\TestCase;
use Tests\Support\LoyaltyAccountsContract;
use Whity\Sdk\Loyalty\Account;
use Whity\Sdk\Loyalty\Accounts;
use Whity\Sdk\Loyalty\Entry;
use Whity\Sdk\Loyalty\LoyaltyRefused;
use Whity\Sdk\Loyalty\Tier;
use Whity\Sdk\Testing\FakeLoyaltyAccounts;

/** The fake keeps the host's promises (SDK 1.212, WHIT-1576), and its ledger is there to check. */
final class FakeLoyaltyAccountsTest extends TestCase
{
    use LoyaltyAccountsContract;

    private FakeLoyaltyAccounts $loyalty;
    private int $card;
    private int $coffee;
    private int $points;

    protected function setUp(): void
    {
        $this->loyalty = new FakeLoyaltyAccounts([11 => ['write' => true, 'manage' => true], 13 => ['write' => true, 'manage' => false]], [43]);
        $this->card = $this->loyalty->addProgram(Account::STAMPS, mostAtOnce: 10);
        $this->coffee = $this->loyalty->addReward($this->card, ['en' => 'A free coffee'], 9);
        $this->points = $this->loyalty->addProgram(Account::POINTS, mostAtOnce: 500, perAmountMinor: 100, pointsPer: 2, tiers: [
            new Tier(100, ['en' => 'Gold'], 150),
            new Tier(0, ['en' => 'Silver'], 100),
        ]);
    }

    private function loyalty(): Accounts
    {
        return $this->loyalty;
    }

    private function coffeeCard(): array
    {
        return ['program' => $this->card, 'reward' => $this->coffee];
    }

    private function pointsProgram(): int
    {
        return $this->points;
    }

    public function testTheLedgerOnlyGrows(): void
    {
        $account = $this->loyalty->join($this->card, 41);
        $this->loyalty->earn($account->id, 2, 'a');
        $this->loyalty->reverse('a');

        self::assertSame([[Entry::EARN, 2], [Entry::REVERSE, -2]], array_map(static fn (Entry $e): array => [$e->kind, $e->points], $this->loyalty->ledger()));
    }

    public function testTheCheckCanBeOffAndTheCardSaysWhoseItIs(): void
    {
        $loyalty = new FakeLoyaltyAccounts(needsCheck: false, names: [41 => 'Emad Nasser'], mobileEnds: [41 => '223']);
        $card = $loyalty->addProgram();
        $coffee = $loyalty->addReward($card, ['en' => 'A free coffee'], 1);
        $account = $loyalty->join($card, 41);
        $loyalty->earn($account->id, 1, 'a');

        self::assertSame(['Emad Nasser', '223', false], [$account->contactName, $account->mobileEnd, $account->needsCheck]);
        self::assertSame(0, $loyalty->redeem($account->id, $coffee, 'b')->balance);
    }

    public function testAJobOrAnAppCantSayTheNameWasChecked(): void
    {
        $loyalty = new FakeLoyaltyAccounts(personIsHere: false);
        $card = $loyalty->addProgram();
        $coffee = $loyalty->addReward($card, ['en' => 'A free coffee'], 1);
        $account = $loyalty->join($card, 41);
        $loyalty->earn($account->id, 1, 'a');

        self::assertSame(LoyaltyRefused::PERSON_ONLY, $this->refused(fn () => $loyalty->redeem($account->id, $coffee, 'b', 11, checked: Accounts::CHECKED_NAME)));
    }

    public function testWithoutPeopleAnyoneMay(): void
    {
        $loyalty = new FakeLoyaltyAccounts();
        $account = $loyalty->join($loyalty->addProgram(), 41);

        self::assertSame(1, $loyalty->earn($account->id, 1, 'x', 99)->balance);
        self::assertSame(0, $loyalty->reverse('x', 98)?->balance);
    }
}
