<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use PDO;
use Whity\Core\Learning\Courses;
use Whity\Core\Learning\Enrolments;
use Whity\Core\Learning\Items;
use Whity\Core\Learning\LearningEvents;
use Whity\Core\Learning\LearningRefused as CoreRefused;
use Whity\Core\Learning\Results;
use Whity\Sdk\Learning\LearningRefused;
use Whity\Sdk\Learning\WorkspaceLearning;

/**
 * {@see WorkspaceLearning} pinned to the workspace the call runs in (SDK 1.280).
 *
 * Declaring the service is not enough. Each kind of call needs a core
 * permission an operator approved for one of the plugin's roles in this
 * workspace ({@see PluginCoreGrants}): reading courses `learn_courses:read`,
 * reading questions `learn_items:read`, writing drafts `learn_items:write`,
 * enrolling `learn_enrolments:manage`, totals `learn_results:read_all`.
 * Without it the call is refused (403). While learning is off in the
 * workspace, every call is refused (404).
 */
final class HostWorkspaceLearning implements WorkspaceLearning
{
    use PinnedWorkspace;

    /** Named in PinnedWorkspace's refusal. */
    private const SERVICE = 'Learning';

    /** @var \Closure(string, int): bool whether the plugin holds an approved permission in a workspace */
    private readonly \Closure $may;

    /** @param \Closure(string, int): bool|null $may null: nothing is approved */
    public function __construct(
        private readonly PDO $db,
        private readonly Results $results,
        \Closure $workspace,
        private readonly ?LearningEvents $events = null,
        ?\Closure $may = null,
    ) {
        $this->workspace = $workspace;
        $this->may = $may ?? static fn (string $permission, int $tenantId): bool => false;
    }

    /**
     * The same service for one plugin in its workspace: the host registers
     * one, each scope pins its own with that plugin's approved permissions.
     *
     * @param \Closure(string, int): bool $may
     */
    public function pinnedTo(\Closure $workspace, \Closure $may): self
    {
        return new self($this->db, $this->results, $workspace, $this->events, $may);
    }

    public function courses(): array
    {
        return $this->guard(\Whity\Core\RBAC\CorePermissions::LEARN_COURSES_READ, fn (): array => array_map(
            static fn (array $c): array => ['id' => $c['id'], 'handle' => $c['handle'], 'title' => $c['title'], 'status' => $c['status']],
            (new Courses($this->db))->all($this->workspace()),
        ));
    }

    public function items(int $courseId, ?string $status = null): array
    {
        return $this->guard(\Whity\Core\RBAC\CorePermissions::LEARN_ITEMS_READ, function () use ($courseId, $status): array {
            (new Courses($this->db))->find($this->workspace(), $courseId);

            return (new Items($this->db))->forStaff($this->workspace(), $courseId, $status);
        });
    }

    public function saveDraft(int $courseId, string $uid, string $type, array $draft): array
    {
        return $this->guard(\Whity\Core\RBAC\CorePermissions::LEARN_ITEMS_WRITE, function () use ($courseId, $uid, $type, $draft): array {
            (new Courses($this->db))->find($this->workspace(), $courseId);

            return (new Items($this->db))->saveDraft($this->workspace(), $courseId, $uid, $type, $draft, null, 'plugin', 'plugin');
        });
    }

    public function saveTopic(int $courseId, string $key, array $name, array $values): void
    {
        $this->guard(\Whity\Core\RBAC\CorePermissions::LEARN_COURSES_MANAGE, function () use ($courseId, $key, $name, $values): bool {
            (new Courses($this->db))->saveFacet($this->workspace(), $courseId, $key, $name, $values);

            return true;
        });
    }

    public function saveSkill(int $courseId, string $key, array $title): void
    {
        $this->guard(\Whity\Core\RBAC\CorePermissions::LEARN_COURSES_MANAGE, function () use ($courseId, $key, $title): bool {
            (new Courses($this->db))->saveSkill($this->workspace(), $courseId, $key, $title);

            return true;
        });
    }

    public function tag(int $courseId, string $uid, array $topics, array $skills): void
    {
        $this->guard(\Whity\Core\RBAC\CorePermissions::LEARN_ITEMS_WRITE, function () use ($courseId, $uid, $topics, $skills): bool {
            $t = $this->workspace();
            $courses = new Courses($this->db);
            $courses->find($t, $courseId);
            $item = (new Items($this->db))->byUid($t, $courseId, $uid);
            if ($item === null) {
                throw new CoreRefused('There is no question with that id in this course', 404);
            }
            $courses->link($t, $courseId, (int) $item['id'], array_values(array_filter($skills, 'is_string')), $topics);

            return true;
        });
    }

    public function enrol(int $courseId, int $contactId, ?string $group = null): void
    {
        $this->guard(\Whity\Core\RBAC\CorePermissions::LEARN_ENROLMENTS_MANAGE, function () use ($courseId, $contactId, $group): bool {
            $t = $this->workspace();
            (new Courses($this->db))->find($t, $courseId);
            (new Enrolments($this->db))->enrol($t, $courseId, $contactId, $group);
            $this->events?->enrolmentCreated($t, $courseId, $contactId, $group, null);

            return true;
        });
    }

    public function endEnrolment(int $courseId, int $contactId): void
    {
        $this->guard(\Whity\Core\RBAC\CorePermissions::LEARN_ENROLMENTS_MANAGE, function () use ($courseId, $contactId): bool {
            (new Enrolments($this->db))->end($this->workspace(), $courseId, $contactId);

            return true;
        });
    }

    public function totals(int $courseId): array
    {
        return $this->guard(\Whity\Core\RBAC\CorePermissions::LEARN_RESULTS_READ_ALL, function () use ($courseId): array {
            $t = $this->workspace();
            (new Courses($this->db))->find($t, $courseId);
            $all = $this->results->forCourse($t, $courseId, null, true, false);
            unset($all['rows']);
            $topics = $this->names(
                'SELECT v.id, f.key AS topic, v.key, v.name FROM learn_facet_values v
                   JOIN learn_facets f ON f.tenant_id = v.tenant_id AND f.id = v.facet_id
                  WHERE v.tenant_id = :t AND f.course_id = :c', $t, $courseId);
            $skills = $this->names('SELECT s.id, \'\' AS topic, s.key, s.title AS name FROM learn_skills s WHERE s.tenant_id = :t AND s.course_id = :c', $t, $courseId);
            $byTopic = [];
            foreach ($all['by_facet_value'] as $r) {
                if (isset($topics[$r['id']])) {
                    $n = $topics[$r['id']];
                    $byTopic[] = ['id' => $r['id'], 'topic' => $n['topic'], 'key' => $n['key'], 'name' => $n['name'], 'total' => $r['total'], 'correct' => $r['correct']];
                }
            }
            $bySkill = [];
            foreach ($all['by_skill'] as $r) {
                if (isset($skills[$r['id']])) {
                    $n = $skills[$r['id']];
                    $bySkill[] = ['id' => $r['id'], 'key' => $n['key'], 'name' => $n['name'], 'total' => $r['total'], 'correct' => $r['correct']];
                }
            }
            $all['by_facet_value'] = $byTopic;
            $all['by_skill'] = $bySkill;

            return $all;
        });
    }

    /**
     * The course's topic values or skills by id, with key and name, so a
     * plugin shows names, never bare numbers.
     *
     * @return array<int, array{topic: string, key: string, name: array<string, string>}>
     */
    private function names(string $sql, int $tenantId, int $courseId): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':t' => $tenantId, ':c' => $courseId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $n) {
            $name = json_decode((string) $n['name'], true);
            $out[(int) $n['id']] = [
                'topic' => (string) $n['topic'],
                'key' => (string) $n['key'],
                'name' => is_array($name) ? array_map('strval', array_filter($name, 'is_string')) : [],
            ];
        }

        return $out;
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function guard(string $permission, \Closure $work): mixed
    {
        try {
            $t = $this->workspace();
            if (!(new \Whity\Core\Learning\LearningSwitches($this->db))->of($t)['enabled']) {
                throw new CoreRefused('Learning is off in this workspace', 404);
            }
            if (!($this->may)($permission, $t)) {
                throw new CoreRefused('This plugin needs the ' . $permission . ' permission approved for one of its roles in this workspace', 403);
            }

            return $work();
        } catch (CoreRefused $e) {
            $field = $e->extra['field'] ?? null;

            throw new LearningRefused($e->clientMessage, $e->status, is_string($field) ? $field : null);
        }
    }
}
