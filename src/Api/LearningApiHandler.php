<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Learning\Courses;
use Whity\Core\Learning\Enrolments;
use Whity\Core\Learning\Items;
use Whity\Core\Learning\LearnerData;
use Whity\Core\Learning\LearningRefused;
use Whity\Core\Learning\Results;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * The staff side of learning (design 57, sections 3 to 5 and 10):
 * courses, topics and skills; questions and their review; enrolments and
 * teachers; results; forgetting a learner; learning's own settings.
 *
 * The router checks each route's permission. On top of that:
 *  - approving, publishing, forgetting and the settings are a person's: an
 *    AI app, an agent, an API key or the host itself is refused (403), and
 *    an agent's request becomes a proposal through approvals instead;
 *  - results: someone with `learn_results:read` sees only the courses and
 *    groups they teach (404 for any other), `learn_results:read_all` sees
 *    all; a caller that is not a person sees codes, not names, and nothing
 *    for a group under five learners;
 *  - the writer can't approve their own version unless
 *    `learning.self_approve` is on.
 */
final class LearningApiHandler
{
    private const PERSON_ONLY = 'Only a person can do this, from Whity itself. An assistant can ask for it through approvals.';

    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
        private readonly RoleChecker $roles,
        private readonly Courses $courses,
        private readonly Items $items,
        private readonly Enrolments $enrolments,
        private readonly Results $results,
        private readonly LearnerData $learners,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?\Whity\Core\Learning\LearningEvents $events = null,
    ) {
    }

    // ── courses ──────────────────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function courses(Request $request, array $params = []): Response
    {
        return $this->run($request, fn (int $t): Response => Response::json(['data' => $this->courses->all($t)]));
    }

    /** @param array<string, string> $params */
    public function createCourse(Request $request, array $params = []): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request): Response {
            $course = $this->courses->save($t, null, JsonBody::parsed($request), $me);
            $this->record($t, $me, 'learn.course_created', 'learn_course', $course['id']);

            return Response::json(['data' => $course], 201);
        });
    }

    /** @param array<string, string> $params */
    public function course(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t) use ($params): Response {
            $id = self::id($params['id'] ?? '');

            return Response::json(['data' => $this->courses->find($t, $id) + $this->outline($t, $id)]);
        });
    }

    /** @param array<string, string> $params */
    public function updateCourse(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params): Response {
            $id = self::id($params['id'] ?? '');
            $before = $this->courses->find($t, $id);
            $course = $this->courses->save($t, $id, JsonBody::parsed($request), $me);
            $this->record($t, $me, 'learn.course_changed', 'learn_course', $course['id']);
            if ($course['timed_only'] && !$before['timed_only']) {
                // Phones drop the keys the next time they open the course.
                $course['note'] = 'Learners who already opened this course may still have its answers on their phones until they open it again.';
            }

            return Response::json(['data' => $course]);
        });
    }

    /** @param array<string, string> $params */
    public function saveFacet(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params): Response {
            $in = JsonBody::parsed($request);
            $course = self::id($params['id'] ?? '');
            $id = $this->courses->saveFacet($t, $course, (string) ($params['key'] ?? ''), is_array($in['name'] ?? null) ? $in['name'] : [], array_values(is_array($in['values'] ?? null) ? $in['values'] : []));
            $this->record($t, $me, 'learn.facet_saved', 'learn_facet', $id, ['course_id' => $course]);

            return Response::json(['data' => ['id' => $id]]);
        });
    }

    /** @param array<string, string> $params */
    public function saveSkill(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params): Response {
            $in = JsonBody::parsed($request);
            $course = self::id($params['id'] ?? '');
            $id = $this->courses->saveSkill($t, $course, (string) ($params['key'] ?? ''), is_array($in['title'] ?? null) ? $in['title'] : []);
            $this->record($t, $me, 'learn.skill_saved', 'learn_skill', $id, ['course_id' => $course]);

            return Response::json(['data' => ['id' => $id]]);
        });
    }

    // ── questions ────────────────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function items(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t) use ($request, $params): Response {
            $course = self::id($params['id'] ?? '');
            $this->courses->find($t, $course);
            $status = self::query($request, 'status');
            if ($status !== null && !in_array($status, ['draft', 'in_review', 'approved', 'published', 'retired'], true)) {
                throw LearningRefused::field('status', 'A status is draft, in_review, approved, published or retired');
            }

            $page = \Whity\Http\PaginationParams::fromPath($request->getPath());

            return Response::json([
                'data' => $this->items->forStaff($t, $course, $status, $page->perPage, $page->offset),
                'pagination' => $page->meta($this->items->countForStaff($t, $course, $status)),
                'explained' => $this->items->explainedForStaff($t, $course, $status),
            ]);
        });
    }

    /** @param array<string, string> $params */
    public function saveItem(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params): Response {
            $course = self::id($params['id'] ?? '');
            $this->courses->find($t, $course);
            $in = JsonBody::parsed($request);
            $draft = is_array($in['draft'] ?? null) ? $in['draft'] : [];
            $origin = self::byMachine($request) ? (self::byAi($request) ? 'ai' : 'plugin') : 'person';
            $saved = $this->items->saveDraft($t, $course, (string) ($in['uid'] ?? ''), (string) ($in['type'] ?? ''), $draft, $me, $origin);
            $this->record($t, $me, 'learn.item_draft_saved', 'learn_item', $saved['item_id'], ['version_no' => $saved['version_no'], 'origin' => $origin]);

            return Response::json(['data' => $saved], $saved['created'] ? 201 : 200);
        });
    }

    /** @param array<string, string> $params */
    public function item(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t) use ($params): Response {
            $item = $this->items->find($t, self::id($params['id'] ?? ''));
            $stmt = $this->db->prepare('SELECT * FROM learn_item_versions WHERE tenant_id = :t AND item_id = :i ORDER BY version_no DESC');
            $stmt->execute([':t' => $t, ':i' => (int) $item['id']]);
            $versions = array_map(static function (array $v): array {
                $out = ['id' => (int) $v['id'], 'version_no' => (int) $v['version_no'], 'origin' => (string) $v['origin'],
                    'written_by' => $v['created_by_profile_id'] === null ? null : (int) $v['created_by_profile_id'],
                    'approved_by' => $v['approved_by_profile_id'] === null ? null : (int) $v['approved_by_profile_id']];
                foreach (['stem', 'options', 'answer_key', 'explanation', 'key_point', 'refs'] as $k) {
                    $out[$k] = json_decode((string) $v[$k], true, 16, JSON_THROW_ON_ERROR);
                }

                return $out + ['difficulty' => (string) $v['difficulty'], 'est_seconds' => $v['est_seconds'] === null ? null : (int) $v['est_seconds']];
            }, $stmt->fetchAll(PDO::FETCH_ASSOC));

            return Response::json(['data' => [
                'id' => (int) $item['id'], 'course_id' => (int) $item['course_id'], 'uid' => (string) $item['uid'], 'type' => (string) $item['type_key'],
                'status' => (string) $item['status'], 'published_version_id' => $item['current_version_id'] === null ? null : (int) $item['current_version_id'],
                'versions' => $versions,
            ]]);
        });
    }

    /** @param array<string, string> $params */
    public function submitItem(Request $request, array $params): Response
    {
        return $this->step($request, $params, false, 'learn.item_submitted', fn (int $t, int $i) => $this->items->submit($t, $i));
    }

    /** @param array<string, string> $params */
    public function giveBackItem(Request $request, array $params): Response
    {
        return $this->step($request, $params, false, 'learn.item_given_back', fn (int $t, int $i) => $this->items->giveBack($t, $i));
    }

    /** @param array<string, string> $params */
    public function approveItem(Request $request, array $params): Response
    {
        return $this->step($request, $params, true, 'learn.item_approved', function (int $t, int $i, int $me) use ($request): void {
            $version = JsonBody::parsed($request)['version_id'] ?? null;
            if (!is_int($version)) {
                throw LearningRefused::field('version_id', 'Send the version_id you read');
            }
            $this->items->approve($t, $i, $me, $this->switches($t)['self_approve'], $version);
        });
    }

    /** @param array<string, string> $params */
    public function publishItem(Request $request, array $params): Response
    {
        return $this->step($request, $params, true, 'learn.item_published', function (int $t, int $i, int $me): void {
            $this->items->publish($t, $i);
            $item = $this->items->find($t, $i);
            $this->events?->itemPublished($t, (int) $item['course_id'], $i, (int) $item['current_version_id'], $me);
        });
    }

    /** @param array<string, string> $params */
    public function retireItem(Request $request, array $params): Response
    {
        return $this->step($request, $params, false, 'learn.item_retired', fn (int $t, int $i) => $this->items->retire($t, $i));
    }

    /** @param array<string, string> $params */
    public function linkItem(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params): Response {
            $item = $this->items->find($t, self::id($params['id'] ?? ''));
            $in = JsonBody::parsed($request);
            $skills = array_values(array_filter(is_array($in['skills'] ?? null) ? $in['skills'] : [], 'is_string'));
            $facets = is_array($in['facets'] ?? null) ? $in['facets'] : [];
            $this->courses->link($t, (int) $item['course_id'], (int) $item['id'], $skills, $facets);
            $this->record($t, $me, 'learn.item_linked', 'learn_item', (int) $item['id'], ['skills' => $skills, 'facets' => array_keys($facets)]);

            return Response::json(['data' => ['id' => (int) $item['id']]]);
        });
    }

    // ── enrolments and teachers ──────────────────────────────────────────

    /** @param array<string, string> $params */
    public function enrol(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params): Response {
            $course = self::id($params['id'] ?? '');
            $this->courses->find($t, $course);
            $contact = self::id($params['contact'] ?? '');
            $group = JsonBody::parsed($request)['group'] ?? null;
            $group = is_string($group) && $group !== '' ? $group : null;
            $this->enrolments->enrol($t, $course, $contact, $group);
            $this->record($t, $me, 'learn.enrolled', 'contact', $contact, ['course_id' => $course]);
            $this->events?->enrolmentCreated($t, $course, $contact, $group, $me);

            return Response::json(['data' => ['course_id' => $course, 'contact_id' => $contact]]);
        });
    }

    /** @param array<string, string> $params */
    public function unenrol(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($params): Response {
            $course = self::id($params['id'] ?? '');
            $contact = self::id($params['contact'] ?? '');
            $this->enrolments->end($t, $course, $contact);
            $this->record($t, $me, 'learn.enrolment_ended', 'contact', $contact, ['course_id' => $course]);

            return new Response(204, '', []);
        });
    }

    /** @param array<string, string> $params */
    public function addTeacher(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params): Response {
            // A teacher reads learners' results: only a person gives that.
            if (self::byMachine($request) || $me === null) {
                return Response::error(self::PERSON_ONLY, 403);
            }
            $course = self::id($params['id'] ?? '');
            $this->courses->find($t, $course);
            $profile = self::id($params['profile'] ?? '');
            $group = JsonBody::parsed($request)['group'] ?? null;
            $this->enrolments->addTeacher($t, $course, $profile, is_string($group) && $group !== '' ? $group : null);
            $this->record($t, $me, 'learn.teacher_added', 'profile', $profile, ['course_id' => $course]);

            return Response::json(['data' => ['course_id' => $course, 'profile_id' => $profile]]);
        });
    }

    /** @param array<string, string> $params */
    public function removeTeacher(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params): Response {
            if (self::byMachine($request) || $me === null) {
                return Response::error(self::PERSON_ONLY, 403);
            }
            $course = self::id($params['id'] ?? '');
            $profile = self::id($params['profile'] ?? '');
            $this->enrolments->removeTeacher($t, $course, $profile);
            $this->record($t, $me, 'learn.teacher_removed', 'profile', $profile, ['course_id' => $course]);

            return new Response(204, '', []);
        });
    }

    // ── results ──────────────────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function results(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params): Response {
            $course = self::id($params['id'] ?? '');
            $this->courses->find($t, $course);
            $groups = null;
            if (!$this->has($request, $t, $me, CorePermissions::LEARN_RESULTS_READ_ALL)) {
                $teaches = $me === null ? null : $this->enrolments->teaches($t, $course, $me);
                if ($teaches === null) {
                    throw LearningRefused::notFound('Course');
                }
                $groups = $teaches['all'] ? null : $teaches['groups'];
            }
            $machine = self::byMachine($request);

            return Response::json(['data' => $this->results->forCourse($t, $course, $groups, $machine, $this->switches($t)['ai_names'])]);
        });
    }

    // ── a learner's data ─────────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function forget(Request $request, array $params): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params): Response {
            if (self::byMachine($request) || $me === null) {
                return Response::error(self::PERSON_ONLY, 403, ['code' => 'person_only']);
            }
            $contact = self::id($params['contact'] ?? '');
            $this->contactIn($t, $contact);
            $counts = $this->learners->forget($t, $contact);
            $this->record($t, $me, 'learn.learner_forgotten', 'contact', $contact, ['counts' => $counts]);

            return Response::json(['data' => ['removed' => $counts]]);
        }, true);
    }

    // ── settings ─────────────────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function getSettings(Request $request, array $params = []): Response
    {
        return $this->run($request, fn (int $t): Response => Response::json(['data' => $this->settingsOf($t)]), true);
    }

    /** @param array<string, string> $params */
    public function updateSettings(Request $request, array $params = []): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request): Response {
            if (self::byMachine($request) || $me === null) {
                return Response::error(self::PERSON_ONLY, 403, ['code' => 'person_only']);
            }
            $in = JsonBody::parsed($request);
            $map = ['enabled' => SettingsRegistry::LEARNING_ENABLED, 'keep_months' => SettingsRegistry::LEARNING_KEEP_MONTHS, 'ai_names' => SettingsRegistry::LEARNING_AI_NAMES, 'self_approve' => SettingsRegistry::LEARNING_SELF_APPROVE];
            $changes = [];
            foreach ($map as $field => $key) {
                if (!array_key_exists($field, $in)) {
                    continue;
                }
                $v = $in[$field];
                $value = is_bool($v) ? ($v ? 'true' : 'false') : (is_int($v) ? (string) $v : null);
                $problem = $value === null ? 'Give true, false or a number' : SettingsRegistry::validate($key, $value);
                if ($problem !== null) {
                    throw LearningRefused::field($field, $problem);
                }
                $changes[$key] = $value;
            }
            foreach ($changes as $key => $value) {
                $this->settings->setTenant($t, $key, $value);
            }
            if ($changes !== []) {
                $this->record($t, $me, 'learn.settings_changed', 'workspace', $t, ['keys' => array_keys($changes)]);
            }

            return Response::json(['data' => $this->settingsOf($t)]);
        }, true);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * Not a person at the keyboard: an AI app or agent (MCP), an API key, or
     * the host itself (a plugin's own code).
     */
    public static function byMachine(Request $request): bool
    {
        $user = $request->user ?? null;

        return self::byAi($request)
            || ActiveApiKey::current() !== null
            || $request->getActorKind() === Request::ACTOR_SYSTEM
            || (is_object($user) && !isset($user->profile_id));
    }

    private static function byAi(Request $request): bool
    {
        $user = $request->user ?? null;

        return McpCallerScope::active() !== null
            || $request->getActorKind() === Request::ACTOR_AGENT
            || (is_object($user) && ($user->type ?? null) === 'mcp');
    }

    /**
     * @param array<string, string>                $params
     * @param callable(int, int, int): void        $do
     */
    private function step(Request $request, array $params, bool $personOnly, string $action, callable $do): Response
    {
        return $this->run($request, function (int $t, ?int $me) use ($request, $params, $personOnly, $action, $do): Response {
            if ($me === null || ($personOnly && self::byMachine($request))) {
                return Response::error(self::PERSON_ONLY, 403, ['code' => 'person_only']);
            }
            $id = self::id($params['id'] ?? '');
            $do($t, $id, $me);
            $this->record($t, $me, $action, 'learn_item', $id);
            $item = $this->items->find($t, $id);

            return Response::json(['data' => ['id' => $id, 'status' => (string) $item['status'], 'published_version_id' => $item['current_version_id'] === null ? null : (int) $item['current_version_id']]]);
        });
    }

    private function has(Request $request, int $t, ?int $me, string $permission): bool
    {
        return $me !== null
            && McpCallerScope::permits($request->user ?? McpCallerScope::active(), $permission, true)
            && $this->roles->hasPermissionForProfile($me, $permission, $t);
    }

    /** @return array{enabled: bool, keep_months: int, ai_names: bool, self_approve: bool} */
    private function switches(int $t): array
    {
        return (new \Whity\Core\Learning\LearningSwitches($this->db))->of($t);
    }

    /** @return array{enabled: bool, keep_months: int, ai_names: bool, self_approve: bool} */
    private function settingsOf(int $t): array
    {
        return $this->switches($t);
    }

    /** @return array{facets: list<array<string, mixed>>, skills: list<array<string, mixed>>} */
    private function outline(int $t, int $course): array
    {
        $facets = $this->db->prepare('SELECT id, key, name FROM learn_facets WHERE tenant_id = :t AND course_id = :c ORDER BY position, id');
        $facets->execute([':t' => $t, ':c' => $course]);
        $values = $this->db->prepare('SELECT v.id, v.facet_id, v.key, v.name FROM learn_facet_values v JOIN learn_facets f ON f.tenant_id = v.tenant_id AND f.id = v.facet_id WHERE v.tenant_id = :t AND f.course_id = :c ORDER BY v.position, v.id');
        $values->execute([':t' => $t, ':c' => $course]);
        $byFacet = [];
        foreach ($values->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $byFacet[(int) $v['facet_id']][] = ['id' => (int) $v['id'], 'key' => (string) $v['key'], 'name' => json_decode((string) $v['name'], true, 8, JSON_THROW_ON_ERROR)];
        }
        $skills = $this->db->prepare('SELECT id, key, title FROM learn_skills WHERE tenant_id = :t AND course_id = :c ORDER BY position, id');
        $skills->execute([':t' => $t, ':c' => $course]);

        return [
            'facets' => array_values(array_map(static fn (array $f): array => ['id' => (int) $f['id'], 'key' => (string) $f['key'], 'name' => json_decode((string) $f['name'], true, 8, JSON_THROW_ON_ERROR), 'values' => $byFacet[(int) $f['id']] ?? []], $facets->fetchAll(PDO::FETCH_ASSOC))),
            'skills' => array_values(array_map(static fn (array $s): array => ['id' => (int) $s['id'], 'key' => (string) $s['key'], 'title' => json_decode((string) $s['title'], true, 8, JSON_THROW_ON_ERROR)], $skills->fetchAll(PDO::FETCH_ASSOC))),
        ];
    }

    private function contactIn(int $t, int $contact): void
    {
        $stmt = $this->db->prepare('SELECT 1 FROM contacts WHERE tenant_id = :t AND id = :i');
        $stmt->execute([':t' => $t, ':i' => $contact]);
        if ($stmt->fetchColumn() === false) {
            throw LearningRefused::notFound('Contact');
        }
    }

    /** @param array<string, mixed> $metadata */
    private function record(int $t, ?int $me, string $action, string $type, int $id, array $metadata = []): void
    {
        $this->audit?->record($action, ['tenant_id' => $t, 'actor_user_id' => $me, 'target_type' => $type, 'target_id' => $id, 'metadata' => $metadata]);
    }

    /** @param callable(int, ?int): Response $work */
    /**
     * @param bool $whileOff only the settings and forgetting a learner work
     *                       while learning is off (design 57, section 7)
     */
    private function run(Request $request, callable $work, bool $whileOff = false): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for learning', 403);
            }
            if (!$whileOff && !$this->switches($tenantId)['enabled']) {
                return Response::error('Learning is off in this workspace', 404);
            }
            $user = $request->user ?? null;
            $me = is_object($user) && isset($user->profile_id) && is_numeric($user->profile_id) ? (int) $user->profile_id : null;

            return $work($tenantId, $me);
        } catch (LearningRefused $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\JsonException) {
            return Response::error('The request body is not valid JSON', 400);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[LearningApiHandler]', $e);

            return Response::error('Something went wrong with learning. Try again.', 500);
        }
    }

    private static function id(string $s): int
    {
        if (preg_match('/^[1-9][0-9]{0,17}$/', $s) !== 1) {
            throw LearningRefused::notFound('Page');
        }

        return (int) $s;
    }

    private static function query(Request $request, string $name): ?string
    {
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $q);
        $v = $q[$name] ?? null;

        return is_string($v) ? $v : null;
    }
}
