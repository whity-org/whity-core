<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty\Referrals;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Core\Catalogue\IssuedCoupons;
use Whity\Core\Contacts\PhoneNumber;
use Whity\Core\Db\DbBool;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Loyalty\LoyaltyAccounts;
use Whity\Core\Loyalty\LoyaltyRejectedException;
use Whity\Sdk\Promotions\NewCoupon;

/**
 * Customer referrals (WHIT-1551): a customer invites a friend with their code,
 * and both earn a perk once the friend buys.
 *
 * 1. INVITE. Each customer has a code; the link is `/@handle/r/{code}`. Whity
 *    sends nothing: the customer copies it, shares it on WhatsApp or shows a QR
 *    code (owner answer 4). Staff can type a code at the counter.
 * 2. JOIN. {@see attribute()} links the friend to whoever invited them. As in
 *    {@see \Whity\Core\Affiliate\AffiliateAttribution}, a code never breaks a
 *    sign-up: whatever is wrong with it is only logged, with its reason.
 * 3. QUALIFY. The friend's first paid invoice at or above the least amount,
 *    within so many days of joining ({@see invoicePaid()}). Joining alone earns
 *    nothing (owner answer 2).
 * 4. REWARD. Allowed: the perks are written at once. Ask first: it waits in
 *    Waiting for you. Off: it is recorded and nobody gets anything.
 * 5. REVERSE. When the invoice is credited below the least amount, or its
 *    payment bounces, both perks are taken back.
 *
 * FRAUD GUARDS, all here and each tested: nobody refers themselves (the same
 * contact, sign-in, email or mobile); a friend whose mobile is already another
 * customer's is refused; staff never earn as referrers; a friend who already
 * bought is not new, so a code can't be added after the first paid invoice
 * (owner answer 6); one referrer per friend; the monthly cap is checked when the
 * perk is written; and a code that is unknown, expired or revoked gets the same
 * answer, behind a rate limit where people can type one.
 *
 * Perks are loyalty entries whose subject is the attribution, so the ledger
 * keeps them append-only, and coupons through the coupon SDK, once per side.
 * Their cost is the workspace's that runs the programme (owner answer 5).
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 *
 * @phpstan-import-type Settings from ReferralSettings
 * @phpstan-import-type Perk from ReferralSettings
 * @phpstan-type Outcome array{result: 'joined'|'rejected', reason: string|null, attribution_id: int|null}
 */
final class Referrals
{
    /** The subject of a perk's loyalty entry, and the start of its coupon's source. */
    public const SUBJECT = 'referral';
    public const SOURCES = ['link', 'counter', 'signup'];
    public const STATUSES = ['joined', 'qualified', 'rewarded', 'rejected', 'reversed'];

    /** Why an attribution or a code was refused, as logged. */
    public const REASONS = [
        'off', 'bad_code', 'self', 'staff', 'phone_taken', 'already_customer', 'already_referred',
        'too_late', 'monthly_cap', 'declined', 'no_sign_in', 'not_live',
    ];

    /** No 0, O, 1, I or L: people read these out loud. */
    private const CODE_LETTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH = 8;
    private const MOST_PER_PAGE = 200;

    /**
     * @param \Closure(int): string $zone the workspace's time zone: a month is the workspace's
     * @param (\Closure(int, array<string, mixed>): void)|null $qualified told after a friend qualifies: `referral.qualified`
     * @param (\Closure(): DateTimeImmutable)|null $clock in UTC
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly ReferralSettings $settings,
        private readonly LoyaltyAccounts $accounts,
        private readonly ?IssuedCoupons $coupons,
        private readonly \Closure $zone,
        private readonly ?\Closure $qualified = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function settings(): ReferralSettings
    {
        return $this->settings;
    }

    // ── codes ────────────────────────────────────────────────────────────

    /**
     * A customer's code, made the first time it is asked for and again when the
     * last one ran out.
     *
     * @return array{id: int, code: string, expires_at: string|null}
     */
    public function codeFor(int $tenantId, int $contactId, ?int $profileId = null): array
    {
        $contact = $this->contact($tenantId, $contactId) ?? throw LoyaltyRejectedException::notFound('Contact');
        $profileId ??= InventoryDb::int($contact['profile_id']);
        $now = self::utc($this->now());

        return $this->db->transaction(function () use ($tenantId, $contactId, $profileId, $now): array {
            $live = $this->db->one(
                'SELECT id, code, expires_at FROM referral_codes WHERE tenant_id = :tenant_id AND contact_id = :contact_id AND revoked_at IS NULL',
                [':tenant_id' => $tenantId, ':contact_id' => $contactId]
            );
            if ($live !== null && ($live['expires_at'] === null || (string) $live['expires_at'] > $now)) {
                return self::code($live);
            }
            if ($live !== null) {
                $this->db->run('UPDATE referral_codes SET revoked_at = :now WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => (int) $live['id'], ':now' => $now]);
            }
            $days = $this->settings->get($tenantId)['code_valid_days'];
            $settings = $this->settings->get($tenantId);
            for ($try = 0; $try < 5; $try++) {
                $this->db->run(
                    'INSERT INTO referral_codes (tenant_id, program_id, contact_id, profile_id, code, created_at, expires_at)
                     VALUES (:tenant_id, :program_id, :contact_id, :profile_id, :code, :now, :expires_at) ON CONFLICT DO NOTHING',
                    [
                        ':tenant_id' => $tenantId, ':program_id' => $settings['program_id'], ':contact_id' => $contactId, ':profile_id' => $profileId,
                        ':code' => self::newCode(), ':now' => $now, ':expires_at' => $days === null ? null : self::utc($this->now()->modify('+' . $days . ' days')),
                    ]
                );
                $made = $this->db->one(
                    'SELECT id, code, expires_at FROM referral_codes WHERE tenant_id = :tenant_id AND contact_id = :contact_id AND revoked_at IS NULL',
                    [':tenant_id' => $tenantId, ':contact_id' => $contactId]
                );
                if ($made !== null) {
                    return self::code($made);
                }
            }

            throw new \RuntimeException('No free referral code was found');
        });
    }

    /**
     * Whether a code can be used now. Unknown, expired and revoked are the same
     * null, so nobody learns which codes exist.
     *
     * @return array{id: int, contact_id: int, profile_id: int|null}|null
     */
    public function find(int $tenantId, string $code): ?array
    {
        $code = self::tidy($code);
        if ($code === '') {
            return null;
        }
        $row = $this->db->one(
            'SELECT id, contact_id, profile_id, expires_at FROM referral_codes WHERE tenant_id = :tenant_id AND code = :code AND revoked_at IS NULL',
            [':tenant_id' => $tenantId, ':code' => $code]
        );
        if ($row === null || ($row['expires_at'] !== null && (string) $row['expires_at'] <= self::utc($this->now()))) {
            return null;
        }

        return ['id' => (int) $row['id'], 'contact_id' => (int) $row['contact_id'], 'profile_id' => InventoryDb::int($row['profile_id'])];
    }

    /** Someone opened a customer's link. Counted when the code is good; nothing else is said. */
    public function opened(int $tenantId, string $code): void
    {
        $found = $this->settings->get($tenantId)['enabled'] ? $this->find($tenantId, $code) : null;
        if ($found !== null) {
            $this->log($tenantId, 'opened', $found['id'], null, null, null);
        }
    }

    // ── joining ──────────────────────────────────────────────────────────

    /**
     * Link a friend to whoever invited them. Never throws for the code or the
     * people: a refusal is logged with its reason and answered as `rejected`.
     *
     * @param 'link'|'counter'|'signup' $source
     * @return Outcome
     */
    public function attribute(int $tenantId, string $code, int $friendContactId, ?int $friendProfileId, string $source, ?int $actor = null): array
    {
        $found = $this->find($tenantId, $code);
        if ($source === 'counter') {
            $this->log($tenantId, 'entered', $found['id'] ?? null, null, null, $actor);
        }
        $refuse = function (string $reason) use ($tenantId, $found, $actor): array {
            $this->log($tenantId, 'rejected', $found['id'] ?? null, null, $reason, $actor);

            return ['result' => 'rejected', 'reason' => $reason, 'attribution_id' => null];
        };
        if (!$this->settings->get($tenantId)['enabled']) {
            return $refuse('off');
        }
        if ($found === null) {
            return $refuse('bad_code');
        }
        $friend = $this->contact($tenantId, $friendContactId);
        $referrer = $this->contact($tenantId, $found['contact_id']);
        if ($friend === null || $referrer === null) {
            return $refuse('bad_code');
        }
        $friendProfileId ??= InventoryDb::int($friend['profile_id']);
        $referrerProfileId = $found['profile_id'] ?? InventoryDb::int($referrer['profile_id']);

        if ($this->attributionOf($tenantId, $friendContactId) !== null) {
            return $refuse('already_referred');
        }
        if (self::same($friend, $referrer, $friendProfileId, $referrerProfileId)) {
            return $refuse('self');
        }
        if ($referrerProfileId !== null && $this->isStaff($tenantId, $referrerProfileId)) {
            return $refuse('staff');
        }
        if ($this->phoneTaken($tenantId, $friend)) {
            return $refuse('phone_taken');
        }
        if ($this->hasBought($tenantId, $friendContactId, null)) {
            return $refuse('already_customer');
        }

        try {
            $id = $this->db->insert(
                'INSERT INTO referral_attributions (tenant_id, code_id, referrer_contact_id, friend_contact_id, friend_profile_id, source, status, created_by_profile_id, joined_at)
                 VALUES (:tenant_id, :code_id, :referrer, :friend, :friend_profile, :source, \'joined\', :actor, :now)',
                [
                    ':tenant_id' => $tenantId, ':code_id' => $found['id'], ':referrer' => $found['contact_id'], ':friend' => $friendContactId,
                    ':friend_profile' => $friendProfileId, ':source' => $source, ':actor' => $actor, ':now' => self::utc($this->now()),
                ]
            );
        } catch (\PDOException $e) {
            // One referrer per friend: whoever was first keeps them.
            if (InventoryDb::isUniqueViolation($e)) {
                return $refuse('already_referred');
            }
            throw $e;
        }

        return ['result' => 'joined', 'reason' => null, 'attribution_id' => $id];
    }

    // ── qualifying ───────────────────────────────────────────────────────

    /**
     * An invoice was paid (`accounting.invoice.paid`): the friend qualifies when
     * it is a sale, at or above the least amount in the programme's currency,
     * within the days after joining. Past those days they never will.
     *
     * @param array<string, mixed> $invoice `kind`, `invoice_id`, `contact_id`, `total_minor`, `currency`
     */
    public function invoicePaid(int $tenantId, array $invoice): ?int
    {
        if (($invoice['kind'] ?? null) !== 'sale' || !is_int($invoice['contact_id'] ?? null) || !is_int($invoice['invoice_id'] ?? null)) {
            return null;
        }
        $attribution = $this->attributionOf($tenantId, $invoice['contact_id']);
        if ($attribution === null || $attribution['status'] !== 'joined') {
            return null;
        }
        $id = (int) $attribution['id'];
        $settings = $this->settings->get($tenantId);
        $now = $this->now();
        $until = (new DateTimeImmutable((string) $attribution['joined_at'], new DateTimeZone('UTC')))->modify('+' . $settings['qualify_days'] . ' days');
        if ($now > $until) {
            $this->reject($tenantId, $id, 'too_late', null);

            return null;
        }
        $amount = (int) ($invoice['total_minor'] ?? 0);
        if (($invoice['currency'] ?? null) !== $settings['currency'] || $amount < $settings['min_amount_minor']) {
            return null;
        }

        $moved = $this->db->run(
            'UPDATE referral_attributions SET status = \'qualified\', qualified_at = :now, qualifying_subject_type = \'invoice\', qualifying_subject_id = :invoice,
                    qualifying_amount_minor = :amount, currency = :currency, awaiting_approval = :waits
              WHERE tenant_id = :tenant_id AND id = :id AND status = \'joined\'',
            [
                ':tenant_id' => $tenantId, ':id' => $id, ':now' => self::utc($now), ':invoice' => $invoice['invoice_id'], ':amount' => $amount,
                ':currency' => $settings['currency'], ':waits' => $settings['approval'] === 'ask_first',
            ]
        )->rowCount();
        if ($moved === 0) {
            // Another payment qualified them at the same moment.
            return null;
        }
        if ($this->qualified !== null) {
            try {
                ($this->qualified)($tenantId, $this->hookPayload($tenantId, $id));
            } catch (\Throwable $e) {
                \Whity\Core\Log\ScrubbedErrorLog::failure('[referrals] referral.qualified listener failed', $e);
            }
        }
        if ($settings['approval'] === 'allowed') {
            $this->give($tenantId, $id, null);
        }

        return $id;
    }

    /**
     * An invoice was credited (`accounting.invoice.credited`): when what is left
     * of it is under the least amount, the perks are taken back.
     */
    public function invoiceCredited(int $tenantId, int $invoiceId): void
    {
        $invoice = $this->db->one('SELECT total_minor, credited_minor FROM acc_invoices WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $invoiceId]);
        if ($invoice === null) {
            return;
        }
        $left = (int) $invoice['total_minor'] - (int) $invoice['credited_minor'];
        foreach ($this->onInvoice($tenantId, $invoiceId) as $attribution) {
            if ($left <= 0 || $left < (int) $this->settings->get($tenantId)['min_amount_minor']) {
                $this->reverse($tenantId, (int) $attribution['id']);
            }
        }
    }

    /** A payment of the invoice bounced (`accounting.cheque.bounced`): it was never paid. */
    public function invoiceUnpaid(int $tenantId, int $invoiceId): void
    {
        foreach ($this->onInvoice($tenantId, $invoiceId) as $attribution) {
            $this->reverse($tenantId, (int) $attribution['id']);
        }
    }

    // ── perks ────────────────────────────────────────────────────────────

    /**
     * A person gives the perks that wait for them.
     *
     * @return array<string, mixed>
     */
    public function approve(int $tenantId, int $id, int $actor): array
    {
        $row = $this->row($tenantId, $id);
        if ($row['status'] !== 'qualified' || !DbBool::of($row['awaiting_approval'])) {
            throw LoyaltyRejectedException::conflict('not_waiting', 'This referral isn\'t waiting for anyone.');
        }
        $this->give($tenantId, $id, $actor);

        return $this->get($tenantId, $id);
    }

    /**
     * A person refuses the perks that wait for them.
     *
     * @return array<string, mixed>
     */
    public function decline(int $tenantId, int $id, int $actor): array
    {
        $row = $this->row($tenantId, $id);
        if ($row['status'] !== 'qualified' || !DbBool::of($row['awaiting_approval'])) {
            throw LoyaltyRejectedException::conflict('not_waiting', 'This referral isn\'t waiting for anyone.');
        }
        $this->reject($tenantId, $id, 'declined', $actor);

        return $this->get($tenantId, $id);
    }

    /**
     * Write both perks, once. The monthly cap is counted here, under a lock on
     * the referrer's attributions, so two at once can't both slip under it.
     */
    private function give(int $tenantId, int $id, ?int $actor): void
    {
        $settings = $this->settings->get($tenantId);
        $this->db->transaction(function () use ($tenantId, $id, $actor, $settings): string {
            $row = $this->row($tenantId, $id, true);
            if ($row['status'] !== 'qualified') {
                return 'done';
            }
            $referrer = (int) $row['referrer_contact_id'];
            if ($settings['monthly_cap'] !== null) {
                if ($this->db->isPostgres()) {
                    $this->db->all('SELECT id FROM referral_attributions WHERE tenant_id = :tenant_id AND referrer_contact_id = :referrer FOR UPDATE', [':tenant_id' => $tenantId, ':referrer' => $referrer]);
                }
                $monthStart = $this->now()->setTimezone($this->zoneOf($tenantId))->modify('first day of this month')->setTime(0, 0);
                $given = (int) ($this->db->one(
                    'SELECT COUNT(*) AS n FROM referral_attributions WHERE tenant_id = :tenant_id AND referrer_contact_id = :referrer AND status IN (\'rewarded\', \'reversed\') AND rewarded_at >= :from',
                    [':tenant_id' => $tenantId, ':referrer' => $referrer, ':from' => self::utc($monthStart)]
                )['n'] ?? 0);
                if ($given >= $settings['monthly_cap']) {
                    $this->reject($tenantId, $id, 'monthly_cap', $actor);

                    return 'capped';
                }
            }

            $cost = 0;
            foreach (['referrer' => [$referrer, $settings['referrer_perk']], 'friend' => [(int) $row['friend_contact_id'], $settings['friend_perk']]] as $side => [$contactId, $perk]) {
                $cost += $this->perk($tenantId, $id, $row, $side, $contactId, $perk, $settings);
            }
            $this->db->run(
                'UPDATE referral_attributions SET status = \'rewarded\', awaiting_approval = :no, rewarded_at = :now, cost_minor = :cost, funded_by_tenant_id = :tenant_id, decided_by_profile_id = :actor
                  WHERE tenant_id = :tenant_id AND id = :id',
                [':tenant_id' => $tenantId, ':id' => $id, ':no' => false, ':now' => self::utc($this->now()), ':cost' => $cost, ':actor' => $actor]
            );

            return 'given';
        });
    }

    /**
     * One side's perk; its money value.
     *
     * @param array<string, mixed> $row
     * @param Perk $perk
     * @param Settings $settings
     */
    private function perk(int $tenantId, int $id, array $row, string $side, int $contactId, array $perk, array $settings): int
    {
        if ($perk['kind'] === 'none') {
            return 0;
        }
        if ($perk['kind'] === 'discount') {
            $profileId = $side === 'friend' ? InventoryDb::int($row['friend_profile_id']) : null;
            $profileId ??= InventoryDb::int($this->contact($tenantId, $contactId)['profile_id'] ?? null);
            if ($profileId === null || $this->coupons === null) {
                // A coupon is a sign-in's own: someone known only at the counter can't hold one.
                $this->log($tenantId, 'rejected', (int) $row['code_id'], $id, 'no_sign_in', null);

                return 0;
            }
            $days = $perk['valid_days'] ?? null;
            $this->coupons->issue($tenantId, new NewCoupon(
                profileId: $profileId,
                sourceType: self::SUBJECT . '.' . $side,
                sourceId: $id,
                name: $side === 'friend' ? ['en' => 'Welcome, from a friend', 'ar' => 'أهلاً بك، من صديق'] : ['en' => 'Thanks for inviting a friend', 'ar' => 'شكراً لدعوة صديق'],
                percentBp: $perk['percent_bp'] ?? null,
                amountMinor: $perk['amount_minor'] ?? null,
                currency: isset($perk['amount_minor']) ? $settings['currency'] : null,
                expiresAt: $days === null ? null : $this->now()->modify('+' . $days . ' days'),
                codePrefix: 'FRIEND',
            ));

            return isset($perk['amount_minor'])
                ? (int) $perk['amount_minor']
                : intdiv((int) ($row['qualifying_amount_minor'] ?? 0) * (int) ($perk['percent_bp'] ?? 0), 10_000);
        }

        $points = $this->settings->pointsOf($tenantId, $perk);
        if ($settings['program_id'] === null || $points < 1) {
            return 0;
        }
        try {
            $this->accounts->grant(
                $tenantId,
                $settings['program_id'],
                $contactId,
                $points,
                self::SUBJECT,
                $id,
                $side === 'friend' ? 'Referral: welcome' : 'Referral: a friend joined',
                'referral:' . $id . ':' . $side,
                $tenantId,
            );
        } catch (LoyaltyRejectedException $e) {
            // The programme was paused or ended since: logged, the other side still gets theirs.
            $this->log($tenantId, 'rejected', (int) $row['code_id'], $id, 'not_live', null);

            return 0;
        }

        return $points * $settings['point_value_minor'];
    }

    /** Take both perks back, once. One waiting or not given yet simply ends. */
    public function reverse(int $tenantId, int $id): void
    {
        $was = $this->db->transaction(function () use ($tenantId, $id): ?string {
            $row = $this->row($tenantId, $id, true);
            if (!in_array($row['status'], ['qualified', 'rewarded'], true)) {
                return null;
            }
            $this->db->run(
                'UPDATE referral_attributions SET status = \'reversed\', awaiting_approval = :no, reversed_at = :now WHERE tenant_id = :tenant_id AND id = :id',
                [':tenant_id' => $tenantId, ':id' => $id, ':no' => false, ':now' => self::utc($this->now())]
            );

            return (string) $row['status'];
        });
        if ($was !== 'rewarded') {
            return;
        }
        foreach ($this->accounts->earnedOn($tenantId, self::SUBJECT, $id) as $entry) {
            $this->accounts->takeBack($tenantId, $entry['id'], 'Referral: the purchase was refunded');
        }
        foreach (['referrer', 'friend'] as $side) {
            $this->coupons?->revoke($tenantId, self::SUBJECT . '.' . $side, $id);
        }
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * Attributions, the latest first.
     *
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(int $tenantId, ?string $status, ?int $contactId, int $limit, int $offset): array
    {
        $where = ' WHERE a.tenant_id = :tenant_id';
        $params = [':tenant_id' => $tenantId];
        if ($status === 'waiting') {
            $where .= ' AND a.status = \'qualified\' AND a.awaiting_approval = :yes';
            $params[':yes'] = true;
        } elseif ($status !== null) {
            $where .= ' AND a.status = :status';
            $params[':status'] = $status;
        }
        if ($contactId !== null) {
            $where .= ' AND (a.referrer_contact_id = :contact OR a.friend_contact_id = :contact)';
            $params[':contact'] = $contactId;
        }
        $total = (int) ($this->db->one('SELECT COUNT(*) AS n FROM referral_attributions a' . $where, $params)['n'] ?? 0);
        $rows = $this->db->all(
            self::SELECT . $where . ' ORDER BY a.id DESC LIMIT :limit OFFSET :offset',
            $params + [':limit' => max(1, min($limit, self::MOST_PER_PAGE)), ':offset' => max(0, $offset)]
        );

        return ['data' => array_map(fn (array $r): array => $this->present($tenantId, $r), $rows), 'total' => $total];
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        return $this->present($tenantId, $this->row($tenantId, $id));
    }

    /**
     * What a customer sees: their code, and how their friends are doing. No
     * friend's name: only counts.
     *
     * @return array{code: string, expires_at: string|null, joined: int, rewarded: int}
     */
    public function forCustomer(int $tenantId, int $contactId, ?int $profileId): array
    {
        $code = $this->codeFor($tenantId, $contactId, $profileId);
        $counts = $this->db->one(
            'SELECT COUNT(*) AS joined, SUM(CASE WHEN status = \'rewarded\' THEN 1 ELSE 0 END) AS rewarded
               FROM referral_attributions WHERE tenant_id = :tenant_id AND referrer_contact_id = :contact AND status <> \'rejected\'',
            [':tenant_id' => $tenantId, ':contact' => $contactId]
        );

        return ['code' => $code['code'], 'expires_at' => $code['expires_at'], 'joined' => (int) ($counts['joined'] ?? 0), 'rewarded' => (int) ($counts['rewarded'] ?? 0)];
    }

    /**
     * Invites, joins, qualified friends, perks and what they cost, between two
     * times.
     *
     * @return array{invites: int, opened: int, entered: int, joins: int, qualified: int, rewarded: int, perks: int, rejected: int, reversed: int, cost_minor: int, currency: string}
     */
    public function totals(int $tenantId, string $fromUtc, string $toUtc): array
    {
        $between = [':tenant_id' => $tenantId, ':from' => $fromUtc, ':to' => $toUtc];
        $events = [];
        foreach ($this->db->all('SELECT kind, COUNT(*) AS n FROM referral_events WHERE tenant_id = :tenant_id AND created_at >= :from AND created_at < :to GROUP BY kind', $between) as $r) {
            $events[(string) $r['kind']] = (int) $r['n'];
        }
        $count = fn (string $column, string $extra = ''): int => (int) ($this->db->one(
            "SELECT COUNT(*) AS n FROM referral_attributions WHERE tenant_id = :tenant_id AND {$column} >= :from AND {$column} < :to" . $extra,
            $between
        )['n'] ?? 0);
        $perks = (int) ($this->db->one(
            'SELECT COUNT(*) AS n FROM loy_entries WHERE tenant_id = :tenant_id AND subject_type = :subject AND kind = \'earn\' AND created_at >= :from AND created_at < :to',
            $between + [':subject' => self::SUBJECT]
        )['n'] ?? 0);
        $coupons = (int) ($this->db->one(
            'SELECT COUNT(*) AS n FROM promo_rules WHERE tenant_id = :tenant_id AND source_type IN (\'referral.referrer\', \'referral.friend\') AND created_at >= :from AND created_at < :to',
            $between
        )['n'] ?? 0);
        $cost = (int) ($this->db->one(
            'SELECT COALESCE(SUM(cost_minor), 0) AS c FROM referral_attributions WHERE tenant_id = :tenant_id AND status = \'rewarded\' AND rewarded_at >= :from AND rewarded_at < :to',
            $between
        )['c'] ?? 0);

        return [
            'invites' => ($events['opened'] ?? 0) + ($events['entered'] ?? 0),
            'opened' => $events['opened'] ?? 0,
            'entered' => $events['entered'] ?? 0,
            'joins' => $count('joined_at'),
            'qualified' => $count('qualified_at'),
            'rewarded' => $count('rewarded_at'),
            'perks' => $perks + $coupons,
            'rejected' => $events['rejected'] ?? 0,
            'reversed' => $count('reversed_at'),
            'cost_minor' => $cost,
            'currency' => $this->settings->get($tenantId)['currency'],
        ];
    }

    /**
     * The refusals, the latest first, each with its reason.
     *
     * @return list<array{at: string, reason: string, code: string|null}>
     */
    public function refusals(int $tenantId, int $limit = 50): array
    {
        return array_map(
            static fn (array $r): array => ['at' => LoyaltyAccounts::iso((string) $r['created_at']), 'reason' => (string) $r['reason'], 'code' => $r['code'] === null ? null : (string) $r['code']],
            $this->db->all(
                'SELECT e.created_at, e.reason, c.code FROM referral_events e LEFT JOIN referral_codes c ON c.id = e.code_id AND c.tenant_id = e.tenant_id
                  WHERE e.tenant_id = :tenant_id AND e.kind = \'rejected\' ORDER BY e.id DESC LIMIT :limit',
                [':tenant_id' => $tenantId, ':limit' => max(1, min($limit, self::MOST_PER_PAGE))]
            )
        );
    }

    /**
     * What a plugin and `referral.qualified` see.
     *
     * @return array<string, mixed>
     */
    public function hookPayload(int $tenantId, int $id): array
    {
        $row = $this->row($tenantId, $id);

        return [
            'tenant_id' => $tenantId,
            'attribution_id' => $id,
            'referrer_contact_id' => (int) $row['referrer_contact_id'],
            'friend_contact_id' => (int) $row['friend_contact_id'],
            'source' => (string) $row['source'],
            'status' => (string) $row['status'],
            'awaiting_approval' => DbBool::of($row['awaiting_approval']),
            'subject_type' => $row['qualifying_subject_type'] === null ? null : (string) $row['qualifying_subject_type'],
            'subject_id' => InventoryDb::int($row['qualifying_subject_id']),
            'amount_minor' => InventoryDb::int($row['qualifying_amount_minor']),
            'currency' => $row['currency'] === null ? null : (string) $row['currency'],
        ];
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private const SELECT = 'SELECT a.*, r.name AS referrer_name, f.name AS friend_name, c.code AS code
        FROM referral_attributions a
        JOIN contacts r ON r.id = a.referrer_contact_id AND r.tenant_id = a.tenant_id
        JOIN contacts f ON f.id = a.friend_contact_id AND f.tenant_id = a.tenant_id
        JOIN referral_codes c ON c.id = a.code_id AND c.tenant_id = a.tenant_id';

    /** @return array<string, mixed> */
    private function row(int $tenantId, int $id, bool $lock = false): array
    {
        return $this->db->one(
            'SELECT * FROM referral_attributions WHERE tenant_id = :tenant_id AND id = :id' . ($lock && $this->db->isPostgres() ? ' FOR UPDATE' : ''),
            [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw LoyaltyRejectedException::notFound('Referral');
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function present(int $tenantId, array $r): array
    {
        if (!isset($r['referrer_name'])) {
            $r = $this->db->one(self::SELECT . ' WHERE a.tenant_id = :tenant_id AND a.id = :id', [':tenant_id' => $tenantId, ':id' => (int) $r['id']]) ?? $r;
        }
        $at = static fn (mixed $v): ?string => $v === null ? null : LoyaltyAccounts::iso((string) $v);

        return [
            'id' => (int) $r['id'],
            'code' => (string) ($r['code'] ?? ''),
            'referrer' => ['contact_id' => (int) $r['referrer_contact_id'], 'name' => (string) ($r['referrer_name'] ?? '')],
            'friend' => ['contact_id' => (int) $r['friend_contact_id'], 'name' => (string) ($r['friend_name'] ?? '')],
            'source' => (string) $r['source'],
            'status' => (string) $r['status'],
            'awaiting_approval' => DbBool::of($r['awaiting_approval']),
            'reject_reason' => $r['reject_reason'] === null ? null : (string) $r['reject_reason'],
            'subject' => $r['qualifying_subject_id'] === null ? null : ['type' => (string) $r['qualifying_subject_type'], 'id' => (int) $r['qualifying_subject_id']],
            'amount_minor' => InventoryDb::int($r['qualifying_amount_minor']),
            'currency' => $r['currency'] === null ? null : (string) $r['currency'],
            'cost_minor' => (int) $r['cost_minor'],
            'joined_at' => (string) $at($r['joined_at']),
            'qualified_at' => $at($r['qualified_at']),
            'rewarded_at' => $at($r['rewarded_at']),
            'rejected_at' => $at($r['rejected_at']),
            'reversed_at' => $at($r['reversed_at']),
        ];
    }

    private function reject(int $tenantId, int $id, string $reason, ?int $actor): void
    {
        $this->db->run(
            'UPDATE referral_attributions SET status = \'rejected\', awaiting_approval = :no, reject_reason = :reason, rejected_at = :now, decided_by_profile_id = :actor
              WHERE tenant_id = :tenant_id AND id = :id AND status IN (\'joined\', \'qualified\')',
            [':tenant_id' => $tenantId, ':id' => $id, ':no' => false, ':reason' => $reason, ':now' => self::utc($this->now()), ':actor' => $actor]
        );
        $code = $this->db->one('SELECT code_id FROM referral_attributions WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        $this->log($tenantId, 'rejected', InventoryDb::int($code['code_id'] ?? null), $id, $reason, $actor);
    }

    private function log(int $tenantId, string $kind, ?int $codeId, ?int $attributionId, ?string $reason, ?int $actor): void
    {
        $this->db->run(
            'INSERT INTO referral_events (tenant_id, kind, code_id, attribution_id, reason, created_by_profile_id, created_at)
             VALUES (:tenant_id, :kind, :code_id, :attribution_id, :reason, :actor, :now)',
            [':tenant_id' => $tenantId, ':kind' => $kind, ':code_id' => $codeId, ':attribution_id' => $attributionId, ':reason' => $reason, ':actor' => $actor, ':now' => self::utc($this->now())]
        );
    }

    /** @return array<string, mixed>|null */
    private function attributionOf(int $tenantId, int $friendContactId): ?array
    {
        return $this->db->one('SELECT id, status, joined_at FROM referral_attributions WHERE tenant_id = :tenant_id AND friend_contact_id = :friend', [':tenant_id' => $tenantId, ':friend' => $friendContactId]);
    }

    /** @return list<array<string, mixed>> */
    private function onInvoice(int $tenantId, int $invoiceId): array
    {
        return $this->db->all(
            'SELECT id FROM referral_attributions WHERE tenant_id = :tenant_id AND qualifying_subject_type = \'invoice\' AND qualifying_subject_id = :invoice AND status IN (\'qualified\', \'rewarded\')',
            [':tenant_id' => $tenantId, ':invoice' => $invoiceId]
        );
    }

    /** Whether the contact is this workspace's. */
    public function hasContact(int $tenantId, int $id): bool
    {
        return $this->contact($tenantId, $id) !== null;
    }

    /** @return array<string, mixed>|null */
    private function contact(int $tenantId, int $id): ?array
    {
        return $this->db->one('SELECT id, name, email, mobile, profile_id, archived_at FROM contacts WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
    }

    /**
     * The same person: the same contact or sign-in, or the same email or mobile.
     *
     * @param array<string, mixed> $friend
     * @param array<string, mixed> $referrer
     */
    private static function same(array $friend, array $referrer, ?int $friendProfileId, ?int $referrerProfileId): bool
    {
        if ((int) $friend['id'] === (int) $referrer['id'] || ($friendProfileId !== null && $friendProfileId === $referrerProfileId)) {
            return true;
        }
        $email = static fn (array $c): string => strtolower(trim((string) ($c['email'] ?? '')));
        if ($email($friend) !== '' && $email($friend) === $email($referrer)) {
            return true;
        }
        $mobile = self::mobile($friend);

        return $mobile !== '' && $mobile === self::mobile($referrer);
    }

    /**
     * Another customer of the workspace already has the friend's mobile: two
     * accounts on one phone.
     *
     * @param array<string, mixed> $friend
     */
    private function phoneTaken(int $tenantId, array $friend): bool
    {
        $mobile = self::mobile($friend);
        if ($mobile === '') {
            return false;
        }
        foreach ($this->db->all(
            'SELECT mobile FROM contacts WHERE tenant_id = :tenant_id AND id <> :id AND is_customer = :yes AND mobile <> \'\'',
            [':tenant_id' => $tenantId, ':id' => (int) $friend['id'], ':yes' => true]
        ) as $other) {
            if (self::mobile($other) === $mobile) {
                return true;
            }
        }

        return false;
    }

    /** A paid sale invoice of the contact, other than `$except`: they bought here before. */
    private function hasBought(int $tenantId, int $contactId, ?int $except): bool
    {
        return $this->db->one(
            'SELECT id FROM acc_invoices WHERE tenant_id = :tenant_id AND contact_id = :contact AND kind = \'sale\' AND status IN (\'paid\', \'credited\') AND id <> :except LIMIT 1',
            [':tenant_id' => $tenantId, ':contact' => $contactId, ':except' => $except ?? 0]
        ) !== null;
    }

    /** Staff and members of the workspace never earn as referrers. */
    private function isStaff(int $tenantId, int $profileId): bool
    {
        return $this->db->one(
            'SELECT id FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile AND kind = \'member\' LIMIT 1',
            [':tenant_id' => $tenantId, ':profile' => $profileId]
        ) !== null;
    }

    /** @param array<string, mixed> $contact */
    private static function mobile(array $contact): string
    {
        $raw = trim((string) ($contact['mobile'] ?? ''));
        if ($raw === '') {
            return '';
        }
        $tidy = PhoneNumber::tidy($raw)['value'] ?? '';

        return $tidy !== '' ? $tidy : (preg_replace('/\D+/', '', $raw) ?? '');
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, code: string, expires_at: string|null}
     */
    private static function code(array $row): array
    {
        return ['id' => (int) $row['id'], 'code' => (string) $row['code'], 'expires_at' => $row['expires_at'] === null ? null : LoyaltyAccounts::iso((string) $row['expires_at'])];
    }

    /** A code as typed: spaces, dashes and case don't matter. */
    public static function tidy(string $code): string
    {
        $code = strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');

        return preg_match('/^[A-Z0-9]{4,12}$/D', $code) === 1 ? $code : '';
    }

    private static function newCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)];
        }

        return $code;
    }

    private function zoneOf(int $tenantId): DateTimeZone
    {
        try {
            return new DateTimeZone(($this->zone)($tenantId));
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
}
