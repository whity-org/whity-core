<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Queue\StoppedJobs;
use Whity\Core\Queue\StoppedJobWords;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\Deletion\WorkspacePurge;
use Whity\Core\Tenant\Deletion\WorkspacePurgeJob;
use Whity\Core\Tenant\TenantContext;

/**
 * Jobs that were cut off (WHIT-2033) or failed on every try (WHIT-2143), for the operator:
 *
 *   GET    /api/platform/stopped-jobs              one line for each workspace and kind of job
 *   POST   /api/platform/stopped-jobs/{id}/run     run them again
 *   POST   /api/platform/stopped-jobs/{id}/leave   leave them
 *
 * Only a person with `settings:manage` in the system workspace: never an agent
 * and never an API key, because running one again can send or charge twice.
 */
final class StoppedJobsApiHandler
{
    private const GONE = 'This job isn\'t waiting any more. Somebody may have dealt with it already.';

    /** @param ?\Closure(): WorkspacePurge $purge says how far the deletion of closed workspaces got */
    public function __construct(
        private readonly StoppedJobs $stopped,
        private readonly RoleChecker $roles,
        private readonly ?\Closure $purge = null,
    ) {
    }

    public function list(Request $request): Response
    {
        $actor = $this->operator($request);
        if ($actor instanceof Response) {
            return $actor;
        }

        return Response::json(['data' => array_map(fn (array $job): array => [
            'id' => $job['id'],
            'workspace' => $job['workspace'],
            'times' => $job['times'],
            'started_at' => $job['started_at'] === null ? null : self::iso($job['started_at']),
            'failed' => $job['failed'],
            'can_run' => $job['can_run'],
        ] + $this->words($job['name']), $this->stopped->list())]);
    }

    /** @return array{label: array{en: string, ar: string}, done: array{en: string, ar: string}} */
    private function words(string $name): array
    {
        $words = StoppedJobWords::of($name);
        if ($name === WorkspacePurgeJob::NAME && $this->purge !== null) {
            try {
                $words['done'] = StoppedJobWords::deletions(($this->purge)()->soFar());
            } catch (\Throwable $e) {
                // The file storage may not answer: then the line says only that part may be gone.
                ScrubbedErrorLog::failure('[stopped-jobs] how far the deletion got', $e);
            }
        }

        return $words;
    }

    /** @param array<string, string> $params */
    public function run(Request $request, array $params): Response
    {
        $actor = $this->operator($request);
        if ($actor instanceof Response) {
            return $actor;
        }

        return $this->stopped->runAgain((int) $params['id'], $actor) ? Response::json(['data' => ['id' => (int) $params['id']]]) : Response::error(self::GONE, 409);
    }

    /** @param array<string, string> $params */
    public function leave(Request $request, array $params): Response
    {
        $actor = $this->operator($request);
        if ($actor instanceof Response) {
            return $actor;
        }

        return $this->stopped->leave((int) $params['id'], $actor) ? Response::json(['data' => ['id' => (int) $params['id']]]) : Response::error(self::GONE, 409);
    }

    /** @return int|Response the person, or the refusal */
    private function operator(Request $request): int|Response
    {
        $actor = $request->user;
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }
        $program = ActiveApiKey::current() !== null || \Whity\Mcp\Auth\McpCallerScope::active() !== null || $request->isAgent()
            || in_array($actor->type ?? null, ['mcp', ApiKeyGate::CLAIM_TYPE], true);
        if ($program || TenantContext::getTenantId() !== SettingsService::SYSTEM_TENANT_ID
            || !$this->roles->hasPermissionForProfile($profileId, CorePermissions::SETTINGS_MANAGE, SettingsService::SYSTEM_TENANT_ID)) {
            return Response::error('Only the person who runs this installation can see stopped jobs.', 403);
        }

        return $profileId;
    }

    private static function iso(string $at): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($at . ' UTC'));
    }
}
