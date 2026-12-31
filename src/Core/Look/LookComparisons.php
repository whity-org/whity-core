<?php

declare(strict_types=1);

namespace Whity\Core\Look;

use PDO;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Skin\SkinLibrary;

/**
 * The operator's comparisons of two or more looks (WHIT-1819, design section
 * 55): start one, stop it, or make one look the normal one. Nothing here
 * happens by itself, and at most one runs at a time.
 */
final class LookComparisons
{
    /** More looks than this would leave too few people for each. */
    private const MOST_LOOKS = 4;

    /** @param \Closure(): string $today the day it is for the installation, Y-m-d */
    public function __construct(
        private readonly PDO $db,
        private readonly SkinLibrary $skins,
        private readonly SettingsService $settings,
        private readonly LookAudience $audience,
        private readonly \Closure $today,
    ) {
    }

    /** @return list<array<string, mixed>> newest first */
    public function list(): array
    {
        $rows = $this->db->query('SELECT * FROM look_comparisons ORDER BY id DESC LIMIT 100');

        return $rows === false ? [] : array_values(array_map($this->present(...), $rows->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Who would take part, before the start.
     *
     * @param array<array-key, mixed> $body
     * @return array{workspaces: int, people: int, in_several: int, taking_part: list<array{id: int, name: string, people: int}>, left_out: list<array{id: int, name: string, own: list<string>, people: int}>}
     */
    public function preview(array $body): array
    {
        $fields = [];
        $tenants = $this->tenants($body['tenant_ids'] ?? null, $fields);
        if ($fields !== []) {
            throw new LookRefused('Some values need fixing.', 422, $fields);
        }

        return $this->audience->preview($tenants);
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM look_comparisons WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new LookRefused('There is no such comparison.', 404);
        }

        return $this->present($row);
    }

    /**
     * @param array<array-key, mixed> $body
     * @return array<string, mixed>
     */
    public function start(array $body, ?int $by): array
    {
        $fields = [];
        $looks = $this->looks($body['looks'] ?? null, $fields);
        $tenants = $this->tenants($body['tenant_ids'] ?? null, $fields);
        $today = ($this->today)();
        $starts = self::day($body['starts_on'] ?? $today);
        $ends = self::day($body['ends_on'] ?? null);
        if ($starts === null || $starts < $today) {
            $fields['starts_on'] = 'Choose today or a later day.';
        }
        if ($ends === null || $ends <= (string) $starts) {
            $fields['ends_on'] = 'Choose a day after the first one.';
        }
        if ($fields !== []) {
            throw new LookRefused('Some values need fixing.', 422, $fields);
        }
        if (trim($this->settings->getGlobal()[SettingsRegistry::BRANDING_SKIN] ?? '') === '') {
            throw new LookRefused('Choose the look of this installation first. Its name and logos stay the same for everybody.', 409, why: 'look_not_chosen');
        }
        if ($this->audience->preview($tenants)['people'] === 0) {
            throw new LookRefused('Nobody would take part: every workspace here has a look of its own, or nobody who works in it.', 409, why: 'nobody_takes_part');
        }

        $stmt = $this->db->prepare(
            "INSERT INTO look_comparisons (status, looks, tenant_ids, starts_on, ends_on, created_by_profile_id)
             VALUES ('running', :looks, :tenants, :starts, :ends, :by)
             ON CONFLICT DO NOTHING RETURNING id"
        );
        $stmt->execute([
            ':looks' => json_encode($looks, JSON_THROW_ON_ERROR),
            ':tenants' => $tenants === null ? null : json_encode($tenants, JSON_THROW_ON_ERROR),
            ':starts' => $starts, ':ends' => $ends, ':by' => $by,
        ]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            throw new LookRefused('A comparison is running already. Stop it first.', 409, why: 'running_already');
        }

        return $this->get((int) $id);
    }

    /**
     * Everybody has the installation's look again from their next page. What was measured stays.
     *
     * @return array<string, mixed>
     */
    public function stop(int $id): array
    {
        $this->close($id, 'stopped', null);

        return $this->get($id);
    }

    /**
     * One of the looks becomes the installation's, and the comparison ends.
     *
     * @return array<string, mixed>
     */
    public function choose(int $id, string $skin): array
    {
        if (!in_array($skin, array_column($this->get($id)['looks'], 'skin'), true)) {
            throw new LookRefused('Choose one of the looks in this comparison.', 422, ['skin' => 'Choose one of the looks in this comparison.']);
        }
        if ($this->skins->find($skin) === null) {
            throw new LookRefused('This look isn\'t installed any more.', 409);
        }
        $this->settings->setGlobal(SettingsRegistry::BRANDING_SKIN, $skin);
        $this->close($id, 'chosen', $skin);

        return $this->get($id);
    }

    private function close(int $id, string $status, ?string $skin): void
    {
        $was = $this->get($id)['status'];
        // One stopped at the end can still have its winner chosen later.
        if ($was === 'chosen' || $was === $status) {
            throw new LookRefused('This comparison has ended.', 409);
        }
        $this->db->prepare('UPDATE look_comparisons SET status = :status, chosen_skin = :skin, closed_at = COALESCE(closed_at, CURRENT_TIMESTAMP) WHERE id = :id')
            ->execute([':status' => $status, ':skin' => $skin, ':id' => $id]);
    }

    /**
     * @param array<string, string> $fields
     * @return list<array{skin: string, share: int}>
     */
    private function looks(mixed $value, array &$fields): array
    {
        $looks = [];
        foreach (is_array($value) ? $value : [] as $look) {
            $skin = is_array($look) ? ($look['skin'] ?? null) : null;
            $share = is_array($look) ? ($look['share'] ?? null) : null;
            if (!is_string($skin) || !is_int($share) || $share < 1 || $this->skins->find($skin) === null) {
                $fields['looks'] = 'Choose looks that are installed, each with a share in whole percents.';

                return [];
            }
            $looks[$skin] = ['skin' => $skin, 'share' => $share];
        }
        if (count($looks) < 2 || count($looks) > self::MOST_LOOKS || count($looks) !== count((array) $value)) {
            $fields['looks'] = 'Choose two to ' . self::MOST_LOOKS . ' different looks.';
        } elseif (array_sum(array_column($looks, 'share')) !== 100) {
            $fields['looks'] = 'The shares must add up to 100.';
        }

        return array_values($looks);
    }

    /**
     * @param array<string, string> $fields
     * @return list<int>|null
     */
    private function tenants(mixed $value, array &$fields): ?array
    {
        if ($value === null) {
            return null;
        }
        $ids = is_array($value) ? array_values(array_unique(array_filter($value, static fn (mixed $id): bool => is_int($id) && $id > 0))) : [];
        if ($ids !== [] && count($ids) === count((array) $value) && count($ids) <= 1000) {
            $stmt = $this->db->prepare('SELECT COUNT(*) FROM tenants WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            if ((int) $stmt->fetchColumn() === count($ids)) {
                return $ids;
            }
        }
        $fields['tenant_ids'] = 'Choose workspaces of this installation, or leave it out for every one.';

        return null;
    }

    private static function day(mixed $value): ?string
    {
        $day = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        return $day !== false && $day->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, status: string, looks: list<array{skin: string, share: int, name: array<string, string>}>, tenant_ids: list<int>|null, starts_on: string, ends_on: string, chosen_skin: ?string, created_at: string, closed_at: ?string}
     */
    private function present(array $row): array
    {
        $names = [];
        foreach ($this->skins->available() as $skin) {
            $names[(string) $skin['id']] = $skin['name'];
        }

        return [
            'id' => (int) $row['id'],
            'status' => (string) $row['status'],
            'looks' => array_map(static fn (array $look): array => $look + ['name' => $names[$look['skin']] ?? ['en' => $look['skin']]], LookForPerson::looksOf($row)),
            'tenant_ids' => LookForPerson::tenantsOf($row),
            'starts_on' => (string) $row['starts_on'],
            'ends_on' => (string) $row['ends_on'],
            'chosen_skin' => $row['chosen_skin'] === null ? null : (string) $row['chosen_skin'],
            'created_at' => (string) $row['created_at'],
            'closed_at' => $row['closed_at'] === null ? null : (string) $row['closed_at'],
        ];
    }
}
