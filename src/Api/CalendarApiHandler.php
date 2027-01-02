<?php

declare(strict_types=1);

namespace Whity\Api;

use DateTimeImmutable;
use Whity\Auth\RoleChecker;
use Whity\Core\Calendar\AttendanceReport;
use Whity\Core\Calendar\AttendanceRepository;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\BranchZones;
use Whity\Core\Calendar\BusyCheckFailures;
use Whity\Core\Calendar\CalendarItems;
use Whity\Core\Taskaat\TaskDueDates;
use Whity\Core\Calendar\CalendarRejectedException;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\CalendarSettings;
use Whity\Core\Calendar\EventPlace;
use Whity\Core\Calendar\Interval;
use Whity\Core\Calendar\RoomRepository;
use Whity\Core\Calendar\ServiceChoices;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Calendar\VisitRecords;
use Whity\Core\Form\FormRejectedException;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * The staff calendar API (WHIT-941, ADR 0017).
 *
 * PERMISSIONS
 * Reading on `calendar:read`. Booking, moving and cancelling customer
 * bookings, and keeping one's OWN events, hours and time off, on
 * `calendar:write`. Services, settings, the staff list, and anybody else's
 * events, hours or time off on `calendar:manage`, which the handler checks
 * itself when the target person is not the caller.
 *
 * AGENTS
 * Create, move and cancel declare no undo window, so an agent's call is
 * always Ask first: it becomes a proposal the person approves, and approval
 * runs the call again under the lock (owner decision 11, ADR 0017 section 9).
 *
 * Ids from another workspace answer 404, never 403.
 */
final class CalendarApiHandler
{
    /** The most people one event invites (ADR 0018). */
    public const MAX_EVENT_PEOPLE = 200;

    private ?TaskDueDates $taskDueDates = null;

    /** WHIT-1334 (SL.8): each service's inventory item, kept in step after a save. */
    private ?\Whity\Core\Calendar\ServiceItems $serviceItems = null;
    private ?\Whity\Core\Calendar\BookingInvoices $bookingInvoices = null;

    private const MAX_RANGE_DAYS = 62;
    /** Year asks for a whole year; a leap year and a clock change fit. */
    private const MAX_COUNT_DAYS = 367;

    public function __construct(
        private readonly CalendarRepository $calendar,
        private readonly ServiceRepository $services,
        private readonly BookingRepository $bookings,
        private readonly BookingService $booking,
        private readonly SettingsService $settings,
        private readonly RoleChecker $roleChecker,
        private readonly ?\Whity\Core\Calendar\CalendarFeed $feed = null,
        private readonly string $feedUrlBase = '',
        private ?RoomRepository $rooms = null,
        private readonly ?\Whity\Core\Plugin\PublicForm\BotCheck $bot = null,
    ) {
        $this->rooms ??= new RoomRepository($this->calendar->db());
    }

    /**
     * Turn on your own ICS feed, or replace its URL (the old one stops
     * working). The URL is shown once, and only to the person whose calendar
     * it is: the feed holds what colleagues read as Busy.
     *
     * @param array<string, string> $params
     */
    public function enableFeed(Request $request, array $params): Response
    {
        return $this->run($request, 'feed', function (int $tenantId, int $actor) use ($params): Response {
            $profileId = $this->staffOr404($tenantId, (int) $params['profileId']);
            if ($actor !== $profileId) {
                throw new CalendarRejectedException('Only the person whose calendar this is can make its link.', 403);
            }
            if ($this->feed === null) {
                throw new CalendarRejectedException('Calendar feeds are not available here', 503);
            }
            $token = $this->feed->issue($tenantId, $profileId);

            return Response::json(['data' => ['url' => rtrim($this->feedUrlBase, '/') . '/api/v1/public/calendar/feeds/' . $token . '.ics']], 201);
        });
    }

    /** @param array<string, string> $params */
    public function disableFeed(Request $request, array $params): Response
    {
        return $this->run($request, 'feed', function (int $tenantId, int $actor) use ($params): Response {
            // WHIT-1285 (#2215): someone who manages the calendar can turn off
            // the feed of a person who has left too; the feed itself already
            // stops answering once they are not active staff.
            $profileId = (int) $params['profileId'];
            if ($profileId <= 0) {
                throw new CalendarRejectedException('Staff member not found', 404);
            }
            $this->assertOwnOrManage($tenantId, $actor, $profileId);
            $this->feed?->revoke($tenantId, $profileId);

            return Response::json(['data' => ['url' => null]]);
        });
    }

    // ── settings ────────────────────────────────────────────────────────

    /**
     * What the caller last chose on the calendar here (design 3.5, CV.2,
     * CV.4, CV.7): the view, Colour by, unticked people and rooms, Also show.
     * Only ever the caller's own.
     */
    public function getMyView(Request $request): Response
    {
        return $this->run($request, 'view', function (int $tenantId, int $actor): Response {
            return Response::json(['data' => (object) $this->viewPreferences()->get($tenantId, $actor)]);
        });
    }

    /** Change the caller's own choices; keys left out keep their value, null forgets one. */
    public function putMyView(Request $request): Response
    {
        return $this->run($request, 'view', function (int $tenantId, int $actor) use ($request): Response {
            if ($actor === 0) {
                throw new CalendarRejectedException('Only a signed-in person has calendar choices', 422);
            }

            return Response::json(['data' => (object) $this->viewPreferences()->update($tenantId, $actor, JsonBody::parsed($request))]);
        });
    }

    private function viewPreferences(): \Whity\Core\Calendar\ViewPreferences
    {
        return new \Whity\Core\Calendar\ViewPreferences($this->calendar->db());
    }

    public function getSettings(Request $request): Response
    {
        return $this->run($request, 'settings', function (int $tenantId): Response {
            return Response::json(['data' => $this->settingsOut($tenantId)]);
        });
    }

    public function putSettings(Request $request): Response
    {
        return $this->run($request, 'settings', function (int $tenantId) use ($request): Response {
            $body = JsonBody::parsed($request);
            $map = [
                'booking_page_enabled' => SettingsRegistry::CALENDAR_BOOKING_PAGE_ENABLED,
                'min_notice_minutes' => SettingsRegistry::CALENDAR_MIN_NOTICE_MINUTES,
                'max_advance_days' => SettingsRegistry::CALENDAR_MAX_ADVANCE_DAYS,
                'slot_step_minutes' => SettingsRegistry::CALENDAR_SLOT_STEP_MINUTES,
                // WHIT-1417: one reminder, from older clients; `reminders` is the list.
                'reminder_hours_before' => SettingsRegistry::CALENDAR_REMINDERS,
                'reminders' => SettingsRegistry::CALENDAR_REMINDERS,
                'payment_hold_minutes' => SettingsRegistry::CALENDAR_PAYMENT_HOLD_MINUTES,
                'week_start' => SettingsRegistry::CALENDAR_WEEK_START,
                'weekend_days' => SettingsRegistry::CALENDAR_WEEKEND_DAYS,
                'instant_booking' => SettingsRegistry::CALENDAR_INSTANT_BOOKING,
                'multi_service_booking' => SettingsRegistry::CALENDAR_MULTI_SERVICE_BOOKING,
                'walkins_enabled' => SettingsRegistry::CALENDAR_WALKINS_ENABLED,
                // WHIT-1427: did they come.
                'no_show_grace_minutes' => SettingsRegistry::CALENDAR_NO_SHOW_GRACE_MINUTES,
                'auto_no_show' => SettingsRegistry::CALENDAR_AUTO_NO_SHOW,
                'late_cancel_hours' => SettingsRegistry::CALENDAR_LATE_CANCEL_HOURS,
                'no_show_window_months' => SettingsRegistry::CALENDAR_NO_SHOW_WINDOW_MONTHS,
                'no_show_flag_after' => SettingsRegistry::CALENDAR_NO_SHOW_FLAG_AFTER,
                'no_show_count_late_cancels' => SettingsRegistry::CALENDAR_NO_SHOW_COUNT_LATE_CANCELS,
                // WHIT-1445: Ask for a deposit, and Your website.
                'deposit_policy' => SettingsRegistry::CALENDAR_DEPOSIT_POLICY,
                'deposit_after_no_shows' => SettingsRegistry::CALENDAR_DEPOSIT_AFTER_NO_SHOWS,
                'approve_policy' => SettingsRegistry::CALENDAR_APPROVE_POLICY,
                'approve_after_no_shows' => SettingsRegistry::CALENDAR_APPROVE_AFTER_NO_SHOWS,
                'embed_origins' => SettingsRegistry::CALENDAR_EMBED_ORIGINS,
            ];
            $writes = [];
            foreach ($map as $field => $key) {
                if (!array_key_exists($field, $body)) {
                    continue;
                }
                $raw = $body[$field];
                if ($field === 'reminder_hours_before' && is_int($raw)) {
                    $raw = $raw > 0 ? (string) $raw : '';
                }
                $value = match (true) {
                    is_bool($raw) => $raw ? 'true' : 'false',
                    is_int($raw) => (string) $raw,
                    is_array($raw) => implode(',', array_map('strval', $raw)),
                    is_string($raw) => $raw,
                    default => null,
                };
                $error = $value === null ? "{$field} has the wrong type" : SettingsRegistry::validate($key, $value);
                if ($error !== null) {
                    return Response::error($error, 422, ['field' => $field]);
                }
                $writes[$key] = $value;
            }
            foreach ($writes as $key => $value) {
                $this->settings->setTenant($tenantId, $key, $value);
            }

            return Response::json(['data' => $this->settingsOut($tenantId)]);
        });
    }

    // ── staff, hours, time off ──────────────────────────────────────────

    public function listStaff(Request $request): Response
    {
        return $this->run($request, 'staff', fn (int $tenantId): Response => Response::json(['data' => $this->calendar->listStaff($tenantId)]));
    }

    /** @param array<string, string> $params */
    public function putStaff(Request $request, array $params): Response
    {
        return $this->run($request, 'staff', function (int $tenantId) use ($request, $params): Response {
            $profileId = (int) $params['profileId'];
            if (!$this->calendar->isStaff($tenantId, $profileId)) {
                throw CalendarRejectedException::notFound('Staff member');
            }
            $body = JsonBody::parsed($request);
            $bookable = isset($body['bookable']) && is_bool($body['bookable']) ? $body['bookable'] : null;
            $sort = isset($body['sort_order']) && is_int($body['sort_order']) ? $body['sort_order'] : null;
            $this->calendar->updateStaff($tenantId, $profileId, $bookable, $sort);
            // The branch they work in (design 3.3); null takes them out of every branch.
            if (array_key_exists('unit_id', $body)) {
                $this->calendar->setStaffUnit($tenantId, $profileId, $this->unitOrNull($tenantId, $body['unit_id']));
            }

            return Response::json(['data' => $this->calendar->listStaff($tenantId)]);
        });
    }

    /** @param array<string, string> $params */
    public function getHours(Request $request, array $params): Response
    {
        return $this->run($request, 'hours', function (int $tenantId) use ($params): Response {
            $profileId = $this->staffOr404($tenantId, (int) $params['profileId']);

            return Response::json(['data' => $this->calendar->hours($tenantId, $profileId)]);
        });
    }

    /** @param array<string, string> $params */
    public function putHours(Request $request, array $params): Response
    {
        return $this->run($request, 'hours', function (int $tenantId, int $actor) use ($request, $params): Response {
            $profileId = $this->staffOr404($tenantId, (int) $params['profileId']);
            $this->assertOwnOrManage($tenantId, $actor, $profileId);
            $body = JsonBody::parsed($request);
            $rows = [];
            foreach (is_array($body['hours'] ?? null) ? $body['hours'] : [] as $i => $row) {
                $weekday = is_array($row) ? ($row['weekday'] ?? null) : null;
                $start = is_array($row) ? ($row['start_time'] ?? null) : null;
                $end = is_array($row) ? ($row['end_time'] ?? null) : null;
                if (!is_int($weekday) || $weekday < 1 || $weekday > 7
                    || !is_string($start) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) !== 1
                    || !is_string($end) || preg_match('/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/', $end) !== 1
                    || strcmp($start, $end) >= 0) {
                    return Response::error("hours[{$i}] needs weekday 1-7 and start_time before end_time as HH:MM", 422);
                }
                $rows[] = ['weekday' => $weekday, 'start_time' => $start, 'end_time' => $end];
            }
            if (count($rows) > 70) {
                return Response::error('Too many working-hours rows', 422);
            }
            $this->calendar->ensureStaff($tenantId, $profileId);
            $this->calendar->replaceHours($tenantId, $profileId, $rows);

            return Response::json(['data' => $this->calendar->hours($tenantId, $profileId)]);
        });
    }

    public function listExceptions(Request $request): Response
    {
        return $this->run($request, 'exceptions', function (int $tenantId, int $actor) use ($request): Response {
            [$from, $to] = $this->range($request);
            $profileId = $this->optionalInt($request, 'profile_id');
            $rows = $this->calendar->exceptions($tenantId, $profileId, $from, $to);
            // WHIT-1285 (#2237): why someone is away is theirs, and for the
            // people who manage the calendar; colleagues see only that they are.
            $manages = $this->callerHas($actor, CorePermissions::CALENDAR_MANAGE, $tenantId, true, $request->user);

            return Response::json(['data' => array_map(static fn (array $r): array => [
                'id' => $r['id'],
                'profile_id' => $r['profile_id'],
                'kind' => $r['kind'],
                'starts_at' => Interval::toApi($r['interval']->start),
                'ends_at' => Interval::toApi($r['interval']->end),
                'note' => $r['kind'] === 'off' && !$manages && (int) $r['profile_id'] !== $actor ? '' : $r['note'],
            ], $rows)]);
        });
    }

    public function createException(Request $request): Response
    {
        return $this->run($request, 'exceptions', function (int $tenantId, int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            $profileId = $this->staffOr404($tenantId, is_int($body['profile_id'] ?? null) ? $body['profile_id'] : $actor);
            $kind = $body['kind'] ?? 'off';
            if ($kind !== 'off' && $kind !== 'open') {
                return Response::error("kind must be 'off' or 'open'", 422);
            }
            $this->assertMayChangeTimeOff($tenantId, $actor, $profileId, $kind);
            $when = $this->interval($body);
            $note = is_string($body['note'] ?? null) ? mb_substr(trim($body['note']), 0, 500) : '';
            $this->calendar->ensureStaff($tenantId, $profileId);
            $id = $this->calendar->addException($tenantId, $profileId, $kind, $when, $note, $actor);
            // WHIT-1440 (AP.17): the bookings the time off covers, so the
            // desk can move them (each asks the customer first) or keep them.
            $covered = $kind === 'off'
                ? array_map([BookingRepository::class, 'toApi'], $this->bookings->list($tenantId, [$profileId], $when->start, $when->end, BookingRepository::LIVE))
                : [];

            return Response::json(['data' => [
                'id' => $id, 'profile_id' => $profileId, 'kind' => $kind,
                'starts_at' => Interval::toApi($when->start), 'ends_at' => Interval::toApi($when->end), 'note' => $note,
            ], 'covered_bookings' => $covered], 201);
        });
    }

    /** @param array<string, string> $params */
    public function deleteException(Request $request, array $params): Response
    {
        return $this->run($request, 'exceptions', function (int $tenantId, int $actor) use ($params): Response {
            $row = $this->calendar->findException($tenantId, (int) $params['id']) ?? throw CalendarRejectedException::notFound('Time off');
            $this->assertMayChangeTimeOff($tenantId, $actor, $row['profile_id'], $row['kind']);
            $this->calendar->deleteException($tenantId, $row['id']);

            return Response::json(['data' => ['id' => $row['id'], 'deleted' => true]]);
        });
    }

    // ── rooms (design 3.3) ──────────────────────────────────────────────

    public function listRooms(Request $request): Response
    {
        return $this->run($request, 'rooms', fn (int $tenantId): Response => Response::json(['data' => $this->roomRepo()->list($tenantId)]));
    }

    /** WHIT-1440 (AP.16): every branch with its own time zone, the ones in use first. */
    public function listBranches(Request $request): Response
    {
        return $this->run($request, 'branches', fn (int $tenantId): Response => Response::json([
            'data' => (new BranchZones($this->calendar->db()))->list($tenantId),
            'workspace_time_zone' => $this->booking->settingsFor($tenantId)->zone->getName(),
        ]));
    }

    /**
     * WHIT-1440 (AP.16): set or clear a branch's time zone. A booking keeps its
     * instant; staff hours in that branch are read in the new zone from now on.
     *
     * @param array<string, string> $params
     */
    public function updateBranch(Request $request, array $params): Response
    {
        return $this->run($request, 'branches', function (int $tenantId) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            if (!array_key_exists('time_zone', $body)) {
                return Response::error('time_zone is required (an IANA name such as Asia/Amman, or null)', 422);
            }
            $zone = $body['time_zone'];
            if ($zone !== null && BranchZones::valid($zone) === null) {
                return Response::error('That time zone is not one Whity knows. Use a name such as Asia/Amman.', 422);
            }
            $branches = new BranchZones($this->calendar->db());
            if (!$branches->set($tenantId, (int) $params['id'], is_string($zone) ? $zone : null)) {
                throw CalendarRejectedException::notFound('Branch');
            }
            foreach ($branches->list($tenantId) as $branch) {
                if ($branch['id'] === (int) $params['id']) {
                    return Response::json(['data' => $branch]);
                }
            }

            throw CalendarRejectedException::notFound('Branch');
        });
    }

    /**
     * WHIT-1440 (AP.17): external calendars that could not be read in the
     * last day, newest first, one row per person and source. Those who manage
     * the calendar see everyone's; anyone else sees only their own.
     */
    public function busyChecks(Request $request): Response
    {
        return $this->run($request, 'busy checks', function (int $tenantId, int $actor) use ($request): Response {
            $manages = $this->callerHas($actor, CorePermissions::CALENDAR_MANAGE, $tenantId, true, $request->user);
            $since = (new DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-1 day');

            return Response::json(['data' => (new BusyCheckFailures($this->calendar->db()))->recent($tenantId, $since, $manages ? null : $actor)]);
        });
    }

    public function createRoom(Request $request): Response
    {
        return $this->run($request, 'rooms', function (int $tenantId) use ($request): Response {
            $id = $this->roomRepo()->insert($tenantId, $this->roomValues($tenantId, JsonBody::parsed($request), null));

            return Response::json(['data' => $this->roomRepo()->find($tenantId, $id)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateRoom(Request $request, array $params): Response
    {
        return $this->run($request, 'rooms', function (int $tenantId) use ($request, $params): Response {
            $existing = $this->roomRepo()->find($tenantId, (int) $params['id']) ?? throw CalendarRejectedException::notFound('Room');
            $this->roomRepo()->update($tenantId, $existing['id'], $this->roomValues($tenantId, JsonBody::parsed($request), $existing));

            return Response::json(['data' => $this->roomRepo()->find($tenantId, $existing['id'])]);
        });
    }

    // ── services ────────────────────────────────────────────────────────

    public function listServices(Request $request): Response
    {
        return $this->run($request, 'services', fn (int $tenantId): Response => Response::json(['data' => array_map(
            fn (array $service): array => $this->withNeeds($tenantId, $service),
            $this->services->list($tenantId),
        )]));
    }

    /** @param array<string, string> $params */
    public function showService(Request $request, array $params): Response
    {
        return $this->run($request, 'services', function (int $tenantId) use ($params): Response {
            $service = $this->services->find($tenantId, (int) $params['id']) ?? throw CalendarRejectedException::notFound('Service');

            return Response::json(['data' => $this->withNeeds($tenantId, $service)]);
        });
    }

    public function createService(Request $request): Response
    {
        return $this->run($request, 'services', function (int $tenantId, int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            $values = $this->serviceValues($tenantId, $body, null);
            $needs = $this->serviceNeeds($tenantId, $body);
            $id = $this->services->insert($tenantId, $values);
            $this->services->replaceStaff($tenantId, $id, $values['staff_profile_ids'], $values['staff_values']);
            if ($needs !== null) {
                $this->roomRepo()->replaceRequirements($tenantId, $id, $needs);
            }
            foreach ($values['staff_profile_ids'] as $profileId) {
                $this->calendar->ensureStaff($tenantId, $profileId);
            }
            $this->syncItem($tenantId, $id, $actor);

            return Response::json(['data' => $this->withNeeds($tenantId, $this->services->find($tenantId, $id) ?? [])], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateService(Request $request, array $params): Response
    {
        return $this->run($request, 'services', function (int $tenantId, int $actor) use ($request, $params): Response {
            $existing = $this->services->find($tenantId, (int) $params['id']) ?? throw CalendarRejectedException::notFound('Service');
            $body = JsonBody::parsed($request);
            $values = $this->serviceValues($tenantId, $body, $existing);
            $needs = $this->serviceNeeds($tenantId, $body);
            $this->services->update($tenantId, $existing['id'], $values);
            $this->services->replaceStaff($tenantId, $existing['id'], $values['staff_profile_ids'], $values['staff_values']);
            if ($needs !== null) {
                $this->roomRepo()->replaceRequirements($tenantId, $existing['id'], $needs);
            }
            foreach ($values['staff_profile_ids'] as $profileId) {
                $this->calendar->ensureStaff($tenantId, $profileId);
            }
            $this->syncItem($tenantId, $existing['id'], $actor);

            return Response::json(['data' => $this->withNeeds($tenantId, $this->services->find($tenantId, $existing['id']) ?? [])]);
        });
    }

    // ── availability and bookings ───────────────────────────────────────

    public function availability(Request $request): Response
    {
        return $this->run($request, 'availability', function (int $tenantId) use ($request): Response {
            // WHIT-1173: `service_ids` (with optional `profile_ids`, `same_person`)
            // asks for times when several services fit back to back.
            $q = $this->query($request);
            $many = ServiceChoices::fromQuery($q);
            if ($many !== null && count($many) > 1) {
                [$from, $to] = $this->range($request);

                // Moving a booking of several: its own time counts as free.
                $except = $this->optionalInt($request, 'except_booking_id');

                return Response::json(['data' => $this->booking->availabilityForMany($tenantId, $many, ServiceChoices::samePerson($q['same_person'] ?? null), $from, $to, false, $except, $except === null)]);
            }
            $serviceId = $many[0]['service_id'] ?? $this->optionalInt($request, 'service_id') ?? throw new CalendarRejectedException('service_id is required', 422);
            [$from, $to] = $this->range($request);

            return Response::json(['data' => $this->booking->availability($tenantId, $serviceId, $this->optionalInt($request, 'profile_id'), $from, $to)]);
        });
    }

    public function listBookings(Request $request): Response
    {
        return $this->run($request, 'bookings', function (int $tenantId) use ($request): Response {
            [$from, $to] = $this->range($request);
            $profileId = $this->optionalInt($request, 'profile_id');
            $statuses = array_values(array_filter(explode(',', $this->query($request)['status'] ?? ''), static fn (string $s): bool => in_array($s, [
                BookingRepository::STATUS_CONFIRMED, BookingRepository::STATUS_PENDING_PAYMENT,
                BookingRepository::STATUS_CANCELLED, BookingRepository::STATUS_EXPIRED,
                BookingRepository::STATUS_REQUESTED,
            ], true)));
            $rows = $this->bookings->list($tenantId, $profileId !== null ? [$profileId] : [], $from, $to, $statuses, $this->optionalInt($request, 'unit_id'));

            // WHIT-1427 (AP.8): each customer's flag, read once for the whole range.
            return Response::json(['data' => $this->booking->withCustomerFlags($tenantId, array_map([BookingRepository::class, 'toApi'], $rows))]);
        });
    }

    /**
     * How many live bookings each day has, by person, room and service, for
     * up to a year at a time (design 3.5, CV.7: the Year view). Days are the
     * workspace's calendar dates.
     */
    public function dayCounts(Request $request): Response
    {
        return $this->run($request, 'bookings', function (int $tenantId) use ($request): Response {
            $q = $this->query($request);
            $from = Interval::fromApi($q['from'] ?? null);
            $to = Interval::fromApi($q['to'] ?? null);
            if ($from === null || $to === null || $to <= $from) {
                throw new CalendarRejectedException('from and to are required, as dates and times with an offset, and from must be before to', 422);
            }
            if ($to->getTimestamp() - $from->getTimestamp() > self::MAX_COUNT_DAYS * 86400) {
                throw new CalendarRejectedException('Ask for at most ' . self::MAX_COUNT_DAYS . ' days at a time', 422);
            }

            return Response::json(['data' => $this->bookings->dayCounts($tenantId, $from, $to, $this->booking->settingsFor($tenantId)->zone)]);
        });
    }

    /** @param array<string, string> $params */
    public function showBooking(Request $request, array $params): Response
    {
        return $this->run($request, 'bookings', function (int $tenantId, int $actor) use ($request, $params): Response {
            $booking = $this->booking->bookingOrFail($tenantId, (int) $params['id']);
            // WHIT-1449: its invoice, for someone who may read invoices.
            if ($this->bookingInvoices !== null
                && $this->callerHas($actor, CorePermissions::INVOICES_READ, $tenantId, true, $request->user)) {
                $booking['invoice'] = $this->bookingInvoices->invoiceFor($tenantId, (int) $params['id']);
            }

            return Response::json(['data' => $booking]);
        });
    }

    /**
     * WHIT-1449 (AP.26, MO.1): Make invoice. A draft invoice for the
     * booking's services, made once; an applied deposit is its payment.
     * A person's action: an agent is refused.
     *
     * @param array<string, string> $params
     */
    public function makeInvoice(Request $request, array $params): Response
    {
        return $this->run($request, 'invoice', function (int $tenantId, int $actor) use ($request, $params): Response {
            if (self::isAgent($request) || $actor <= 0) {
                throw new CalendarRejectedException('Only a person can make an invoice from a booking.', 403);
            }
            if ($this->bookingInvoices === null) {
                throw new CalendarRejectedException('Invoices are not available here.', 503);
            }
            [$sameAs, $new] = self::whoItIs($request);
            $made = $this->bookingInvoices->make($tenantId, (int) $params['id'], $actor, $sameAs, $new);

            return Response::json(['data' => $made], $made['repeated'] ? 200 : 201);
        });
    }

    /**
     * Who a customer with only a name is, when Contacts has someone like them (WHIT-2361).
     *
     * @return array{0: ?int, 1: bool} the contact it is, or that it is someone new
     */
    private static function whoItIs(Request $request): array
    {
        $body = JsonBody::parsed($request);
        $same = $body['contact_id'] ?? null;
        if (($same !== null && (!is_int($same) || $same < 1)) || !is_bool($body['new_contact'] ?? false)) {
            throw new CalendarRejectedException('contact_id is a contact\'s id, and new_contact is true or false.', 422);
        }

        return [$same, ($body['new_contact'] ?? false) === true];
    }

    public function setBookingInvoices(\Whity\Core\Calendar\BookingInvoices $bookingInvoices): void
    {
        $this->bookingInvoices = $bookingInvoices;
    }

    public function createBooking(Request $request): Response
    {
        return $this->run($request, 'bookings', function (int $tenantId, int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            // WHIT-1173: `services` books several back to back as one booking.
            $many = ServiceChoices::fromBody($body);
            $serviceId = $many[0]['service_id'] ?? (is_int($body['service_id'] ?? null) ? $body['service_id'] : throw new CalendarRejectedException('service_id is required', 422));
            $start = Interval::fromApi($body['starts_at'] ?? null) ?? throw new CalendarRejectedException('starts_at must be a date and time with an offset, such as 2026-11-16T09:00:00+03:00', 422);
            $profileId = is_int($body['profile_id'] ?? null) ? $body['profile_id'] : null;
            $customer = $this->customer($tenantId, $body);
            $isAgent = self::isAgent($request);
            $booking = $this->booking->book($tenantId, [
                'items' => $many ?? [],
                'same_person' => ServiceChoices::samePerson($body['same_person'] ?? null),
                'service_id' => $serviceId,
                'profile_id' => $profileId,
                'starts_at' => $start,
                'customer_profile_id' => $customer['profile_id'],
                'customer_name' => $customer['name'],
                'customer_email' => $customer['email'],
                'customer_phone' => $customer['phone'],
                'customer_note' => $customer['note'],
                'source' => $isAgent ? BookingRepository::SOURCE_AGENT : BookingRepository::SOURCE_STAFF,
                'created_by_profile_id' => $actor,
                // A person at the desk may book outside the published hours;
                // an agent keeps to them.
                'enforce_hours' => $isAgent || ($body['keep_to_hours'] ?? false) === true,
                'public' => false,
            ] + self::gridOptions($body, $isAgent));

            unset($booking['manage_token']);

            return Response::json(['data' => $booking], 201);
        });
    }

    /** @param array<string, string> $params */
    public function moveBooking(Request $request, array $params): Response
    {
        return $this->run($request, 'bookings', function (int $tenantId) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $start = Interval::fromApi($body['starts_at'] ?? null) ?? throw new CalendarRejectedException('starts_at must be a date and time with an offset', 422);
            $profileId = is_int($body['profile_id'] ?? null) ? $body['profile_id'] : null;
            $isAgent = self::isAgent($request);
            $options = self::gridOptions($body, $isAgent);
            $booking = $this->booking->move(
                $tenantId,
                (int) $params['id'],
                $start,
                $profileId,
                $isAgent || ($body['keep_to_hours'] ?? false) === true,
                $options['notify'],
                $options['book_anyway'],
                $options['within_hours'],
            );
            // The customer's new link goes to the customer, by email, not to staff.
            unset($booking['manage_token']);

            return Response::json(['data' => $booking]);
        });
    }

    /** @param array<string, string> $params */
    public function cancelBooking(Request $request, array $params): Response
    {
        return $this->run($request, 'bookings', function (int $tenantId) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $reason = is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
            // WHIT-1427 (AP.5): "The customer asked" or "We cancelled".
            $for = is_string($body['cancelled_for'] ?? null) ? $body['cancelled_for'] : null;

            return Response::json(['data' => $this->booking->cancel($tenantId, (int) $params['id'], 'staff', $reason, $for)]);
        });
    }

    /**
     * Accept a customer's request (design 3.3).
     *
     * @param array<string, string> $params
     */
    public function acceptBooking(Request $request, array $params): Response
    {
        return $this->run($request, 'bookings', function (int $tenantId) use ($request, $params): Response {
            $booking = $this->booking->accept($tenantId, (int) $params['id'], Interval::shown(JsonBody::parsed($request)['starts_at'] ?? null));
            unset($booking['manage_token']);

            return Response::json(['data' => $booking]);
        });
    }

    /**
     * Suggest another time for a customer's request (design 3.3).
     *
     * @param array<string, string> $params
     */
    public function suggestBooking(Request $request, array $params): Response
    {
        return $this->run($request, 'bookings', function (int $tenantId) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $start = Interval::fromApi($body['starts_at'] ?? null) ?? throw new CalendarRejectedException('starts_at must be a date and time with an offset', 422);
            $profileId = is_int($body['profile_id'] ?? null) ? $body['profile_id'] : null;
            $booking = $this->booking->suggest($tenantId, (int) $params['id'], $start, $profileId);
            unset($booking['manage_token']);

            return Response::json(['data' => $booking]);
        });
    }

    /**
     * The customer arrived (POST) or did not after all (DELETE).
     *
     * @param array<string, string> $params
     */
    public function checkIn(Request $request, array $params): Response
    {
        return $this->run($request, 'bookings', fn (int $tenantId, int $actor): Response => Response::json(['data' => $this->booking->checkIn($tenantId, (int) $params['id'], $request->getMethod() !== 'DELETE', $actor)]));
    }

    /**
     * The waitlist, oldest first (WHIT-1442, AP.23), and how many are on it.
     */
    public function listWaitlist(Request $request): Response
    {
        return $this->run($request, 'waitlist', function (int $tenantId) use ($request): Response {
            $status = $this->query($request)['status'] ?? null;
            $statuses = is_string($status) && $status !== '' ? array_values(array_filter(explode(',', $status), static fn (string $s): bool => in_array($s, [...\Whity\Core\Calendar\Waitlist::OPEN, \Whity\Core\Calendar\Waitlist::BOOKED, \Whity\Core\Calendar\Waitlist::REMOVED], true))) : [];
            $waitlist = $this->booking->waitlist();

            return Response::json(['data' => $waitlist->list($tenantId, $statuses), 'count' => $waitlist->count($tenantId)]);
        });
    }

    /** Staff add someone to the waitlist (WHIT-1442, AP.23). */
    public function addWaitlist(Request $request): Response
    {
        return $this->run($request, 'waitlist', fn (int $tenantId, int $actor): Response => Response::json([
            'data' => $this->booking->waitlist()->add($tenantId, JsonBody::parsed($request), $actor, 'staff'),
        ], 201));
    }

    /**
     * Take someone off the waitlist; their open offers close.
     *
     * @param array<string, string> $params
     */
    public function removeWaitlist(Request $request, array $params): Response
    {
        return $this->run($request, 'waitlist', function (int $tenantId) use ($params): Response {
            $this->booking->waitlist()->remove($tenantId, (int) $params['id']);

            return Response::json(['data' => $this->booking->waitlist()->find($tenantId, (int) $params['id'])]);
        });
    }

    /**
     * Offer a time by hand (WHIT-1442, AP.23): the customer is sent a link to
     * take it. An agent's call is a proposal: no undo window.
     *
     * @param array<string, string> $params
     */
    public function offerWaitlist(Request $request, array $params): Response
    {
        return $this->run($request, 'waitlist', function (int $tenantId, int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $start = Interval::fromApi($body['starts_at'] ?? null) ?? throw new CalendarRejectedException('starts_at is a time with an offset or Z', 422);
            $profileId = is_int($body['profile_id'] ?? null) ? $this->staffOr404($tenantId, $body['profile_id']) : throw new CalendarRejectedException('profile_id is required', 422);
            $offer = $this->booking->waitlist()->offerByHand($tenantId, (int) $params['id'], $profileId, $start, $actor);
            unset($offer['token']);

            return Response::json(['data' => $offer], 201);
        });
    }

    /**
     * The front desk's day in one read (WHIT-1441, AP.27, AP.28). `since`
     * (from the last answer's `now`) returns only the bookings changed since.
     */
    public function desk(Request $request): Response
    {
        return $this->run($request, 'desk', function (int $tenantId) use ($request): Response {
            $q = $this->query($request);
            $since = is_string($q['since'] ?? null) && $q['since'] !== '' ? Interval::fromApi($q['since']) : null;
            if (is_string($q['since'] ?? null) && $q['since'] !== '' && $since === null) {
                return Response::error('since must be a time with an offset or Z', 422);
            }
            $date = is_string($q['date'] ?? null) ? $q['date'] : null;

            return Response::json(['data' => $this->booking->deskDay($tenantId, $date, $this->optionalInt($request, 'unit_id'), $since)]);
        });
    }

    /**
     * Check in, Start, Finish, or back a step (WHIT-1441, AP.27).
     *
     * @param array<string, string> $params
     */
    public function deskStatus(Request $request, array $params): Response
    {
        return $this->run($request, 'desk', function (int $tenantId, int $actor) use ($request, $params): Response {
            $status = JsonBody::parsed($request)['status'] ?? null;
            if (!is_string($status)) {
                throw new CalendarRejectedException('status is expected, arrived, with_staff or done.', 422);
            }

            return Response::json(['data' => $this->booking->setDeskStatus($tenantId, (int) $params['id'], $status, $actor)]);
        });
    }

    /**
     * The customer is running late by `minutes`, or null to clear (WHIT-1441, AP.29).
     *
     * @param array<string, string> $params
     */
    public function bookingLate(Request $request, array $params): Response
    {
        return $this->run($request, 'desk', function (int $tenantId) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            if (!array_key_exists('minutes', $body) || ($body['minutes'] !== null && !is_int($body['minutes']))) {
                throw new CalendarRejectedException('minutes is a whole number from 1 to 240, or null.', 422);
            }

            return Response::json(['data' => $this->booking->markLate($tenantId, (int) $params['id'], $body['minutes'])]);
        });
    }

    /**
     * A staff member is behind: the rest of their day pushed by `minutes`,
     * read only (WHIT-1441, AP.29).
     *
     * @param array<string, string> $params
     */
    public function staffLatePlan(Request $request, array $params): Response
    {
        return $this->run($request, 'desk', function (int $tenantId) use ($request, $params): Response {
            $minutes = $this->optionalInt($request, 'minutes') ?? throw new CalendarRejectedException('minutes is required', 422);

            return Response::json(['data' => $this->booking->lateStaffPlan($tenantId, $this->staffOr404($tenantId, (int) $params['profileId']), $minutes)]);
        });
    }

    /**
     * Move and tell them (WHIT-1441, AP.29): the bookings named are pushed and
     * each customer is told. An agent's call is a proposal: no undo window.
     *
     * @param array<string, string> $params
     */
    public function staffLateApply(Request $request, array $params): Response
    {
        return $this->run($request, 'desk', function (int $tenantId, int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $minutes = $body['minutes'] ?? null;
            $ids = $body['booking_ids'] ?? null;
            if (!is_int($minutes) || !is_array($ids) || !array_is_list($ids) || array_filter($ids, 'is_int') !== $ids) {
                throw new CalendarRejectedException('minutes is a whole number and booking_ids a list of booking ids', 422);
            }

            return Response::json(['data' => $this->booking->applyLateStaff($tenantId, $this->staffOr404($tenantId, (int) $params['profileId']), $minutes, $ids, $actor)]);
        });
    }

    /**
     * WHIT-1443 (AP.20): the forms a service asks for.
     *
     * @param array<string, string> $params
     */
    public function serviceForms(Request $request, array $params): Response
    {
        return $this->run($request, 'intake', fn (int $tenantId): Response => Response::json([
            'data' => $this->booking->intake()->forService($tenantId, (int) $params['id']),
        ]));
    }

    /**
     * WHIT-1443 (AP.20): replace the forms a service asks for.
     *
     * @param array<string, string> $params
     */
    public function putServiceForms(Request $request, array $params): Response
    {
        return $this->run($request, 'intake', function (int $tenantId) use ($request, $params): Response {
            $this->services->find($tenantId, (int) $params['id']) ?? throw CalendarRejectedException::notFound('Service');
            $forms = JsonBody::parsed($request)['forms'] ?? null;
            if (!is_array($forms) || !array_is_list($forms)) {
                throw new CalendarRejectedException('forms is a list', 422);
            }
            $this->booking->intake()->replaceForService($tenantId, (int) $params['id'], $forms);

            return Response::json(['data' => $this->booking->intake()->forService($tenantId, (int) $params['id'])]);
        });
    }

    /**
     * WHIT-1443 (AP.20): Send again (`send` true, emailed to the customer) or
     * Fill in at the desk (a link for the tablet).
     *
     * @param array<string, string> $params
     */
    public function intakeLink(Request $request, array $params): Response
    {
        return $this->run($request, 'intake', function (int $tenantId) use ($request, $params): Response {
            $send = (JsonBody::parsed($request)['send'] ?? false) === true;
            $link = $this->booking->intakeLink($tenantId, (int) $params['id'], (int) $params['formId'], $send);

            return Response::json(['data' => $send ? ['sent' => $link['sent']] : ['url' => $link['url'] . '&kiosk=1']], 201);
        });
    }

    /**
     * WHIT-1443 (AP.21): the visit record, for someone with
     * calendar:visit_notes or the person treating the customer. Audited.
     *
     * @param array<string, string> $params
     */
    public function visit(Request $request, array $params): Response
    {
        return $this->run($request, 'visit', function (int $tenantId, int $actor) use ($request, $params): Response {
            $bookingId = $this->visitAllowed($request, $tenantId, $actor, (int) $params['id']);

            return Response::json(['data' => $this->booking->visits()->read($tenantId, $bookingId, $actor)]);
        });
    }

    /**
     * Write the visit notes; refused once the visit is finished.
     *
     * @param array<string, string> $params
     */
    public function putVisit(Request $request, array $params): Response
    {
        return $this->run($request, 'visit', function (int $tenantId, int $actor) use ($request, $params): Response {
            $bookingId = $this->visitAllowed($request, $tenantId, $actor, (int) $params['id']);
            $body = JsonBody::parsed($request)['body'] ?? null;
            if (!is_string($body)) {
                throw new CalendarRejectedException('body is the notes, as text', 422);
            }

            return Response::json(['data' => $this->booking->visits()->write($tenantId, $bookingId, $body, $actor)]);
        });
    }

    /**
     * Finish visit: the notes are signed and never change again.
     *
     * @param array<string, string> $params
     */
    public function finishVisit(Request $request, array $params): Response
    {
        return $this->run($request, 'visit', function (int $tenantId, int $actor) use ($request, $params): Response {
            $bookingId = $this->visitAllowed($request, $tenantId, $actor, (int) $params['id']);

            return Response::json(['data' => $this->booking->visits()->finish($tenantId, $bookingId, $actor)]);
        });
    }

    /**
     * Add a dated correction to a finished visit.
     *
     * @param array<string, string> $params
     */
    public function correctVisit(Request $request, array $params): Response
    {
        return $this->run($request, 'visit', function (int $tenantId, int $actor) use ($request, $params): Response {
            $bookingId = $this->visitAllowed($request, $tenantId, $actor, (int) $params['id']);
            $body = JsonBody::parsed($request)['body'] ?? null;
            if (!is_string($body)) {
                throw new CalendarRejectedException('body is the correction, as text', 422);
            }

            return Response::json(['data' => $this->booking->visits()->correct($tenantId, $bookingId, $body, $actor)], 201);
        });
    }

    /**
     * Keep a file on the visit (multipart `file`), in the tenant's own storage.
     *
     * @param array<string, string> $params
     */
    public function addVisitFile(Request $request, array $params): Response
    {
        return $this->run($request, 'visit', function (int $tenantId, int $actor) use ($request, $params): Response {
            $bookingId = $this->visitAllowed($request, $tenantId, $actor, (int) $params['id']);
            try {
                $part = \Whity\Http\UploadedFilePart::read($request, 'file');
            } catch (\Whity\Http\UploadedFilePartException $e) {
                return Response::error($e->clientMessage, $e->status);
            }

            return Response::json(['data' => $this->booking->visits()->addFile($tenantId, $bookingId, $part['bytes'], $part['media_type'], $part['filename'], $actor)], 201);
        });
    }

    /**
     * A visit file's bytes, for someone allowed to see the visit. Audited.
     *
     * @param array<string, string> $params
     */
    public function visitFile(Request $request, array $params): Response
    {
        return $this->run($request, 'visit', function (int $tenantId, int $actor) use ($request, $params): Response {
            $bookingId = $this->booking->visits()->bookingOfFile($tenantId, (int) $params['id']) ?? throw CalendarRejectedException::notFound('File');
            $this->visitAllowed($request, $tenantId, $actor, $bookingId);
            $file = $this->booking->visits()->fileBytes($tenantId, (int) $params['id'], $actor);
            $name = preg_replace('/[^\x20-\x7e]/', '_', str_replace(['"', '\\', "\r", "\n"], '', $file['filename'])) ?? 'file';

            return new Response(200, $file['bytes'], [
                'Content-Type' => $file['content_type'],
                'Content-Length' => (string) strlen($file['bytes']),
                'Content-Disposition' => 'attachment; filename="' . $name . '"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        });
    }

    /**
     * WHIT-1445 (AP.26, Q13): Refund the deposit, pressed by a person with
     * calendar:manage. Money moves only on a person's click, so an agent is
     * refused. `outside: true` records a refund made in the provider's own
     * dashboard. Audited.
     *
     * @param array<string, string> $params
     */
    public function refundDeposit(Request $request, array $params): Response
    {
        return $this->run($request, 'deposit', function (int $tenantId, int $actor) use ($request, $params): Response {
            if (self::isAgent($request) || $actor <= 0) {
                throw new CalendarRejectedException('Only a person can refund a deposit.', 403);
            }
            $outside = (JsonBody::parsed($request)['outside'] ?? false) === true;

            return Response::json(['data' => $this->booking->refundDeposit($tenantId, (int) $params['id'], $actor, $outside)]);
        });
    }

    /** WHIT-1444 (AP.22): a customer's treatment plans (`contact_id`). */
    public function listPlans(Request $request): Response
    {
        return $this->run($request, 'plans', function (int $tenantId) use ($request): Response {
            $contactId = (int) ($this->query($request)['contact_id'] ?? 0);
            if ($contactId <= 0) {
                throw new CalendarRejectedException('contact_id is required', 422);
            }

            return Response::json(['data' => $this->booking->plans()->forContact($tenantId, $contactId)]);
        });
    }

    /**
     * WHIT-1444 (AP.22): a new plan, by hand (`steps`) or from a service's
     * template (`template_id`). An agent's call is a proposal.
     */
    public function createPlan(Request $request): Response
    {
        return $this->run($request, 'plans', function (int $tenantId, int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            $contactId = $body['contact_id'] ?? null;
            $profileId = $body['profile_id'] ?? null;
            if (!is_int($contactId) || !is_int($profileId)) {
                throw new CalendarRejectedException('contact_id and profile_id are required', 422);
            }
            $plans = $this->booking->plans();
            $templateId = $body['template_id'] ?? null;
            if (is_int($templateId)) {
                $plan = $plans->createFromTemplate($tenantId, $templateId, $contactId, $this->staffOr404($tenantId, $profileId), $actor);
            } else {
                $steps = $body['steps'] ?? null;
                if (!is_array($steps) || !array_is_list($steps)) {
                    throw new CalendarRejectedException('steps is a list, or give a template_id', 422);
                }
                $plan = $plans->create($tenantId, $contactId, $this->staffOr404($tenantId, $profileId), is_string($body['title'] ?? null) ? $body['title'] : '', $steps, $actor);
            }

            return Response::json(['data' => $plan], 201);
        });
    }

    /** @param array<string, string> $params */
    public function getPlan(Request $request, array $params): Response
    {
        return $this->run($request, 'plans', fn (int $tenantId): Response => Response::json([
            'data' => $this->booking->plans()->findOrFail($tenantId, (int) $params['id']),
        ]));
    }

    /**
     * Mark a plan done or stopped, or active again.
     *
     * @param array<string, string> $params
     */
    public function patchPlan(Request $request, array $params): Response
    {
        return $this->run($request, 'plans', function (int $tenantId) use ($request, $params): Response {
            $status = JsonBody::parsed($request)['status'] ?? null;
            if (!is_string($status)) {
                throw new CalendarRejectedException('status is required', 422);
            }

            return Response::json(['data' => $this->booking->plans()->setStatus($tenantId, (int) $params['id'], $status)]);
        });
    }

    /**
     * Book the next visit: the first free time in the next step's gap with
     * the same person. Nothing is booked.
     *
     * @param array<string, string> $params
     */
    public function planNext(Request $request, array $params): Response
    {
        return $this->run($request, 'plans', fn (int $tenantId): Response => Response::json([
            'data' => $this->booking->plans()->nextSlot($tenantId, (int) $params['id']),
        ]));
    }

    /**
     * Book the next step, at `starts_at` or the first free time in its gap.
     *
     * @param array<string, string> $params
     */
    public function planBookNext(Request $request, array $params): Response
    {
        return $this->run($request, 'plans', function (int $tenantId, int $actor) use ($request, $params): Response {
            $raw = JsonBody::parsed($request)['starts_at'] ?? null;
            $start = $raw !== null ? (Interval::fromApi($raw) ?? throw new CalendarRejectedException('starts_at is an ISO 8601 time', 422)) : null;

            return Response::json(['data' => $this->booking->plans()->bookNext($tenantId, (int) $params['id'], $start, $actor)], 201);
        });
    }

    /**
     * Book all: every step still to book; the ones that can't be placed are
     * left and listed.
     *
     * @param array<string, string> $params
     */
    public function planBookAll(Request $request, array $params): Response
    {
        return $this->run($request, 'plans', fn (int $tenantId, int $actor): Response => Response::json([
            'data' => $this->booking->plans()->bookAll($tenantId, (int) $params['id'], $actor),
        ]));
    }

    /**
     * The plan a booking is a step of ("step 3 of 6"), or null.
     *
     * @param array<string, string> $params
     */
    public function bookingPlan(Request $request, array $params): Response
    {
        return $this->run($request, 'plans', function (int $tenantId) use ($params): Response {
            $this->bookings->find($tenantId, (int) $params['id']) ?? throw CalendarRejectedException::notFound('Booking');

            return Response::json(['data' => $this->booking->plans()->forBooking($tenantId, (int) $params['id'])]);
        });
    }

    /** @param array<string, string> $params */
    public function planTemplates(Request $request, array $params): Response
    {
        return $this->run($request, 'plans', function (int $tenantId) use ($params): Response {
            $this->services->find($tenantId, (int) $params['id']) ?? throw CalendarRejectedException::notFound('Service');

            return Response::json(['data' => $this->booking->plans()->templates($tenantId, (int) $params['id'])]);
        });
    }

    /**
     * Replace a service's plan templates.
     *
     * @param array<string, string> $params
     */
    public function putPlanTemplates(Request $request, array $params): Response
    {
        return $this->run($request, 'plans', function (int $tenantId) use ($request, $params): Response {
            $this->services->find($tenantId, (int) $params['id']) ?? throw CalendarRejectedException::notFound('Service');
            $templates = JsonBody::parsed($request)['templates'] ?? null;
            if (!is_array($templates) || !array_is_list($templates)) {
                throw new CalendarRejectedException('templates is a list', 422);
            }

            return Response::json(['data' => $this->booking->plans()->replaceTemplates($tenantId, (int) $params['id'], $templates)]);
        });
    }

    /**
     * The booking's id, when the caller may see its visit record: with
     * calendar:visit_notes, or as the person treating the customer. An agent
     * needs the permission itself. Otherwise 403, saying nothing about it.
     */
    private function visitAllowed(Request $request, int $tenantId, int $actor, int $bookingId): int
    {
        $booking = $this->bookings->find($tenantId, $bookingId) ?? throw CalendarRejectedException::notFound('Booking');
        $has = $this->callerHas($actor, CorePermissions::CALENDAR_VISIT_NOTES, $tenantId, strtoupper($request->getMethod()) === 'GET', $request->user);
        if (!VisitRecords::may($booking, $actor, $has, self::isAgent($request))) {
            throw new CalendarRejectedException('Only the person treating them, or someone allowed to see visit records, can open this.', 403, ['required' => CorePermissions::CALENDAR_VISIT_NOTES]);
        }

        return $bookingId;
    }

    /**
     * The desk changes the room or equipment a booking holds (WHIT-1439, AP.18).
     *
     * @param array<string, string> $params
     */
    public function changeBookingResources(Request $request, array $params): Response
    {
        return $this->run($request, 'resources', function (int $tenantId) use ($request, $params): Response {
            $ids = JsonBody::parsed($request)['resource_ids'] ?? null;
            if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, 'is_int') !== $ids) {
                throw new CalendarRejectedException('resource_ids is a list of ids, one for each need', 422);
            }

            return Response::json(['data' => $this->booking->changeResources($tenantId, (int) $params['id'], $ids)]);
        });
    }

    /**
     * Came, didn't come, or clear the mark (WHIT-1427, AP.3). An agent's call
     * is a proposal a person approves: the route declares no undo window.
     *
     * @param array<string, string> $params
     */
    public function markAttendance(Request $request, array $params): Response
    {
        return $this->run($request, 'attendance', function (int $tenantId, int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            if (!array_key_exists('attendance', $body) || ($body['attendance'] !== null && !is_string($body['attendance']))) {
                throw new CalendarRejectedException('attendance is attended, no_show or null.', 422);
            }

            return Response::json(['data' => $this->booking->markAttendance($tenantId, (int) $params['id'], $body['attendance'], $actor)]);
        });
    }

    /** Did they come? Today's bookings past their start that nobody marked (WHIT-1427, AP.4). */
    public function unmarkedAttendance(Request $request): Response
    {
        return $this->run($request, 'attendance', function (int $tenantId) use ($request): Response {
            $date = $this->query($request)['date'] ?? null;

            return Response::json(['data' => $this->booking->unmarkedToday($tenantId, is_string($date) && $date !== '' ? $date : null, $this->optionalInt($request, 'unit_id'))]);
        });
    }

    /**
     * The rates for a period (WHIT-1427, AP.6). `calendar:reports`, or your
     * own rate (`profile_id` = you) with `calendar:read` (AP.9).
     */
    public function attendanceRates(Request $request): Response
    {
        return $this->run($request, 'attendance', function (int $tenantId, int $actor) use ($request): Response {
            [$from, $to] = $this->longRange($request);
            $profileId = $this->optionalInt($request, 'profile_id');
            $own = $profileId !== null && $profileId === $actor;
            if (!$own && !$this->callerHas($actor, CorePermissions::CALENDAR_REPORTS, $tenantId, true, $request->user)) {
                throw new CalendarRejectedException('Seeing these rates needs the calendar:reports permission. You can always see your own.', 403);
            }
            $q = $this->query($request);
            $source = is_string($q['source'] ?? null) && in_array($q['source'], [
                BookingRepository::SOURCE_STAFF, BookingRepository::SOURCE_PUBLIC, BookingRepository::SOURCE_AGENT, BookingRepository::SOURCE_WALKIN,
            ], true) ? $q['source'] : null;
            $customer = AttendanceRepository::keyFor($this->optionalInt($request, 'contact_id'), is_string($q['email'] ?? null) ? $q['email'] : null);

            return Response::json(['data' => $this->booking->attendanceRates($tenantId, $from, $to, [
                'profile_id' => $profileId,
                'service_id' => $this->optionalInt($request, 'service_id'),
                'customer' => $customer,
                'source' => $source,
            ])]);
        });
    }

    /**
     * Reports › Appointments (WHIT-1437, AP.6–AP.9): the rates for a period,
     * broken down one way (`by`), with the period before for the trend, as
     * JSON or `format=csv`. `period` is a named period in the workspace's zone
     * (this month by default), or `from` and `to`. `calendar:reports`; without
     * it, a person gets only their own bookings (`profile_id` is them).
     */
    public function attendanceReport(Request $request): Response
    {
        return $this->run($request, 'attendance', function (int $tenantId, int $actor) use ($request): Response {
            $q = $this->query($request);
            $settings = $this->booking->settingsFor($tenantId);
            $now = $this->booking->now();
            if (isset($q['from']) || isset($q['to'])) {
                [$from, $to] = $this->longRange($request);
                $previousFrom = $from->modify('-' . max(1, $to->getTimestamp() - $from->getTimestamp()) . ' seconds');
            } else {
                $name = is_string($q['period'] ?? null) && $q['period'] !== '' ? $q['period'] : 'this_month';
                if (!in_array($name, AttendanceReport::PERIODS, true)) {
                    throw new CalendarRejectedException('period is one of ' . implode(', ', AttendanceReport::PERIODS) . '.', 422);
                }
                [$from, $to, $previousFrom] = AttendanceReport::period($name, $now, $settings);
            }
            $profileId = $this->optionalInt($request, 'profile_id');
            $reports = $this->callerHas($actor, CorePermissions::CALENDAR_REPORTS, $tenantId, true, $request->user);
            if (!$reports) {
                if ($profileId !== null && $profileId !== $actor) {
                    throw new CalendarRejectedException('Seeing other people\'s rates needs the calendar:reports permission. You can always see your own.', 403);
                }
                $profileId = $actor;
            }
            $source = is_string($q['source'] ?? null) && in_array($q['source'], [
                BookingRepository::SOURCE_STAFF, BookingRepository::SOURCE_PUBLIC, BookingRepository::SOURCE_AGENT, BookingRepository::SOURCE_WALKIN,
            ], true) ? $q['source'] : null;
            $by = is_string($q['by'] ?? null) && $q['by'] !== '' ? $q['by'] : 'staff';
            $report = (new AttendanceReport($this->calendar->db(), $this->calendar, $this->services))->build(
                $tenantId,
                $from,
                $to,
                $previousFrom,
                $by,
                ['profile_id' => $profileId, 'service_id' => $this->optionalInt($request, 'service_id'), 'source' => $source],
                $settings,
                $now,
            ) + ['own' => !$reports, 'time_zone' => $settings->zone->getName()];

            if (($q['format'] ?? '') === 'csv') {
                $language = is_string($q['lang'] ?? null) ? $q['lang'] : 'en';

                return new Response(200, AttendanceReport::csv($report, $language), [
                    'Content-Type' => 'text/csv; charset=utf-8',
                    'Content-Disposition' => 'attachment; filename="appointments-' . $by . '-' . substr((string) $report['from'], 0, 10) . '.csv"',
                    'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }

            return Response::json(['data' => $report]);
        });
    }

    /** One customer's line and flag (WHIT-1427, AP.8): `contact_id` or `email`. */
    public function customerAttendance(Request $request): Response
    {
        return $this->run($request, 'attendance', function (int $tenantId) use ($request): Response {
            $q = $this->query($request);
            $key = AttendanceRepository::keyFor($this->optionalInt($request, 'contact_id'), is_string($q['email'] ?? null) ? $q['email'] : null)
                ?? throw new CalendarRejectedException('Give contact_id or email.', 422);

            return Response::json(['data' => $this->booking->customerAttendance($tenantId, $key)]);
        });
    }

    /** "Start again from today" for a customer's count (WHIT-1427, AP.10); `calendar:manage`. */
    public function resetCustomerAttendance(Request $request): Response
    {
        return $this->run($request, 'attendance', function (int $tenantId, int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            $key = AttendanceRepository::keyFor(is_int($body['contact_id'] ?? null) ? $body['contact_id'] : null, is_string($body['email'] ?? null) ? $body['email'] : null)
                ?? throw new CalendarRejectedException('Give contact_id or email.', 422);
            $this->booking->resetCustomerAttendance($tenantId, $key, $actor);

            return Response::json(['data' => $this->booking->customerAttendance($tenantId, $key)]);
        });
    }

    /**
     * A period for the rates: `from` and `to`, up to 13 months.
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    private function longRange(Request $request): array
    {
        $q = $this->query($request);
        $from = Interval::fromApi($q['from'] ?? null) ?? throw new CalendarRejectedException('from must be a date and time with an offset', 422, ['code' => 'choose_day']);
        $to = Interval::fromApi($q['to'] ?? null) ?? throw new CalendarRejectedException('to must be a date and time with an offset', 422, ['code' => 'choose_day']);
        if ($to <= $from || $to > $from->modify('+400 days')) {
            throw new CalendarRejectedException('Choose a period of up to 13 months.', 422, ['code' => $to <= $from ? 'order_wrong' : 'period_long']);
        }

        return [$from, $to];
    }

    /** The Today panel: booked, checked in, open requests and reminders sent (design 3.3). */
    public function today(Request $request): Response
    {
        return $this->run($request, 'bookings', function (int $tenantId) use ($request): Response {
            $date = $this->query($request)['date'] ?? null;

            return Response::json(['data' => $this->booking->today($tenantId, is_string($date) && $date !== '' ? $date : null, $this->optionalInt($request, 'unit_id'))]);
        });
    }

    // ── events ──────────────────────────────────────────────────────────

    /**
     * GET /api/calendar/items?from&to[&people=1,2][&kinds=booking,meeting][&cancelled=1][&unit_id]
     *
     * Everything on the calendar in one list with one shape (ADR 0018):
     * bookings, events, meetings, time off and synced events, each with a
     * `kind`, an `id` of the form "booking:7", who is invited and what the
     * viewer may do with it (`can`). Someone else's time off reads "Away" and
     * their synced events "Busy".
     */
    public function items(Request $request): Response
    {
        return $this->run($request, 'items', function (int $tenantId, int $actor) use ($request): Response {
            [$from, $to] = $this->range($request);
            $q = $this->query($request);
            $people = self::idList($q['people'] ?? '', 'people');
            $kinds = array_values(array_filter(explode(',', $q['kinds'] ?? ''), static fn (string $k): bool => $k !== ''));
            $allowed = [...CalendarItems::KINDS, TaskDueDates::KIND];
            foreach ($kinds as $kind) {
                if (!in_array($kind, $allowed, true)) {
                    throw new CalendarRejectedException('kinds are ' . implode(', ', $allowed), 422);
                }
            }
            // Tasks due come from Taskaat only when asked for by name (Also show,
            // off by default) and only for someone who may read tasks.
            $withTasks = in_array(TaskDueDates::KIND, $kinds, true);
            $kinds = array_values(array_diff($kinds, [TaskDueDates::KIND]));
            $manages = $this->callerHas($actor, CorePermissions::CALENDAR_MANAGE, $tenantId, true, $request->user);
            // Asking for tasks due alone reads nothing else.
            $items = $withTasks && $kinds === [] ? [] : (new CalendarItems($this->bookings, $this->calendar))->between(
                $tenantId,
                $actor,
                $from,
                $to,
                $people,
                $kinds,
                ($q['cancelled'] ?? '') === '1',
                $manages,
                $this->optionalInt($request, 'unit_id'),
            );
            // WHIT-1427 (AP.8): each booking's customer flag, read once for the range.
            $shown = [];
            foreach ($items as $i => $item) {
                if (is_array($item['booking'] ?? null)) {
                    $shown[$i] = $item['booking'];
                }
            }
            if ($shown !== []) {
                $flagged = $this->booking->withCustomerFlags($tenantId, array_values($shown));
                foreach (array_keys($shown) as $n => $i) {
                    $items[$i]['booking'] = $flagged[$n];
                }
            }
            $unavailable = [];
            if ($withTasks && $this->taskDueDates !== null
                && $this->callerHas($actor, CorePermissions::TASKS_READ, $tenantId, true, $request->user)) {
                $zone = CalendarSettings::fromSettings($this->settings->effective($tenantId))->zone;
                $tasks = $this->taskDueDates->between($tenantId, $from, $to, $zone, $people);
                if ($tasks === null) {
                    $unavailable[] = TaskDueDates::KIND;
                } else {
                    $items = [...$items, ...$tasks];
                    usort($items, static fn (array $a, array $b): int => [$a['starts_at'], $a['id']] <=> [$b['starts_at'], $b['id']]);
                }
            }

            return Response::json(['data' => $items, 'unavailable' => $unavailable]);
        });
    }

    /** ADR 0018: tasks due on the calendar, read from Taskaat. */
    public function setServiceItems(\Whity\Core\Calendar\ServiceItems $serviceItems): void
    {
        $this->serviceItems = $serviceItems;
    }

    /** Write a saved service to its item; a failure is logged and never undoes the save. */
    private function syncItem(int $tenantId, int $serviceId, int $actor): void
    {
        if ($this->serviceItems === null) {
            return;
        }
        try {
            $this->serviceItems->sync($tenantId, $serviceId, $actor > 0 ? $actor : null);
        } catch (\Throwable $e) {
            error_log('[CalendarApiHandler] service ' . $serviceId . ' item not kept in step: ' . $e->getMessage());
        }
    }

    public function setTaskDueDates(TaskDueDates $taskDueDates): void
    {
        $this->taskDueDates = $taskDueDates;
    }

    /** @return list<int> */
    private static function idList(string $raw, string $name): array
    {
        if ($raw === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            if (preg_match('/^\d+$/', $part) !== 1) {
                throw new CalendarRejectedException("{$name} is a comma-separated list of ids", 422);
            }
            $ids[] = (int) $part;
        }
        if (count($ids) > self::MAX_EVENT_PEOPLE) {
            throw new CalendarRejectedException("Ask for at most " . self::MAX_EVENT_PEOPLE . " {$name} at a time", 422);
        }

        return array_values(array_unique($ids));
    }

    public function listEvents(Request $request): Response
    {
        return $this->run($request, 'events', function (int $tenantId, int $actor) use ($request): Response {
            [$from, $to] = $this->range($request);
            $profileId = $this->optionalInt($request, 'profile_id');

            // Time off and extra hours have their own route; meetings arrive with T4.
            $events = $this->calendar->listEvents($tenantId, $profileId !== null ? [$profileId] : [], $from, $to, [
                CalendarRepository::KIND_EVENT, CalendarRepository::KIND_EXTERNAL, CalendarRepository::KIND_MEETING,
            ]);

            // WHIT-1285 (#2237): the same privacy as the grid (CalendarItems).
            return Response::json(['data' => array_map(
                static fn (array $e): array => CalendarItems::redactedFor($e, $actor),
                $events,
            )]);
        });
    }

    public function createEvent(Request $request): Response
    {
        return $this->run($request, 'events', function (int $tenantId, int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            $profileId = $this->staffOr404($tenantId, is_int($body['profile_id'] ?? null) ? $body['profile_id'] : $actor);
            $this->assertOwnOrManage($tenantId, $actor, $profileId);
            [$title, $notes, $when, $allDay, $busy] = $this->eventValues($body);
            $result = $this->booking->createEvent(
                $tenantId, $profileId, $title, $notes, $when, $allDay, $busy, $actor,
                place: $this->eventPlace($tenantId, $body) ?? new EventPlace(),
                people: $this->eventPeople($tenantId, $body),
            );

            return Response::json(['data' => $result['event'], 'overlapping_bookings' => $result['overlapping_bookings']], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateEvent(Request $request, array $params): Response
    {
        return $this->run($request, 'events', function (int $tenantId, int $actor) use ($request, $params): Response {
            $existing = $this->eventToChange($tenantId, $actor, (int) $params['id']);
            $body = JsonBody::parsed($request);
            [$title, $notes, $when, $allDay, $busy] = $this->eventValues($body + [
                'title' => $existing['title'], 'notes' => $existing['notes'],
                'starts_at' => $existing['starts_at'], 'ends_at' => $existing['ends_at'],
                'all_day' => $existing['all_day'], 'busy' => $existing['busy'],
            ]);
            $result = $this->booking->updateEvent(
                $tenantId, (int) $existing['id'], $title, $notes, $when, $allDay, $busy,
                place: $this->eventPlace($tenantId, $body + ['room_id' => $existing['room_id'], 'location' => $existing['location']], array_key_exists('room_id', $body) || array_key_exists('location', $body)),
                people: $this->eventPeople($tenantId, $body),
            );

            return Response::json(['data' => CalendarItems::redactedFor($result['event'], $actor), 'overlapping_bookings' => $result['overlapping_bookings']]);
        });
    }

    /** @param array<string, string> $params */
    public function deleteEvent(Request $request, array $params): Response
    {
        return $this->run($request, 'events', function (int $tenantId, int $actor) use ($params): Response {
            $existing = $this->eventToChange($tenantId, $actor, (int) $params['id']);
            $this->booking->cancelEvent($tenantId, (int) $existing['id']);

            return Response::json(['data' => ['id' => (int) $existing['id'], 'deleted' => true]]);
        });
    }

    /**
     * POST /api/calendar/events/{id}/answer `{ "response": "accepted" }`: an
     * invited person says whether they'll come (ADR 0018). Declining frees
     * their time. Only someone invited can answer, and only for themselves.
     *
     * @param array<string, string> $params
     */
    public function answerEvent(Request $request, array $params): Response
    {
        return $this->run($request, 'events', function (int $tenantId, int $actor) use ($request, $params): Response {
            $response = JsonBody::parsed($request)['response'] ?? null;
            if (!is_string($response) || !in_array($response, ['accepted', 'declined', 'tentative'], true)) {
                throw new CalendarRejectedException('response is accepted, declined or tentative', 422);
            }
            $existing = $this->calendar->findEvent($tenantId, (int) $params['id']) ?? throw CalendarRejectedException::notFound('Event');
            if ($actor <= 0 || !$this->calendar->answerEvent($tenantId, (int) $existing['id'], $actor, $response)) {
                throw CalendarRejectedException::notFound('Invitation');
            }

            return Response::json(['data' => CalendarItems::redactedFor($this->calendar->findEvent($tenantId, (int) $existing['id']) ?? $existing, $actor)]);
        });
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * The event somebody wants to change or remove: their own, or anyone's
     * when they manage the calendar. One synced from a person's own calendar
     * is private to that person (ADR 0018), so nobody else changes it.
     *
     * @return array<string, mixed>
     */
    private function eventToChange(int $tenantId, int $actor, int $id): array
    {
        $event = $this->calendar->findEvent($tenantId, $id) ?? throw CalendarRejectedException::notFound('Event');
        self::assertNotAMeeting($event);
        if ($event['kind'] === CalendarRepository::KIND_EXTERNAL && (int) $event['profile_id'] !== $actor) {
            throw new CalendarRejectedException('This comes from the person\'s own calendar. Only they can change it.', 403, ['code' => 'private_event']);
        }
        $this->assertOwnOrManage($tenantId, $actor, (int) $event['profile_id']);

        return $event;
    }

    /**
     * A formal meeting is changed on the meeting (its date, place and guests
     * are the meeting's record, ADR 0018), never through the events API.
     *
     * @param array<string, mixed> $event
     */
    private static function assertNotAMeeting(array $event): void
    {
        if (($event['kind'] ?? null) === CalendarRepository::KIND_MEETING) {
            throw new CalendarRejectedException('This is a meeting. Change its date, place or guests on the meeting itself.', 409, ['code' => 'meeting']);
        }
    }

    /**
     * Where an event happens, from `room_id` and `location` (ADR 0018). Null
     * when the body says nothing about it and `$required` is false.
     *
     * @param array<string, mixed> $body
     */
    private function eventPlace(int $tenantId, array $body, bool $required = true): ?EventPlace
    {
        if (!$required) {
            return null;
        }
        $roomId = $body['room_id'] ?? null;
        if ($roomId !== null && (!is_int($roomId) || $this->roomRepo()->find($tenantId, $roomId) === null)) {
            throw CalendarRejectedException::notFound('Room');
        }
        $location = $body['location'] ?? '';
        if (!is_string($location) || mb_strlen($location) > EventPlace::LOCATION_MAX) {
            throw new CalendarRejectedException('location is text, up to ' . EventPlace::LOCATION_MAX . ' characters', 422, ['code' => 'place_long', 'max' => EventPlace::LOCATION_MAX]);
        }

        return new EventPlace($roomId, trim($location));
    }

    /**
     * Who is invited, from `people` (staff of this workspace), or null when
     * the body doesn't say.
     *
     * @param array<string, mixed> $body
     * @return list<int>|null
     */
    private function eventPeople(int $tenantId, array $body): ?array
    {
        if (!array_key_exists('people', $body)) {
            return null;
        }
        $raw = $body['people'];
        if (!is_array($raw) || count($raw) > self::MAX_EVENT_PEOPLE) {
            throw new CalendarRejectedException('people is a list of up to ' . self::MAX_EVENT_PEOPLE . ' people', 422, ['code' => 'people_many', 'max' => self::MAX_EVENT_PEOPLE]);
        }
        $people = [];
        foreach ($raw as $id) {
            if (!is_int($id)) {
                throw new CalendarRejectedException('people is a list of people\'s ids', 422);
            }
            $people[] = $this->staffOr404($tenantId, $id);
        }

        return array_values(array_unique($people));
    }

    /** @param callable(int, int): Response $work */
    private function run(Request $request, string $area, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null) {
                return Response::error('Tenant context is required', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : 0;

            return $work($tenantId, $actor);
        } catch (CalendarRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (LocalizedTextRejected $e) {
            return Response::error($e->clientMessage, 422, $e->details);
        } catch (FormRejectedException $e) {
            return Response::error($e->clientMessage, 422);
        } catch (\Throwable $e) {
            error_log('[CalendarApiHandler] ' . $area . ' failed: ' . $e->getMessage());

            return Response::error('Failed to update the calendar', 500);
        }
    }

    /**
     * What the calendar grid adds to a create or a move (design 3.5, CV.8,
     * CV.9): "Email the customer" (default on), Book anyway when the person is
     * busy, and keeping to the person's hours. An agent never books over
     * someone's time. A booking's length is its service's (owner, Q35.7), so
     * a length of its own is refused rather than ignored.
     *
     * @param array<string, mixed> $body
     * @return array{notify: bool, book_anyway: bool, within_hours: bool}
     */
    private static function gridOptions(array $body, bool $isAgent): array
    {
        if (array_key_exists('duration_minutes', $body)) {
            throw new CalendarRejectedException('A booking lasts as long as its service. Choose another service to change its length.', 422, ['code' => 'length_by_service']);
        }

        return [
            'notify' => ($body['notify'] ?? true) !== false,
            'book_anyway' => !$isAgent && ($body['book_anyway'] ?? false) === true,
            'within_hours' => ($body['within_hours'] ?? false) === true,
        ];
    }

    /**
     * The settings, and the public booking page's address so staff can share
     * it (WHIT-1117): `{app}/book/{workspace}`, the same link the booking
     * emails use for "Book again". Null when the workspace has no slug or no
     * app address is configured.
     *
     * @return array<string, mixed>
     */
    private function settingsOut(int $tenantId): array
    {
        $out = $this->booking->settingsFor($tenantId)->toApi();
        $slug = (new \Whity\Core\Branding\TenantHostRepository($this->calendar->db()))->findSlugById($tenantId);
        $base = rtrim($this->feedUrlBase, '/');
        $out['booking_page_url'] = $slug !== null && $slug !== '' && $base !== '' ? $base . '/book/' . rawurlencode($slug) : null;
        // WHIT-1445 (AP.24, AP.26): the widget's script tag, and whether a payment provider takes and refunds deposits.
        $out['embed_script'] = $slug !== null && $slug !== '' && $base !== '' ? '<script src="' . $base . '/embed.js" data-workspace="' . htmlspecialchars($slug, ENT_QUOTES) . '" async></script>' : null;
        $out['deposits_connected'] = $this->booking->depositsConnected($tenantId);
        $out['refunds_connected'] = $this->booking->refundsConnected($tenantId);
        // WHIT-1535: false while the public booking page refuses everyone because
        // the instance has no bot check (WHIT-1298), so Calendar settings can say
        // so. Only whether it is ready, never the provider or its keys.
        $out['bot_check_ready'] = $this->bot?->isReady() ?? true;

        return $out;
    }

    private static function isAgent(Request $request): bool
    {
        $user = $request->user;

        return is_object($user) && ($user->principal_kind ?? null) === McpPrincipal::KIND_AGENT;
    }

    /**
     * Who may add or remove time off (#2256). The routes take no permission of
     * their own, so this is the whole check:
     *  - your OWN time off: any member of staff, with no grant from an admin;
     *  - your own extra open hours (`open`), which make you bookable: `calendar:write`;
     *  - anybody else's: `calendar:write` and `calendar:manage`, as before.
     */
    private function callerHas(int $actor, string $permission, int $tenantId, bool $readOnly = true, mixed $user = null): bool
    {
        return $actor > 0
            && \Whity\Mcp\Auth\McpCallerScope::permits($user ?? \Whity\Mcp\Auth\McpCallerScope::active(), $permission, $readOnly)
            && $this->roleChecker->hasPermissionForProfile($actor, $permission, $tenantId);
    }

    private function assertMayChangeTimeOff(int $tenantId, int $actor, int $profileId, string $kind): void
    {
        $write = $this->callerHas($actor, CorePermissions::CALENDAR_WRITE, $tenantId, false);
        if ($actor > 0 && $actor === $profileId && ($write || ($kind === 'off' && $this->roleChecker->isActiveStaff($actor, $tenantId)
            && !PrivatePeople::includes($this->calendar->db(), $actor, $tenantId)))) {
            return;
        }
        if (!$write) {
            throw new CalendarRejectedException('You need permission to change the calendar.', 403, ['required' => CorePermissions::CALENDAR_WRITE]);
        }
        $this->assertOwnOrManage($tenantId, $actor, $profileId);
    }

    private function assertOwnOrManage(int $tenantId, int $actor, int $profileId): void
    {
        if ($actor === $profileId) {
            return;
        }
        if (!$this->callerHas($actor, CorePermissions::CALENDAR_MANAGE, $tenantId, false)) {
            throw new CalendarRejectedException('Only someone who manages the calendar can change another person\'s calendar.', 403, ['required' => CorePermissions::CALENDAR_MANAGE]);
        }
    }

    private function staffOr404(int $tenantId, int $profileId): int
    {
        if ($profileId <= 0 || !$this->calendar->isStaff($tenantId, $profileId)) {
            throw CalendarRejectedException::notFound('Staff member');
        }

        return $profileId;
    }

    private function roomRepo(): RoomRepository
    {
        return $this->rooms ?? new RoomRepository($this->calendar->db());
    }

    /** A branch id from the body: null, or an organisational unit of this workspace. */
    private function unitOrNull(int $tenantId, mixed $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        if (!is_int($raw) || !$this->roomRepo()->isUnit($tenantId, $raw)) {
            throw CalendarRejectedException::notFound('Branch');
        }

        return $raw;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed>|null $existing
     * @return array{name: array<string, string>, unit_id: ?int, active: bool, sort_order: int}
     */
    private function roomValues(int $tenantId, array $body, ?array $existing): array
    {
        $pick = static fn (string $k, mixed $default): mixed => array_key_exists($k, $body) ? $body[$k] : $default;
        $sort = $pick('sort_order', $existing['sort_order'] ?? 0);
        if (!is_int($sort) || $sort < 0 || $sort > 100000) {
            throw new CalendarRejectedException('sort_order must be a whole number from 0 to 100000', 422);
        }

        // WHIT-1439 (AP.18): what it is, and the group it belongs to.
        $kind = $pick('kind', $existing['kind'] ?? 'room');
        if (!is_string($kind) || !in_array($kind, ['room', 'chair', 'equipment', 'other'], true)) {
            throw new CalendarRejectedException('kind is room, chair, equipment or other', 422);
        }
        $group = $pick('group_key', $existing['group_key'] ?? '');
        if (!is_string($group) || mb_strlen(trim($group)) > 80) {
            throw new CalendarRejectedException('group_key is a short name, up to 80 characters', 422);
        }

        return [
            'name' => LocalizedText::label($pick('name', $existing['name'] ?? null), 'name'),
            'unit_id' => array_key_exists('unit_id', $body) ? $this->unitOrNull($tenantId, $body['unit_id']) : ($existing['unit_id'] ?? null),
            'active' => $pick('active', $existing['active'] ?? true) === true,
            'sort_order' => $sort,
            'kind' => $kind,
            'group_key' => trim($group),
        ];
    }

    /**
     * A service's needs from its body (WHIT-1439, AP.18): `resources`, each a
     * specific `resource_id` or any one from a `group_key`, in order; or, from
     * a client that knows only rooms, `room_id` as the one need. Null when the
     * body says neither (nothing changes).
     *
     * @param array<string, mixed> $body
     * @return list<array{resource_id: ?int, group_key: ?string}>|null
     */
    private function serviceNeeds(int $tenantId, array $body): ?array
    {
        if (array_key_exists('resources', $body)) {
            $raw = $body['resources'];
            if (!is_array($raw) || count($raw) > 8) {
                throw new CalendarRejectedException('resources is a list of up to 8 needs', 422);
            }
            $groups = $this->roomRepo()->groups($tenantId);
            $needs = [];
            foreach ($raw as $need) {
                $resource = is_array($need) ? ($need['resource_id'] ?? null) : null;
                $group = is_array($need) ? ($need['group_key'] ?? null) : null;
                if (is_int($resource) && $group === null) {
                    $this->roomRepo()->find($tenantId, $resource) ?? throw CalendarRejectedException::notFound('Room or equipment');
                    $needs[] = ['resource_id' => $resource, 'group_key' => null];
                } elseif (is_string($group) && $resource === null && in_array(trim($group), $groups, true)) {
                    $needs[] = ['resource_id' => null, 'group_key' => trim($group)];
                } else {
                    throw new CalendarRejectedException('Each need is a resource_id, or the group_key of an existing group', 422);
                }
            }

            return $needs;
        }
        if (array_key_exists('room_id', $body)) {
            return is_int($body['room_id']) ? [['resource_id' => $body['room_id'], 'group_key' => null]] : [];
        }

        return null;
    }

    /**
     * A service with its needs, as the API shows it.
     *
     * @param array<string, mixed> $service
     * @return array<string, mixed>
     */
    private function withNeeds(int $tenantId, array $service): array
    {
        $service['resources'] = $this->roomRepo()->requirements($tenantId, (int) $service['id']);
        if ($service['resources'] === [] && is_int($service['room_id'] ?? null)) {
            $service['resources'] = [['resource_id' => $service['room_id'], 'group_key' => null]];
        }

        return $service;
    }

    /** @return array{0: DateTimeImmutable, 1: DateTimeImmutable} */
    private function range(Request $request): array
    {
        $q = $this->query($request);
        $from = Interval::fromApi($q['from'] ?? null);
        $to = Interval::fromApi($q['to'] ?? null);
        if ($from === null || $to === null || $to <= $from) {
            throw new CalendarRejectedException('from and to are required, as dates and times with an offset, and from must be before to', 422);
        }
        if ($to->getTimestamp() - $from->getTimestamp() > self::MAX_RANGE_DAYS * 86400) {
            throw new CalendarRejectedException('Ask for at most ' . self::MAX_RANGE_DAYS . ' days at a time', 422);
        }

        return [$from, $to];
    }

    private function optionalInt(Request $request, string $name): ?int
    {
        $raw = $this->query($request)[$name] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        if (preg_match('/^\d+$/', $raw) !== 1) {
            throw new CalendarRejectedException("{$name} must be a whole number", 422);
        }

        return (int) $raw;
    }

    /** @return array<string, string> */
    private function query(Request $request): array
    {
        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $query[$k] = $v;
            }
        }
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $query[$k] = $v;
                }
            }
        }

        return $query;
    }

    /** @param array<string, mixed> $body */
    private function interval(array $body): Interval
    {
        $start = Interval::fromApi($body['starts_at'] ?? null);
        $end = Interval::fromApi($body['ends_at'] ?? null);
        if ($start === null || $end === null || $end <= $start) {
            throw new CalendarRejectedException('starts_at and ends_at are required, with an offset, and must be in order', 422, ['code' => 'order_wrong']);
        }
        if ($end->getTimestamp() - $start->getTimestamp() > 366 * 86400) {
            throw new CalendarRejectedException('That is longer than a year', 422, ['code' => 'time_long']);
        }

        return new Interval($start, $end);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: string, 1: string, 2: Interval, 3: bool, 4: bool}
     */
    private function eventValues(array $body): array
    {
        $title = is_string($body['title'] ?? null) ? trim($body['title']) : '';
        if ($title === '' || mb_strlen($title) > 200) {
            throw new CalendarRejectedException('title is required, up to 200 characters', 422, ['code' => 'event_title']);
        }
        $notes = is_string($body['notes'] ?? null) ? mb_substr($body['notes'], 0, 5000) : '';

        return [$title, $notes, $this->interval($body), ($body['all_day'] ?? false) === true, ($body['busy'] ?? true) !== false];
    }

    /**
     * The customer on a staff booking: an existing customer or member by
     * profile id, or details typed at the desk.
     *
     * @param array<string, mixed> $body
     * @return array{profile_id: ?int, name: string, email: string, phone: string, note: string}
     */
    private function customer(int $tenantId, array $body): array
    {
        $c = is_array($body['customer'] ?? null) ? $body['customer'] : [];
        $profileId = is_int($c['profile_id'] ?? null) ? $c['profile_id'] : null;
        $name = is_string($c['name'] ?? null) ? trim($c['name']) : '';
        $email = is_string($c['email'] ?? null) ? strtolower(trim($c['email'])) : '';
        $phone = is_string($c['phone'] ?? null) ? trim($c['phone']) : '';
        $note = is_string($c['note'] ?? null) ? mb_substr(trim($c['note']), 0, 1000) : '';
        if ($profileId !== null) {
            if ($this->calendar->membershipKind($tenantId, $profileId) === null) {
                throw CalendarRejectedException::notFound('Customer');
            }
            if ($name === '') {
                $name = $this->calendar->displayName($profileId);
            }
        }
        if ($name === '' || mb_strlen($name) > 200) {
            throw new CalendarRejectedException('The customer\'s name is required, up to 200 characters', 422, ['code' => 'customer_name']);
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new CalendarRejectedException('The customer\'s email address does not look right', 422, ['code' => 'customer_email']);
        }
        if ($phone !== '' && preg_match('/^\+?[0-9 ()-]{6,40}$/', $phone) !== 1) {
            throw new CalendarRejectedException('The customer\'s phone number does not look right', 422, ['code' => 'customer_phone']);
        }

        return ['profile_id' => $profileId, 'name' => $name, 'email' => $email, 'phone' => $phone, 'note' => $note];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    private function serviceValues(int $tenantId, array $body, ?array $existing): array
    {
        $pick = static fn (string $k, mixed $default): mixed => array_key_exists($k, $body) ? $body[$k] : $default;
        $name = LocalizedText::label($pick('name', $existing['name'] ?? null), 'name');
        $descriptionRaw = $pick('description', $existing['description'] ?? []);
        // A stored empty description reads back as `{}` (an empty object), so a
        // PATCH that leaves `description` out must treat that as empty too.
        if ($descriptionRaw instanceof \stdClass && get_object_vars($descriptionRaw) === []) {
            $descriptionRaw = [];
        }
        $description = $descriptionRaw === [] || $descriptionRaw === '' || $descriptionRaw === null ? [] : LocalizedText::label($descriptionRaw, 'description');
        $int = static function (string $k, mixed $v, int $min, int $max): int {
            if (!is_int($v) || $v < $min || $v > $max) {
                throw new CalendarRejectedException("{$k} must be a whole number from {$min} to {$max}", 422);
            }

            return $v;
        };
        $price = $pick('price_minor', $existing['price_minor'] ?? null);
        if ($price !== null && (!is_int($price) || $price < 0)) {
            throw new CalendarRejectedException('price_minor must be a whole number of minor units ($12.50 is 1250, JOD 12.500 is 12500), or null', 422);
        }
        $settings = CalendarSettings::fromSettings($this->settings->effective($tenantId));
        $currency = $pick('currency', $existing['currency'] ?? $settings->currency);
        if (!is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new CalendarRejectedException('currency must be a three-letter code such as USD', 422);
        }
        $staff = $pick('staff_profile_ids', $existing['staff_profile_ids'] ?? []);
        if (!is_array($staff) || count($staff) > 200) {
            throw new CalendarRejectedException('staff_profile_ids must be a list of staff', 422);
        }
        // WHIT-1440 (AP.19): `staff` names the people with their own length,
        // buffer after and price (null is the service's). It replaces
        // `staff_profile_ids` when sent; without it each person keeps theirs.
        $own = null;
        if (array_key_exists('staff', $body)) {
            if (!is_array($body['staff']) || count($body['staff']) > 200) {
                throw new CalendarRejectedException('staff must be a list of people', 422);
            }
            $own = [];
            $staff = [];
            foreach ($body['staff'] as $row) {
                if (!is_array($row) || !is_int($row['profile_id'] ?? null)) {
                    throw new CalendarRejectedException('Each person in staff needs a profile_id', 422);
                }
                $values = ['duration_minutes' => null, 'buffer_after_minutes' => null, 'price_minor' => null];
                foreach (['duration_minutes' => [5, 1440], 'buffer_after_minutes' => [0, 240]] as $key => [$min, $max]) {
                    $v = $row[$key] ?? null;
                    if ($v !== null) {
                        $values[$key] = $int($key, $v, $min, $max);
                    }
                }
                $v = $row['price_minor'] ?? null;
                if ($v !== null && (!is_int($v) || $v < 0)) {
                    throw new CalendarRejectedException('price_minor must be a whole number of minor units, or null', 422);
                }
                $values['price_minor'] = $v;
                $own[$row['profile_id']] = $values;
                $staff[] = $row['profile_id'];
            }
        }
        $staffIds = [];
        foreach ($staff as $id) {
            if (!is_int($id) || !$this->calendar->isStaff($tenantId, $id)) {
                throw CalendarRejectedException::notFound('Staff member');
            }
            $staffIds[] = $id;
        }

        $room = $pick('room_id', $existing['room_id'] ?? null);
        if ($room !== null && (!is_int($room) || $this->roomRepo()->find($tenantId, $room) === null)) {
            throw CalendarRejectedException::notFound('Room');
        }
        // WHIT-1445 (AP.26): none, a fixed amount, or a percentage of the price.
        $deposit = \Whity\Core\Calendar\Deposits::validate($pick('deposit', $existing['deposit'] ?? null), $price);

        return [
            'name' => $name,
            'description' => $description,
            'room_id' => $room,
            'needs_approval' => $pick('needs_approval', $existing['needs_approval'] ?? false) === true,
            'duration_minutes' => $int('duration_minutes', $pick('duration_minutes', $existing['duration_minutes'] ?? null), 5, 1440),
            'buffer_before_minutes' => $int('buffer_before_minutes', $pick('buffer_before_minutes', $existing['buffer_before_minutes'] ?? 0), 0, 240),
            'buffer_after_minutes' => $int('buffer_after_minutes', $pick('buffer_after_minutes', $existing['buffer_after_minutes'] ?? 0), 0, 240),
            'price_minor' => $price,
            'currency' => $currency,
            'bookable_online' => $pick('bookable_online', $existing['bookable_online'] ?? true) === true,
            'active' => $pick('active', $existing['active'] ?? true) === true,
            'sort_order' => $int('sort_order', $pick('sort_order', $existing['sort_order'] ?? 0), 0, 100000),
            'staff_profile_ids' => array_values(array_unique($staffIds)),
            'staff_values' => $own,
            'deposit' => $deposit,
        ];
    }
}
