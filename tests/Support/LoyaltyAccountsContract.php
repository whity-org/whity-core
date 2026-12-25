<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Sdk\Loyalty\Account;
use Whity\Sdk\Loyalty\Accounts;
use Whity\Sdk\Loyalty\Entry;
use Whity\Sdk\Loyalty\LoyaltyRefused;

/**
 * What {@see Accounts} promises a plugin (SDK 1.212, WHIT-1576), asked of the
 * host on a real database and of the fake a plugin tests with.
 *
 * The workspace has a live coffee card (stamps, 10 at most at once, a free
 * coffee for 9) and live points (2 for each 100 spent, 500 at most at once;
 * Silver from 0, Gold from 100 earning half as much again). Contacts 41 and 42
 * are its customers, 43 is archived. Profile 11 holds `loyalty:write` and
 * `loyalty:manage`, 13 only `loyalty:write`, 99 neither.
 */
trait LoyaltyAccountsContract
{
    abstract private function loyalty(): Accounts;

    /** @return array{program: int, reward: int} */
    abstract private function coffeeCard(): array;

    abstract private function pointsProgram(): int;

    public function testACodeFindsItsAccountHoweverItIsTyped(): void
    {
        $account = $this->loyalty()->join($this->coffeeCard()['program'], 41);
        self::assertSame([Account::STAMPS, 'live', 41, 0, 0, null], [$account->kind, $account->programStatus, $account->contactId, $account->balance, $account->lifetime, $account->tier]);
        self::assertSame($account->id, $this->loyalty()->join($this->coffeeCard()['program'], 41)->id, 'joining again is the same account');

        $typed = strtolower(substr($account->code, 0, 4)) . ' - ' . substr($account->code, 4);
        self::assertSame($account->id, $this->loyalty()->find($typed)?->id);
        self::assertNull($this->loyalty()->find('NOBODY99'));
        self::assertNull($this->loyalty()->get(987_654));
        self::assertSame([$account->id], array_map(static fn (Account $a): int => $a->id, $this->loyalty()->forContact(41)));
        self::assertSame([], $this->loyalty()->forContact(42));
        self::assertSame([[9, false]], array_map(static fn ($r): array => [$r->cost, $r->ready], $account->rewards));
    }

    public function testAReferenceCountsOnce(): void
    {
        $account = $this->loyalty()->join($this->coffeeCard()['program'], 41);
        $first = $this->loyalty()->earn($account->id, 2, 'scan-1');
        $again = $this->loyalty()->earn($account->id, 2, 'scan-1');

        self::assertSame([Entry::EARN, 2, 2, 'scan-1', false], [$first->kind, $first->points, $first->balance, $first->externalRef, $first->repeated]);
        self::assertSame([$first->id, true, 2], [$again->id, $again->repeated, $again->balance]);
        self::assertSame(2, $this->loyalty()->get($account->id)?->balance);
        self::assertSame(LoyaltyRefused::EXTERNAL_REF, $this->refused(fn () => $this->loyalty()->redeem($account->id, $this->coffeeCard()['reward'], 'scan-1')));
        $other = $this->loyalty()->join($this->coffeeCard()['program'], 42);
        self::assertSame(LoyaltyRefused::EXTERNAL_REF, $this->refused(fn () => $this->loyalty()->earn($other->id, 2, 'scan-1')));
    }

    public function testWhatDoesntLookRightIsRefused(): void
    {
        $account = $this->loyalty()->join($this->coffeeCard()['program'], 41);
        self::assertSame([LoyaltyRefused::INVALID, 'points'], $this->refusedField(fn () => $this->loyalty()->earn($account->id, 11, 'too-many')));
        self::assertSame([LoyaltyRefused::INVALID, 'external_ref'], $this->refusedField(fn () => $this->loyalty()->earn($account->id, 1, '')));
        self::assertSame([LoyaltyRefused::INVALID, 'amount_minor'], $this->refusedField(fn () => $this->loyalty()->earnForSpend($account->id, 500, 'stamps-dont-count-spending')));
        self::assertSame(LoyaltyRefused::NOT_FOUND, $this->refused(fn () => $this->loyalty()->earn(987_654, 1, 'nobody')));
        self::assertSame(LoyaltyRefused::NOT_ENOUGH, $this->refused(fn () => $this->loyalty()->redeem($account->id, $this->coffeeCard()['reward'], 'too-soon')));
        self::assertSame(LoyaltyRefused::ARCHIVED, $this->refused(fn () => $this->loyalty()->join($this->coffeeCard()['program'], 43)));
        self::assertSame([], array_filter([$this->loyalty()->get($account->id)?->balance]), 'nothing was written');
    }

    public function testARewardIsHandedOverAndUndone(): void
    {
        ['program' => $card, 'reward' => $coffee] = $this->coffeeCard();
        $account = $this->loyalty()->join($card, 41);
        foreach (range(1, 9) as $visit) {
            $this->loyalty()->earn($account->id, 1, 'visit-' . $visit);
        }
        self::assertSame([true], array_map(static fn ($r): bool => $r->ready, $this->loyalty()->get($account->id)->rewards ?? []));

        $given = $this->loyalty()->redeem($account->id, $coffee, 'coffee-1', 11, 'Flat white', checked: Accounts::CHECKED_NAME);
        self::assertSame([Entry::REDEEM, -9, 0, false], [$given->kind, $given->points, $given->balance, $given->repeated]);
        self::assertTrue($this->loyalty()->redeem($account->id, $coffee, 'coffee-1')->repeated);
        self::assertSame(LoyaltyRefused::USED, $this->refused(fn () => $this->loyalty()->reverse('visit-9')), 'the coffee used it');

        $back = $this->loyalty()->reverse('coffee-1');
        self::assertSame([Entry::REVERSE, 9, 9, $given->id], [$back?->kind, $back?->points, $back?->balance, $back?->reversesEntryId]);
        self::assertSame(-1, $this->loyalty()->reverse('visit-9')?->points);
        self::assertSame([8, 8], [$this->loyalty()->get($account->id)?->balance, $this->loyalty()->get($account->id)?->lifetime]);
    }

    public function testARewardNeedsTheNameCheckedAndEarningDoesnt(): void
    {
        ['program' => $card, 'reward' => $coffee] = $this->coffeeCard();
        $account = $this->loyalty()->join($card, 41);
        self::assertTrue($account->needsCheck);
        $this->loyalty()->earn($account->id, 9, 'nine');

        self::assertSame(LoyaltyRefused::NEEDS_CHECK, $this->refused(fn () => $this->loyalty()->redeem($account->id, $coffee, 'coffee-1', 11)));
        self::assertSame([LoyaltyRefused::INVALID, 'checked'], $this->refusedField(fn () => $this->loyalty()->redeem($account->id, $coffee, 'coffee-1', 11, checked: 'photo')));
        foreach ([null, Accounts::CHECKED_NAME] as $checked) {
            self::assertSame(LoyaltyRefused::PERSON_ONLY, $this->refused(fn () => $this->loyalty()->redeem($account->id, $coffee, 'coffee-1', checked: $checked)), 'the plugin itself can\'t ask a name');
        }
        self::assertSame(9, $this->loyalty()->get($account->id)?->balance, 'nothing was handed over');
        self::assertSame(0, $this->loyalty()->redeem($account->id, $coffee, 'coffee-1', 11, checked: Accounts::CHECKED_NAME)->balance);
    }

    public function testReverseUndoesOnceAndKnowsNothingOfAnUnknownReference(): void
    {
        $account = $this->loyalty()->join($this->coffeeCard()['program'], 41);
        $sale = $this->loyalty()->earn($account->id, 3, 'sale-1');

        $undone = $this->loyalty()->reverse('sale-1', note: 'Refunded');
        $again = $this->loyalty()->reverse('sale-1');
        self::assertSame([Entry::REVERSE, -3, 0, $sale->id, false], [$undone?->kind, $undone?->points, $undone?->balance, $undone?->reversesEntryId, $undone?->repeated]);
        self::assertSame([$undone?->id, true], [$again?->id, $again?->repeated]);
        self::assertSame([0, 0], [$this->loyalty()->get($account->id)?->balance, $this->loyalty()->get($account->id)?->lifetime]);
        self::assertNull($this->loyalty()->reverse('never-sent'));
    }

    public function testSpendingEarnsByTheRuleAndTheTier(): void
    {
        $account = $this->loyalty()->join($this->pointsProgram(), 42);
        self::assertSame([Account::POINTS, 0, ['en' => 'Silver']], [$account->kind, $account->tier?->from, $account->tier?->names]);

        $first = $this->loyalty()->earnForSpend($account->id, 5099, 'order-1'); // 2 for each whole 100
        self::assertSame([100, 100], [$first->points, $first->balance]);
        self::assertSame([100, 150], [$this->loyalty()->get($account->id)?->tier?->from, $this->loyalty()->get($account->id)?->tier?->earnPercent]);
        self::assertSame(30, $this->loyalty()->earnForSpend($account->id, 1000, 'order-2')->points, 'half as much again in Gold');
        self::assertSame([LoyaltyRefused::INVALID, 'amount_minor'], $this->refusedField(fn () => $this->loyalty()->earnForSpend($account->id, 99, 'order-3')));

        $this->loyalty()->reverse('order-1');
        $now = $this->loyalty()->get($account->id);
        self::assertSame([30, 30, 0], [$now?->balance, $now?->lifetime, $now?->tier?->from], 'undoing what was earned takes the tier back too');
    }

    public function testAPersonActsWithTheirOwnPermissions(): void
    {
        $account = $this->loyalty()->join($this->coffeeCard()['program'], 41);
        self::assertSame(LoyaltyRefused::NOT_ALLOWED, $this->refused(fn () => $this->loyalty()->earn($account->id, 1, 'by-99', 99)));
        self::assertSame(LoyaltyRefused::NOT_ALLOWED, $this->refused(fn () => $this->loyalty()->reverse('anything', 99)));

        $this->loyalty()->earn($account->id, 1, 'by-13', 13);
        $this->loyalty()->earn($account->id, 1, 'by-till');
        self::assertSame(LoyaltyRefused::NOT_YOURS, $this->refused(fn () => $this->loyalty()->reverse('by-till', 13)), 'only a manager undoes someone else\'s');
        self::assertSame(-1, $this->loyalty()->reverse('by-13', 13)?->points, 'their own, the same day');
        self::assertSame(-1, $this->loyalty()->reverse('by-till', 11)?->points);
        self::assertSame(0, $this->loyalty()->get($account->id)?->balance);
    }

    private function refused(callable $do): string
    {
        return $this->refusedField($do)[0];
    }

    /** @return array{0: string, 1: ?string} */
    private function refusedField(callable $do): array
    {
        try {
            $do();
        } catch (LoyaltyRefused $e) {
            return [$e->reason, $e->field];
        }
        self::fail('Expected LoyaltyRefused');
    }
}
