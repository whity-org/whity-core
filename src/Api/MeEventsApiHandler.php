<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Events\DeviceEvents;
use Whity\Core\Events\PublicEvents;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * `GET /api/v1/me/events?since=<cursor>&events=<names>`: what happened in the
 * workspace that the phone and desktop apps' modules react to (WHIT-1600).
 *
 * Desktop cannot receive webhooks and a phone is woken only by push, so the
 * apps pull ({@see DeviceEvents}). whity-mobile ARCHITECTURE.md §5.5 and
 * whity-desktop ADR 0004 (`crates/modules/src/events.rs`) read it.
 *
 * - **Who:** the signed-in person, or a device token acting for them, in this
 *   workspace. Each event is served only to a caller holding the permission
 *   its record's own screen asks for, the same rule as webhooks and channel
 *   posts.
 * - **Which:** `events` is the comma-separated list the app's installed
 *   modules declare (5.5, 5.10). Names this core does not know are ignored.
 *   Without it, the events the workspace's own plugins listen to (the
 *   `events` of `GET /api/v1/app-modules`).
 * - **From where:** `since` (or `after`, desktop's name) is the `cursor` of the
 *   last answer. Without one, the answer has no events and only the cursor
 *   where the feed stands, so a new device does not replay the past.
 * - **What:** the name, when, and what it is about (`record`, `id`, `path`),
 *   never the record itself: the app reads that with the person's token. Push
 *   that carries an event uses the same names (`event` in the message data).
 * - **How long:** events are kept {@see DeviceEvents::KEEP_DAYS} days. A
 *   device away longer reloads what it shows instead.
 *
 * Holds no request state; safe for a FrankenPHP worker.
 */
final class MeEventsApiHandler
{
    private const DEFAULT_PAGE = 100;

    /**
     * @param \Closure(int): list<string> $workspaceEvents the events the workspace's plugins listen to
     */
    public function __construct(
        private readonly DeviceEvents $events,
        private readonly RoleChecker $roleChecker,
        private readonly \Closure $workspaceEvents,
    ) {
    }

    public function list(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            return Response::error('Tenant context is required', 403);
        }
        $actor = $request->user;
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($profileId === null) {
            return Response::error('Authentication required', 403);
        }

        $query = self::query($request);
        $since = self::text($query['since'] ?? $query['after'] ?? null);
        if ($since !== '' && preg_match('/^\d{1,18}$/', $since) !== 1) {
            return Response::error('since must be the cursor of an earlier answer.', 400);
        }
        $limitText = self::text($query['limit'] ?? null);
        if ($limitText !== '' && (preg_match('/^\d{1,3}$/', $limitText) !== 1 || (int) $limitText < 1 || (int) $limitText > DeviceEvents::MAX_PAGE)) {
            return Response::error('limit must be a number from 1 to ' . DeviceEvents::MAX_PAGE . '.', 400);
        }
        $limit = $limitText === '' ? self::DEFAULT_PAGE : (int) $limitText;

        try {
            $names = $this->names($query['events'] ?? null, $tenantId, $profileId);
            $head = $this->events->head($tenantId);
            if ($since === '' || (int) $since >= $head) {
                // A new device starts here; a cursor past the end (a restored
                // database) starts again from where the feed stands.
                return self::answer([], $head, false, $names);
            }
            $rows = $this->events->page($tenantId, (int) $since, $head, $names, $limit + 1);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[MeEventsApiHandler] list failed', $e);

            return Response::error('The events could not be read right now.', 500);
        }

        $more = count($rows) > $limit;
        if ($more) {
            $rows = array_slice($rows, 0, $limit);
        }
        $cursor = $more ? $rows[count($rows) - 1]['id'] : $head;
        $data = [];
        foreach ($rows as $row) {
            $data[] = [
                'id' => (string) $row['id'],
                'name' => $row['event'],
                'occurredAt' => self::iso($row['happened_at']),
                'payload' => [
                    'workspace_id' => $tenantId,
                    'record' => $row['record'],
                    'id' => $row['record_id'],
                    'path' => isset(PublicEvents::API_PATHS[$row['record']])
                        ? '/api/v1' . PublicEvents::API_PATHS[$row['record']] . $row['record_id']
                        : null,
                ],
            ];
        }

        return self::answer($data, $cursor, $more, $names);
    }

    /**
     * The event names asked for (or the workspace's plugins' when none are),
     * known to this core and visible to the caller.
     *
     * @return list<string>
     */
    private function names(mixed $asked, int $tenantId, int $profileId): array
    {
        if (is_string($asked) && trim($asked) !== '') {
            $wanted = array_map('trim', explode(',', $asked));
        } elseif (is_array($asked)) {
            $wanted = array_map(static fn (mixed $n): string => is_string($n) ? trim($n) : '', $asked);
        } else {
            $wanted = ($this->workspaceEvents)($tenantId);
        }
        $out = [];
        foreach (array_unique($wanted) as $name) {
            if (isset(PublicEvents::ALL[$name])
                && $this->roleChecker->hasPermissionForProfile($profileId, PublicEvents::ALL[$name]['permission'], $tenantId)) {
                $out[] = $name;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $data
     * @param list<string> $names
     */
    private static function answer(array $data, int $cursor, bool $more, array $names): Response
    {
        return Response::json([
            'data' => $data,
            'cursor' => (string) $cursor,
            'more' => $more,
            'events' => $names,
            'keptDays' => DeviceEvents::KEEP_DAYS,
        ], 200)->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    private static function iso(string $at): string
    {
        return str_replace(' ', 'T', substr($at, 0, 19)) . 'Z';
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /**
     * The query string. At runtime it is in `$_GET` (the path has none); in
     * tests it is on the path, as {@see AppVersionsApiHandler} reads it.
     *
     * @return array<int|string, mixed>
     */
    private static function query(Request $request): array
    {
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $query);

            return $query;
        }

        return $_GET;
    }
}
