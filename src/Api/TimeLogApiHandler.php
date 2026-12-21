<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\TimeLog\TimeLog;
use Whity\Core\TimeLog\TimeLogRejectedException;
use Whity\Http\JsonBody;

/**
 * The time log (WHIT-1466, design section 44 §6, register PQ.10), under
 * `/api/time`: codes, entries, the timer and the summary.
 *
 * Every route is gated in the router (`time:log`, or `settings:write` for
 * changing codes). On top of that a person reads and changes only their own
 * entries; `time:read:all` lets them read everyone's. Nobody changes someone
 * else's time: an agent's entry is a proposal its person accepts.
 */
final class TimeLogApiHandler
{
    public function __construct(
        private readonly TimeLog $log,
        private readonly ?RoleChecker $roleChecker = null,
    ) {
    }

    // ── codes ────────────────────────────────────────────────────────────

    public function codes(Request $request): Response
    {
        return $this->run($request, 'codes', function (int $tenantId) use ($request): Response {
            $q = self::query($request);
            $closed = ($q['closed'] ?? '') === 'true';
            $task = isset($q['taskaat_task_ref']) && $q['taskaat_task_ref'] !== '' ? $q['taskaat_task_ref'] : null;

            return Response::json(['data' => $this->log->codes($tenantId, $closed, $task)]);
        });
    }

    public function createCode(Request $request): Response
    {
        return $this->run($request, 'codes', fn (int $tenantId, int $actor): Response => Response::json(['data' => $this->log->createCode($tenantId, JsonBody::parsed($request), $actor)], 201));
    }

    /**
     * The code for a Taskaat task (WHIT-1677): the one already tied to
     * `taskaat_task_ref` (200), or a new one for it (201). Gated by
     * `time:log`, so anyone who logs time can time a task.
     */
    public function taskCode(Request $request): Response
    {
        return $this->run($request, 'codes', function (int $tenantId, int $actor) use ($request): Response {
            $result = $this->log->codeForTask($tenantId, JsonBody::parsed($request), $actor);

            return Response::json(['data' => $result['code']], $result['created'] ? 201 : 200);
        });
    }

    /** @param array<string, string> $params */
    public function updateCode(Request $request, array $params): Response
    {
        return $this->run($request, 'codes', fn (int $tenantId): Response => Response::json(['data' => $this->log->updateCode($tenantId, (int) $params['id'], JsonBody::parsed($request))]));
    }

    // ── entries ──────────────────────────────────────────────────────────

    /**
     * Entries between `from` and `to` (at most 93 days): the caller's own, or
     * `profile_id` (an id, or `all`) with `time:read:all`. Also `time_code_id`,
     * `billable`, and `taskaat_task_ref` (WHIT-1677; the days are then optional).
     */
    public function entries(Request $request): Response
    {
        return $this->run($request, 'entries', function (int $tenantId, int $actor) use ($request): Response {
            $q = self::query($request);
            $filter = ['from' => $q['from'] ?? null, 'to' => $q['to'] ?? null, 'profile_id' => self::person($q['profile_id'] ?? null)];
            if (isset($q['time_code_id'])) {
                $filter['time_code_id'] = self::intParam($q['time_code_id'], 'time_code_id');
            }
            if (isset($q['taskaat_task_ref']) && $q['taskaat_task_ref'] !== '') {
                $filter['taskaat_task_ref'] = $q['taskaat_task_ref'];
                foreach (['from', 'to'] as $day) {
                    if (($q[$day] ?? '') === '') {
                        unset($filter[$day]);
                    }
                }
            }
            if (isset($q['billable'])) {
                $filter['billable'] = match ($q['billable']) {
                    'true' => true,
                    'false' => false,
                    default => throw TimeLogRejectedException::field('billable', 'billable is true or false'),
                };
            }

            return Response::json($this->log->entries($tenantId, $actor, $this->canSeeAll($request, $tenantId, $actor), $filter));
        });
    }

    public function createEntry(Request $request): Response
    {
        return $this->run($request, 'entries', function (int $tenantId, int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            $result = $this->log->log($tenantId, $actor, $body, [
                'external_ref' => is_string($body['external_ref'] ?? null) && $body['external_ref'] !== '' ? $body['external_ref'] : null,
            ]);

            return Response::json(['data' => $result['entry']], $result['repeated'] ? 200 : 201);
        });
    }

    /** @param array<string, string> $params */
    public function entry(Request $request, array $params): Response
    {
        return $this->run($request, 'entries', fn (int $tenantId, int $actor): Response => Response::json([
            'data' => $this->log->entry($tenantId, $actor, $this->canSeeAll($request, $tenantId, $actor), (int) $params['id']),
        ]));
    }

    /** @param array<string, string> $params */
    public function updateEntry(Request $request, array $params): Response
    {
        return $this->run($request, 'entries', fn (int $tenantId, int $actor): Response => Response::json([
            'data' => $this->log->update($tenantId, $actor, (int) $params['id'], JsonBody::parsed($request)),
        ]));
    }

    /** @param array<string, string> $params */
    public function deleteEntry(Request $request, array $params): Response
    {
        return $this->run($request, 'entries', function (int $tenantId, int $actor) use ($params): Response {
            $this->log->delete($tenantId, $actor, (int) $params['id']);

            return Response::json(['data' => ['deleted' => true]]);
        });
    }

    // ── the timer and the summary ────────────────────────────────────────

    public function timer(Request $request): Response
    {
        return $this->run($request, 'timer', fn (int $tenantId, int $actor): Response => Response::json(['data' => $this->log->running($tenantId, $actor)]));
    }

    public function startTimer(Request $request): Response
    {
        return $this->run($request, 'timer', fn (int $tenantId, int $actor): Response => Response::json(['data' => $this->log->start($tenantId, $actor, JsonBody::parsed($request))], 201));
    }

    public function stopTimer(Request $request): Response
    {
        return $this->run($request, 'timer', fn (int $tenantId, int $actor): Response => Response::json(['data' => $this->log->stop($tenantId, $actor)]));
    }

    /** Minutes per person and per code between `from` and `to` (at most 400 days). */
    public function summary(Request $request): Response
    {
        return $this->run($request, 'summary', function (int $tenantId, int $actor) use ($request): Response {
            $q = self::query($request);
            $filter = ['from' => $q['from'] ?? null, 'to' => $q['to'] ?? null, 'profile_id' => self::person($q['profile_id'] ?? null) ?? 'me'];

            return Response::json(['data' => $this->log->summary($tenantId, $actor, $this->canSeeAll($request, $tenantId, $actor), $filter)]);
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function canSeeAll(Request $request, int $tenantId, int $actor): bool
    {
        return $this->roleChecker !== null
            && $this->roleChecker->hasPermissionForProfile($actor, CorePermissions::TIME_READ_ALL, $tenantId)
            && \Whity\Mcp\Auth\McpCallerScope::permits($request->user, CorePermissions::TIME_READ_ALL, true);
    }

    /** @param callable(int, int): Response $work */
    private function run(Request $request, string $area, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for the time log', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;
            if ($actor === null) {
                // Time is always someone's: an API key with no person has none.
                return Response::error('The time log needs a person, not only a key', 403);
            }

            return $work($tenantId, $actor);
        } catch (TimeLogRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[TimeLogApiHandler] ' . $area . ' failed', $e);

            return Response::error('Something went wrong with the time log. Try again.', 500);
        }
    }

    private static function person(?string $value): string|int|null
    {
        if ($value === null || $value === '' || $value === 'me' || $value === 'all') {
            return $value === '' ? null : $value;
        }

        return self::intParam($value, 'profile_id');
    }

    private static function intParam(string $value, string $field): int
    {
        if (preg_match('/^[1-9][0-9]{0,9}$/', $value) !== 1) {
            throw TimeLogRejectedException::field($field, "{$field} is an id");
        }

        return (int) $value;
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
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
}
