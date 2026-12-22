<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;

/**
 * The guided way as a test (WHIT-1707): who was given which version of a form, and
 * how long filling it in took them (`form_guided_runs`, migration 463).
 *
 * A person is given a version once and keeps it, on any device, whatever the share
 * becomes later. What they switched to since is `shown`; what they are compared by
 * is always `assigned`, so people leaving the guided way can't make it look better.
 *
 * Times and counts only. The browser reports how long the page was in use and which
 * section it is on; the server keeps no more than the clock allows since it last
 * heard, and every date is its own. Nothing here can stop somebody sending a form.
 */
final class GuidedRuns
{
    public const GUIDED = 'guided';
    public const NORMAL = 'normal';

    /** They had a draft from before they were given a version. */
    public const EXCLUDED_DRAFT = 'draft';
    /** They manage this workspace's forms, so this is a look, not an answer. */
    public const EXCLUDED_STAFF = 'staff';
    /** They are changing something they already sent. */
    public const EXCLUDED_EDIT = 'edit';

    /** Slack for a report that was on its way when the clock was read. */
    private const CLOCK_SLACK = 5;

    /** @var \Closure(): int */
    private readonly \Closure $now;

    /** @param (\Closure(): int)|null $now */
    public function __construct(private readonly PDO $db, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): int => time();
    }

    /**
     * Which version the next person gets.
     *
     * Random, but in blocks that each hold the exact share: at 50 the two versions
     * are never more than one person apart, so a small test is even too.
     *
     * @param int   $share  Of every 100 people, how many start guided.
     * @param int   $guided How many were given the guided way at this share so far.
     * @param int   $total  How many were given either.
     * @param float $roll   At least 0 and under 1.
     */
    public static function pick(int $share, int $guided, int $total, float $roll): string
    {
        $block = intdiv(100, self::gcd($share, 100));
        $perBlock = intdiv($share * $block, 100);
        $left = $block - $total % $block;
        $owed = $perBlock - ($guided - intdiv($total, $block) * $perBlock);

        return $roll < $owed / $left ? self::GUIDED : self::NORMAL;
    }

    /**
     * The person's run, given to them now if they have none.
     *
     * @param array<string, mixed> $form     A normalized `forms` row.
     * @param string|null          $excluded One of the EXCLUDED reasons, or null to count them.
     * @return array<string, mixed>
     */
    public function open(array $form, ?int $profileId, ?string $visitorHash, ?string $excluded): array
    {
        $tenantId = (int) $form['tenant_id'];
        $formId = (int) $form['id'];
        $run = $this->find($tenantId, $formId, $profileId, $visitorHash);
        if ($run !== null) {
            return $run;
        }

        $share = (int) $form['guided_share'];
        $roll = random_int(0, 999_999) / 1_000_000;
        if ($excluded === null) {
            [$guided, $total] = $this->givenAt($tenantId, $formId, $share);
            $version = self::pick($share, $guided, $total, $roll);
        } else {
            $version = $excluded === self::EXCLUDED_STAFF ? self::pick($share, 0, 0, $roll) : self::NORMAL;
        }

        $now = $this->stamp();
        $stmt = $this->db->prepare(
            'INSERT INTO form_guided_runs
                 (tenant_id, form_id, profile_id, visitor_hash, assigned, shown, share, excluded, opened_at, last_seen_at)
             VALUES (:tenant_id, :form_id, :profile_id, :visitor_hash, :assigned, :shown, :share, :excluded, :opened_at, :last_seen_at)
             ON CONFLICT DO NOTHING'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':form_id' => $formId,
            ':profile_id' => $profileId,
            ':visitor_hash' => $visitorHash,
            ':assigned' => $version,
            ':shown' => $version,
            ':share' => $share,
            ':excluded' => $excluded,
            ':opened_at' => $now,
            ':last_seen_at' => $now,
        ]);

        // Two tabs opened at once: whichever was first is what both get.
        return $this->find($tenantId, $formId, $profileId, $visitorHash)
            ?? throw new \RuntimeException('A guided test run could not be read back');
    }

    /** @return array<string, mixed>|null */
    public function find(int $tenantId, int $formId, ?int $profileId, ?string $visitorHash): ?array
    {
        if ($profileId === null && $visitorHash === null) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT * FROM form_guided_runs WHERE tenant_id = :tenant_id AND form_id = :form_id AND '
            . ($profileId !== null ? 'profile_id = :person' : 'visitor_hash = :person') . ' LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_id' => $formId, ':person' => $profileId ?? $visitorHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * What the page says happened since it last reported.
     *
     * @param array<string, mixed> $run
     * @param int|null $step Where they are, as {@see stepIndex()} counts.
     * @param array{kept: int, changed: int}|null $suggestions So far, not since last time (WHIT-1710).
     * @return string The version they see from now on.
     */
    public function report(array $run, ?string $version, ?int $step, int $activeSeconds, bool $started, ?array $suggestions = null): string
    {
        $shown = $version ?? (string) $run['shown'];
        $switched = $shown !== (string) $run['shown'];
        // Sending it closes the measurement; a later visit still remembers their choice.
        if ($run['submitted_at'] !== null) {
            if ($switched) {
                $this->db->prepare('UPDATE form_guided_runs SET shown = :shown WHERE id = :id AND tenant_id = :tenant_id')
                    ->execute([':shown' => $shown, ':id' => $run['id'], ':tenant_id' => $run['tenant_id']]);
            }

            return $shown;
        }

        $clock = ($this->now)();
        $sinceLast = max(0, $clock - self::epoch((string) $run['last_seen_at']));
        $sinceOpened = max(0, $clock - self::epoch((string) $run['opened_at'])) - (int) $run['active_seconds'];
        $possible = min($sinceLast, $sinceOpened) + self::CLOCK_SLACK;
        $now = $this->stamp();
        $sets = ['last_seen_at = :now', 'active_seconds = active_seconds + :active', 'shown = :shown'];
        $params = [
            ':now' => $now,
            ':active' => max(0, min($activeSeconds, $possible)),
            ':shown' => $shown,
            ':id' => $run['id'],
            ':tenant_id' => $run['tenant_id'],
        ];
        if ($step !== null) {
            $sets[] = 'furthest_step = CASE WHEN furthest_step < :step THEN :step_2 ELSE furthest_step END';
            $params[':step'] = $step;
            $params[':step_2'] = $step;
        }
        if ($switched) {
            $sets[] = 'switches = switches + 1';
            $sets[] = 'switched_step = COALESCE(switched_step, :switched_step)';
            $params[':switched_step'] = $step ?? (int) $run['furthest_step'];
        }
        if ($suggestions !== null) {
            $sets[] = 'suggestions_kept = :kept';
            $sets[] = 'suggestions_changed = :changed';
            $params[':kept'] = $suggestions['kept'];
            $params[':changed'] = $suggestions['changed'];
        }
        if ($started) {
            $sets[] = 'started_at = COALESCE(started_at, :started_at)';
            $params[':started_at'] = $now;
        }
        $this->db->prepare(
            'UPDATE form_guided_runs SET ' . implode(', ', $sets) . ' WHERE id = :id AND tenant_id = :tenant_id AND submitted_at IS NULL'
        )->execute($params);

        return $shown;
    }

    /** The person sent the form. Does nothing for somebody with no run, or who had sent it before. */
    public function submitted(int $tenantId, int $formId, ?int $profileId, ?string $visitorHash): void
    {
        if ($profileId === null && $visitorHash === null) {
            return;
        }
        $now = $this->stamp();
        $this->db->prepare(
            'UPDATE form_guided_runs
                SET submitted_at = :submitted_at, submitted_in = shown, last_seen_at = :last_seen_at,
                    started_at = COALESCE(started_at, :started_at)
              WHERE tenant_id = :tenant_id AND form_id = :form_id AND submitted_at IS NULL AND '
            . ($profileId !== null ? 'profile_id = :person' : 'visitor_hash = :person')
        )->execute([
            ':submitted_at' => $now,
            ':last_seen_at' => $now,
            ':started_at' => $now,
            ':tenant_id' => $tenantId,
            ':form_id' => $formId,
            ':person' => $profileId ?? $visitorHash,
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function listForForm(int $tenantId, int $formId): array
    {
        $stmt = $this->db->prepare(
            'SELECT assigned, submitted_in, excluded, switches, switched_step, furthest_step, active_seconds,
                    suggestions_kept, suggestions_changed, opened_at, last_seen_at, started_at, submitted_at
               FROM form_guided_runs
              WHERE tenant_id = :tenant_id AND form_id = :form_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_id' => $formId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /** Whether this person has unsent answers on the form. */
    public function hasDraft(int $tenantId, int $formId, int $profileId): bool
    {
        return (new FormDraftRepository($this->db))->find($tenantId, $profileId, $formId) !== null;
    }

    /**
     * A section's place among all the form's sections, whoever is asking: a page
     * leaves out sections with nothing to ask, so its own count would differ from
     * person to person. The review step comes after the last. Null when the form has
     * no such section.
     *
     * @param list<array{key: ?string}> $sections {@see FormRenderer::sectionsOf()}
     */
    public static function stepIndex(array $sections, ?string $section, bool $review): ?int
    {
        if ($review) {
            return count($sections);
        }
        foreach ($sections as $index => $candidate) {
            if ($candidate['key'] === $section) {
                return $index;
            }
        }

        return null;
    }

    /** Seconds since 1970 of a stored date, which this class writes in UTC. */
    public static function epoch(string $stored): int
    {
        return (int) strtotime($stored . ' UTC');
    }

    public function now(): int
    {
        return ($this->now)();
    }

    private function stamp(): string
    {
        return gmdate('Y-m-d H:i:s', ($this->now)());
    }

    /** @return array{0: int, 1: int} Given the guided way, and given either, at this share. */
    private function givenAt(int $tenantId, int $formId, int $share): array
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN assigned = 'guided' THEN 1 ELSE 0 END), 0) AS guided
               FROM form_guided_runs
              WHERE tenant_id = :tenant_id AND form_id = :form_id AND share = :share AND excluded IS NULL"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_id' => $formId, ':share' => $share]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? [0, 0] : [(int) $row['guided'], (int) $row['total']];
    }

    private static function gcd(int $a, int $b): int
    {
        return $b === 0 ? $a : self::gcd($b, $a % $b);
    }
}
