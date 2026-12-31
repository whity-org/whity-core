<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;

/**
 * What each customer collects, and the ledger it comes from (WHIT-1522, design
 * section 45 §11, register MK.16 and MK.29).
 *
 * A balance is never written by itself. Every change locks the account, writes
 * what has expired by then, checks what is asked against the entries, writes one
 * new entry, and works the balance out again from all of them
 * ({@see LoyaltyBalance}). So two people giving the same reward at once give it
 * once: the second waits, then sees what is left.
 *
 * A reward is something handed over at the counter: never cash, store credit or
 * a balance of money. Undoing is a new entry too.
 *
 * After each new entry, plugins are told `loyalty.earned`, `loyalty.redeemed`,
 * `loyalty.reversed` and `loyalty.tier.changed` (WHIT-1577, SDK 1.212); a
 * repeated `external_ref` tells nothing.
 *
 * TENANT-OWNED: every statement binds `tenant_id`, except {@see due()}.
 *
 * @phpstan-import-type Program from LoyaltyPrograms
 * @phpstan-import-type Entry from LoyaltyBalance
 * @phpstan-type Written array{account: array<string, mixed>, entry: array<string, mixed>, repeated: bool}
 * @phpstan-type Write array{points: int, expires_at?: ?string, reward_id?: int, reward_names?: string, reverses_entry_id?: int, subject_type?: string, subject_id?: int, funded_by_tenant_id?: ?int}
 */
final class LoyaltyAccounts
{
    /** How long someone may undo their own entry without `loyalty:manage`. */
    public const UNDO_HOURS = 24;
    private const NOTE_MAX = 300;
    /** No 0, O, 1, I or L: people read these out loud. */
    private const CODE_LETTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH = 8;

    private const SELECT = 'SELECT a.*, c.name AS contact_name, c.mobile AS contact_mobile, c.archived_at AS contact_archived_at
        FROM loy_accounts a JOIN contacts c ON c.id = a.contact_id AND c.tenant_id = a.tenant_id';

    /**
     * @param (\Closure(int): string)|null $zone the workspace's time zone: points last to the end of a day there
     * @param (\Closure(): DateTimeImmutable)|null $clock in UTC
     * @param (\Closure(int, int): void)|null $changed told the workspace and the account after what it has changed
     * @param HookManager|null $hooks tells plugins what was written (WHIT-1577)
     * @param (\Closure(int): bool)|null $asksName whether a workspace's staff ask the customer's name before a reward (WHIT-1988); without it, they do
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly LoyaltyPrograms $programs,
        private readonly ?\Closure $zone = null,
        private readonly ?\Closure $clock = null,
        private readonly ?\Closure $changed = null,
        private readonly ?HookManager $hooks = null,
        private readonly ?\Closure $asksName = null,
    ) {
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * Who collects, the latest first. `q` finds by name, mobile or code.
     *
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(int $tenantId, ?int $programId, string $q, int $limit, int $offset): array
    {
        $where = ' WHERE a.tenant_id = :tenant_id';
        $params = [':tenant_id' => $tenantId];
        if ($programId !== null) {
            $where .= ' AND a.program_id = :program_id';
            $params[':program_id'] = $programId;
        }
        $q = trim($q);
        if ($q !== '') {
            $params[':like'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($q)) . '%';
            $params[':code'] = strtoupper(preg_replace('/[\s-]+/', '', $q) ?? '');
            $find = "LOWER(c.name) LIKE :like ESCAPE '\\' OR a.code = :code";
            // A mobile however it is typed or kept: 079 111 222 finds +96279111222.
            $digits = ltrim(preg_replace('/\D+/', '', $q) ?? '', '0');
            if (strlen($digits) >= 3) {
                $params[':digits'] = '%' . $digits . '%';
                $find .= ' OR c.mobile LIKE :digits';
            }
            $where .= ' AND (' . $find . ')';
        }
        $total = (int) ($this->db->one('SELECT COUNT(*) AS n FROM loy_accounts a JOIN contacts c ON c.id = a.contact_id AND c.tenant_id = a.tenant_id' . $where, $params)['n'] ?? 0);
        $rows = $this->db->all(
            self::SELECT . $where . ' ORDER BY COALESCE(a.last_entry_at, a.created_at) DESC, a.id DESC LIMIT :limit OFFSET :offset',
            $params + [':limit' => $limit, ':offset' => $offset]
        );
        $programs = array_column($this->programs->list($tenantId), null, 'id');

        return ['data' => array_map(fn (array $r): array => $this->present($tenantId, $r, $programs[(int) $r['program_id']]), $rows), 'total' => $total];
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        $row = $this->row($tenantId, $id);

        return $this->present($tenantId, $row, $this->programs->get($tenantId, (int) $row['program_id']));
    }

    /**
     * What one customer has in every programme, each with its rewards: what the
     * person at the counter sees.
     *
     * @return array{contact: array{id: int, name: string, mobile: string}, redeem_check: string, programs: list<array<string, mixed>>}
     */
    public function forContact(int $tenantId, int $contactId): array
    {
        $contact = $this->contact($tenantId, $contactId);

        return [
            'contact' => ['id' => $contactId, 'name' => (string) $contact['name'], 'mobile' => (string) $contact['mobile']],
            'redeem_check' => $this->asksName($tenantId) ? RedeemCheck::NAME : RedeemCheck::OFF,
            'programs' => $this->cards($tenantId, [$contactId], ['live', 'paused', 'ended']),
        ];
    }

    /**
     * The programmes one customer can collect in or has collected in, with what
     * they have and the rewards. Someone who hasn't joined sees the live ones.
     *
     * @param list<int> $contactIds the customer's own
     * @param list<string> $statuses
     * @return list<array{program: Program, account: array<string, mixed>|null, rewards: list<array<string, mixed>>}>
     */
    public function cards(int $tenantId, array $contactIds, array $statuses): array
    {
        $accounts = [];
        foreach ($contactIds as $contactId) {
            foreach ($this->db->all(self::SELECT . ' WHERE a.tenant_id = :tenant_id AND a.contact_id = :contact_id ORDER BY a.id', [':tenant_id' => $tenantId, ':contact_id' => $contactId]) as $row) {
                $accounts[(int) $row['program_id']][] = $row;
            }
        }
        $rewards = [];
        foreach ($this->programs->rewards($tenantId) as $reward) {
            $rewards[$reward['program_id']][] = $reward;
        }
        $cards = [];
        foreach ($this->programs->list($tenantId) as $program) {
            $mine = $accounts[$program['id']] ?? [];
            if (!in_array($program['status'], $statuses, true) || ($mine === [] && $program['status'] !== 'live')) {
                continue;
            }
            foreach ($mine === [] ? [null] : $mine as $row) {
                $account = $row === null ? null : $this->present($tenantId, $row, $program);
                $balance = $account['balance'] ?? 0;
                $cards[] = ['program' => $program, 'account' => $account, 'rewards' => array_map(
                    static fn (array $r): array => [
                        'id' => $r['id'], 'name' => $r['name'], 'names' => $r['names'], 'cost' => $r['cost'],
                        'ready' => $program['status'] !== 'ended' && $balance >= $r['cost'],
                    ],
                    $rewards[$program['id']] ?? []
                )];
            }
        }

        return $cards;
    }

    /**
     * An account's entries, the newest first.
     *
     * @return array{entries: list<array<string, mixed>>, more: bool}
     */
    public function entries(int $tenantId, int $accountId, ?int $before = null, int $limit = 30): array
    {
        $rows = $this->db->all(
            'SELECT e.*, p.display_name AS by_name, r.id AS reversed_by
               FROM loy_entries e
               LEFT JOIN profiles p ON p.id = e.created_by_profile_id
               LEFT JOIN loy_entries r ON r.tenant_id = e.tenant_id AND r.reverses_entry_id = e.id
              WHERE e.tenant_id = :tenant_id AND e.account_id = :account_id' . ($before === null ? '' : ' AND e.id < :before') . '
              ORDER BY e.id DESC LIMIT :limit',
            [':tenant_id' => $tenantId, ':account_id' => $accountId, ':limit' => $limit + 1] + ($before === null ? [] : [':before' => $before])
        );

        return ['entries' => array_map(fn (array $r): array => $this->presentEntry($tenantId, $r), array_slice($rows, 0, $limit)), 'more' => count($rows) > $limit];
    }

    /** The account a code belongs to, as someone says or shows it (WHIT-1576). */
    public function idForCode(int $tenantId, string $code): ?int
    {
        $code = strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');
        if ($code === '' || strlen($code) > 12) {
            return null;
        }

        return InventoryDb::int($this->db->one('SELECT id FROM loy_accounts WHERE tenant_id = :tenant_id AND code = :code', [':tenant_id' => $tenantId, ':code' => $code])['id'] ?? null);
    }

    /**
     * A contact's accounts, the oldest first (WHIT-1576).
     *
     * @return list<int>
     */
    public function idsForContact(int $tenantId, int $contactId): array
    {
        return array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db->all('SELECT id FROM loy_accounts WHERE tenant_id = :tenant_id AND contact_id = :contact_id ORDER BY id', [':tenant_id' => $tenantId, ':contact_id' => $contactId])
        );
    }

    /** Whether a reward here needs the customer's name checked first (WHIT-1988). */
    public function asksName(int $tenantId): bool
    {
        return $this->asksName === null || ($this->asksName)($tenantId);
    }

    /**
     * The entry an `external_ref` wrote, with the one that undid it (WHIT-1576).
     *
     * @return array{id: int, account_id: int, kind: string, reversed_by: ?int}|null
     */
    public function entryForRef(int $tenantId, string $ref): ?array
    {
        $row = $this->db->one(
            'SELECT e.id, e.account_id, e.kind, r.id AS reversed_by FROM loy_entries e
               LEFT JOIN loy_entries r ON r.tenant_id = e.tenant_id AND r.reverses_entry_id = e.id
              WHERE e.tenant_id = :tenant_id AND e.external_ref = :ref',
            [':tenant_id' => $tenantId, ':ref' => $ref]
        );

        return $row === null ? null : ['id' => (int) $row['id'], 'account_id' => (int) $row['account_id'], 'kind' => (string) $row['kind'], 'reversed_by' => InventoryDb::int($row['reversed_by'])];
    }

    /**
     * One entry as {@see entries()} shows it.
     *
     * @return array<string, mixed>
     */
    public function entry(int $tenantId, int $accountId, int $entryId): array
    {
        return $this->entries($tenantId, $accountId, $entryId + 1, 1)['entries'][0] ?? throw LoyaltyRejectedException::notFound('Entry');
    }

    // ── writing ──────────────────────────────────────────────────────────

    /** Someone starts collecting, with nothing yet. Their account's id, also when they already do. */
    public function join(int $tenantId, int $programId, int $contactId): int
    {
        if ($this->programs->get($tenantId, $programId)['status'] !== 'live') {
            throw LoyaltyRejectedException::conflict('not_live', 'Nobody can join this programme now.');
        }

        return $this->db->transaction(fn (): int => $this->locked($tenantId, $programId, $contactId, true));
    }

    /**
     * Add stamps or points at the counter: so many, or what a purchase earns.
     *
     * @param array<array-key, mixed> $data `program_id`, `contact_id`, `points` or `amount_minor`, `note`, `external_ref`
     * @return Written
     */
    public function earn(int $tenantId, array $data, ?int $actor): array
    {
        $program = $this->programs->get($tenantId, self::id($data, 'program_id', 'Choose a programme'));
        if ($program['status'] !== 'live') {
            throw LoyaltyRejectedException::conflict('not_live', 'This programme isn\'t live, so nothing can be added.');
        }
        $points = $data['points'] ?? null;
        $amount = $data['amount_minor'] ?? null;
        if (($points === null) === ($amount === null)) {
            throw LoyaltyRejectedException::field('points', 'Say how many to add, or how much was spent', 'how_many');
        }
        $amount = $amount === null ? null : LoyaltyPrograms::whole($amount, 'amount_minor', 'Say how much was spent', 1, 1_000_000_000);
        $most = $program['most_at_once'];
        $points = $points === null ? null : LoyaltyPrograms::whole($points, 'points', 'Say how many to add', 1, $most);

        return $this->write($tenantId, $program, self::id($data, 'contact_id', 'Choose a customer'), 'earn', $data, $actor, function (LoyaltyBalance $has) use ($tenantId, $program, $points, $amount, $most): array {
            $points ??= LoyaltyPrograms::pointsFor($program, (int) $amount, $has->lifetime);
            if ($points < 1) {
                throw LoyaltyRejectedException::field('amount_minor', 'That is too little to earn a point.', 'too_little');
            }
            if ($points > $most) {
                throw LoyaltyRejectedException::field('amount_minor', 'That earns ' . number_format($points) . '. The most added at once is ' . number_format($most) . '.', 'too_much', ['count' => $points, 'most' => $most]);
            }

            return ['points' => $points, 'expires_at' => $this->endOfLastDay($tenantId, $program['expire_days'])];
        });
    }

    /**
     * Hand over a reward at the counter. No order is needed (MK.29).
     *
     * A code shows whose card it is, not who holds it. So whoever hands the
     * reward over asks the customer their name first and says so with
     * `checked: name`, unless the workspace turned that off (WHIT-1988). Only a
     * person can say so (`$byPerson`): `person_only` for a key, an app or a job.
     *
     * @param array<array-key, mixed> $data `reward_id`, `contact_id`, `checked`, `note`, `external_ref`
     * @return Written
     */
    public function redeem(int $tenantId, array $data, ?int $actor, bool $byPerson = false): array
    {
        $reward = $this->programs->reward($tenantId, self::id($data, 'reward_id', 'Choose a reward'));
        $program = $this->programs->get($tenantId, $reward['program_id']);
        if ($reward['archived'] || !in_array($program['status'], ['live', 'paused'], true)) {
            throw LoyaltyRejectedException::conflict('not_given', 'This reward isn\'t given any more.');
        }

        $checked = $data['checked'] ?? null;
        if ($checked !== null && $checked !== RedeemCheck::NAME) {
            throw LoyaltyRejectedException::field('checked', 'checked is "name", once you asked the customer their name');
        }
        $contactId = self::id($data, 'contact_id', 'Choose a customer');
        $byPerson = $byPerson && $actor !== null;

        return $this->write($tenantId, $program, $contactId, 'redeem', $data, $actor, function (LoyaltyBalance $has) use ($tenantId, $reward, $checked, $contactId, $byPerson): array {
            if ($has->balance < $reward['cost']) {
                throw new LoyaltyRejectedException(
                    'They need ' . number_format($reward['cost'] - $has->balance) . ' more for this reward.',
                    409,
                    ['code' => 'not_enough', 'balance' => $has->balance, 'cost' => $reward['cost']]
                );
            }
            // After the retry and the balance: nobody is asked their name for a reward they can't have.
            $asks = $this->asksName($tenantId);
            if (!$byPerson && ($asks || $checked !== null)) {
                throw new LoyaltyRejectedException('Only a person signed in to Whity can ask the customer their name and hand over this reward.', 403, ['code' => 'person_only']);
            }
            if ($checked === null && $asks) {
                $contact = $this->contact($tenantId, $contactId);
                throw new LoyaltyRejectedException(
                    'Ask the customer their name first, then hand over the reward.',
                    409,
                    ['code' => 'needs_check', 'name' => (string) $contact['name'], 'mobile_end' => RedeemCheck::mobileEnd((string) $contact['mobile'])]
                );
            }

            return ['points' => -$reward['cost'], 'reward_id' => $reward['id'], 'reward_names' => LocalizedText::encode($reward['names'])];
        });
    }

    /**
     * Put a balance right, up or down, and say why. It doesn't count towards a tier.
     *
     * @param array<array-key, mixed> $data `points` (below 0 takes away), `note`, `external_ref`
     * @return Written
     */
    public function adjust(int $tenantId, int $accountId, array $data, ?int $actor): array
    {
        $row = $this->row($tenantId, $accountId);
        $program = $this->programs->get($tenantId, (int) $row['program_id']);
        $points = LoyaltyPrograms::whole($data['points'] ?? null, 'points', 'Say how many to add or take away', -LoyaltyPrograms::MOST_POINTS, LoyaltyPrograms::MOST_POINTS);
        if ($points === 0) {
            throw LoyaltyRejectedException::field('points', 'Say how many to add or take away', 'how_many_change');
        }
        if (self::note($data) === '') {
            throw LoyaltyRejectedException::field('note', 'Say why, so others understand it later', 'no_reason');
        }

        return $this->write($tenantId, $program, (int) $row['contact_id'], 'adjust', $data, $actor, function (LoyaltyBalance $has) use ($tenantId, $program, $points): array {
            if ($has->balance + $points < 0) {
                throw LoyaltyRejectedException::field('points', 'They only have ' . number_format($has->balance) . '.', 'only_have', ['count' => $has->balance]);
            }

            return ['points' => $points, 'expires_at' => $points > 0 ? $this->endOfLastDay($tenantId, $program['expire_days']) : null];
        });
    }

    /**
     * Undo an entry with a new one. Once each; someone's own for a day, anyone's
     * with `$any` (`loyalty:manage`).
     *
     * @param array<array-key, mixed> $data `note`, `external_ref`
     * @return Written
     */
    public function reverse(int $tenantId, int $entryId, array $data, ?int $actor, bool $any): array
    {
        $entry = $this->db->one(
            'SELECT account_id, kind, points, created_by_profile_id, created_at FROM loy_entries WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $entryId]
        ) ?? throw LoyaltyRejectedException::notFound('Entry');
        if (!in_array($entry['kind'], ['earn', 'redeem', 'adjust'], true)) {
            throw LoyaltyRejectedException::conflict('not_undone', 'This can\'t be undone. Correct the balance instead.');
        }
        $own = $actor !== null && InventoryDb::int($entry['created_by_profile_id']) === $actor
            && (string) $entry['created_at'] >= self::utc($this->now()->modify('-' . self::UNDO_HOURS . ' hours'));
        if (!$any && !$own) {
            throw new LoyaltyRejectedException('You can undo what you did in the last ' . self::UNDO_HOURS . ' hours. Ask someone who manages loyalty to undo this one.', 403, ['code' => 'not_yours']);
        }
        $row = $this->row($tenantId, (int) $entry['account_id']);
        $program = $this->programs->get($tenantId, (int) $row['program_id']);
        $points = -(int) $entry['points'];

        return $this->write($tenantId, $program, (int) $row['contact_id'], 'reverse', $data, $actor, function (LoyaltyBalance $has) use ($tenantId, $entryId, $points): array {
            if ($this->db->one('SELECT id FROM loy_entries WHERE tenant_id = :tenant_id AND reverses_entry_id = :id', [':tenant_id' => $tenantId, ':id' => $entryId]) !== null) {
                throw LoyaltyRejectedException::conflict('undone', 'This was already undone.');
            }
            if ($points < 0 && $has->partlyExpired($entryId)) {
                throw LoyaltyRejectedException::conflict('expired', 'Some of these have expired already. Correct the balance instead.');
            }
            if ($has->balance + $points < 0) {
                throw LoyaltyRejectedException::conflict('used', 'They have used some of these already. Undo the reward first, or correct the balance.');
            }

            return ['points' => $points, 'reverses_entry_id' => $entryId];
        });
    }

    /**
     * Stamps or points earned on something else, such as a referral (WHIT-1551):
     * an `earn` entry whose subject is what earned it, and who pays for it
     * (`$fundedBy`, the workspace that runs the programme). `$ref` makes it
     * count once however often it is asked. Only while the programme is live.
     *
     * @return Written
     */
    public function grant(int $tenantId, int $programId, int $contactId, int $points, string $subjectType, int $subjectId, string $note, string $ref, ?int $fundedBy): array
    {
        $program = $this->programs->get($tenantId, $programId);
        if ($program['status'] !== 'live') {
            throw LoyaltyRejectedException::conflict('not_live', 'This programme is not live, so nothing can be added.');
        }
        $points = LoyaltyPrograms::whole($points, 'points', 'Say how many to add', 1, LoyaltyPrograms::MOST_POINTS);

        return $this->write($tenantId, $program, $contactId, 'earn', ['note' => $note, 'external_ref' => $ref], null, fn (LoyaltyBalance $has): array => [
            'points' => $points,
            'expires_at' => $this->endOfLastDay($tenantId, $program['expire_days']),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'funded_by_tenant_id' => $fundedBy,
        ]);
    }

    /**
     * The entries earned on one subject that nobody undid yet: what to take
     * back when it is refunded.
     *
     * @return list<array{id: int, account_id: int, points: int}>
     */
    public function earnedOn(int $tenantId, string $subjectType, int $subjectId): array
    {
        return array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'account_id' => (int) $r['account_id'], 'points' => (int) $r['points']],
            $this->db->all(
                'SELECT e.id, e.account_id, e.points FROM loy_entries e
                  WHERE e.tenant_id = :tenant_id AND e.subject_type = :type AND e.subject_id = :id AND e.kind = :earn
                    AND NOT EXISTS (SELECT 1 FROM loy_entries r WHERE r.tenant_id = e.tenant_id AND r.reverses_entry_id = e.id)
                  ORDER BY e.id',
                [':tenant_id' => $tenantId, ':type' => $subjectType, ':id' => $subjectId, ':earn' => 'earn']
            )
        );
    }

    /**
     * Take back an entry earned on a subject that was refunded: undo it, or,
     * when some of it was used or expired, take away what is left of it. How
     * many were taken back.
     */
    public function takeBack(int $tenantId, int $entryId, string $note): int
    {
        $entry = $this->db->one('SELECT account_id, points FROM loy_entries WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $entryId])
            ?? throw LoyaltyRejectedException::notFound('Entry');
        try {
            return -(int) $this->reverse($tenantId, $entryId, ['note' => $note, 'external_ref' => 'take-back:' . $entryId], null, true)['entry']['points'];
        } catch (LoyaltyRejectedException $e) {
            if (!in_array($e->extra['code'] ?? null, ['used', 'expired'], true)) {
                throw $e;
            }
        }
        $left = min((int) $entry['points'], (int) $this->get($tenantId, (int) $entry['account_id'])['balance']);
        if ($left < 1) {
            return 0;
        }
        $this->adjust($tenantId, (int) $entry['account_id'], ['points' => -$left, 'note' => $note, 'external_ref' => 'take-back:' . $entryId], null);

        return $left;
    }

    /**
     * Undo the entry an `external_ref` wrote, once: undoing again answers the
     * same reversal as repeated (WHIT-1576). Null when no entry has it.
     *
     * @return Written|null
     */
    public function reverseByRef(int $tenantId, string $ref, string $note, ?int $actor, bool $any): ?array
    {
        $entry = $this->entryForRef($tenantId, $ref);
        if ($entry === null) {
            return null;
        }
        if ($entry['reversed_by'] === null) {
            try {
                return $this->reverse($tenantId, $entry['id'], ['note' => $note], $actor, $any);
            } catch (LoyaltyRejectedException $e) {
                // Undone by someone else at the same moment: theirs is the answer.
                if (($e->extra['code'] ?? null) !== 'undone') {
                    throw $e;
                }
                $entry = $this->entryForRef($tenantId, $ref) ?? throw $e;
            }
        }
        $by = $entry['reversed_by'] ?? throw LoyaltyRejectedException::conflict('undone', 'This was already undone.');

        return ['account' => $this->get($tenantId, $entry['account_id']), 'entry' => $this->entry($tenantId, $entry['account_id'], $by), 'repeated' => true];
    }

    // ── the code ─────────────────────────────────────────────────────────

    /**
     * New codes for all of one customer's cards (WHIT-1988). The old ones stop
     * at once; what they have and what happened stay. Saved wallet cards are
     * told, as after any change.
     *
     * @param list<int> $contactIds the customer's own
     * @return list<int> the accounts that got one
     */
    public function newCodes(int $tenantId, array $contactIds): array
    {
        $ids = $this->db->transaction(function () use ($tenantId, $contactIds): array {
            $done = [];
            foreach ($contactIds as $contactId) {
                foreach ($this->idsForContact($tenantId, $contactId) as $id) {
                    $this->row($tenantId, $id, true);
                    $this->db->run(
                        'UPDATE loy_accounts SET code = :code WHERE tenant_id = :tenant_id AND id = :id',
                        [':code' => $this->freeCode($tenantId), ':tenant_id' => $tenantId, ':id' => $id]
                    );
                    $done[] = $id;
                }
            }

            return $done;
        });
        foreach ($ids as $id) {
            $this->changed($tenantId, $id);
        }

        return $ids;
    }

    private function freeCode(int $tenantId): string
    {
        do {
            $code = self::newCode();
        } while ($this->idForCode($tenantId, $code) !== null);

        return $code;
    }

    // ── expiry ───────────────────────────────────────────────────────────

    /**
     * Accounts with something past its last day, in any workspace.
     *
     * @return list<array{tenant_id: int, id: int}>
     */
    public function due(int $limit): array
    {
        // @tenant-guard-ignore: the hourly job's list, across workspaces; expire() then binds each one's own
        $sql = 'SELECT tenant_id, id FROM loy_accounts WHERE next_expires_at <= :now ORDER BY next_expires_at, id LIMIT :limit';

        return array_map(
            static fn (array $r): array => ['tenant_id' => (int) $r['tenant_id'], 'id' => (int) $r['id']],
            $this->db->all($sql, [':now' => self::utc($this->now()), ':limit' => $limit])
        );
    }

    /** Write what has expired on one account; how many. */
    public function expire(int $tenantId, int $accountId): int
    {
        $expired = $this->db->transaction(function () use ($tenantId, $accountId): int {
            $this->row($tenantId, $accountId, true);
            $entries = $this->ledger($tenantId, $accountId);
            $expired = $this->writeExpired($tenantId, $accountId, $entries);
            $this->project($tenantId, $accountId, $entries, null);

            return $expired;
        });
        $this->changed($tenantId, $accountId);

        return $expired;
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * One new entry, under the account's lock. `$decide` sees what there is now
     * and answers what to write, or refuses.
     *
     * @param Program $program
     * @param array<array-key, mixed> $data
     * @param callable(LoyaltyBalance): Write $decide
     * @return Written
     */
    private function write(int $tenantId, array $program, int $contactId, string $kind, array $data, ?int $actor, callable $decide): array
    {
        $note = self::note($data);
        $ref = $data['external_ref'] ?? null;
        if ($ref !== null && (!is_string($ref) || $ref === '' || strlen($ref) > 128)) {
            throw LoyaltyRejectedException::field('external_ref', 'external_ref is text of up to 128 characters');
        }
        $refUsed = LoyaltyRejectedException::conflict('external_ref', 'This external_ref was used for something else.');
        try {
            [$accountId, $entryId, $repeated, $lifetimes, $written] = $this->db->transaction(function () use ($tenantId, $program, $contactId, $kind, $note, $ref, $refUsed, $actor, $decide): array {
                $accountId = $this->locked($tenantId, $program['id'], $contactId, $kind === 'earn');
                if ($ref !== null) {
                    $done = $this->db->one('SELECT id, account_id, kind FROM loy_entries WHERE tenant_id = :tenant_id AND external_ref = :ref', [':tenant_id' => $tenantId, ':ref' => $ref]);
                    if ($done !== null) {
                        return (int) $done['account_id'] === $accountId && $done['kind'] === $kind ? [$accountId, (int) $done['id'], true, [0, 0], ['points' => 0]] : throw $refUsed;
                    }
                }
                $entries = $this->ledger($tenantId, $accountId);
                $this->writeExpired($tenantId, $accountId, $entries);
                $has = LoyaltyBalance::of($entries, self::utc($this->now()));
                $written = $decide($has);
                $entryId = $this->append($tenantId, $accountId, $kind, $written, $note, $ref, $actor, $entries);
                // Undoing a reward gives back what it cost with the last day it had, which may be past.
                $this->writeExpired($tenantId, $accountId, $entries);
                $this->project($tenantId, $accountId, $entries, self::utc($this->now()));

                return [$accountId, $entryId, false, [$has->lifetime, LoyaltyBalance::of($entries, self::utc($this->now()))->lifetime], $written];
            });
        } catch (\PDOException $e) {
            // The same reference, sent for two customers at the same moment.
            throw $ref !== null && InventoryDb::isUniqueViolation($e) ? $refUsed : $e;
        }
        if (!$repeated) {
            $this->changed($tenantId, $accountId);
        }
        $account = $this->get($tenantId, $accountId);
        if (!$repeated) {
            $this->tell($tenantId, $program, $account, $kind, $entryId, $written, $ref, $actor, $lifetimes);
        }

        return [
            'account' => $account,
            'entry' => $this->entry($tenantId, $accountId, $entryId),
            'repeated' => $repeated,
        ];
    }

    /**
     * Tell plugins what was written, once it is saved (WHIT-1577, SDK 1.212). A
     * listener that fails is logged; the entry stays.
     *
     * @param Program $program
     * @param array<string, mixed> $account
     * @param Write $written
     * @param array{0: int, 1: int} $lifetimes before and after
     */
    private function tell(int $tenantId, array $program, array $account, string $kind, int $entryId, array $written, ?string $ref, ?int $actor, array $lifetimes): void
    {
        $hooks = $this->hooks;
        if ($hooks === null) {
            return;
        }
        $who = ['tenant_id' => $tenantId, 'account_id' => $account['id'], 'program_id' => $program['id'], 'contact_id' => $account['contact']['id'], 'entry_id' => $entryId];
        $base = $who + ['points' => $written['points'], 'balance' => $account['balance'], 'lifetime' => $account['lifetime'], 'external_ref' => $ref, 'acting_profile_id' => $actor];
        $told = [];
        if ($kind === 'earn') {
            $told[Events::LOYALTY_EARNED] = $base;
        } elseif ($kind === 'redeem') {
            $told[Events::LOYALTY_REDEEMED] = $base + ['reward_id' => $written['reward_id'] ?? null];
        } elseif ($kind === 'reverse') {
            $undone = $this->db->one('SELECT kind, external_ref FROM loy_entries WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $written['reverses_entry_id'] ?? 0]);
            $told[Events::LOYALTY_REVERSED] = $base + [
                'reverses_entry_id' => $written['reverses_entry_id'] ?? null,
                'reversed_kind' => $undone['kind'] ?? null,
                'reversed_external_ref' => $undone['external_ref'] ?? null,
            ];
        }
        [$was, $is] = [LoyaltyPrograms::tier($program, $lifetimes[0])['now'], LoyaltyPrograms::tier($program, $lifetimes[1])['now']];
        if (($was['from'] ?? null) !== ($is['from'] ?? null)) {
            $tier = static fn (?array $t): ?array => $t === null ? null : ['from' => $t['from'], 'names' => $t['names']];
            $told[Events::LOYALTY_TIER_CHANGED] = $who + ['lifetime' => $lifetimes[1], 'tier' => $tier($is), 'previous_tier' => $tier($was), 'acting_profile_id' => $actor];
        }
        foreach ($told as $event => $payload) {
            // Apart, so a listener that throws doesn't keep the queued one from being told.
            foreach ([fn () => $hooks->dispatch($event, $payload), fn () => $hooks->dispatchAsync($event . '.async', $payload)] as $say) {
                try {
                    $say();
                } catch (\Throwable $e) {
                    ScrubbedErrorLog::failure('[Loyalty] ' . $event . ' could not be told', $e);
                }
            }
        }
    }

    private function changed(int $tenantId, int $accountId): void
    {
        if ($this->changed !== null) {
            ($this->changed)($tenantId, $accountId);
        }
    }

    /**
     * @param Write $write
     * @param list<Entry> $entries
     */
    private function append(int $tenantId, int $accountId, string $kind, array $write, string $note, ?string $ref, ?int $actor, array &$entries): int
    {
        $expiresAt = $write['expires_at'] ?? null;
        $reverses = $write['reverses_entry_id'] ?? null;
        $id = $this->db->insert(
            'INSERT INTO loy_entries (tenant_id, account_id, kind, points, reward_id, reward_names, reverses_entry_id, expires_at, note, subject_type, subject_id, funded_by_tenant_id, external_ref, ou_id, created_by_profile_id, created_at)
             VALUES (:tenant_id, :account_id, :kind, :points, :reward_id, :reward_names, :reverses, :expires_at, :note, :subject_type, :subject_id, :funded_by, :ref, :ou_id, :actor, :now)',
            [
                ':tenant_id' => $tenantId, ':account_id' => $accountId, ':kind' => $kind, ':points' => $write['points'],
                ':reward_id' => $write['reward_id'] ?? null, ':reward_names' => $write['reward_names'] ?? null, ':reverses' => $reverses,
                ':expires_at' => $expiresAt, ':note' => $note, ':ref' => $ref,
                ':subject_type' => $write['subject_type'] ?? null, ':subject_id' => $write['subject_id'] ?? null, ':funded_by' => $write['funded_by_tenant_id'] ?? null, ':ou_id' => $this->branchOf($tenantId, $actor), ':actor' => $actor, ':now' => self::utc($this->now()),
            ]
        );
        $entries[] = ['id' => $id, 'kind' => $kind, 'points' => $write['points'], 'expires_at' => $expiresAt, 'reverses_entry_id' => $reverses];

        return $id;
    }

    /** The branch someone works in now, kept on what they write: where the calendar has them, else their membership's. */
    private function branchOf(int $tenantId, ?int $actor): ?int
    {
        return $actor === null ? null : InventoryDb::int($this->db->one(
            'SELECT COALESCE(s.unit_id, m.ou_id) AS ou_id
               FROM memberships m LEFT JOIN calendar_staff s ON s.tenant_id = m.tenant_id AND s.profile_id = m.profile_id
              WHERE m.tenant_id = :tenant_id AND m.profile_id = :actor ORDER BY m.id LIMIT 1',
            [':tenant_id' => $tenantId, ':actor' => $actor]
        )['ou_id'] ?? null);
    }

    /** @param list<Entry> $entries */
    private function writeExpired(int $tenantId, int $accountId, array &$entries): int
    {
        $due = LoyaltyBalance::of($entries, self::utc($this->now()))->due;
        if ($due > 0) {
            $this->append($tenantId, $accountId, 'expire', ['points' => -$due], '', null, null, $entries);
        }

        return $due;
    }

    /** @param list<Entry> $entries */
    private function project(int $tenantId, int $accountId, array $entries, ?string $lastEntryAt): void
    {
        $is = LoyaltyBalance::of($entries, self::utc($this->now()));
        $this->db->run(
            'UPDATE loy_accounts SET balance = :balance, lifetime = :lifetime, next_expires_at = :next_at, next_expires = :next' . ($lastEntryAt === null ? '' : ', last_entry_at = :last') . '
              WHERE tenant_id = :tenant_id AND id = :id',
            [
                ':tenant_id' => $tenantId, ':id' => $accountId, ':balance' => $is->balance, ':lifetime' => $is->lifetime,
                ':next_at' => $is->nextExpiresAt, ':next' => $is->nextExpires,
            ] + ($lastEntryAt === null ? [] : [':last' => $lastEntryAt])
        );
    }

    /** @return list<Entry> */
    private function ledger(int $tenantId, int $accountId): array
    {
        return array_map(
            static fn (array $r): array => [
                'id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'points' => (int) $r['points'],
                'expires_at' => $r['expires_at'] !== null ? (string) $r['expires_at'] : null, 'reverses_entry_id' => InventoryDb::int($r['reverses_entry_id']),
            ],
            $this->db->all('SELECT id, kind, points, expires_at, reverses_entry_id FROM loy_entries WHERE tenant_id = :tenant_id AND account_id = :account_id ORDER BY id', [':tenant_id' => $tenantId, ':account_id' => $accountId])
        );
    }

    /** The customer's account in a programme, locked until the transaction ends. */
    private function locked(int $tenantId, int $programId, int $contactId, bool $make): int
    {
        $contact = $this->contact($tenantId, $contactId);
        $find = 'SELECT id FROM loy_accounts WHERE tenant_id = :tenant_id AND program_id = :program_id AND contact_id = :contact_id' . ($this->db->isPostgres() ? ' FOR UPDATE' : '');
        $params = [':tenant_id' => $tenantId, ':program_id' => $programId, ':contact_id' => $contactId];
        $row = $this->db->one($find, $params);
        if ($row === null && $make && $contact['archived_at'] !== null) {
            throw LoyaltyRejectedException::conflict('archived', 'This contact is archived. Bring them back first.');
        }
        while ($row === null && $make) {
            // When nothing is written, they joined at the same moment, or the code is someone else's.
            $this->db->run(
                'INSERT INTO loy_accounts (tenant_id, program_id, contact_id, code, created_at) VALUES (:tenant_id, :program_id, :contact_id, :code, :now) ON CONFLICT DO NOTHING',
                $params + [':code' => self::newCode(), ':now' => self::utc($this->now())]
            );
            $row = $this->db->one($find, $params);
        }

        return (int) ($row ?? throw LoyaltyRejectedException::conflict('not_enough', 'They haven\'t collected anything here yet.'))['id'];
    }

    /** @return array<string, mixed> */
    private function row(int $tenantId, int $id, bool $lock = false): array
    {
        return $this->db->one(self::SELECT . ' WHERE a.tenant_id = :tenant_id AND a.id = :id' . ($lock && $this->db->isPostgres() ? ' FOR UPDATE OF a' : ''), [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw LoyaltyRejectedException::notFound('Member');
    }

    /** @return array<string, mixed> */
    private function contact(int $tenantId, int $id): array
    {
        return $this->db->one('SELECT name, mobile, archived_at FROM contacts WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw LoyaltyRejectedException::notFound('Contact');
    }

    /**
     * @param array<string, mixed> $row
     * @param Program $program
     * @return array<string, mixed>
     */
    private function present(int $tenantId, array $row, array $program): array
    {
        $now = self::utc($this->now());
        [$balance, $nextAt, $next] = [(int) $row['balance'], $row['next_expires_at'] !== null ? (string) $row['next_expires_at'] : null, (int) $row['next_expires']];
        if ($nextAt !== null && $nextAt <= $now) {
            // Some ran out since the last entry, and the hourly job hasn't written it yet.
            $is = LoyaltyBalance::of($this->ledger($tenantId, (int) $row['id']), $now);
            [$balance, $nextAt, $next] = [$is->balance, $is->nextExpiresAt, $is->nextExpires];
        }
        $tier = LoyaltyPrograms::tier($program, (int) $row['lifetime']);

        return [
            'id' => (int) $row['id'],
            'program_id' => $program['id'],
            'kind' => $program['kind'],
            'contact' => ['id' => (int) $row['contact_id'], 'name' => (string) $row['contact_name'], 'mobile' => (string) $row['contact_mobile'], 'archived' => $row['contact_archived_at'] !== null],
            'code' => (string) $row['code'],
            'balance' => $balance,
            'lifetime' => (int) $row['lifetime'],
            'tier' => $tier['now'],
            'next_tier' => $tier['next'],
            'expires_next' => $nextAt === null ? null : ['points' => $next, 'on' => $this->lastDay($tenantId, $nextAt)],
            'last_entry_at' => $row['last_entry_at'] === null ? null : self::iso((string) $row['last_entry_at']),
            'joined_at' => self::iso((string) $row['created_at']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentEntry(int $tenantId, array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'points' => (int) $row['points'],
            'reward_names' => $row['reward_names'] === null ? null : LocalizedText::decode($row['reward_names']),
            'reverses_entry_id' => InventoryDb::int($row['reverses_entry_id']),
            'reversed' => $row['reversed_by'] !== null,
            'expires_on' => $row['expires_at'] === null ? null : $this->lastDay($tenantId, (string) $row['expires_at']),
            'note' => (string) $row['note'],
            'by' => $row['created_by_profile_id'] === null ? null : ['profile_id' => (int) $row['created_by_profile_id'], 'name' => (string) ($row['by_name'] ?? '')],
            'at' => self::iso((string) $row['created_at']),
        ];
    }

    /** The end of the last day, where the workspace is: today and `$days` more. */
    private function endOfLastDay(int $tenantId, ?int $days): ?string
    {
        return $days === null ? null : self::utc($this->now()->setTimezone($this->zoneOf($tenantId))->modify('+' . ($days + 1) . ' days')->setTime(0, 0));
    }

    /** The last day something can be used, `YYYY-MM-DD`, where the workspace is. */
    private function lastDay(int $tenantId, string $expiresAt): string
    {
        return (new DateTimeImmutable($expiresAt, new DateTimeZone('UTC')))->modify('-1 second')->setTimezone($this->zoneOf($tenantId))->format('Y-m-d');
    }

    private function zoneOf(int $tenantId): DateTimeZone
    {
        try {
            return new DateTimeZone($this->zone === null ? 'UTC' : ($this->zone)($tenantId));
        } catch (\Exception) {
            return new DateTimeZone('UTC');
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock === null ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : ($this->clock)();
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** A time as it is kept, as the API writes it. */
    public static function iso(string $at): string
    {
        return (new DateTimeImmutable($at, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }

    /** @param array<array-key, mixed> $data */
    private static function id(array $data, string $field, string $message): int
    {
        $id = $data[$field] ?? null;

        return is_int($id) && $id > 0 ? $id : throw LoyaltyRejectedException::field($field, $message, 'choose_' . $field);
    }

    /** @param array<array-key, mixed> $data */
    private static function note(array $data): string
    {
        $note = is_string($data['note'] ?? null) ? trim($data['note']) : '';

        return mb_strlen($note) > self::NOTE_MAX ? throw LoyaltyRejectedException::field('note', 'Keep the note under ' . self::NOTE_MAX . ' characters', 'note_long', ['most' => self::NOTE_MAX]) : $note;
    }

    private static function newCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)];
        }

        return $code;
    }
}
