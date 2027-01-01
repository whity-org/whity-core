<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\i18n\LocalizedText;

/**
 * A platform's browse tree (WHIT-1519, design section 45 §4.1): what customers
 * look through and vendors are put under. At most three levels.
 *
 * @phpstan-type Category array{id: int, parent_id: ?int, key: string, name: array<string, string>, sort: int, level: int, fields: array<string, mixed>}
 */
final class PlatformCategories
{
    private const MOST = 500;
    private const LEVELS = 3;

    public function __construct(private readonly InventoryDb $db)
    {
    }

    /**
     * In the order people see them: each followed by the ones under it.
     *
     * @return list<Category>
     */
    public function list(int $platformId): array
    {
        $rows = $this->db->all(
            'SELECT id, parent_id, key, name, sort, fields FROM platform_categories WHERE platform_id = :platform_id ORDER BY sort, id',
            [':platform_id' => $platformId]
        );
        $under = [];
        foreach ($rows as $row) {
            $under[(int) ($row['parent_id'] ?? 0)][] = $row;
        }

        return self::branch($under, 0, 1);
    }

    /**
     * @param array<string, mixed>                              $data  `key`, `name`, `parent_id`, `sort`, `fields` (by `<plugin>.<key>`)
     * @param array<string, \Whity\Sdk\Platform\PlatformField> $asked the fields plugins add in the owner's workspace
     * @return Category
     */
    public function create(OwnedPlatform $platform, array $data, array $asked = []): array
    {
        return $this->alone($platform, function (array $all) use ($platform, $data, $asked): int {
            if (count($all) >= self::MOST) {
                throw new PlatformRejectedException('A platform can have up to ' . self::MOST . ' categories', extra: ['code' => 'categories_many', 'max' => self::MOST]);
            }
            $parent = $this->parent($all, $data['parent_id'] ?? null, null);
            $beside = count(array_filter($all, static fn (array $c): bool => $c['parent_id'] === $parent));
            $key = PlatformInput::key($data['key'] ?? null);
            if (in_array($key, array_column($all, 'key'), true)) {
                throw PlatformRejectedException::field('key', 'Another category already has this key', 409, 'key_taken');
            }

            return $this->db->insert(
                'INSERT INTO platform_categories (platform_id, parent_id, key, name, sort, fields) VALUES (:platform_id, :parent, :key, :name, :sort, :fields)',
                [
                    ':platform_id' => $platform->id, ':parent' => $parent, ':key' => $key,
                    ':name' => LocalizedText::encode(PlatformInput::name($data['name'] ?? null, 'name')),
                    ':sort' => PlatformInput::sort($data['sort'] ?? $beside),
                    ':fields' => self::encode(PlatformPart::answers($asked, $data['fields'] ?? null, 'fields')),
                ]
            );
        });
    }

    /**
     * @param array<string, mixed>                              $changes `name`, `parent_id`, `sort`, `fields`; a key never changes, links use it
     * @param array<string, \Whity\Sdk\Platform\PlatformField> $asked   the fields plugins add in the owner's workspace
     * @return Category
     */
    public function update(OwnedPlatform $platform, int $id, array $changes, array $asked = []): array
    {
        return $this->alone($platform, function (array $all) use ($platform, $id, $changes, $asked): int {
            $now = $all[$id] ?? throw PlatformRejectedException::notFound('Category');
            $this->db->run(
                'UPDATE platform_categories SET name = :name, parent_id = :parent, sort = :sort, fields = :fields, updated_at = CURRENT_TIMESTAMP WHERE platform_id = :platform_id AND id = :id',
                [
                    ':name' => LocalizedText::encode(array_key_exists('name', $changes) ? PlatformInput::name($changes['name'], 'name', $now['name']) : $now['name']),
                    ':parent' => array_key_exists('parent_id', $changes) ? $this->parent($all, $changes['parent_id'], $id) : $now['parent_id'],
                    ':sort' => array_key_exists('sort', $changes) ? PlatformInput::sort($changes['sort']) : $now['sort'],
                    // Values of a plugin that is off are kept for when it is on again.
                    ':fields' => self::encode(array_key_exists('fields', $changes) ? PlatformPart::answers($asked, $changes['fields'], 'fields') + array_diff_key($now['fields'], $asked) : $now['fields']),
                    ':platform_id' => $platform->id,
                    ':id' => $id,
                ]
            );

            return $id;
        });
    }

    /** Delete one that nothing is under and no vendor is in. */
    public function delete(OwnedPlatform $platform, int $id): void
    {
        $this->db->transaction(function () use ($platform, $id): void {
            $platform->alone($this->db);
            $all = array_column($this->list($platform->id), null, 'id');
            if (!isset($all[$id])) {
                throw PlatformRejectedException::notFound('Category');
            }
            if (in_array($id, array_column($all, 'parent_id'), true)) {
                throw PlatformRejectedException::conflict('in_use', 'There are categories under this one. Move or delete them first.', ['by' => 'categories']);
            }
            // `category_ids` is stored as `[3,7]`.
            $vendor = $this->db->one(
                "SELECT v.id FROM platform_vendors v
                  WHERE v.platform_id = :platform_id AND REPLACE(REPLACE(v.category_ids, '[', ','), ']', ',') LIKE :category LIMIT 1",
                [':platform_id' => $platform->id, ':category' => '%,' . $id . ',%']
            );
            if ($vendor !== null) {
                throw PlatformRejectedException::conflict('in_use', 'Vendors are in this category. Move them to another first.', ['by' => 'vendors']);
            }
            $this->db->run('DELETE FROM platform_categories WHERE platform_id = :platform_id AND id = :id', [':platform_id' => $platform->id, ':id' => $id]);
        });
    }

    /**
     * The ids a vendor may be put under, checked to be this platform's.
     *
     * @return list<int>
     */
    public function chosen(OwnedPlatform $platform, mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > 20) {
            throw PlatformRejectedException::field('category_ids', 'category_ids is a list of up to 20 categories', code: 'categories_chosen', values: ['max' => 20]);
        }
        $known = $raw === [] ? [] : array_column($this->list($platform->id), 'id');
        foreach ($raw as $id) {
            if (!in_array($id, $known, true)) {
                throw PlatformRejectedException::field('category_ids', 'Choose from this platform\'s categories', code: 'category_gone');
            }
        }

        return array_values(array_unique($raw));
    }

    // ---- helpers ----

    /**
     * One change to the tree at a time, so two moves can't make a loop together.
     *
     * @param \Closure(array<int, Category>): int $change
     * @return Category
     */
    private function alone(OwnedPlatform $platform, \Closure $change): array
    {
        $id = $this->db->transaction(function () use ($platform, $change): int {
            $platform->alone($this->db);

            return $change(array_column($this->list($platform->id), null, 'id'));
        });

        return array_column($this->list($platform->id), null, 'id')[$id] ?? throw PlatformRejectedException::notFound('Category');
    }

    /** @param array<string, mixed> $fields */
    private static function encode(array $fields): string
    {
        return $fields === [] ? '{}' : PlatformInput::encode($fields);
    }

    /**
     * @param array<int, list<array<string, mixed>>> $under
     * @return list<Category>
     */
    private static function branch(array $under, int $parent, int $level): array
    {
        $out = [];
        foreach ($under[$parent] ?? [] as $row) {
            $out[] = [
                'id' => (int) $row['id'], 'parent_id' => InventoryDb::int($row['parent_id']), 'key' => (string) $row['key'],
                'name' => LocalizedText::decode($row['name']), 'sort' => (int) $row['sort'], 'level' => $level, 'fields' => PlatformInput::json($row['fields']),
            ];
            array_push($out, ...self::branch($under, (int) $row['id'], $level + 1));
        }

        return $out;
    }

    /** @param array<int, Category> $all */
    private function parent(array $all, mixed $raw, ?int $moving): ?int
    {
        if ($raw === null) {
            return null;
        }
        if (!is_int($raw) || !isset($all[$raw])) {
            throw PlatformRejectedException::field('parent_id', 'Choose one of this platform\'s categories', code: 'category_gone');
        }
        // What is under the one being moved goes with it, so its depth counts too.
        $deepest = $moving === null ? 0 : $all[$moving]['level'];
        foreach ($moving === null ? [] : $all as $category) {
            for ($up = $category['id']; $up !== null && $up !== $moving; $up = $all[$up]['parent_id'] ?? null);
            if ($up !== $moving) {
                continue;
            }
            if ($category['id'] === $raw) {
                throw PlatformRejectedException::field('parent_id', 'A category can\'t be under itself', code: 'parent_inside');
            }
            $deepest = max($deepest, $category['level']);
        }
        $depth = $moving === null ? 1 : $deepest - $all[$moving]['level'] + 1;
        if ($all[$raw]['level'] + $depth > self::LEVELS) {
            throw PlatformRejectedException::field('parent_id', 'Categories go ' . self::LEVELS . ' levels deep at most', code: 'too_deep', values: ['max' => self::LEVELS]);
        }

        return $raw;
    }
}
