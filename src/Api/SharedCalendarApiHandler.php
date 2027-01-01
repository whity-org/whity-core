<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Calendar\CalendarRejectedException;
use Whity\Core\Calendar\Shared\Closures;
use Whity\Core\Calendar\Shared\SharedCalendarAccess;
use Whity\Core\Calendar\Shared\SharedCategories;
use Whity\Core\Calendar\Shared\SharedEvents;
use Whity\Core\Calendar\Shared\UnitTree;
use Whity\Core\Calendar\Shared\WorkingDays;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTexts;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Ou\OuReachResolver;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * The shared calendars (WHIT-1565, design section 49): the workspace's
 * calendar and each unit's, their categories, closed days and working days,
 * under `/api/calendar/shared` and `/api/calendar/working-days`.
 *
 * Every route is gated by `calendar:read`. Who sees a unit's calendar and who
 * posts to one is {@see SharedCalendarAccess}'s, from `calendar:shared_manage`,
 * `calendar:unit_post` and the person's reach; categories change with
 * `calendar:shared_manage`.
 */
final class SharedCalendarApiHandler
{
    public function __construct(
        private readonly InventoryDb $db,
        private readonly SharedCategories $categories,
        private readonly SharedEvents $events,
        private readonly Closures $closures,
        private readonly WorkingDays $workingDays,
        private readonly OuReachResolver $reach,
        private readonly RoleChecker $roles,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    /**
     * Each unit's name in every language it has (WHIT-1582): the name as
     * written plus the other languages, as `/api/ous` gives them, so the
     * screens name units in the reader's language without needing `ous:read`.
     *
     * @param list<array<string, mixed>> $rows organizational_units rows with id, name and name_language
     * @return array<int, array<string, string>|\stdClass>
     */
    private function unitNames(int $tenantId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $others = (new LocalizedTexts($this->db->pdo))->forEntities($tenantId, LocalizedTexts::ENTITY_OU, array_map(static fn (array $row): int => (int) $row['id'], $rows));
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $language = (string) ($row['name_language'] ?? '') !== '' ? (string) $row['name_language'] : 'en';
            $names = LocalizedText::merge((string) $row['name'], $language, $others[$id] ?? []);
            $out[$id] = $names === [] ? new \stdClass() : $names;
        }

        return $out;
    }

    /**
     * The events with their unit's names in every language (`ou.names`).
     *
     * @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    private function withUnitNames(int $tenantId, array $events): array
    {
        $ids = [];
        foreach ($events as $event) {
            if (is_array($event['ou'] ?? null)) {
                $ids[(int) $event['ou']['id']] = true;
            }
        }
        if ($ids === []) {
            return $events;
        }
        $params = [':tenant_id' => $tenantId];
        foreach (array_keys($ids) as $n => $id) {
            $params[':ou' . $n] = $id;
        }
        $placeholders = implode(', ', array_filter(array_keys($params), static fn (string $key): bool => $key !== ':tenant_id'));
        $rows = $this->db->all(
            "SELECT id, name, name_language FROM organizational_units WHERE tenant_id = :tenant_id AND id IN ({$placeholders})",
            $params,
        );
        $names = $this->unitNames($tenantId, $rows);
        foreach ($events as $i => $event) {
            if (is_array($event['ou'] ?? null)) {
                $events[$i]['ou']['names'] = $names[(int) $event['ou']['id']] ?? new \stdClass();
            }
        }

        return $events;
    }

    // ── calendars ────────────────────────────────────────────────────────

    /** The calendars this person sees, and whether they may post to each. */
    public function calendars(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $access = $this->access($request, $tenantId, $actor);
            $seen = array_fill_keys($access->seenUnits(), true);
            $units = [];
            $rows = array_values(array_filter(
                $this->db->all('SELECT id, name, name_language, parent_id FROM organizational_units WHERE tenant_id = :tenant_id ORDER BY name, id', [':tenant_id' => $tenantId]),
                static fn (array $row): bool => isset($seen[(int) $row['id']]),
            ));
            $names = $this->unitNames($tenantId, $rows);
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $units[] = ['id' => $id, 'name' => (string) $row['name'], 'names' => $names[$id] ?? new \stdClass(), 'parent_id' => InventoryDb::int($row['parent_id']), 'may_post' => $access->mayPost($id)];
            }

            return Response::json(['data' => [
                'workspace' => ['may_post' => $access->mayPost(null)],
                'units' => $units,
                'may_post' => $access->postsAnywhere(),
                'may_manage' => $access->managesAll,
            ]]);
        });
    }

    // ── events ───────────────────────────────────────────────────────────

    public function events(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $only = null;
            if (($q['calendar'] ?? '') !== '') {
                $only = $q['calendar'] === 'workspace' ? [true, null] : [true, self::id($q['calendar'], 'calendar')];
            }

            return Response::json(['data' => $this->withUnitNames($tenantId, $this->events->list($tenantId, $this->access($request, $tenantId, $actor), $q['from'] ?? '', $q['to'] ?? '', $only))]);
        });
    }

    /** @param array<string, string> $params */
    public function event(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->withUnitNames($tenantId, [$this->events->get($tenantId, $this->access($request, $tenantId, $actor), (int) $params['id'])])[0]]));
    }

    public function createEvent(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $event = $this->events->create($tenantId, $this->access($request, $tenantId, $actor, false), JsonBody::parsed($request), $actor);
            $this->record('calendar.shared_event.created', $tenantId, $actor, $event);

            return Response::json(['data' => $this->withUnitNames($tenantId, [$event])[0]], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateEvent(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $result = $this->events->update($tenantId, $this->access($request, $tenantId, $actor, false), (int) $params['id'], JsonBody::parsed($request), $actor);
            $changed = array_keys(array_filter(
                $result['after'],
                static fn (mixed $value, string $key): bool => !in_array($key, ['updated_at', 'may_edit'], true) && $value !== ($result['before'][$key] ?? null),
                ARRAY_FILTER_USE_BOTH,
            ));
            if ($changed !== []) {
                $this->record('calendar.shared_event.changed', $tenantId, $actor, $result['after'], ['changed' => $changed]);
            }

            return Response::json(['data' => $this->withUnitNames($tenantId, [$result['after']])[0]]);
        });
    }

    /** @param array<string, string> $params */
    public function deleteEvent(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $event = $this->events->delete($tenantId, $this->access($request, $tenantId, $actor, false), (int) $params['id']);
            $this->record('calendar.shared_event.deleted', $tenantId, $actor, $event);

            return Response::json(['data' => ['id' => $event['id'], 'deleted' => true]]);
        });
    }

    // ── categories ───────────────────────────────────────────────────────

    public function categories(Request $request): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->categories->list($tenantId)]));
    }

    public function createCategory(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $this->assertManages($request, $tenantId, $actor);
            $category = $this->categories->create($tenantId, JsonBody::parsed($request));
            $this->audit?->record('calendar.shared_category.created', ['tenant_id' => $tenantId, 'actor_user_id' => $actor, 'target_type' => 'calendar_shared_category', 'target_id' => $category['id'], 'metadata' => ['name' => LocalizedText::resolve($category['names'], 'en')]]);

            return Response::json(['data' => $category], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateCategory(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $this->assertManages($request, $tenantId, $actor);
            $before = $this->categories->get($tenantId, (int) $params['id']);
            $after = $this->categories->update($tenantId, $before['id'], JsonBody::parsed($request));
            if ($after !== $before) {
                $this->audit?->record('calendar.shared_category.changed', ['tenant_id' => $tenantId, 'actor_user_id' => $actor, 'target_type' => 'calendar_shared_category', 'target_id' => $after['id'], 'metadata' => [
                    'name' => LocalizedText::resolve($after['names'], 'en'),
                    'changed' => array_keys(array_filter($after, static fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH)),
                    'closes' => $after['closes'],
                ]]);
            }

            return Response::json(['data' => $after]);
        });
    }

    // ── closed days and working days ─────────────────────────────────────

    public function closedDays(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $ou = $this->seenUnit($request, $tenantId, $actor, $q);
            [$from, $to] = SharedEvents::range($q['from'] ?? '', $q['to'] ?? '');
            $out = [];
            foreach ($this->closures->days($tenantId, $ou, $from, $to) as $date => $closure) {
                $out[] = ['date' => $date] + $closure;
            }

            return Response::json(['data' => $out]);
        });
    }

    public function workingDays(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $ou = $this->seenUnit($request, $tenantId, $actor, $q);
            $days = $this->workingDays->days($tenantId, $ou, $q['from'] ?? '', $q['to'] ?? '');

            return Response::json(['data' => [
                'working_days' => count(array_filter($days, static fn (array $d): bool => $d['working'])),
                'days' => $days,
            ]]);
        });
    }

    public function addWorkingDays(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $ou = $this->seenUnit($request, $tenantId, $actor, $q);
            $from = $q['from'] ?? '';
            $days = self::id($q['days'] ?? '', 'days', true);

            return Response::json(['data' => ['from' => $from, 'days' => $days, 'date' => $this->workingDays->add($tenantId, $ou, $from, $days)]]);
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * What this caller sees and may post to. Posting rights are a person's
     * permission and what they act through allowing it (an agent's grant, an
     * API key's scope).
     */
    private function access(Request $request, int $tenantId, ?int $actor, bool $readOnly = true): SharedCalendarAccess
    {
        $tree = UnitTree::of($this->db, $tenantId);
        if ($actor === null) {
            return SharedCalendarAccess::of($tree, [], false, false);
        }

        return SharedCalendarAccess::of(
            $tree,
            $this->reach->reachableOuIds($tenantId, $actor),
            $this->callerHas($request, $tenantId, $actor, CorePermissions::CALENDAR_SHARED_MANAGE, $readOnly),
            $this->callerHas($request, $tenantId, $actor, CorePermissions::CALENDAR_UNIT_POST, $readOnly),
        );
    }

    private function callerHas(Request $request, int $tenantId, int $actor, string $permission, bool $readOnly): bool
    {
        return McpCallerScope::permits($request->user ?? McpCallerScope::active(), $permission, $readOnly)
            && $this->roles->hasPermissionForProfile($actor, $permission, $tenantId);
    }

    private function assertManages(Request $request, int $tenantId, ?int $actor): void
    {
        if ($actor === null || !$this->callerHas($request, $tenantId, $actor, CorePermissions::CALENDAR_SHARED_MANAGE, false)) {
            throw new CalendarRejectedException('You need permission to change the shared calendars\' categories.', 403, ['code' => 'may_not_sort', 'required' => CorePermissions::CALENDAR_SHARED_MANAGE]);
        }
    }

    /**
     * The unit asked about (`ou_id`), which the caller must see; null for the
     * workspace.
     *
     * @param array<string, string> $q
     */
    private function seenUnit(Request $request, int $tenantId, ?int $actor, array $q): ?int
    {
        if (($q['ou_id'] ?? '') === '') {
            return null;
        }
        $ou = self::id($q['ou_id'], 'ou_id');
        if (!$this->access($request, $tenantId, $actor)->sees($ou)) {
            throw CalendarRejectedException::notFound('Unit');
        }

        return $ou;
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $extra
     */
    private function record(string $action, int $tenantId, ?int $actor, array $event, array $extra = []): void
    {
        /** @var array<string, string> $titles */
        $titles = $event['titles'];
        /** @var array{id: int, name: string}|null $ou */
        $ou = $event['ou'];
        $this->audit?->record($action, ['tenant_id' => $tenantId, 'actor_user_id' => $actor, 'target_type' => 'calendar_shared_event', 'target_id' => $event['id'], 'metadata' => [
            'name' => LocalizedText::resolve($titles, 'en'),
            'calendar' => $ou === null ? 'workspace' : $ou['name'],
            'ou_id' => $ou['id'] ?? null,
            'start_date' => $event['start_date'],
            'end_date' => $event['end_date'],
            'closure' => $event['is_closure'],
        ] + $extra]);
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
    {
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $inPath);

        $query = [];
        foreach ($inPath + $_GET as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $query[$name] = $value;
            }
        }

        return $query;
    }

    private static function id(string $value, string $field, bool $zero = false): int
    {
        if (preg_match('/^\d{1,9}$/', $value) !== 1 || (!$zero && (int) $value === 0)) {
            throw CalendarRejectedException::field($field, $field . ' is a whole number');
        }

        return (int) $value;
    }

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for the shared calendars', 403);
            }
            $user = $request->user;

            return $work($tenantId, is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null);
        } catch (CalendarRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[SharedCalendarApiHandler]', $e);

            return Response::error('Something went wrong with the shared calendars. Try again.', 500);
        }
    }
}
