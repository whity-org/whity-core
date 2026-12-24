<?php

declare(strict_types=1);

namespace Whity\Core\Splash;

use PDO;

/**
 * A workspace's splash screens, for the people who make them (WHIT-1802,
 * design section 52). In the system workspace (0) they are the operator's.
 *
 * Who saw what never leaves this class: {@see self::present()} gives totals.
 */
final class Splashes
{
    public const OPERATOR = 0;

    private const NEW = [
        'kind' => null, 'notice_for' => null, 'reason' => '', 'reach' => 'all', 'place' => 2, 'texts' => [], 'link' => '',
        'starts_on' => null, 'ends_on' => null, 'role_ids' => [],
    ];

    /** @param \Closure(int): string $today the day it is in that workspace, Y-m-d */
    public function __construct(private readonly PDO $db, private readonly \Closure $today)
    {
    }

    /** @return list<array<string, mixed>> newest first */
    public function list(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM splashes WHERE tenant_id = :tid ORDER BY id DESC LIMIT 200');
        $stmt->execute([':tid' => $tenantId]);
        $numbers = $this->numbers($tenantId);
        $roles = $this->roles($tenantId);

        return array_values(array_map(
            fn (array $row): array => $this->present($row, $roles[(int) $row['id']] ?? [], $numbers[(int) $row['id']] ?? []),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        ));
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        return $this->present($this->row($tenantId, $id), $this->roles($tenantId, $id)[$id] ?? [], $this->numbers($tenantId, $id)[$id] ?? []);
    }

    /**
     * @param array<array-key, mixed> $body
     * @return array<string, mixed>
     */
    public function create(int $tenantId, array $body, ?int $by): array
    {
        $values = SplashFields::read($body, self::NEW, $tenantId === self::OPERATOR);
        $this->assertRoles($tenantId, $values['role_ids']);

        return $this->get($tenantId, $this->insert($tenantId, $values, '', $by));
    }

    /**
     * What is not sent stays as it is. A published one must still be complete.
     *
     * @param array<array-key, mixed> $body
     * @return array<string, mixed>
     */
    public function change(int $tenantId, int $id, array $body): array
    {
        $row = $this->row($tenantId, $id);
        $this->assertNotEnded($tenantId, $row);
        $before = self::values($row, $this->roles($tenantId, $id)[$id] ?? []);
        $values = SplashFields::read($body, $before, $tenantId === self::OPERATOR);
        if (array_diff($values['role_ids'], $before['role_ids']) !== []) {
            $this->assertRoles($tenantId, $values['role_ids']);
        }
        if ($row['status'] === 'published') {
            $this->assertComplete($tenantId, $values + ['picture' => (string) $row['picture']]);
        }

        $this->together(function () use ($tenantId, $id, $values): void {
            $this->db->prepare(
                'UPDATE splashes SET kind = :kind, notice_for = :notice_for, reason = :reason, reach = :reach, place = :place, texts = :texts, link = :link,
                        starts_on = :starts_on, ends_on = :ends_on, updated_at = CURRENT_TIMESTAMP
                  WHERE id = :id AND tenant_id = :tid'
            )->execute(self::bind($values) + [':id' => $id, ':tid' => $tenantId]);
            $this->saveRoles($tenantId, $id, $values['role_ids']);
        });

        return $this->get($tenantId, $id);
    }

    /** Puts a stored picture on it and answers the one it replaces, '' for none. */
    public function setPicture(int $tenantId, int $id, string $name): string
    {
        $row = $this->row($tenantId, $id);
        $this->assertNotEnded($tenantId, $row);
        $this->db->prepare('UPDATE splashes SET picture = :picture, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND tenant_id = :tid')
            ->execute([':picture' => $name, ':id' => $id, ':tid' => $tenantId]);

        return (string) $row['picture'];
    }

    /** Whether a splash still shows this picture; a copy shares it. */
    public function uses(int $tenantId, string $picture): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM splashes WHERE tenant_id = :tid AND picture = :picture LIMIT 1');
        $stmt->execute([':tid' => $tenantId, ':picture' => $picture]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return array<string, mixed> */
    public function publish(int $tenantId, int $id): array
    {
        $row = $this->row($tenantId, $id);
        if ($row['status'] !== 'draft') {
            throw new SplashRefused('Only a draft can be published. Copy this one to use it again.', 409);
        }
        $values = self::values($row, $this->roles($tenantId, $id)[$id] ?? []);
        $this->assertComplete($tenantId, $values + ['picture' => (string) $row['picture']]);
        $this->db->prepare(
            "UPDATE splashes SET status = 'published', published_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
              WHERE id = :id AND tenant_id = :tid AND status = 'draft'"
        )->execute([':id' => $id, ':tid' => $tenantId]);

        return $this->get($tenantId, $id);
    }

    /** @return array<string, mixed> */
    public function end(int $tenantId, int $id): array
    {
        $row = $this->row($tenantId, $id);
        if ($this->status($tenantId, $row) !== 'published') {
            throw new SplashRefused('Only a published splash screen can be ended.', 409);
        }
        $this->db->prepare(
            "UPDATE splashes SET status = 'ended', ended_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND tenant_id = :tid"
        )->execute([':id' => $id, ':tid' => $tenantId]);

        return $this->get($tenantId, $id);
    }

    /**
     * A new draft with the same words, picture and people, and no dates. People
     * who dismissed the first one see it again. The reason of a required notice
     * is not copied: each one needs its own.
     *
     * @return array<string, mixed>
     */
    public function copy(int $tenantId, int $id, ?int $by): array
    {
        $row = $this->row($tenantId, $id);
        $values = ['starts_on' => null, 'ends_on' => null, 'notice_for' => null, 'reason' => ''] + self::values($row, $this->roles($tenantId, $id)[$id] ?? []);

        return $this->get($tenantId, $this->insert($tenantId, $values, (string) $row['picture'], $by));
    }

    /**
     * A draft or an ended one, with its numbers.
     *
     * @return array<string, mixed> what it was
     */
    public function delete(int $tenantId, int $id): array
    {
        $was = $this->get($tenantId, $id);
        if ($was['status'] === 'published') {
            throw new SplashRefused('End it before deleting it.', 409);
        }
        $this->db->prepare('DELETE FROM splashes WHERE id = :id AND tenant_id = :tid')->execute([':id' => $id, ':tid' => $tenantId]);

        return $was + ['picture' => $this->pictureOf($was)];
    }

    /** @return list<array{id: int, name: string}> the roles an author may choose from; never a private one */
    public function rolesToChoose(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT id, name FROM roles WHERE (tenant_id = :tid OR tenant_id IS NULL) AND private_set_by IS NULL ORDER BY name, id');
        $stmt->execute([':tid' => $tenantId]);

        $roles = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $roles[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        return $roles;
    }

    /** The address that serves a picture, or null. */
    public static function pictureUrl(int $tenantId, string $picture): ?string
    {
        return $picture === '' ? null : '/api/v1/branding/asset/' . $tenantId . '/' . rawurlencode($picture);
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function textsOf(mixed $stored): array
    {
        $decoded = is_string($stored) ? json_decode($stored, true) : null;
        $out = [];
        foreach (SplashFields::LANGUAGES as $language) {
            $texts = is_array($decoded) ? ($decoded[$language] ?? null) : null;
            if (is_array($texts)) {
                foreach (array_keys(SplashFields::TEXTS) as $name) {
                    $out[$language][$name] = is_string($texts[$name] ?? null) ? $texts[$name] : '';
                }
            }
        }

        return $out;
    }

    // ── inside ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $was */
    private function pictureOf(array $was): string
    {
        return is_string($was['picture_url']) ? rawurldecode(basename($was['picture_url'])) : '';
    }

    /** @return array<string, mixed> */
    private function row(int $tenantId, int $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM splashes WHERE id = :id AND tenant_id = :tid');
        $stmt->execute([':id' => $id, ':tid' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw SplashRefused::notFound();
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<int> $roleIds
     * @return array{kind: ?string, notice_for: ?string, reason: string, reach: string, place: int, texts: array<string, array<string, string>>, link: string, starts_on: ?string, ends_on: ?string, role_ids: list<int>}
     */
    private static function values(array $row, array $roleIds): array
    {
        return [
            'kind' => is_string($row['kind']) ? $row['kind'] : null,
            'notice_for' => is_string($row['notice_for']) ? $row['notice_for'] : null,
            'reason' => (string) $row['reason'],
            'reach' => (string) $row['reach'],
            'place' => (int) $row['place'],
            'texts' => self::textsOf($row['texts']),
            'link' => (string) $row['link'],
            'starts_on' => is_string($row['starts_on']) ? substr($row['starts_on'], 0, 10) : null,
            'ends_on' => is_string($row['ends_on']) ? substr($row['ends_on'], 0, 10) : null,
            'role_ids' => $roleIds,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<int> $roleIds
     * @param array<string, int> $numbers
     * @return array<string, mixed>
     */
    private function present(array $row, array $roleIds, array $numbers): array
    {
        $values = self::values($row, $roleIds);
        $empty = array_fill_keys(array_keys(SplashFields::TEXTS), '');
        $texts = [];
        foreach (SplashFields::LANGUAGES as $language) {
            $texts[$language] = $values['texts'][$language] ?? $empty;
        }

        return [
            'id' => (int) $row['id'],
            'status' => $this->status((int) $row['tenant_id'], $row),
            'place' => array_search($values['place'], SplashFields::PLACES, true) ?: 'usual',
            'texts' => $texts,
            'audience' => (string) $row['audience'],
            'picture_url' => self::pictureUrl((int) $row['tenant_id'], (string) $row['picture']),
            'numbers' => $numbers + ['shown' => 0, 'opened' => 0, 'dismissed' => 0, 'later' => 0],
        ] + $values;
    }

    /** @param array<string, mixed> $row */
    private function status(int $tenantId, array $row): string
    {
        $over = $row['status'] === 'published' && is_string($row['ends_on']) && substr($row['ends_on'], 0, 10) < ($this->today)($tenantId);

        return $over ? 'ended' : (string) $row['status'];
    }

    /** @param array<string, mixed> $row */
    private function assertNotEnded(int $tenantId, array $row): void
    {
        // One that ended by its last day can still get a later one.
        if ($row['status'] === 'ended') {
            throw new SplashRefused('This one has ended. Copy it to use it again.', 409);
        }
    }

    /** @param array{kind: ?string, notice_for: ?string, reason: string, reach: string, texts: array<string, array<string, string>>, link: string, picture: string, role_ids: list<int>, ends_on: ?string} $splash */
    private function assertComplete(int $tenantId, array $splash): void
    {
        $missing = SplashFields::missing($splash, ($this->today)($tenantId), $tenantId === self::OPERATOR);
        if ($missing !== []) {
            throw new SplashRefused('Something is missing before people can see it.', 422, $missing);
        }
    }

    /** @param list<int> $roleIds */
    private function assertRoles(int $tenantId, array $roleIds): void
    {
        if ($roleIds === []) {
            return;
        }
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM roles WHERE (tenant_id = ? OR tenant_id IS NULL) AND private_set_by IS NULL
                AND id IN (' . implode(', ', array_fill(0, count($roleIds), '?')) . ')'
        );
        $stmt->execute([$tenantId, ...$roleIds]);
        if ((int) $stmt->fetchColumn() !== count($roleIds)) {
            throw new SplashRefused('Some values need fixing.', 422, ['role_ids' => 'Choose roles of this workspace. Private roles can\'t see splash screens.']);
        }
    }

    /** @param array{kind: ?string, notice_for: ?string, reason: string, reach: string, place: int, texts: array<string, array<string, string>>, link: string, starts_on: ?string, ends_on: ?string, role_ids: list<int>} $values */
    private function insert(int $tenantId, array $values, string $picture, ?int $by): int
    {
        return $this->together(function () use ($tenantId, $values, $picture, $by): int {
            $stmt = $this->db->prepare(
                'INSERT INTO splashes (tenant_id, kind, notice_for, reason, reach, place, texts, link, starts_on, ends_on, picture, created_by_profile_id)
                 VALUES (:tid, :kind, :notice_for, :reason, :reach, :place, :texts, :link, :starts_on, :ends_on, :picture, :by) RETURNING id'
            );
            $stmt->execute(self::bind($values) + [':tid' => $tenantId, ':picture' => $picture, ':by' => $by]);
            $id = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
            $this->saveRoles($tenantId, $id, $values['role_ids']);

            return $id;
        });
    }

    /**
     * @param array{kind: ?string, notice_for: ?string, reason: string, reach: string, place: int, texts: array<string, array<string, string>>, link: string, starts_on: ?string, ends_on: ?string, role_ids: list<int>} $values
     * @return array<string, int|string|null>
     */
    private static function bind(array $values): array
    {
        return [
            ':kind' => $values['kind'],
            ':notice_for' => $values['notice_for'],
            ':reason' => $values['reason'],
            ':reach' => $values['reach'],
            ':place' => $values['place'],
            ':texts' => json_encode($values['texts'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT),
            ':link' => $values['link'],
            ':starts_on' => $values['starts_on'],
            ':ends_on' => $values['ends_on'],
        ];
    }

    /** @param list<int> $roleIds */
    private function saveRoles(int $tenantId, int $id, array $roleIds): void
    {
        $this->db->prepare('DELETE FROM splash_roles WHERE splash_id = :id AND tenant_id = :tid')->execute([':id' => $id, ':tid' => $tenantId]);
        $add = $this->db->prepare('INSERT INTO splash_roles (splash_id, role_id, tenant_id) VALUES (:id, :role, :tid)');
        foreach ($roleIds as $role) {
            $add->execute([':id' => $id, ':role' => $role, ':tid' => $tenantId]);
        }
    }

    /** @return array<int, list<int>> splash id => role ids */
    private function roles(int $tenantId, ?int $id = null): array
    {
        $stmt = $this->db->prepare('SELECT splash_id, role_id FROM splash_roles WHERE tenant_id = :tid' . ($id === null ? '' : ' AND splash_id = :id') . ' ORDER BY role_id');
        $stmt->execute([':tid' => $tenantId] + ($id === null ? [] : [':id' => $id]));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['splash_id']][] = (int) $row['role_id'];
        }

        return $out;
    }

    /**
     * People, not times.
     *
     * @return array<int, array<string, int>> splash id => totals
     */
    private function numbers(int $tenantId, ?int $id = null): array
    {
        $stmt = $this->db->prepare(
            "SELECT splash_id, COUNT(*) AS shown,
                    SUM(CASE WHEN outcome = 'opened' THEN 1 ELSE 0 END) AS opened,
                    SUM(CASE WHEN outcome = 'dismissed' THEN 1 ELSE 0 END) AS dismissed,
                    SUM(CASE WHEN outcome = 'later' THEN 1 ELSE 0 END) AS later
               FROM splash_answers WHERE tenant_id = :tid" . ($id === null ? '' : ' AND splash_id = :id') . ' GROUP BY splash_id'
        );
        $stmt->execute([':tid' => $tenantId] + ($id === null ? [] : [':id' => $id]));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['splash_id']] = [
                'shown' => (int) $row['shown'], 'opened' => (int) $row['opened'],
                'dismissed' => (int) $row['dismissed'], 'later' => (int) $row['later'],
            ];
        }

        return $out;
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function together(callable $work): mixed
    {
        if ($this->db->inTransaction()) {
            return $work();
        }
        $this->db->beginTransaction();
        try {
            $done = $work();
            $this->db->commit();

            return $done;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
