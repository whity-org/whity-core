<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

use PDO;
use Whity\Core\Db\DbBool;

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
     * `timed_only`: no learner gets a question's key, reasons or explanation
     * before their hand-in is recorded (no tutor mode, no keys in content).
     *
     * @param array<string, mixed> $in handle, title, summary, languages, status, timed_only
     *
     * @return array<string, mixed>
     */
    public function save(int $tenantId, ?int $id, array $in, ?int $by): array
    {
        $fields = [];
        if ($id === null || array_key_exists('handle', $in)) {
            $handle = $in['handle'] ?? null;
            if (!is_string($handle) || preg_match('/^[a-z0-9][a-z0-9-]{0,63}\z/', $handle) !== 1) {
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
        if (array_key_exists('timed_only', $in)) {
            if (!is_bool($in['timed_only'])) {
                throw LearningRefused::field('timed_only', 'Give true or false');
            }
            $fields['timed_only'] = $in['timed_only'] ? 1 : 0;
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
        $facetId = $this->upsert('learn_facets', ['course_id' => $courseId], $tenantId, $key, $nameJson, 'name');
        foreach (array_values($values) as $i => $v) {
            if (!is_array($v) || !is_string($v['key'] ?? null)) {
                throw LearningRefused::field('values', 'Each value needs a key and a name');
            }
            self::key($v['key']);
            $this->upsert('learn_facet_values', ['facet_id' => $facetId], $tenantId, $v['key'], self::text($v['name'] ?? null, 'values', true), 'name', $i);
        }

        return $facetId;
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
     * course only.
     *
     * @param list<string>                $skills
     * @param array<string, list<string>> $facets facet key => value keys
     */
    public function link(int $tenantId, int $courseId, int $itemId, array $skills, array $facets): void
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
    private function upsert(string $table, array $parent, int $tenantId, string $key, string $text, string $column, int $position = 0): int
    {
        $col = array_key_first($parent);
        $find = $this->db->prepare("SELECT id FROM {$table} WHERE tenant_id = :t AND {$col} = :p AND key = :k");
        $find->execute([':t' => $tenantId, ':p' => $parent[$col], ':k' => $key]);
        $id = $find->fetchColumn();
        if ($id !== false) {
            $this->db->prepare("UPDATE {$table} SET {$column} = :x, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :t AND id = :i")
                ->execute([':x' => $text, ':t' => $tenantId, ':i' => (int) $id]);

            return (int) $id;
        }
        $this->db->prepare("INSERT INTO {$table} (tenant_id, {$col}, key, {$column}, position) VALUES (:t, :p, :k, :x, :pos)")
            ->execute([':t' => $tenantId, ':p' => $parent[$col], ':k' => $key, ':x' => $text, ':pos' => $position]);

        return (int) $this->db->lastInsertId();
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
            'timed_only' => DbBool::of($r['timed_only'] ?? false),
        ];
    }
}
