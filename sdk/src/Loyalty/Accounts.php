<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/**
 * Read what a customer collects and add to it, from a plugin (SDK 1.212,
 * WHIT-1576, design section 45 §11.1): a scan of a customer's code, a till
 * giving stamps for a sale, a reward handed over.
 *
 * A host service, resolved from the container:
 *
 *     $loyalty = \Whity\app(\Whity\Sdk\Loyalty\Accounts::class);
 *     $account = $loyalty?->find($scanned);
 *     $loyalty?->earnForSpend($account->id, 5099, 'till-2-000187');
 *     // the sale was refunded:
 *     $loyalty?->reverse('till-2-000187');
 *
 * It writes the same append-only ledger as the counter, with the same checks,
 * and core tells the `loyalty.*` events afterwards.
 *
 * ONCE PER REFERENCE: every write carries your own `externalRef` (up to 128
 * characters, unique in the workspace). Sending it again answers the entry it
 * made with {@see Entry::$repeated} true and counts nothing; a reference used
 * for another account or kind is refused (`external_ref`). `reverse()` again
 * answers the same reversal.
 *
 * WHO ACTED: `$actingProfileId` null is the plugin itself (a till, a job): the
 * entry has no person and it may undo any entry. A person given must hold
 * `loyalty:write` (`not_allowed` otherwise); the entry is theirs, and they undo
 * their own for a day, anyone's with `loyalty:manage`, as at the counter.
 *
 * THE WORKSPACE is the one the call runs in, never an argument. In tests use
 * {@see \Whity\Sdk\Testing\FakeLoyaltyAccounts}. Absent (null from the
 * container) on a host older than 1.212.
 */
interface Accounts
{
    /** For {@see self::redeem()}: someone asked the customer their name, and it matches (SDK 1.278). */
    public const CHECKED_NAME = 'name';

    /**
     * The account a customer's code belongs to, as they say or show it: any
     * case, spaces and dashes dropped. Null when it is nobody's here.
     *
     * @throws LoyaltyRefused only `no_workspace`
     */
    public function find(string $code): ?Account;

    /** @throws LoyaltyRefused only `no_workspace` */
    public function get(int $accountId): ?Account;

    /**
     * A contact's accounts, one per programme they joined, the oldest first.
     *
     * @return list<Account>
     * @throws LoyaltyRefused only `no_workspace`
     */
    public function forContact(int $contactId): array;

    /**
     * Start collecting in a live programme. The same account when they already do.
     *
     * @throws LoyaltyRefused `not_found`, `not_live`, `archived`
     */
    public function join(int $programId, int $contactId): Account;

    /**
     * Add so many stamps or points, up to the programme's most at once.
     *
     * @throws LoyaltyRefused `not_found`, `not_live`, `invalid`, `external_ref`, `not_allowed`
     */
    public function earn(int $accountId, int $points, string $externalRef, ?int $actingProfileId = null, string $note = ''): Entry;

    /**
     * Add what a purchase earns by the programme's rule, with what the
     * customer's tier adds. `amountMinor` in the programme's currency.
     *
     * @throws LoyaltyRefused `not_found`, `not_live`, `invalid` (too little, or a programme that doesn't count spending), `external_ref`, `not_allowed`
     */
    public function earnForSpend(int $accountId, int $amountMinor, string $externalRef, ?int $actingProfileId = null, string $note = ''): Entry;

    /**
     * Hand over a reward of the account's programme. No order is needed.
     *
     * A code shows whose card it is, not who holds it. Unless the workspace
     * turned it off ({@see Account::$needsCheck}), someone asks the customer
     * their name, compares it with {@see Account::$contactName}, and only then
     * you pass `checked: Accounts::CHECKED_NAME` (SDK 1.278, WHIT-1988). Ask an
     * open question: showing or saying the name first gives the answer away.
     * Never pass it when nobody asked. Without it: `needs_check`, and nothing
     * is handed over.
     *
     * Only a person can check a name. While the check is on, or when you pass
     * `checked`, `$actingProfileId` must be the person signed in to Whity whose
     * request this is; core keeps who it was. A job, a schedule, an event
     * listener told later, a public address, an API key and an AI app get
     * `person_only`.
     *
     * @param string|null $checked {@see self::CHECKED_NAME}, or null when nobody asked
     * @throws LoyaltyRefused `not_found`, `not_given`, `not_enough`, `needs_check`, `person_only`, `external_ref`, `not_allowed`
     */
    public function redeem(int $accountId, int $rewardId, string $externalRef, ?int $actingProfileId = null, string $note = '', ?string $checked = null): Entry;

    /**
     * Undo the entry this reference wrote, with a new entry. Null when no
     * entry has it: nothing was counted, so there is nothing to undo.
     *
     * @throws LoyaltyRefused `used`, `expired`, `not_undone`, `not_yours`, `not_allowed`
     */
    public function reverse(string $externalRef, ?int $actingProfileId = null, string $note = ''): ?Entry;
}
