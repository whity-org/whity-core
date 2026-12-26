<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Loyalty\Account;
use Whity\Sdk\Loyalty\Accounts;
use Whity\Sdk\Loyalty\Entry;
use Whity\Sdk\Loyalty\LoyaltyRefused;
use Whity\Sdk\Loyalty\Reward;
use Whity\Sdk\Loyalty\Tier;

/**
 * Loyalty in memory, for a plugin's tests (SDK 1.212). The host's promises,
 * once per reference and an append-only ledger, without expiry or a clock:
 *
 *     $loyalty = new FakeLoyaltyAccounts();
 *     $card = $loyalty->addProgram(Account::STAMPS, mostAtOnce: 10);
 *     $coffee = $loyalty->addReward($card, ['en' => 'A free coffee'], 9);
 *     $account = $loyalty->join($card, contactId: 41);
 *     $loyalty->earn($account->id, 1, 'scan-1');
 *
 * People: pass `$people` (profile id => `['write' => bool, 'manage' => bool]`)
 * to check who may act; without it anyone may. Contacts in `$archived` don't join.
 * A reward needs `checked` (SDK 1.278) as on the host, unless `$needsCheck` is false;
 * `$names` and `$mobileEnds` (by contact id) are whose cards they are.
 * The acting person counts as the one making the request, unless `$personIsHere` is
 * false: a job, an API key or an AI app.
 */
final class FakeLoyaltyAccounts implements Accounts
{
    /** @var array<int, array{kind: string, status: string, most: int, per: ?int, points: int, tiers: list<Tier>}> */
    private array $programs = [];
    /** @var array<int, array{program: int, names: array<string, string>, cost: int}> */
    private array $rewards = [];
    /** @var array<int, array{program: int, contact: int, code: string}> */
    private array $accounts = [];
    /** @var array<int, array{account: int, kind: string, points: int, ref: ?string, reverses: ?int, by: ?int, at: \DateTimeImmutable}> */
    private array $entries = [];
    private int $next = 100;

    /**
     * @param array<int, array{write: bool, manage: bool}>|null $people
     * @param list<int> $archived
     * @param array<int, string> $names
     * @param array<int, string> $mobileEnds contact id => the last 3 digits of their mobile
     */
    public function __construct(
        private readonly ?array $people = null,
        private readonly array $archived = [],
        private readonly \DateTimeImmutable $now = new \DateTimeImmutable(),
        private readonly bool $needsCheck = true,
        private readonly array $names = [],
        private readonly array $mobileEnds = [],
        private readonly bool $personIsHere = true,
    ) {
    }

    // ── setting up ───────────────────────────────────────────────────────

    /**
     * A programme; its id.
     *
     * @param int|null $perAmountMinor with `$pointsPer`: what spending earns; null counts no spending
     * @param list<Tier> $tiers
     */
    public function addProgram(string $kind = Account::STAMPS, string $status = 'live', int $mostAtOnce = 10, ?int $perAmountMinor = null, int $pointsPer = 1, array $tiers = []): int
    {
        usort($tiers, static fn (Tier $a, Tier $b): int => $a->from <=> $b->from);
        $this->programs[$id = ++$this->next] = ['kind' => $kind, 'status' => $status, 'most' => $mostAtOnce, 'per' => $perAmountMinor, 'points' => $pointsPer, 'tiers' => $tiers];

        return $id;
    }

    /** @param array<string, string> $names */
    public function addReward(int $programId, array $names, int $cost): int
    {
        $this->rewards[$id = ++$this->next] = ['program' => $programId, 'names' => $names, 'cost' => $cost];

        return $id;
    }

    /** @return list<Entry> every entry, the oldest first, as a ledger a test can check */
    public function ledger(): array
    {
        return array_map(fn (int $id): Entry => $this->entryOf($id, false), array_keys($this->entries));
    }

    // ── Accounts ─────────────────────────────────────────────────────────

    public function find(string $code): ?Account
    {
        $code = strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');
        foreach ($this->accounts as $id => $account) {
            if ($account['code'] === $code) {
                return $this->get($id);
            }
        }

        return null;
    }

    public function get(int $accountId): ?Account
    {
        if (!isset($this->accounts[$accountId])) {
            return null;
        }
        ['program' => $programId, 'contact' => $contactId, 'code' => $code] = $this->accounts[$accountId];
        $program = $this->programs[$programId];
        [$balance, $lifetime] = $this->sums($accountId);
        $rewards = array_filter($this->rewards, static fn (array $r): bool => $r['program'] === $programId);
        uasort($rewards, static fn (array $a, array $b): int => $a['cost'] <=> $b['cost']);
        $list = [];
        foreach ($rewards as $id => $r) {
            $list[] = new Reward($id, $r['names'], $r['cost'], $program['status'] !== 'ended' && $balance >= $r['cost']);
        }

        return new Account($accountId, $programId, $program['kind'], $program['status'], $contactId, $code, $balance, $lifetime, $this->tier($programId, $lifetime), $list, $this->names[$contactId] ?? '', $this->mobileEnds[$contactId] ?? '', $this->needsCheck);
    }

    public function forContact(int $contactId): array
    {
        $found = [];
        foreach ($this->accounts as $id => $account) {
            if ($account['contact'] === $contactId) {
                $found[] = $this->get($id) ?? throw new \LogicException('gone');
            }
        }

        return $found;
    }

    public function join(int $programId, int $contactId): Account
    {
        $program = $this->programs[$programId] ?? throw new LoyaltyRefused('Programme not found', LoyaltyRefused::NOT_FOUND);
        foreach ($this->accounts as $id => $account) {
            if ($account['program'] === $programId && $account['contact'] === $contactId) {
                return $this->get($id) ?? throw new \LogicException('gone');
            }
        }
        if ($program['status'] !== 'live') {
            throw new LoyaltyRefused('Nobody can join this programme now.', LoyaltyRefused::NOT_LIVE);
        }
        if (in_array($contactId, $this->archived, true)) {
            throw new LoyaltyRefused('This contact is archived. Bring them back first.', LoyaltyRefused::ARCHIVED);
        }
        $id = ++$this->next;
        $this->accounts[$id] = ['program' => $programId, 'contact' => $contactId, 'code' => strtoupper(substr(hash('sha256', 'loyalty#' . $id), 0, 8))];

        return $this->get($id) ?? throw new \LogicException('gone');
    }

    public function earn(int $accountId, int $points, string $externalRef, ?int $actingProfileId = null, string $note = ''): Entry
    {
        return $this->write($accountId, Entry::EARN, $externalRef, $actingProfileId, function (array $program) use ($points): int {
            if ($program['status'] !== 'live') {
                throw new LoyaltyRefused('This programme isn\'t live, so nothing can be added.', LoyaltyRefused::NOT_LIVE);
            }
            if ($points < 1 || $points > $program['most']) {
                throw new LoyaltyRefused('Say how many to add', LoyaltyRefused::INVALID, 'points');
            }

            return $points;
        });
    }

    public function earnForSpend(int $accountId, int $amountMinor, string $externalRef, ?int $actingProfileId = null, string $note = ''): Entry
    {
        return $this->write($accountId, Entry::EARN, $externalRef, $actingProfileId, function (array $program, int $balance, int $lifetime, int $programId) use ($amountMinor): int {
            if ($program['status'] !== 'live') {
                throw new LoyaltyRefused('This programme isn\'t live, so nothing can be added.', LoyaltyRefused::NOT_LIVE);
            }
            if ($program['per'] === null || $amountMinor < 1) {
                throw new LoyaltyRefused('Say how many to add', LoyaltyRefused::INVALID, 'amount_minor');
            }
            $points = intdiv(intdiv($amountMinor, $program['per']) * $program['points'] * ($this->tier($programId, $lifetime)->earnPercent ?? 100), 100);
            if ($points < 1 || $points > $program['most']) {
                throw new LoyaltyRefused('That is too little, or more than may be added at once.', LoyaltyRefused::INVALID, 'amount_minor');
            }

            return $points;
        });
    }

    public function redeem(int $accountId, int $rewardId, string $externalRef, ?int $actingProfileId = null, string $note = '', ?string $checked = null): Entry
    {
        return $this->write($accountId, Entry::REDEEM, $externalRef, $actingProfileId, function (array $program, int $balance, int $lifetime, int $programId) use ($rewardId, $checked, $actingProfileId): int {
            $reward = $this->rewards[$rewardId] ?? null;
            if ($reward === null || $reward['program'] !== $programId) {
                throw new LoyaltyRefused('Reward not found', LoyaltyRefused::NOT_FOUND);
            }
            if (!in_array($program['status'], ['live', 'paused'], true)) {
                throw new LoyaltyRefused('This reward isn\'t given any more.', LoyaltyRefused::NOT_GIVEN);
            }
            if ($checked !== null && $checked !== Accounts::CHECKED_NAME) {
                throw new LoyaltyRefused('checked is "name", once you asked the customer their name', LoyaltyRefused::INVALID, 'checked');
            }
            if ($balance < $reward['cost']) {
                throw new LoyaltyRefused('They need ' . ($reward['cost'] - $balance) . ' more for this reward.', LoyaltyRefused::NOT_ENOUGH);
            }
            if (($this->needsCheck || $checked !== null) && ($actingProfileId === null || !$this->personIsHere)) {
                throw new LoyaltyRefused('Only a person signed in to Whity can ask the customer their name and hand over this reward.', LoyaltyRefused::PERSON_ONLY);
            }
            if ($checked === null && $this->needsCheck) {
                throw new LoyaltyRefused('Ask the customer their name first, then hand over the reward.', LoyaltyRefused::NEEDS_CHECK);
            }

            return -$reward['cost'];
        });
    }

    public function reverse(string $externalRef, ?int $actingProfileId = null, string $note = ''): ?Entry
    {
        $this->mayWrite($actingProfileId);
        $undone = $this->byRef($externalRef);
        if ($undone === null) {
            return null;
        }
        foreach ($this->entries as $id => $entry) {
            if ($entry['reverses'] === $undone) {
                return $this->entryOf($id, true);
            }
        }
        $entry = $this->entries[$undone];
        if (!in_array($entry['kind'], [Entry::EARN, Entry::REDEEM, Entry::ADJUST], true)) {
            throw new LoyaltyRefused('This can\'t be undone. Correct the balance instead.', LoyaltyRefused::NOT_UNDONE);
        }
        if ($actingProfileId !== null && !($this->people[$actingProfileId]['manage'] ?? $this->people === null) && $entry['by'] !== $actingProfileId) {
            throw new LoyaltyRefused('Ask someone who manages loyalty to undo this one.', LoyaltyRefused::NOT_YOURS);
        }
        if ($this->sums($entry['account'])[0] - $entry['points'] < 0) {
            throw new LoyaltyRefused('They have used some of these already. Undo the reward first, or correct the balance.', LoyaltyRefused::USED);
        }
        $id = ++$this->next;
        $this->entries[$id] = ['account' => $entry['account'], 'kind' => Entry::REVERSE, 'points' => -$entry['points'], 'ref' => null, 'reverses' => $undone, 'by' => $actingProfileId, 'at' => $this->now];

        return $this->entryOf($id, false);
    }

    // ── inside ───────────────────────────────────────────────────────────

    /** @param callable(array{kind: string, status: string, most: int, per: ?int, points: int, tiers: list<Tier>}, int, int, int): int $points */
    private function write(int $accountId, string $kind, string $ref, ?int $actor, callable $points): Entry
    {
        $this->mayWrite($actor);
        if ($ref === '' || strlen($ref) > 128) {
            throw new LoyaltyRefused('external_ref is text of up to 128 characters', LoyaltyRefused::INVALID, 'external_ref');
        }
        $account = $this->accounts[$accountId] ?? throw new LoyaltyRefused('Member not found', LoyaltyRefused::NOT_FOUND);
        $done = $this->byRef($ref);
        if ($done !== null) {
            return $this->entries[$done]['account'] === $accountId && $this->entries[$done]['kind'] === $kind
                ? $this->entryOf($done, true)
                : throw new LoyaltyRefused('This external_ref was used for something else.', LoyaltyRefused::EXTERNAL_REF);
        }
        [$balance, $lifetime] = $this->sums($accountId);
        $n = $points($this->programs[$account['program']], $balance, $lifetime, $account['program']);
        $id = ++$this->next;
        $this->entries[$id] = ['account' => $accountId, 'kind' => $kind, 'points' => $n, 'ref' => $ref, 'reverses' => null, 'by' => $actor, 'at' => $this->now];

        return $this->entryOf($id, false);
    }

    private function mayWrite(?int $profileId): void
    {
        if ($profileId !== null && $this->people !== null && !($this->people[$profileId]['write'] ?? false)) {
            throw new LoyaltyRefused('This person can\'t add to or take from loyalty here.', LoyaltyRefused::NOT_ALLOWED);
        }
    }

    private function byRef(string $ref): ?int
    {
        foreach ($this->entries as $id => $entry) {
            if ($entry['ref'] === $ref) {
                return $id;
            }
        }

        return null;
    }

    private function entryOf(int $id, bool $repeated): Entry
    {
        $e = $this->entries[$id];

        return new Entry($id, $e['account'], $e['kind'], $e['points'], $this->sums($e['account'])[0], $e['ref'], $e['reverses'], $e['at'], $repeated);
    }

    /** @return array{0: int, 1: int} balance and lifetime */
    private function sums(int $accountId): array
    {
        [$balance, $lifetime] = [0, 0];
        foreach ($this->entries as $entry) {
            if ($entry['account'] !== $accountId) {
                continue;
            }
            $balance += $entry['points'];
            if ($entry['kind'] === Entry::EARN || ($entry['reverses'] !== null && $this->entries[$entry['reverses']]['kind'] === Entry::EARN)) {
                $lifetime += $entry['points'];
            }
        }

        return [$balance, $lifetime];
    }

    private function tier(int $programId, int $lifetime): ?Tier
    {
        $now = null;
        foreach ($this->programs[$programId]['tiers'] as $tier) {
            if ($tier->from > $lifetime) {
                break;
            }
            $now = $tier;
        }

        return $now;
    }
}
