<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

use PDO;

/**
 * Courses, their topics (facets and values) and skills (design 57, section
 * 3). Staff only. Every query binds the workspace.
 */
final class Courses
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM learn_courses WHERE tenant_id = :t ORDER BY id');
        $stmt->execute([':t' => $tenantId]);

        return array_values(array_map(self::out(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array<string, mixed> */
    public function find(int $tenantId, int $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM learn_courses WHERE tenant_id = :t AND id = :i');
        $stmt->execute([':t' => $tenantId, ':i' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw LearningRefused::notFound('Course');
        }

        return self::out($row);
    }

    /**
     * @param array<string, mixed> $in handle, title, summary, languages, status
     *
     * @return array<string, mixed>
     */
    public function save(int $tenantId, ?int $id, array $in, ?int $by): array
    {
        $fields = [];
        if ($id === null || array_key_exists('handle', $in)) {
            $handle = $in['handle'] ?? null;
            if (!is_string($handle) || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $handle) !== 1) {
                throw LearningRefused::field('handle', 'A short name of lower-case letters, digits and dashes');
            }
            $taken = $this->db->prepare('SELECT 1 FROM learn_courses WHERE tenant_id = :t AND handle = :h AND id <> :i');
            $taken->execute([':t' => $tenantId, ':h' => $handle, ':i' => $id ?? 0]);
            if ($taken->fetchColumn() !== false) {
                throw LearningRefused::field('handle', 'Another course has this short name');
            }
            $fields['handle'] = $handle;
        }
        if ($id === null || array_key_exists('title', $in)) {
            $fields['title'] = self::text($in['title'] ?? null, 'title', true);
        }
        if (array_key_exists('summary', $in)) {
            $fields['summary'] = self::text($in['summary'], 'summary', false);
        }
        if (array_key_exists('languages', $in)) {
            $langs = $in['languages'];
            if (!is_array($langs) || $langs === [] || !array_is_list($langs) || array_filter($langs, static fn (mixed $l): bool => !is_string($l) || preg_match('/^[a-z]{2}$/', $l) !== 1) !== []) {
                throw LearningRefused::field('languages', 'Languages are two-letter codes, such as ["en", "ar"]');
            }
            $fields['languages'] = json_encode(array_values(array_unique($langs)), JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('status', $in)) {
            if (!in_array($in['status'], ['draft', 'published', 'archived'], true)) {
                throw LearningRefused::field('status', 'A course is a draft, published or archived');
            }
            $fields['status'] = $in['status'];
        }
        if ($id === null) {
            $cols = array_keys($fields);
            $this->db->prepare('INSERT INTO learn_courses (tenant_id, created_by_profile_id, ' . implode(', ', $cols) . ') VALUES (:t, :by, :' . implode(', :', $cols) . ')')
                ->execute([':t' => $tenantId, ':by' => $by] + array_combine(array_map(static fn (string $c): string => ':' . $c, $cols), array_values($fields)));

            return $this->find($tenantId, (int) $this->db->lastInsertId());
        }
        $this->find($tenantId, $id);
        if ($fields !== []) {
            $set = implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($fields)));
            $this->db->prepare("UPDATE learn_courses SET {$set}, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :t AND id = :i")
                ->execute([':t' => $tenantId, ':i' => $id] + array_combine(array_map(static fn (string $c): string => ':' . $c, array_keys($fields)), array_values($fields)));
        }

        return $this->find($tenantId, $id);
    }

    /**
     * Adds or renames a topic group (facet) and its values, by key.
     *
     * @param array<string, mixed>       $name
     * @param array<mixed> $values key and name each, as sent
     */
    public function saveFacet(int $tenantId, int $courseId, string $key, array $name, array $values): int
    {
        $this->find($tenantId, $courseId);
        self::key($key);
        $nameJson = self::text($name, 'name', true);
        // Every value is checked before anything is written, and the writes
        // are one transaction: a bad value saves neither the group nor the rest.
        $rows = [];
        foreach (array_values($values) as $i => $v) {
            if (!is_array($v) || !is_string($v['key'] ?? null)) {
                throw LearningRefused::field('values', 'Each value needs a key and a name');
            }
            self::key($v['key']);
            $rows[$i] = [$v['key'], self::text($v['name'] ?? null, 'values', true)];
        }

        return $this->inTransaction(function () use ($tenantId, $courseId, $key, $nameJson, $rows): int {
            $facetId = $this->upsert('learn_facets', ['course_id' => $courseId], $tenantId, $key, $nameJson, 'name');
            foreach ($rows as $i => [$valueKey, $valueName]) {
                $this->upsert('learn_facet_values', ['facet_id' => $facetId], $tenantId, $valueKey, $valueName, 'name', $i, true);
            }

            return $facetId;
        });
    }

    /** @param array<string, mixed> $title */
    public function saveSkill(int $tenantId, int $courseId, string $key, array $title): int
    {
        $this->find($tenantId, $courseId);
        self::key($key);

        return $this->upsert('learn_skills', ['course_id' => $courseId], $tenantId, $key, self::text($title, 'title', true), 'title');
    }

    /**
     * Sets which skills and topic values a question has, by key, within its
     * course only. All or nothing: a key that is not text, or not in the
     * course, changes nothing. Two writers at once on one question go one
     * after the other (the question's row is locked), so the tags are always
     * one writer's, never a mix.
     *
     * @param array<mixed> $skills skill keys
     * @param array<mixed> $facets facet key => value keys
     */
    public function link(int $tenantId, int $courseId, int $itemId, array $skills, array $facets): void
    {
        foreach ($skills as $k) {
            if (!is_string($k)) {
                throw LearningRefused::field('skills', 'Each skill is given by its key');
            }
        }
        foreach ($facets as $values) {
            if (!is_array($values) || array_filter($values, static fn (mixed $v): bool => !is_string($v)) !== []) {
                throw LearningRefused::field('facets', 'Each topic gives a list of value keys');
            }
        }
        $this->inTransaction(function () use ($tenantId, $courseId, $itemId, $skills, $facets): void {
            $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ' FOR UPDATE' : '';
            $row = $this->db->prepare('SELECT id FROM learn_items WHERE tenant_id = :t AND course_id = :c AND id = :i' . $lock);
            $row->execute([':t' => $tenantId, ':c' => $courseId, ':i' => $itemId]);
            if ($row->fetchColumn() === false) {
                throw LearningRefused::notFound('Question');
            }
            $this->relink($tenantId, $courseId, $itemId, $skills, $facets);
        });
    }

    /**
     * @param array<mixed> $skills checked: keys as text
     * @param array<mixed> $facets checked: lists of keys as text
     */
    private function relink(int $tenantId, int $courseId, int $itemId, array $skills, array $facets): void
    {
        $ids = function (string $sql, array $p): array {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($p);
            $row = $stmt->fetchColumn();
            if ($row === false) {
                throw LearningRefused::field('links', 'A skill or topic that is not in this course');
            }

            return [(int) $row];
        };
        $skillIds = [];
        foreach ($skills as $k) {
            $skillIds = [...$skillIds, ...$ids('SELECT id FROM learn_skills WHERE tenant_id = :t AND course_id = :c AND key = :k', [':t' => $tenantId, ':c' => $courseId, ':k' => $k])];
        }
        $valueIds = [];
        foreach ($facets as $facet => $values) {
            foreach ((array) $values as $v) {
                // A key made of digits comes back from a PHP array as a number.
                $valueIds = [...$valueIds, ...$ids(
                    'SELECT v.id FROM learn_facet_values v JOIN learn_facets f ON f.tenant_id = v.tenant_id AND f.id = v.facet_id
                      WHERE v.tenant_id = :t AND f.course_id = :c AND f.key = :f AND v.key = :k',
                    [':t' => $tenantId, ':c' => $courseId, ':f' => (string) $facet, ':k' => (string) $v]
                )];
            }
        }
        $p = [':t' => $tenantId, ':i' => $itemId];
        $this->db->prepare('DELETE FROM learn_item_skills WHERE tenant_id = :t AND item_id = :i')->execute($p);
        $this->db->prepare('DELETE FROM learn_item_facet_values WHERE tenant_id = :t AND item_id = :i')->execute($p);
        foreach (array_unique($skillIds) as $s) {
            $this->db->prepare('INSERT INTO learn_item_skills (tenant_id, item_id, skill_id) VALUES (:t, :i, :s)')->execute($p + [':s' => $s]);
        }
        foreach (array_unique($valueIds) as $v) {
            $this->db->prepare('INSERT INTO learn_item_facet_values (tenant_id, item_id, facet_value_id) VALUES (:t, :i, :v)')->execute($p + [':v' => $v]);
        }
    }

    /** @param array<string, int> $parent */
    private function upsert(string $table, array $parent, int $tenantId, string $key, string $text, string $column, int $position = 0, bool $reorder = false): int
    {
        $col = array_key_first($parent);
        // Values follow the order they were last sent in; a group or skill keeps its place.
        $move = $reorder ? ', position = excluded.position' : '';
        // One statement, so two writers with the same new key both succeed:
        // the second waits for the first and renames what it made.
        $this->db->prepare(
            "INSERT INTO {$table} (tenant_id, {$col}, key, {$column}, position) VALUES (:t, :p, :k, :x, :pos)
             ON CONFLICT (tenant_id, {$col}, key) DO UPDATE SET {$column} = excluded.{$column}{$move}, updated_at = CURRENT_TIMESTAMP"
        )->execute([':t' => $tenantId, ':p' => $parent[$col], ':k' => $key, ':x' => $text, ':pos' => $position]);
        $find = $this->db->prepare("SELECT id FROM {$table} WHERE tenant_id = :t AND {$col} = :p AND key = :k");
        $find->execute([':t' => $tenantId, ':p' => $parent[$col], ':k' => $key]);

        return (int) $find->fetchColumn();
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function inTransaction(\Closure $work): mixed
    {
        if ($this->db->inTransaction()) {
            return $work();
        }
        $this->db->beginTransaction();
        try {
            $out = $work();
            $this->db->commit();

            return $out;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private static function key(string $key): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $key) !== 1) {
            throw LearningRefused::field('key', 'A key is lower-case letters, digits, dashes or underscores');
        }
    }

    private static function text(mixed $v, string $field, bool $required): string
    {
        if ($v === null && !$required) {
            return '{}';
        }
        if (!is_array($v) || $v === [] || array_is_list($v)) {
            throw LearningRefused::field($field, 'Give the text by language, for example {"en": "…"}');
        }
        foreach ($v as $lang => $s) {
            if (!is_string($lang) || preg_match('/^[a-z]{2}$/', $lang) !== 1 || !is_string($s) || mb_strlen($s) > 2000) {
                throw LearningRefused::field($field, 'Give the text by language, for example {"en": "…"}');
            }
        }

        return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return array<string, mixed>
     */
    private static function out(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'handle' => (string) $r['handle'],
            'title' => json_decode((string) $r['title'], true, 8, JSON_THROW_ON_ERROR),
            'summary' => json_decode((string) $r['summary'], true, 8, JSON_THROW_ON_ERROR),
            'languages' => json_decode((string) $r['languages'], true, 4, JSON_THROW_ON_ERROR),
            'status' => (string) $r['status'],
        ];
    }
}
