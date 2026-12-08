<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\TimeLog\TimeLog;

/**
 * Estimates that learn from finished work (WHIT-1484, design section 44 §8,
 * register PQ.14): what each accepted option was estimated at against what was
 * logged to its time code.
 *
 * An option counts once it has three finished items in the last twelve
 * months. FINISHED means its time code is closed, and at least a minute was
 * logged to it: a code nobody logged to says nothing about the work. When the
 * median is more than 15% away from the option's default hours, the median,
 * rounded to half an hour, is suggested. Nothing changes until a person makes
 * it the default, which publishes a new version of the option.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Calibration
{
    private const MIN_ITEMS = 3;
    private const DIFFERENCE_PERCENT = 15;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /** @param (\Closure(): \DateTimeImmutable)|null $now UTC now */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Catalog $catalog,
        private readonly TimeLog $time,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * The options with enough finished work, those with a suggestion first.
     *
     * @return list<array<string, mixed>>
     */
    public function options(int $tenantId, ?int $catalogId = null): array
    {
        $finished = [];
        foreach ($this->db->all(
            'SELECT i.id AS item_id, i.option_id, i.minutes AS estimated, p.id AS proposal_id, p.number, p.title, ct.name AS contact_name, c.closed_at, SUM(e.minutes) AS logged
               FROM time_codes c
               JOIN prop_proposal_items i ON i.tenant_id = c.tenant_id AND i.id = c.proposal_item_id
               JOIN prop_proposals p ON p.tenant_id = i.tenant_id AND p.id = i.proposal_id
               JOIN contacts ct ON ct.tenant_id = p.tenant_id AND ct.id = p.contact_id
               JOIN time_entries e ON e.tenant_id = c.tenant_id AND e.time_code_id = c.id
              WHERE c.tenant_id = :tenant_id AND c.closed_at >= :since
              GROUP BY i.id, i.option_id, i.minutes, p.id, p.number, p.title, ct.name, c.closed_at
             HAVING SUM(e.minutes) > 0
              ORDER BY c.closed_at DESC, i.id DESC',
            [':tenant_id' => $tenantId, ':since' => ($this->now)()->modify('-12 months')->format('Y-m-d H:i:s')]
        ) as $r) {
            $finished[(int) $r['option_id']][] = [
                'item_id' => (int) $r['item_id'], 'proposal_id' => (int) $r['proposal_id'], 'number' => (string) $r['number'], 'title' => (string) $r['title'],
                'contact_name' => (string) $r['contact_name'], 'estimated_minutes' => (int) $r['estimated'], 'logged_minutes' => (int) $r['logged'], 'finished_at' => (string) $r['closed_at'],
            ];
        }
        $finished = array_filter($finished, static fn (array $items): bool => count($items) >= self::MIN_ITEMS);
        if ($finished === []) {
            return [];
        }
        $dismissed = [];
        foreach ($this->db->all("SELECT from_version_id, sample_count FROM prop_hour_suggestions WHERE tenant_id = :tenant_id AND status = 'dismissed'", [':tenant_id' => $tenantId]) as $r) {
            $dismissed[(int) $r['from_version_id']] = (int) $r['sample_count'];
        }
        $out = [];
        foreach ($this->db->all(
            "SELECT o.id, o.key, o.catalog_id, o.current_version_id, v.name, v.names, v.default_minutes
               FROM prop_options o JOIN prop_option_versions v ON v.tenant_id = o.tenant_id AND v.id = o.current_version_id
              WHERE o.tenant_id = :tenant_id AND o.archived_at IS NULL AND v.pricing = 'hours'" . ($catalogId === null ? '' : ' AND o.catalog_id = :catalog_id') . '
              ORDER BY o.catalog_id, o.position, o.id',
            [':tenant_id' => $tenantId] + ($catalogId === null ? [] : [':catalog_id' => $catalogId])
        ) as $o) {
            $items = $finished[(int) $o['id']] ?? null;
            if ($items === null) {
                continue;
            }
            $logged = array_column($items, 'logged_minutes');
            $default = (int) $o['default_minutes'];
            $median = self::median($logged);
            $suggested = max(30, (int) round($median / 30) * 30);
            $far = abs($median - $default) * 100 > self::DIFFERENCE_PERCENT * $default && $suggested !== $default;
            // "Not now" holds until another project finishes.
            $waits = ($dismissed[(int) $o['current_version_id']] ?? 0) >= count($items);
            $names = ProposalText::decode($o['names']);
            $over = array_map(
                static fn (array $i): int => intdiv(($i['logged_minutes'] - $i['estimated_minutes']) * 10000, $i['estimated_minutes']),
                array_filter($items, static fn (array $i): bool => $i['estimated_minutes'] > 0)
            );
            $out[] = [
                'option_id' => (int) $o['id'], 'catalog_id' => (int) $o['catalog_id'], 'key' => (string) $o['key'], 'version_id' => (int) $o['current_version_id'],
                'names' => $names === [] ? ['en' => (string) $o['name']] : $names, 'default_minutes' => $default,
                'finished_count' => count($items), 'median_minutes' => $median, 'lowest_minutes' => min($logged), 'highest_minutes' => max($logged),
                'overrun_bp' => $over === [] ? null : self::median($over), 'suggested_minutes' => $far && !$waits ? $suggested : null, 'items' => $items,
            ];
        }
        usort($out, static fn (array $a, array $b): int => ($b['suggested_minutes'] !== null) <=> ($a['suggested_minutes'] !== null));

        return $out;
    }

    /**
     * A person makes the suggested hours the option's default: a new version
     * of it is published, and proposals already made keep theirs.
     *
     * @param int $minutes what the person saw, so a figure that moved since is not published unseen
     * @return array<string, mixed> the option
     */
    public function accept(int $tenantId, int $optionId, int $minutes, ?int $actor): array
    {
        $row = $this->suggestion($tenantId, $optionId);
        if ($row['suggested_minutes'] !== $minutes) {
            throw ProposalsRejectedException::conflict('The suggested hours changed since you looked. Look at them again.', 'changed');
        }
        if ($this->catalog->option($tenantId, $optionId)['draft'] !== null) {
            throw ProposalsRejectedException::conflict('This option has a draft with other changes. Publish or discard it first.', 'has_draft');
        }

        return $this->db->transaction(function () use ($tenantId, $optionId, $minutes, $actor, $row): array {
            $this->keep($tenantId, $row, 'accepted', $actor);
            $this->catalog->saveDraft($tenantId, $optionId, ['default_minutes' => $minutes], $actor);

            return $this->catalog->publish($tenantId, $optionId, 'Calibrated from ' . $row['finished_count'] . ' projects', $actor);
        });
    }

    /** Not now: it comes back once another project finishes. */
    public function dismiss(int $tenantId, int $optionId, ?int $actor): void
    {
        $this->keep($tenantId, $this->suggestion($tenantId, $optionId), 'dismissed', $actor);
    }

    /** The monthly job: every new suggestion waits for a person, once. Returns how many are new. */
    public function suggest(int $tenantId): int
    {
        $new = 0;
        foreach ($this->options($tenantId) as $row) {
            if ($row['suggested_minutes'] !== null) {
                $new += $this->keep($tenantId, $row, 'proposed', null) ? 1 : 0;
            }
        }

        return $new;
    }

    /**
     * The suggestions waiting for a person that still hold: an option
     * republished or back within 15% since drops out on its own.
     *
     * @return list<array<string, mixed>> as {@see options()}, with `suggested_at`
     */
    public function waiting(int $tenantId): array
    {
        $at = [];
        foreach ($this->db->all("SELECT from_version_id, created_at FROM prop_hour_suggestions WHERE tenant_id = :tenant_id AND status = 'proposed'", [':tenant_id' => $tenantId]) as $r) {
            $at[(int) $r['from_version_id']] = (string) $r['created_at'];
        }
        $out = [];
        foreach ($at === [] ? [] : $this->options($tenantId) as $row) {
            if ($row['suggested_minutes'] !== null && isset($at[$row['version_id']])) {
                $out[] = $row + ['suggested_at' => $at[$row['version_id']]];
            }
        }

        return $out;
    }

    /**
     * One proposal's accepted options: estimated, logged and the difference.
     *
     * @return array{items: list<array<string, mixed>>, estimated_minutes: int, logged_minutes: int, finished: bool}
     */
    public function project(int $tenantId, int $proposalId): array
    {
        if ($this->db->one('SELECT id FROM prop_proposals WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $proposalId]) === null) {
            throw ProposalsRejectedException::notFound('Proposal');
        }
        $items = array_map(static function (array $r): array {
            $names = ProposalText::decode($r['names']);

            return [
                'item_id' => (int) $r['id'], 'option_id' => (int) $r['option_id'], 'names' => $names === [] ? ['en' => (string) $r['name']] : $names, 'phase_id' => (int) $r['phase_quote_id'],
                'time_code_id' => (int) $r['code_id'], 'code' => (string) $r['code'], 'estimated_minutes' => (int) $r['minutes'], 'logged_minutes' => (int) $r['logged'],
                'difference_minutes' => (int) $r['logged'] - (int) $r['minutes'], 'finished_at' => is_string($r['closed_at']) ? $r['closed_at'] : null,
                'taskaat_task_ref' => is_string($r['taskaat_task_ref']) ? $r['taskaat_task_ref'] : null,
            ];
        }, $this->db->all(
            'SELECT i.id, i.option_id, i.phase_quote_id, i.minutes, v.name, v.names, c.id AS code_id, c.code, c.closed_at, c.taskaat_task_ref,
                    (SELECT COALESCE(SUM(e.minutes), 0) FROM time_entries e WHERE e.tenant_id = c.tenant_id AND e.time_code_id = c.id) AS logged
               FROM prop_proposal_items i
               JOIN prop_option_versions v ON v.tenant_id = i.tenant_id AND v.id = i.option_version_id
               JOIN time_codes c ON c.tenant_id = i.tenant_id AND c.proposal_item_id = i.id
              WHERE i.tenant_id = :tenant_id AND i.proposal_id = :proposal_id ORDER BY i.position, i.id',
            [':tenant_id' => $tenantId, ':proposal_id' => $proposalId]
        ));

        return [
            'items' => $items,
            'estimated_minutes' => array_sum(array_column($items, 'estimated_minutes')), 'logged_minutes' => array_sum(array_column($items, 'logged_minutes')),
            'finished' => $items !== [] && !in_array(null, array_column($items, 'finished_at'), true),
        ];
    }

    /**
     * An option's work is done, so its hours count and take no more time, or
     * it is open again.
     *
     * @return array{items: list<array<string, mixed>>, estimated_minutes: int, logged_minutes: int, finished: bool}
     */
    public function finish(int $tenantId, int $proposalId, int $itemId, bool $finished): array
    {
        $code = $this->db->one(
            'SELECT c.id FROM time_codes c JOIN prop_proposal_items i ON i.tenant_id = c.tenant_id AND i.id = c.proposal_item_id
              WHERE c.tenant_id = :tenant_id AND i.id = :item_id AND i.proposal_id = :proposal_id',
            [':tenant_id' => $tenantId, ':item_id' => $itemId, ':proposal_id' => $proposalId]
        ) ?? throw ProposalsRejectedException::notFound('Accepted option');
        $this->time->updateCode($tenantId, (int) $code['id'], ['closed' => $finished]);

        return $this->project($tenantId, $proposalId);
    }

    /** @param non-empty-list<int>|array<int, int> $values */
    public static function median(array $values): int
    {
        sort($values);
        $n = count($values);
        $middle = intdiv($n, 2);

        return $n % 2 === 1 ? $values[$middle] : (int) round(($values[$middle - 1] + $values[$middle]) / 2);
    }

    /** @return array<string, mixed> */
    private function suggestion(int $tenantId, int $optionId): array
    {
        foreach ($this->options($tenantId) as $row) {
            if ($row['option_id'] === $optionId && $row['suggested_minutes'] !== null) {
                return $row;
            }
        }
        $this->catalog->option($tenantId, $optionId);

        throw ProposalsRejectedException::conflict('There is nothing to suggest for this option now', 'nothing');
    }

    /**
     * One row per version of an option. The job never reopens what a person
     * decided, unless another project has finished since.
     *
     * @param array<string, mixed> $row
     * @return bool whether it is new or changed
     */
    private function keep(int $tenantId, array $row, string $status, ?int $actor): bool
    {
        $now = ($this->now)()->format('Y-m-d H:i:s');
        $decided = $status === 'proposed' ? null : $now;

        return $this->db->run(
            "INSERT INTO prop_hour_suggestions (tenant_id, option_id, from_version_id, sample_count, median_minutes, suggested_minutes, status, decided_by_profile_id, decided_at, created_at)
             VALUES (:tenant_id, :option_id, :version_id, :samples, :median, :suggested, :status, :actor, :decided_at, :created_at)
             ON CONFLICT (tenant_id, from_version_id) DO UPDATE SET sample_count = excluded.sample_count, median_minutes = excluded.median_minutes,
                    suggested_minutes = excluded.suggested_minutes, status = excluded.status, decided_by_profile_id = excluded.decided_by_profile_id, decided_at = excluded.decided_at
              WHERE excluded.status <> 'proposed' OR prop_hour_suggestions.status = 'dismissed'",
            [
                ':tenant_id' => $tenantId, ':option_id' => $row['option_id'], ':version_id' => $row['version_id'], ':samples' => $row['finished_count'],
                ':median' => $row['median_minutes'], ':suggested' => $row['suggested_minutes'], ':status' => $status, ':actor' => $actor, ':decided_at' => $decided, ':created_at' => $now,
            ]
        )->rowCount() === 1;
    }
}
