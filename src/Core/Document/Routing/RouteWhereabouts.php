<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Privacy\PrivatePeople;

/**
 * Where a route is now, and whether somebody can take back what they passed on
 * (WHIT-1856). Reads only: the trail and the open items are the record.
 *
 * For the people a route reached. The person who SENT a form reads its stages
 * through {@see \Whity\Core\Form\SubmissionProgress} instead, without names.
 *
 * TAKING BACK is open to one person, for one act: whoever made the newest move
 * on the route by passing it on, while nobody it reached has acted. A note is no
 * move, and neither is a change to what was sent or asking for it back. Asking for
 * an opinion is one: people were asked to work on it. CHANGING what was sent is
 * open to the same person for exactly as long.
 *
 * Stateless — worker-safe.
 *
 * @phpstan-type Now array{state: string, stage: ?string, position: ?int, people: list<string>, more: int, stand_ins: list<array{for: string, name: string}>, since: ?string, outcome: ?string, instead: bool}
 */
final class RouteWhereabouts
{
    /** Somebody holds it. */
    public const WAITING = 'waiting';
    /** Back with the person who sent it, for changes. */
    public const WITH_AUTHOR = 'with_author';
    public const FINISHED = 'finished';
    public const WITHDRAWN = 'withdrawn';

    /** Names shown before "and N more". */
    private const NAMES = 3;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Where each route is now, by route id. A route the office moved a form away
     * from answers with where the form is now.
     *
     * @param list<int> $routeIds
     * @return array<int, Now>
     */
    public function now(int $tenantId, array $routeIds): array
    {
        $current = $this->current($tenantId, $routeIds);
        if ($current === []) {
            return [];
        }
        $ids = array_values(array_unique($current));

        $items = [];
        foreach ($this->openItems($tenantId, $ids) as $row) {
            $items[(int) $row['route_id']][] = $row;
        }
        $last = $this->lastMoves($tenantId, $ids);
        $verdicts = $this->verdicts($tenantId, $ids);
        $away = $this->awayAmong($tenantId, array_map(intval(...), array_column(array_merge(...$items), 'profile_id')));

        $found = [];
        foreach ($ids as $id) {
            $open = $items[$id] ?? [];
            if ($open === []) {
                $withdrawn = isset($last[$id]) && DbBool::of($last[$id]['withdrawal'] ?? false);
                $found[$id] = [
                    'state' => $withdrawn ? self::WITHDRAWN : self::FINISHED,
                    'stage' => null,
                    'position' => null,
                    'people' => [],
                    'more' => 0,
                    'stand_ins' => [],
                    'since' => isset($last[$id]) ? (string) $last[$id]['occurred_at'] : null,
                    'outcome' => $withdrawn ? null : ($verdicts[$id] ?? null),
                    'instead' => false,
                ];
                continue;
            }
            // Several stages can hold it at once: the furthest one is where it got to.
            $position = max(array_map(static fn (array $row): int => (int) $row['position'], $open));
            $at = array_values(array_filter($open, static fn (array $row): bool => (int) $row['position'] === $position));
            $names = [];
            foreach ($at as $row) {
                $names[(int) $row['profile_id']] = trim((string) ($row['display_name'] ?? ''));
            }
            $names = array_filter(PrivatePeople::names($this->db, $names, $tenantId), static fn (string $name): bool => $name !== '');
            $shown = array_slice($names, 0, self::NAMES, true);
            $label = trim((string) ($at[0]['label'] ?? ''));
            $found[$id] = [
                'state' => $at[0]['role'] === RouteRecipientRepository::ROLE_AUTHOR ? self::WITH_AUTHOR : self::WAITING,
                'stage' => $label !== '' ? $label : null,
                'position' => $position,
                'people' => array_values($shown),
                'more' => max(0, count(array_unique(array_column($at, 'profile_id'))) - min(self::NAMES, count($names))),
                'stand_ins' => $this->standIns($tenantId, $at, array_intersect_key($shown, $away)),
                'since' => min(array_map(static fn (array $row): string => (string) $row['since'], $at)),
                'outcome' => null,
                // WHIT-2132: back for changes, with somebody else than whoever sent it.
                'instead' => $at[0]['role'] === RouteRecipientRepository::ROLE_AUTHOR && $at[0]['asked_by_event_id'] !== null,
            ];
        }

        $out = [];
        foreach ($current as $routeId => $id) {
            $out[$routeId] = $found[$id];
        }

        return $out;
    }

    /**
     * The routes on which this person can take back what they passed on, with the
     * trail event that passed it on: route id => event id.
     *
     * @param list<int> $routeIds
     * @return array<int, int>
     */
    public function takeable(int $tenantId, int $profileId, array $routeIds): array
    {
        $mine = array_filter(
            $this->lastMoves($tenantId, $routeIds),
            static fn (array $event): bool => $event['action'] === RouteAction::FORWARDED && (int) $event['actor_profile_id'] === $profileId,
        );
        $out = [];
        foreach ($mine as $routeId => $event) {
            if ($this->whyNot($tenantId, $routeId, (int) $event['id'], (string) $event['occurred_at']) === null) {
                $out[$routeId] = (int) $event['id'];
            }
        }

        return $out;
    }

    /**
     * Whether this person can take it back, and if not, who acted since and when.
     * Null when they passed nothing on here.
     *
     * @return array{can: bool, event_id: int, sent_at: string, reason: ?string, by: ?string, at: ?string}|null
     */
    public function takeBack(int $tenantId, int $profileId, int $routeId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, occurred_at FROM document_route_events
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND action = :forwarded AND actor_profile_id = :profile_id
              ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':forwarded' => RouteAction::FORWARDED, ':profile_id' => $profileId]);
        $sent = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($sent)) {
            return null;
        }
        $answer = ['event_id' => (int) $sent['id'], 'sent_at' => (string) $sent['occurred_at']];

        // The first move after it. My own means it came back to me, or I took it back.
        $after = $this->db->prepare(
            "SELECT e.actor_profile_id, e.occurred_at, p.display_name FROM document_route_events e
               LEFT JOIN profiles p ON p.id = e.actor_profile_id
                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = :tenant_id)
              WHERE e.tenant_id = :tenant_id AND e.route_id = :route_id AND e.id > :event_id
                AND (e.action NOT IN ('noted', 'changed', 'return_asked', 'handed_on') OR e.withdrawal = TRUE)
              ORDER BY e.id ASC LIMIT 1"
        );
        $after->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':event_id' => $answer['event_id']]);
        $next = $after->fetch(PDO::FETCH_ASSOC);
        $after->closeCursor();
        if (is_array($next)) {
            if ((int) $next['actor_profile_id'] === $profileId) {
                return null;
            }

            return ['can' => false] + $answer + [
                'reason' => 'acted',
                'by' => $this->name($tenantId, (int) $next['actor_profile_id'], $next['display_name']),
                'at' => (string) $next['occurred_at'],
            ];
        }
        $why = $this->whyNot($tenantId, $routeId, $answer['event_id'], $answer['sent_at']);

        return ['can' => $why === null] + $answer + ($why ?? ['reason' => null, 'by' => null, 'at' => null]);
    }

    /**
     * What this person sent last, as it stands (WHIT-1856): the note and the
     * values, with any change they made since. Given while they may still change
     * it, and after they took it back, so they never type it again.
     *
     * @return array{step_id: int, note: ?string, values: array<string, string>, changed_at: ?string, can_change: bool}|null
     */
    public function sent(int $tenantId, int $profileId, int $routeId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, step_id, note FROM document_route_events
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND action = :forwarded AND actor_profile_id = :profile_id
              ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':forwarded' => RouteAction::FORWARDED, ':profile_id' => $profileId]);
        $sent = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $last = $this->lastMoves($tenantId, [$routeId])[$routeId] ?? null;
        if (!is_array($sent) || $sent['step_id'] === null || $last === null) {
            return null;
        }
        $can = $this->takeBack($tenantId, $profileId, $routeId)['can'] ?? false;
        $tookBack = $last['action'] === RouteAction::TAKEN_BACK && (int) $last['actor_profile_id'] === $profileId;
        if (!$can && !$tookBack) {
            return null;
        }
        $change = $this->newestAfter($tenantId, $routeId, RouteAction::CHANGED, (int) $sent['id']);
        $values = [];
        foreach ((new RouteStepValueRepository($this->db))->currentForRoute($tenantId, $routeId) as $key => $value) {
            if ($value['step_id'] === (int) $sent['step_id'] && $value['event_id'] >= (int) $sent['id']) {
                $values[$key] = $value['value'];
            }
        }
        $note = $change === null ? $sent['note'] : $change['note'];

        return [
            'step_id' => (int) $sent['step_id'],
            'note' => $note === null || trim((string) $note) === '' ? null : (string) $note,
            'values' => $values,
            'changed_at' => $change === null ? null : (string) $change['occurred_at'],
            'can_change' => $can,
        ];
    }

    /**
     * When the sender last changed what the people here now were sent, and who.
     *
     * @return array{by: ?string, at: string}|null
     */
    public function changed(int $tenantId, int $routeId): ?array
    {
        $last = $this->lastMoves($tenantId, [$routeId])[$routeId] ?? null;
        $change = $last === null || $last['action'] !== RouteAction::FORWARDED
            ? null
            : $this->newestAfter($tenantId, $routeId, RouteAction::CHANGED, (int) $last['id']);

        return $last === null || $change === null ? null : [
            'by' => $this->name($tenantId, (int) $change['actor_profile_id'], $change['display_name']),
            'at' => (string) $change['occurred_at'],
        ] + $this->whatChanged($tenantId, $routeId, (int) $last['id'], $change['note']);
    }

    /**
     * What differs between how it was sent and how it stands: the note, and the
     * values by key. A person is given by name.
     *
     * @return array{note: array{before: ?string, after: ?string}|null, values: list<array{key: string, before: string, after: string}>}
     */
    private function whatChanged(int $tenantId, int $routeId, int $forwardId, mixed $note): array
    {
        $stmt = $this->db->prepare(
            'SELECT e.note, s.inputs FROM document_route_events e
               LEFT JOIN document_route_steps s ON s.id = e.step_id AND s.tenant_id = e.tenant_id
              WHERE e.tenant_id = :tenant_id AND e.id = :id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $forwardId]);
        $sent = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $people = [];
        foreach (RouteStepInputs::decode(is_array($sent) ? ($sent['inputs'] ?? []) : []) as $input) {
            $people[$input['key']] = $input['type'] === RouteStepInputs::TYPE_PERSON;
        }
        $shown = fn (string $key, string $value): string => ($people[$key] ?? false) && ctype_digit($value)
            ? ((new RouteRecipientRepository($this->db))->memberName($tenantId, (int) $value) ?: $value)
            : $value;

        $rows = $this->db->prepare(
            "SELECT v.value_key, v.value, v.event_id FROM route_step_values v
               JOIN document_route_events e ON e.id = v.event_id AND e.tenant_id = v.tenant_id
              WHERE v.tenant_id = :tenant_id AND v.route_id = :route_id
                AND (v.event_id = :forward_id OR (v.event_id > :forward_id AND e.action = 'changed'))
              ORDER BY v.id ASC"
        );
        $rows->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':forward_id' => $forwardId]);
        $before = [];
        $after = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int) $row['event_id'] === $forwardId) {
                $before[(string) $row['value_key']] = (string) $row['value'];
            } else {
                $after[(string) $row['value_key']] = (string) $row['value'];
            }
        }
        $values = [];
        foreach ($after as $key => $value) {
            $was = $before[$key] ?? '';
            if ($was !== $value) {
                $values[] = ['key' => (string) $key, 'before' => $shown((string) $key, $was), 'after' => $shown((string) $key, $value)];
            }
        }
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? $value : null;
        $was = $text(is_array($sent) ? $sent['note'] : null);

        return [
            'note' => $was === $text($note) ? null : ['before' => $was, 'after' => $text($note)],
            'values' => $values,
        ];
    }

    /**
     * When each of these routes was changed since it reached the people who have
     * it: route id => time (UTC).
     *
     * @param list<int> $routeIds
     * @return array<int, string>
     */
    public function changedAt(int $tenantId, array $routeIds): array
    {
        $forwards = array_filter(
            $this->lastMoves($tenantId, $routeIds),
            static fn (array $event): bool => $event['action'] === RouteAction::FORWARDED,
        );
        if ($forwards === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($forwards), '?'));
        $stmt = $this->db->prepare(
            "SELECT id, route_id, occurred_at FROM document_route_events
              WHERE tenant_id = ? AND route_id IN ({$marks}) AND action = 'changed'
              ORDER BY id ASC"
        );
        $stmt->execute([$tenantId, ...array_keys($forwards)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int) $row['id'] > (int) $forwards[(int) $row['route_id']]['id']) {
                $out[(int) $row['route_id']] = (string) $row['occurred_at'];
            }
        }

        return $out;
    }

    /**
     * Somebody who sent it on asked the people who have it now to return it.
     *
     * @return array{profile_id: int, by: ?string, at: string}|null
     */
    public function returnAsked(int $tenantId, int $routeId, ?int $askedBy = null): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT MAX(created_by_event_id) FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND closed_by_event_id IS NULL'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId]);
        $since = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($since === false || $since === null) {
            return null;
        }
        $asked = $this->newestAfter($tenantId, $routeId, RouteAction::RETURN_ASKED, (int) $since, $askedBy);

        return $asked === null ? null : [
            'profile_id' => (int) $asked['actor_profile_id'],
            'by' => $this->name($tenantId, (int) $asked['actor_profile_id'], $asked['display_name']),
            'at' => (string) $asked['occurred_at'],
        ];
    }

    /** @return array<string, mixed>|null */
    private function newestAfter(int $tenantId, int $routeId, string $action, int $eventId, ?int $actorId = null): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT e.id, e.actor_profile_id, e.occurred_at, e.note, p.display_name FROM document_route_events e
               LEFT JOIN profiles p ON p.id = e.actor_profile_id
                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = :tenant_id)
              WHERE e.tenant_id = :tenant_id AND e.route_id = :route_id AND e.action = :action AND e.id > :event_id'
            . ($actorId !== null ? ' AND e.actor_profile_id = :actor' : '')
            . ' ORDER BY e.id DESC LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':action' => $action, ':event_id' => $eventId]
            + ($actorId !== null ? [':actor' => $actorId] : []));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    /**
     * What stops taking back the newest move of a route, or null.
     *
     * @return array{reason: string, by: ?string, at: ?string}|null
     */
    private function whyNot(int $tenantId, int $routeId, int $eventId, string $sentAt): ?array
    {
        $finished = ['reason' => 'finished', 'by' => null, 'at' => null];
        // The office moved it to another route, or the final document is on its way.
        if ($this->current($tenantId, [$routeId])[$routeId] !== $routeId
            || (new RouteFinalisationRepository($this->db))->findForRoute($tenantId, $routeId) !== null) {
            return $finished;
        }
        $stmt = $this->db->prepare(
            'SELECT r.step_id, r.closed_by_event_id, s.satisfied_by FROM document_route_recipients r
               JOIN document_route_steps s ON s.id = r.step_id AND s.tenant_id = :tenant_id
              WHERE r.tenant_id = :tenant_id AND r.route_id = :route_id AND r.created_by_event_id = :event_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':event_id' => $eventId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $asked = array_filter($rows, static fn (array $row): bool => !RouteSatisfaction::isDelivery($row['satisfied_by']));
        foreach ($asked as $row) {
            if ($row['closed_by_event_id'] !== null) {
                return $finished;
            }
        }
        // It only told people, so there it ended. Nobody at all is another matter:
        // that is a send worth undoing.
        if ($rows !== [] && $asked === []) {
            return $finished;
        }
        if ($asked === []) {
            return null;
        }
        $steps = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['step_id'], $asked)));
        $marks = implode(', ', array_fill(0, count($steps), '?'));
        $opinion = $this->db->prepare(
            "SELECT o.requested_by, o.requested_at, p.display_name FROM route_opinions o
               LEFT JOIN profiles p ON p.id = o.requested_by
              WHERE o.tenant_id = ? AND o.route_id = ? AND (o.closed_at IS NULL OR o.requested_at >= ?) AND o.step_id IN ({$marks})
              ORDER BY o.id ASC LIMIT 1"
        );
        $opinion->execute([$tenantId, $routeId, $sentAt, ...$steps]);
        $asker = $opinion->fetch(PDO::FETCH_ASSOC);
        $opinion->closeCursor();

        return is_array($asker)
            ? ['reason' => 'acted', 'by' => $this->name($tenantId, (int) $asker['requested_by'], $asker['display_name']), 'at' => (string) $asker['requested_at']]
            : null;
    }

    private function name(int $tenantId, int $profileId, mixed $name): ?string
    {
        $name = trim((string) $name);

        return $name === '' ? null : PrivatePeople::names($this->db, [$profileId => $name], $tenantId)[$profileId];
    }

    /**
     * Route asked about => the route that carries the subject now.
     *
     * @param list<int> $routeIds
     * @return array<int, int>
     */
    private function current(int $tenantId, array $routeIds): array
    {
        $current = [];
        foreach (array_unique($routeIds) as $id) {
            $current[$id] = $id;
        }
        // A form moves a handful of times at most.
        for ($i = 0; $i < 10 && $current !== []; $i++) {
            $ids = array_values(array_unique($current));
            $marks = implode(', ', array_fill(0, count($ids), '?'));
            $stmt = $this->db->prepare(
                "SELECT id, superseded_by_route_id FROM document_routes
                  WHERE tenant_id = ? AND id IN ({$marks}) AND superseded_by_route_id IS NOT NULL"
            );
            $stmt->execute([$tenantId, ...$ids]);
            $moved = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $moved[(int) $row['id']] = (int) $row['superseded_by_route_id'];
            }
            if ($moved === []) {
                break;
            }
            $current = array_map(static fn (int $id): int => $moved[$id] ?? $id, $current);
        }

        return $current;
    }

    /**
     * @param non-empty-list<int> $routeIds
     * @return list<array<string, mixed>>
     */
    private function openItems(int $tenantId, array $routeIds): array
    {
        $marks = implode(', ', array_fill(0, count($routeIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT r.route_id, r.step_id, r.profile_id, r.role, r.asked_by_event_id, s.label, s.position, COALESCE(a.occurred_at, e.occurred_at) AS since, p.display_name
               FROM document_route_recipients r
               JOIN document_route_steps s ON s.id = r.step_id AND s.tenant_id = r.tenant_id
               JOIN document_route_events e ON e.id = r.created_by_event_id AND e.tenant_id = r.tenant_id
               LEFT JOIN document_route_events a ON a.id = r.asked_by_event_id AND a.tenant_id = r.tenant_id
               LEFT JOIN profiles p ON p.id = r.profile_id
                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = r.tenant_id)
              WHERE r.tenant_id = ? AND r.route_id IN ({$marks}) AND r.closed_by_event_id IS NULL
                -- Given to somebody else since (WHIT-2118): it is with them, not with whoever lost access.
                AND NOT (NOT EXISTS (SELECT 1 FROM memberships m JOIN profiles mp ON mp.id = m.profile_id AND mp.status <> 'inactive'
                                      WHERE m.tenant_id = r.tenant_id AND m.profile_id = r.profile_id AND m.status = 'active')
                         AND EXISTS (SELECT 1 FROM document_route_recipients n
                                      WHERE n.tenant_id = r.tenant_id AND n.route_id = r.route_id AND n.step_id = r.step_id
                                        AND n.created_by_event_id = r.created_by_event_id AND n.closed_by_event_id IS NULL
                                        AND n.asked_by_event_id > COALESCE(r.asked_by_event_id, 0)))
              ORDER BY r.id ASC"
        );
        $stmt->execute([$tenantId, ...$routeIds]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Which of these people may be away: asked once for a whole page, so that who stands
     * in ({@see RouteRecipientRepository::standInFor()}) is asked only for them.
     *
     * @param list<int> $profileIds
     * @return array<int, true>
     */
    private function awayAmong(int $tenantId, array $profileIds): array
    {
        if ($profileIds === []) {
            return [];
        }
        $ids = array_values(array_unique($profileIds));
        $stmt = $this->db->prepare(
            'SELECT DISTINCT profile_id FROM away_periods
              WHERE tenant_id = ? AND ended_at IS NULL AND starts_on <= ? AND back_on > ?
                AND profile_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')'
        );
        // No zone is more than a day from UTC.
        $stmt->execute([$tenantId, gmdate('Y-m-d', time() + 86400), gmdate('Y-m-d', time() - 86400), ...$ids]);

        return array_fill_keys(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /**
     * Who decides for the people named while they are away (WHIT-2134).
     *
     * @param list<array<string, mixed>> $items
     * @param array<int, string> $people who may be away, by profile id
     * @return list<array{for: string, name: string}>
     */
    private function standIns(int $tenantId, array $items, array $people): array
    {
        $recipients = new RouteRecipientRepository($this->db);
        $found = [];
        foreach ($items as $item) {
            $id = (int) $item['profile_id'];
            if (!isset($people[$id]) || isset($found[$id]) || $item['role'] !== RouteRecipientRepository::ROLE_STEP) {
                continue;
            }
            $standIn = $recipients->standInFor($tenantId, (int) $item['step_id'], $id);
            $name = $standIn === null ? '' : $recipients->memberName($tenantId, $standIn);
            if ($name !== '') {
                $found[$id] = ['for' => $people[$id], 'name' => $name];
            }
        }

        return array_values($found);
    }

    /**
     * The newest entry of each route that moved it, notes left out.
     *
     * @param list<int> $routeIds
     * @return array<int, array<string, mixed>>
     */
    private function lastMoves(int $tenantId, array $routeIds): array
    {
        $routeIds = array_values(array_unique($routeIds));
        if ($routeIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($routeIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT e.id, e.route_id, e.action, e.actor_profile_id, e.occurred_at, e.withdrawal
               FROM document_route_events e
              WHERE e.tenant_id = ? AND e.id IN (
                    SELECT MAX(l.id) FROM document_route_events l
                     WHERE l.tenant_id = ? AND l.route_id IN ({$marks}) AND (l.action NOT IN ('noted', 'changed', 'return_asked', 'handed_on') OR l.withdrawal = TRUE)
                     GROUP BY l.route_id)"
        );
        $stmt->execute([$tenantId, $tenantId, ...$routeIds]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['route_id']] = $row;
        }

        return $out;
    }

    /**
     * The newest decision on each route.
     *
     * @param non-empty-list<int> $routeIds
     * @return array<int, string>
     */
    private function verdicts(int $tenantId, array $routeIds): array
    {
        $marks = implode(', ', array_fill(0, count($routeIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT e.route_id, e.verdict FROM document_route_events e
              WHERE e.tenant_id = ? AND e.id IN (
                    SELECT MAX(v.id) FROM document_route_events v
                     WHERE v.tenant_id = ? AND v.route_id IN ({$marks}) AND v.verdict IS NOT NULL
                     GROUP BY v.route_id)"
        );
        $stmt->execute([$tenantId, $tenantId, ...$routeIds]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['route_id']] = (string) $row['verdict'];
        }

        return $out;
    }
}
