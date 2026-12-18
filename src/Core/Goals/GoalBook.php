<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;

/**
 * One workspace's goals as one person sees them, for one answer (WHIT-1512):
 * each goal's progress and verdict, whether its percentage may be shown to
 * them, and the summary the API gives. Built by {@see Goals}; every number
 * about a goal leaves through {@see summary()}, so this is the one place one
 * could slip out.
 *
 * Progress is counted for everyone the same way; only what is shown differs.
 * A goal from a KPI the person can't see the number of keeps its verdict and
 * shows no percentage and no amount, and so does every goal averaged from it,
 * all the way up.
 */
final class GoalBook
{
    /** @var array<int, array<string, mixed>> */
    private array $byId = [];
    /** @var array<int, list<int>> */
    private array $children = [];
    /** @var array<int, int|null> */
    private array $progress = [];
    /** @var array<int, bool> */
    private array $restricted = [];
    /** @var array<int, true> */
    private array $counting = [];

    /**
     * @param list<array<string, mixed>> $rows every goal of the workspace
     * @param array<int, array<string, mixed>> $kpis every KPI, by id
     * @param array<int, int> $latest each KPI's newest current amount
     * @param \Closure(array<string, mixed>): bool $sees
     * @param \Closure(array<string, mixed>): bool $edits
     * @param \Closure(array<string, mixed>): bool $checksIn
     */
    public function __construct(
        public readonly array $rows,
        public readonly array $kpis,
        private readonly array $latest,
        private readonly KpiViewer $viewer,
        private readonly string $today,
        private readonly \Closure $sees,
        private readonly \Closure $edits,
        private readonly \Closure $checksIn,
    ) {
        foreach ($rows as $row) {
            $this->byId[(int) $row['id']] = $row;
            $parent = InventoryDb::int($row['parent_id']);
            if ($parent !== null) {
                $this->children[$parent][] = (int) $row['id'];
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function row(int $id): ?array
    {
        return $this->byId[$id] ?? null;
    }

    /** @param array<string, mixed> $row */
    public function visible(array $row): bool
    {
        return ($this->sees)($row);
    }

    /** @return array<string, mixed> */
    public function visibleRow(int $id): array
    {
        $row = $this->row($id);
        if ($row === null || !$this->visible($row)) {
            throw GoalsRejectedException::notFound('Goal');
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function kpi(?int $id): ?array
    {
        return $id === null ? null : ($this->kpis[$id] ?? null);
    }

    public function latestAmount(int $kpiId): ?int
    {
        return $this->latest[$kpiId] ?? null;
    }

    /** Whether `$id` is somewhere below `$ancestor`. */
    public function isBelow(int $id, int $ancestor): bool
    {
        $seen = [];
        for ($at = InventoryDb::int($this->byId[$id]['parent_id'] ?? null); $at !== null && !isset($seen[$at]); $at = InventoryDb::int($this->byId[$at]['parent_id'] ?? null)) {
            if ($at === $ancestor) {
                return true;
            }
            $seen[$at] = true;
        }

        return false;
    }

    /** The goal's progress, 0 to 10000, or null with nothing counted yet. A closed goal's stays as it was. */
    public function progress(int $id): ?int
    {
        if (array_key_exists($id, $this->progress)) {
            return $this->progress[$id];
        }
        $row = $this->byId[$id] ?? null;
        if ($row === null || isset($this->counting[$id])) {
            return null;
        }
        $this->counting[$id] = true;
        $restricted = false;
        if ($row['state'] === 'closed') {
            $progress = InventoryDb::int($row['final_progress']);
            $restricted = $this->kpiRestricted($row) || ($row['progress_from'] === Goals::FROM_GOALS && $this->anyChildRestricted($id));
        } else {
            switch ((string) $row['progress_from']) {
                case Goals::FROM_KPI:
                    $kpiId = InventoryDb::int($row['kpi_id']);
                    $latest = $kpiId === null ? null : $this->latestAmount($kpiId);
                    $start = InventoryDb::int($row['start_amount']);
                    $target = InventoryDb::int($row['target_amount']);
                    $progress = $latest === null || $start === null || $target === null ? null : GoalProgress::fromKpi($latest, $start, $target);
                    $restricted = $this->kpiRestricted($row);
                    break;
                case Goals::FROM_GOALS:
                    $progress = GoalProgress::average(array_map(fn (int $c): ?int => $this->progress($c), $this->children[$id] ?? []));
                    $restricted = $this->anyChildRestricted($id);
                    break;
                case Goals::FROM_HAND:
                    $progress = InventoryDb::int($row['hand_progress']);
                    break;
                default:
                    $progress = null;
            }
        }
        unset($this->counting[$id]);
        $this->restricted[$id] = $restricted;

        return $this->progress[$id] = $progress;
    }

    public function verdict(int $id): string
    {
        $row = $this->byId[$id];
        if ($row['state'] === 'closed') {
            return (string) ($row['final_verdict'] ?? $row['result']);
        }

        return GoalProgress::verdict($this->progress($id), self::day($row['period_from']), self::day($row['period_to']), $this->today);
    }

    /** Whether this person may see the percentage. */
    public function progressVisible(int $id): bool
    {
        $this->progress($id);

        return !($this->restricted[$id] ?? false);
    }

    /** @param array<string, mixed> $row */
    public function kpiVisible(array $row): bool
    {
        return $row['progress_from'] === Goals::FROM_KPI && !$this->kpiRestricted($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function summary(array $row): array
    {
        $id = (int) $row['id'];
        $progress = $this->progress($id);
        $visible = $this->progressVisible($id);
        $from = self::day($row['period_from']);
        $to = self::day($row['period_to']);
        $open = $row['state'] === 'open';
        $parent = $this->row((int) ($row['parent_id'] ?? 0));

        return [
            'id' => $id,
            'title' => (string) $row['title'],
            'reason' => (string) $row['reason'],
            'level' => (string) $row['level'],
            'branch' => $row['level'] === Goals::BRANCH ? ['id' => InventoryDb::int($row['ou_id']), 'name' => self::nullable($row['ou_name'])] : null,
            'person' => self::person($row['person_profile_id'], $row['person_name']),
            'owner' => self::person($row['owner_profile_id'], $row['owner_name']),
            'parent' => $parent !== null && $this->visible($parent) ? ['id' => (int) $parent['id'], 'title' => (string) $parent['title']] : null,
            'period_from' => $from,
            'period_to' => $to,
            'progress_from' => (string) $row['progress_from'],
            'check_in_every' => (string) $row['check_in_every'],
            'kpi' => $this->kpiPart($row),
            'progress' => $visible ? $progress : null,
            'progress_visible' => $visible,
            'typed' => $row['progress_from'] === Goals::FROM_HAND && $row['hand_at'] !== null
                ? ['by' => self::person($row['hand_by_profile_id'], $row['hand_by_name']), 'at' => KpiView::at($row['hand_at'])]
                : null,
            'time_gone' => GoalProgress::timeGone($from, $to, $this->today),
            'verdict' => $this->verdict($id),
            'state' => (string) $row['state'],
            'result' => self::nullable($row['result']),
            'lesson' => (string) $row['lesson'],
            'closed' => $open ? null : ['by' => self::person($row['closed_by_profile_id'], $row['closed_by_name']), 'at' => KpiView::at($row['closed_at'])],
            'last_check_in_at' => KpiView::at($row['last_check_in_at']),
            'goals_below' => count(array_filter($this->children[$id] ?? [], fn (int $c): bool => $this->visible($this->byId[$c]))),
            'can' => [
                'edit' => $open && ($this->edits)($row),
                'check_in' => $open && ($this->checksIn)($row),
                'close' => $open && ($this->edits)($row),
                'edit_target' => $open && ($this->edits)($row) && $this->kpiVisible($row),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function kpiPart(array $row): ?array
    {
        if ($row['progress_from'] !== Goals::FROM_KPI) {
            return null;
        }
        $kpi = $this->kpi(InventoryDb::int($row['kpi_id']));
        if ($kpi === null || !KpiView::exists($kpi, $this->viewer)) {
            return null;
        }
        $sees = KpiView::sees($kpi, $this->viewer);
        $unit = (string) $kpi['unit'];
        $currency = self::nullable($kpi['currency']);
        $text = static fn (mixed $amount): ?string => $sees && ($n = InventoryDb::int($amount)) !== null ? KpiAmount::text($n, $unit, $currency) : null;

        return [
            'id' => (int) $kpi['id'],
            'name' => (string) $kpi['name'],
            'names' => LocalizedText::decode($kpi['names']),
            'unit' => $unit,
            'currency' => $currency,
            'number_visible' => $sees,
            'start' => $text($row['start_amount']),
            'target' => $text($row['target_amount']),
            'latest' => $text($this->latest[(int) $kpi['id']] ?? null),
        ];
    }

    /** @param array<string, mixed> $row */
    private function kpiRestricted(array $row): bool
    {
        if ($row['progress_from'] !== Goals::FROM_KPI) {
            return false;
        }
        $kpi = $this->kpi(InventoryDb::int($row['kpi_id']));

        return $kpi === null || !KpiView::exists($kpi, $this->viewer) || !KpiView::sees($kpi, $this->viewer);
    }

    private function anyChildRestricted(int $id): bool
    {
        foreach ($this->children[$id] ?? [] as $child) {
            $this->progress($child);
            if ($this->restricted[$child] ?? false) {
                return true;
            }
        }

        return false;
    }

    /** @return array{profile_id: int, name: string}|null */
    private static function person(mixed $id, mixed $name): ?array
    {
        $id = InventoryDb::int($id);

        return $id === null ? null : ['profile_id' => $id, 'name' => (string) $name];
    }

    private static function day(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }

    private static function nullable(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
