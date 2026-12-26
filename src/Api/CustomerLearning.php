<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Learning\Enrolments;
use Whity\Core\Learning\Items;
use Whity\Core\Learning\LearnerData;
use Whity\Core\Learning\LearningRefused;
use Whity\Core\Learning\Practice;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Http\JsonBody;

/**
 * The learner's side of learning in the customer area (design 57, section 9):
 * `/api/v1/customer-area/{handle}/learn/{rest}`. The customer area has
 * already found the workspace and a signed-in customer; this finds the
 * learner's own contacts and answers only from their own enrolments. With
 * learning off, every address answers 404, as a course they aren't in does.
 *
 *  GET   courses                      their courses
 *  GET   courses/{id}/content[?mode=timed]   published questions; keys for tutor mode only
 *  GET   courses/{id}/state[?since=]  their states, notes, open tests, removals
 *  GET   courses/{id}/results         their results by topic and skill
 *  POST  sessions                     a test, by client_uuid
 *  PATCH sessions/{id}                time used and state, If-Match
 *  GET   sessions/{id}/review         a submitted test's answers and keys
 *  POST  responses                    an answer, by client_uuid
 *  PUT   items/{id}/state             flag and crossed-out choices, If-Match
 *  PUT   items/{id}/note              their note, If-Match; empty deletes
 */
final class CustomerLearning
{
    private const NOT_FOUND = 'This page is not here.';

    /** The reason a learner's phone reads as "keep my answers, try later". */
    public const PAUSED_CODE = 'learning_off';

    private const PAUSED = 'Learning is paused in this workspace. Your answers are kept.';

    public function __construct(
        private readonly PDO $db,
        private readonly SharedStoreInterface $store,
        private readonly Enrolments $enrolments,
        private readonly Items $items,
        private readonly Practice $practice,
        private readonly LearnerData $data,
        private readonly ?\Whity\Core\Learning\LearningEvents $events = null,
    ) {
    }

    private ?int $profileId = null;

    /** @param list<int> $contactIds the signed-in customer's contacts in this workspace */
    public function answer(Request $request, int $tenantId, array $contactIds, string $rest, ?int $profileId = null): Response
    {
        if (!(new \Whity\Core\Learning\LearningSwitches($this->db))->of($tenantId)['enabled']) {
            // Someone enrolled in a published course here already knows learning
            // exists: tell their phone it is paused, not gone, so it keeps the
            // answers waiting. Everybody else gets the plain 404.
            if ($contactIds !== [] && $this->enrolments->activeCourses($tenantId, $contactIds) !== []) {
                return Response::error(self::PAUSED, 404, ['code' => self::PAUSED_CODE]);
            }

            return Response::error(self::NOT_FOUND, 404);
        }
        $method = $request->getMethod();
        $parts = explode('/', trim($rest, '/'));
        if ($method !== 'GET' && $contactIds !== []) {
            // Writes, per learner: high enough for a phone sending a day's queue at once.
            $refused = RateLimits::learnWritesPerHour()->take($this->store, 'learn-write:' . $tenantId . ':' . min($contactIds));
            if ($refused !== null) {
                return $refused;
            }
        }
        $this->profileId = $profileId;
        try {
            return match (true) {
                $method === 'GET' && $parts === ['courses'] => $this->courses($tenantId, $contactIds),
                $method === 'GET' && count($parts) === 3 && $parts[0] === 'courses' && $parts[2] === 'content' => $this->content($request, $tenantId, $contactIds, self::id($parts[1])),
                $method === 'GET' && count($parts) === 3 && $parts[0] === 'courses' && $parts[2] === 'state' => $this->state($request, $tenantId, $contactIds, self::id($parts[1])),
                $method === 'GET' && count($parts) === 3 && $parts[0] === 'courses' && $parts[2] === 'results' => $this->results($tenantId, $contactIds, self::id($parts[1])),
                $method === 'POST' && $parts === ['sessions'] => $this->startSession($request, $tenantId, $contactIds),
                $method === 'PATCH' && count($parts) === 2 && $parts[0] === 'sessions' => $this->updateSession($request, $tenantId, $contactIds, self::id($parts[1])),
                $method === 'GET' && count($parts) === 3 && $parts[0] === 'sessions' && $parts[2] === 'review' => $this->review($tenantId, $contactIds, self::id($parts[1])),
                $method === 'POST' && $parts === ['responses'] => $this->respond($request, $tenantId, $contactIds),
                $method === 'PUT' && count($parts) === 3 && $parts[0] === 'items' && in_array($parts[2], ['state', 'note'], true) => $this->itemWrite($request, $tenantId, $contactIds, self::id($parts[1]), $parts[2]),
                default => Response::error(self::NOT_FOUND, 404),
            };
        } catch (LearningRefused $e) {
            return $e->status === 404 ? Response::error(self::NOT_FOUND, 404) : Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\JsonException) {
            return Response::error('Send the body as JSON', 400);
        }
    }

    /** @param list<int> $contactIds */
    private function courses(int $tenantId, array $contactIds): Response
    {
        $courses = $this->enrolments->activeCourses($tenantId, $contactIds);
        if ($courses === []) {
            return Response::json(['data' => []]);
        }
        $in = implode(',', array_fill(0, count($courses), '?'));
        $stmt = $this->db->prepare("SELECT id, handle, title, summary, languages, timed_only FROM learn_courses WHERE tenant_id = ? AND id IN ({$in}) ORDER BY id");
        $stmt->execute([$tenantId, ...array_keys($courses)]);

        return Response::json(['data' => array_map(static fn (array $c): array => [
            'id' => (int) $c['id'],
            'handle' => (string) $c['handle'],
            'title' => json_decode((string) $c['title'], true, 8, JSON_THROW_ON_ERROR),
            'summary' => json_decode((string) $c['summary'], true, 8, JSON_THROW_ON_ERROR),
            'languages' => json_decode((string) $c['languages'], true, 4, JSON_THROW_ON_ERROR),
            // Timed tests only: the phone offers no tutor mode and keeps no keys.
            'timed_only' => DbBool::of($c['timed_only']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC))]);
    }

    /** @param list<int> $contactIds */
    private function content(Request $request, int $tenantId, array $contactIds, int $courseId): Response
    {
        $contactId = $this->enrolments->learnerIn($tenantId, $courseId, $contactIds);
        $timedOnly = $this->practice->timedOnly($tenantId, $courseId);
        // A timed-only course gives no keys whatever the mode asked.
        $timed = $timedOnly || self::query($request, 'mode') === 'timed';
        $items = $this->items->published($tenantId, $courseId, !$timed);
        $structure = $this->structure($tenantId, $courseId);
        $body = ['course_id' => $courseId, 'with_keys' => !$timed, 'timed_only' => $timedOnly] + $structure + ['items' => $items];
        $etag = '"' . hash('sha256', json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) . '"';
        if ($request->getHeader('If-None-Match') === $etag) {
            return new Response(304, '', ['ETag' => $etag]);
        }
        if (!$timed) {
            $key = 'learn:' . $tenantId . ':' . $contactId . ':' . $courseId;
            foreach ([RateLimits::learnContentPerHour(), RateLimits::learnContentPerDay()] as $rule) {
                $refused = $rule->take($this->store, $key . ':' . $rule->name);
                if ($refused !== null) {
                    return $refused;
                }
            }
        }

        return Response::json(['data' => $body])->withHeaders(['ETag' => $etag]);
    }

    /** @param list<int> $contactIds */
    private function state(Request $request, int $tenantId, array $contactIds, int $courseId): Response
    {
        $since = self::query($request, 'since');
        $removals = $this->data->removalsSince($tenantId, $contactIds, is_string($since) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/', $since) === 1 ? str_replace('T', ' ', $since) : '1970-01-01 00:00:00', $this->profileId);
        $mine = array_values(array_filter($removals, static fn (array $r): bool => $r['course_id'] === $courseId));
        try {
            $contactId = $this->enrolments->learnerIn($tenantId, $courseId, $contactIds);
        } catch (LearningRefused $e) {
            // A device of a forgotten learner learns to remove its copy.
            if ($mine !== []) {
                return Response::json(['data' => ['removed' => $mine]], 410);
            }
            throw $e;
        }

        // Forgotten and enrolled again: another phone still has to drop its old copy first.
        return Response::json(['data' => $this->practice->state($tenantId, $courseId, $contactId) + ['removed' => $mine]]);
    }

    /** @param list<int> $contactIds */
    private function results(int $tenantId, array $contactIds, int $courseId): Response
    {
        $contactId = $this->enrolments->learnerIn($tenantId, $courseId, $contactIds);
        $tally = function (string $join, string $key) use ($tenantId, $courseId, $contactId): array {
            $stmt = $this->db->prepare(
                "SELECT {$key} AS k, COUNT(*) AS total, SUM(CASE WHEN r.correct THEN 1 ELSE 0 END) AS correct
                   FROM learn_responses r {$join}
                  WHERE r.tenant_id = :t AND r.course_id = :c AND r.contact_id = :p AND " . Practice::COUNTED . "
                  GROUP BY {$key} ORDER BY {$key}"
            );
            $stmt->execute([':t' => $tenantId, ':c' => $courseId, ':p' => $contactId]);

            return array_map(static fn (array $r): array => ['id' => (int) $r['k'], 'total' => (int) $r['total'], 'correct' => (int) $r['correct']], $stmt->fetchAll(PDO::FETCH_ASSOC));
        };
        $overall = $tally('', 'r.course_id');

        return Response::json(['data' => [
            'overall' => $overall[0] ?? ['id' => $courseId, 'total' => 0, 'correct' => 0],
            'by_facet_value' => $tally('JOIN learn_item_facet_values f ON f.tenant_id = r.tenant_id AND f.item_id = r.item_id', 'f.facet_value_id'),
            'by_skill' => $tally('JOIN learn_item_skills s ON s.tenant_id = r.tenant_id AND s.item_id = r.item_id', 's.skill_id'),
        ]]);
    }

    /** @param list<int> $contactIds */
    private function startSession(Request $request, int $tenantId, array $contactIds): Response
    {
        $b = JsonBody::decode($request->getBody());
        $courseId = is_int($b['course_id'] ?? null) ? $b['course_id'] : 0;
        $contactId = $this->enrolments->learnerIn($tenantId, $courseId, $contactIds);
        $ids = $b['item_version_ids'] ?? null;
        $session = $this->practice->startSession(
            $tenantId,
            $courseId,
            $contactId,
            is_string($b['client_uuid'] ?? null) ? $b['client_uuid'] : '',
            is_string($b['mode'] ?? null) ? $b['mode'] : '',
            is_array($ids) && array_is_list($ids) ? $ids : [],
            is_array($b['filters'] ?? null) ? $b['filters'] : [],
            is_int($b['time_limit_s'] ?? null) ? $b['time_limit_s'] : null,
            is_int($b['elapsed_s'] ?? null) ? $b['elapsed_s'] : null,
        );

        return Response::json(['data' => $session], 201)->withHeaders(['ETag' => '"' . $session['version'] . '"']);
    }

    /** @param list<int> $contactIds */
    private function updateSession(Request $request, int $tenantId, array $contactIds, int $sessionId): Response
    {
        $b = JsonBody::decode($request->getBody());
        $courseId = $this->courseOf('learn_sessions', $tenantId, $sessionId);
        $contactId = $this->enrolments->learnerIn($tenantId, $courseId, $contactIds);
        $version = self::ifMatch($request);
        if ($version === null) {
            return Response::error('Send If-Match with the version you changed', 428);
        }
        $s = $this->practice->updateSession($tenantId, $contactId, $sessionId, $version, is_int($b['time_used_s'] ?? null) ? $b['time_used_s'] : null, is_string($b['state'] ?? null) ? $b['state'] : null);
        if ($s['state'] === 'submitted') {
            $this->events?->sessionSubmitted($tenantId, $courseId, $sessionId, $s['mode'], count($s['item_version_ids']));
        }

        return Response::json(['data' => $s])->withHeaders(['ETag' => '"' . $s['version'] . '"']);
    }

    /** @param list<int> $contactIds */
    private function review(int $tenantId, array $contactIds, int $sessionId): Response
    {
        $courseId = $this->courseOf('learn_sessions', $tenantId, $sessionId);
        $contactId = $this->enrolments->learnerIn($tenantId, $courseId, $contactIds);

        return Response::json(['data' => $this->practice->review($tenantId, $contactId, $sessionId)]);
    }

    /** @param list<int> $contactIds */
    private function respond(Request $request, int $tenantId, array $contactIds): Response
    {
        $b = JsonBody::decode($request->getBody());
        $courseId = is_int($b['course_id'] ?? null) ? $b['course_id'] : 0;
        $contactId = $this->enrolments->learnerIn($tenantId, $courseId, $contactIds);
        $sessionId = null;
        if (is_string($b['session_uuid'] ?? null)) {
            $stmt = $this->db->prepare('SELECT id FROM learn_sessions WHERE tenant_id = :t AND client_uuid = :u AND contact_id = :p');
            $stmt->execute([':t' => $tenantId, ':u' => $b['session_uuid'], ':p' => $contactId]);
            $found = $stmt->fetchColumn();
            if ($found === false) {
                throw LearningRefused::notFound('Test');
            }
            $sessionId = (int) $found;
        }
        try {
            $at = new \DateTimeImmutable(is_string($b['answered_at'] ?? null) ? $b['answered_at'] : 'now');
        } catch (\Exception) {
            throw LearningRefused::field('answered_at', 'Give the time as ISO 8601');
        }
        $now = new \DateTimeImmutable('now');
        if ($at > $now->modify('+5 minutes') || $at < $now->modify('-90 days')) {
            $at = $now;
        }
        $out = $this->practice->answer(
            $tenantId,
            $courseId,
            $contactId,
            is_string($b['client_uuid'] ?? null) ? $b['client_uuid'] : '',
            $sessionId,
            is_int($b['item_id'] ?? null) ? $b['item_id'] : 0,
            is_int($b['item_version_id'] ?? null) ? $b['item_version_id'] : 0,
            is_array($b['answer'] ?? null) ? $b['answer'] : [],
            is_bool($b['client_correct'] ?? null) ? $b['client_correct'] : null,
            is_int($b['seconds'] ?? null) ? $b['seconds'] : 0,
            ($b['changed'] ?? false) === true,
            $at,
            is_int($b['waited_s'] ?? null) ? $b['waited_s'] : null,
        );

        return Response::json(['data' => $out['response']], $out['stored'] ? 201 : 200);
    }

    /** @param list<int> $contactIds */
    private function itemWrite(Request $request, int $tenantId, array $contactIds, int $itemId, string $what): Response
    {
        $b = JsonBody::decode($request->getBody());
        $courseId = $this->courseOf('learn_items', $tenantId, $itemId);
        $contactId = $this->enrolments->learnerIn($tenantId, $courseId, $contactIds);
        $version = self::ifMatch($request);
        if ($version === null) {
            return Response::error('Send If-Match with the version you changed ("0" for none)', 428);
        }
        if ($what === 'note') {
            $out = $this->practice->setNote($tenantId, $courseId, $contactId, $itemId, $version, is_string($b['body'] ?? null) ? $b['body'] : '');
        } else {
            $struck = $b['struck'] ?? null;
            $out = $this->practice->setState($tenantId, $courseId, $contactId, $itemId, $version, is_bool($b['flagged'] ?? null) ? $b['flagged'] : null, is_array($struck) && array_is_list($struck) ? $struck : null);
        }

        return Response::json(['data' => $out])->withHeaders(['ETag' => '"' . $out['version'] . '"']);
    }

    /** @return array{facets: list<array<string, mixed>>, skills: list<array<string, mixed>>} */
    private function structure(int $tenantId, int $courseId): array
    {
        $facets = $this->db->prepare('SELECT id, key, name FROM learn_facets WHERE tenant_id = :t AND course_id = :c ORDER BY position, id');
        $facets->execute([':t' => $tenantId, ':c' => $courseId]);
        $values = $this->db->prepare('SELECT v.id, v.facet_id, v.key, v.name FROM learn_facet_values v JOIN learn_facets f ON f.tenant_id = v.tenant_id AND f.id = v.facet_id
                                       WHERE v.tenant_id = :t AND f.course_id = :c ORDER BY v.position, v.id');
        $values->execute([':t' => $tenantId, ':c' => $courseId]);
        $byFacet = [];
        foreach ($values->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $byFacet[(int) $v['facet_id']][] = ['id' => (int) $v['id'], 'key' => (string) $v['key'], 'name' => json_decode((string) $v['name'], true, 8, JSON_THROW_ON_ERROR)];
        }
        $skills = $this->db->prepare('SELECT id, key, title FROM learn_skills WHERE tenant_id = :t AND course_id = :c ORDER BY position, id');
        $skills->execute([':t' => $tenantId, ':c' => $courseId]);
        $links = $this->db->prepare(
            'SELECT l.item_id, l.skill_id AS id, \'skill\' AS kind FROM learn_item_skills l JOIN learn_items i ON i.tenant_id = l.tenant_id AND i.id = l.item_id WHERE l.tenant_id = :t AND i.course_id = :c
             UNION ALL
             SELECT l.item_id, l.facet_value_id AS id, \'value\' AS kind FROM learn_item_facet_values l JOIN learn_items i ON i.tenant_id = l.tenant_id AND i.id = l.item_id WHERE l.tenant_id = :t2 AND i.course_id = :c2'
        );
        $links->execute([':t' => $tenantId, ':c' => $courseId, ':t2' => $tenantId, ':c2' => $courseId]);
        $itemLinks = [];
        foreach ($links->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $itemLinks[] = ['item_id' => (int) $l['item_id'], 'kind' => (string) $l['kind'], 'id' => (int) $l['id']];
        }

        return [
            'facets' => array_values(array_map(static fn (array $f): array => ['id' => (int) $f['id'], 'key' => (string) $f['key'], 'name' => json_decode((string) $f['name'], true, 8, JSON_THROW_ON_ERROR), 'values' => $byFacet[(int) $f['id']] ?? []], $facets->fetchAll(PDO::FETCH_ASSOC))),
            'skills' => array_values(array_map(static fn (array $s): array => ['id' => (int) $s['id'], 'key' => (string) $s['key'], 'title' => json_decode((string) $s['title'], true, 8, JSON_THROW_ON_ERROR)], $skills->fetchAll(PDO::FETCH_ASSOC))),
            'links' => $itemLinks,
        ];
    }

    private function courseOf(string $table, int $tenantId, int $id): int
    {
        $stmt = $this->db->prepare("SELECT course_id FROM {$table} WHERE tenant_id = :t AND id = :i");
        $stmt->execute([':t' => $tenantId, ':i' => $id]);
        $course = $stmt->fetchColumn();
        if ($course === false) {
            throw LearningRefused::notFound('Page');
        }

        return (int) $course;
    }

    private static function id(string $s): int
    {
        if (preg_match('/^[1-9][0-9]{0,17}$/', $s) !== 1) {
            throw LearningRefused::notFound('Page');
        }

        return (int) $s;
    }

    private static function ifMatch(Request $request): ?int
    {
        $raw = trim((string) $request->getHeader('If-Match'));
        if (preg_match('/^(?:W\/)?"(\d{1,9})"$/', $raw, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    private static function query(Request $request, string $name): ?string
    {
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $q);
        $v = $q[$name] ?? null;

        return is_string($v) ? $v : null;
    }
}
