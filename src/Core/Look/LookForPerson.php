<?php

declare(strict_types=1);

namespace Whity\Core\Look;

use PDO;

/**
 * Which look a person has while looks are compared (WHIT-1819, design section
 * 55 "Who gets which look").
 *
 * WHO: staff, an active `member`, in a workspace that takes part. Never a
 * customer or somebody private, and never in a workspace with a brand or look
 * of its own. Everybody else has the installation's look, as always.
 *
 * WHEN: given once, on the person's first page, and kept with their account: the
 * same on every device and in every workspace that takes part.
 *
 * HOW: at random, in blocks that each hold the exact shares, counted in the
 * workspace they are in, so a small one is split evenly too.
 */
final class LookForPerson
{
    /** @param \Closure(): string $today the day it is for the installation, Y-m-d */
    public function __construct(
        private readonly PDO $db,
        private readonly LookAudience $audience,
        private readonly \Closure $today,
    ) {
    }

    /**
     * Their look, given to them now if they have none yet. Null for somebody
     * outside the comparison, and when none runs.
     *
     * `ask`: they have had it long enough for the one question, and weren't asked yet.
     *
     * @return array{shown: string, given: string, looks: list<string>, ask: bool}|null
     */
    public function look(int $tenantId, int $profileId): ?array
    {
        $comparison = $this->running();
        if ($comparison === null || !$this->takesPart($comparison, $tenantId)) {
            return null;
        }
        $looks = self::looksOf($comparison);
        $id = (int) $comparison['id'];
        $today = ($this->today)();
        $row = $this->row($id, $profileId);
        if (!$this->audience->isStaff($tenantId, $profileId)) {
            return null;
        }
        if ($row === null) {
            if ($today > (string) $comparison['ends_on']) {
                return null; // Nobody new after the last day.
            }
            $given = self::pick(array_column($looks, 'share', 'skin'), $this->givenIn($id, $tenantId), random_int(0, 999_999) / 1_000_000);
            $stmt = $this->db->prepare(
                'INSERT INTO look_comparison_people (comparison_id, profile_id, drawn_in, given, shown, given_on, last_seen_on)
                 VALUES (:id, :pid, :tid, :given, :shown, :given_on, :seen) ON CONFLICT (comparison_id, profile_id) DO NOTHING'
            );
            $stmt->execute([':id' => $id, ':pid' => $profileId, ':tid' => $tenantId, ':given' => $given, ':shown' => $given, ':given_on' => $today, ':seen' => $today]);
            if ($stmt->rowCount() === 1) {
                LookCounts::add($this->db, $id, $given, LookCounts::DAYS, $today);
            }
            // Two tabs opened at once: whichever was first is what both get.
            $row = $this->row($id, $profileId);
            if ($row === null) {
                return null;
            }
        } elseif ((string) $row['last_seen_on'] < $today) {
            $stmt = $this->db->prepare('UPDATE look_comparison_people SET last_seen_on = :today WHERE comparison_id = :id AND profile_id = :pid AND last_seen_on < :before');
            $stmt->execute([':today' => $today, ':id' => $id, ':pid' => $profileId, ':before' => $today]);
            if ($stmt->rowCount() === 1) {
                LookCounts::add($this->db, $id, (string) $row['given'], LookCounts::DAYS, $today);
            }
        }

        $ask = $row['asked_on'] === null && $today <= (string) $comparison['ends_on']
            && $today >= (new \DateTimeImmutable((string) $row['given_on']))->modify('+' . LookMeasures::ASK_AFTER_DAYS . ' days')->format('Y-m-d');

        return ['shown' => (string) $row['shown'], 'given' => (string) $row['given'], 'looks' => array_column($looks, 'skin'), 'ask' => $ask];
    }

    /**
     * The look they were given in the comparison that runs, for what is measured. Never gives one.
     *
     * @return array{id: int, look: string}|null
     */
    public function given(int $tenantId, int $profileId): ?array
    {
        $comparison = $this->running();
        if ($comparison === null || !$this->takesPart($comparison, $tenantId) || !$this->audience->isStaff($tenantId, $profileId)) {
            return null;
        }
        $row = $this->row((int) $comparison['id'], $profileId);

        return $row === null ? null : ['id' => (int) $comparison['id'], 'look' => (string) $row['given']];
    }

    /** The look, if it is one of those compared now; null otherwise. */
    public function offered(?string $look): ?string
    {
        $comparison = $look === null || $look === '' ? null : $this->running();

        return $comparison !== null && in_array($look, array_column(self::looksOf($comparison), 'skin'), true) ? $look : null;
    }

    /**
     * They try the next look, or go back to their first.
     *
     * @return array{shown: string, given: string, looks: list<string>, ask: bool}
     */
    public function change(int $tenantId, int $profileId, string $to): array
    {
        if (!in_array($to, ['other', 'first'], true)) {
            throw new LookRefused('Use other or first.', 422);
        }
        $look = $this->look($tenantId, $profileId) ?? throw new LookRefused('There is no other look to try.', 404);
        $at = array_search($look['shown'], $look['looks'], true);
        $shown = $to === 'first' ? $look['given'] : $look['looks'][((int) $at + 1) % count($look['looks'])];
        $stmt = $this->db->prepare(
            "UPDATE look_comparison_people SET shown = :shown, tries = tries + :tried
              WHERE profile_id = :pid AND comparison_id = (SELECT id FROM look_comparisons WHERE status = 'running')"
        );
        $stmt->execute([':shown' => $shown, ':tried' => $shown === $look['given'] ? 0 : 1, ':pid' => $profileId]);

        return ['shown' => $shown] + $look;
    }

    /**
     * Which look the next person gets. In each block of people every look has
     * exactly its share: at 50 and 50 two looks are never more than one person apart.
     *
     * @param array<string, int> $shares look => its share, 100 together
     * @param array<string, int> $given  look => how many have it so far
     * @param float              $roll   At least 0 and under 1.
     */
    public static function pick(array $shares, array $given, float $roll): string
    {
        $divisor = 100;
        foreach ($shares as $share) {
            $divisor = self::gcd($share, $divisor);
        }
        $given = array_intersect_key($given, $shares);
        $blocks = intdiv(array_sum($given), intdiv(100, $divisor));
        $owed = [];
        foreach ($shares as $look => $share) {
            $owed[$look] = max(0, intdiv($share, $divisor) * ($blocks + 1) - ($given[$look] ?? 0));
        }
        $at = $roll * array_sum($owed);
        foreach ($owed as $look => $places) {
            if ($at < $places) {
                return (string) $look;
            }
            $at -= $places;
        }

        return (string) array_key_first($shares);
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{skin: string, share: int}>
     */
    public static function looksOf(array $row): array
    {
        $looks = json_decode((string) $row['looks'], true);

        return is_array($looks) ? array_values(array_map(static fn (array $look): array => ['skin' => (string) $look['skin'], 'share' => (int) $look['share']], $looks)) : [];
    }

    /**
     * @param array<string, mixed> $row
     * @return list<int>|null null for every workspace
     */
    public static function tenantsOf(array $row): ?array
    {
        $ids = $row['tenant_ids'] === null ? null : json_decode((string) $row['tenant_ids'], true);

        return is_array($ids) ? array_values(array_map(intval(...), $ids)) : null;
    }

    /** @return array<string, mixed>|null the one that runs and has begun */
    private function running(): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM look_comparisons WHERE status = 'running' AND starts_on <= :today");
        $stmt->execute([':today' => ($this->today)()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $comparison */
    private function takesPart(array $comparison, int $tenantId): bool
    {
        $tenants = self::tenantsOf($comparison);

        return $tenantId > 0 && ($tenants === null || in_array($tenantId, $tenants, true)) && $this->audience->ownLook($tenantId) === [];
    }

    /** @return array<string, mixed>|null */
    private function row(int $comparisonId, int $profileId): ?array
    {
        $stmt = $this->db->prepare('SELECT given, shown, given_on, last_seen_on, asked_on FROM look_comparison_people WHERE comparison_id = :id AND profile_id = :pid');
        $stmt->execute([':id' => $comparisonId, ':pid' => $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<string, int> */
    private function givenIn(int $comparisonId, int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT given, COUNT(*) AS people FROM look_comparison_people WHERE comparison_id = :id AND drawn_in = :tid GROUP BY given');
        $stmt->execute([':id' => $comparisonId, ':tid' => $tenantId]);

        return array_map(intval(...), array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'people', 'given'));
    }

    private static function gcd(int $a, int $b): int
    {
        return $b === 0 ? $a : self::gcd($b, $a % $b);
    }
}
