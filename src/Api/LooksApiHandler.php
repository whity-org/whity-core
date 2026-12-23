<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLogger;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Look\LookComparisons;
use Whity\Core\Look\LookForPerson;
use Whity\Core\Look\LookRefused;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;

/**
 * Comparing two looks (WHIT-1819, design section 55).
 *
 * `/api/v1/me/look`: the signed-in person tries the other look, or goes back.
 * `/api/v1/look-comparisons`: the operator's, from the system workspace only.
 */
final class LooksApiHandler
{
    public function __construct(
        private readonly LookForPerson $person,
        private readonly LookComparisons $comparisons,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function change(Request $request, array $params = []): Response
    {
        return $this->run($request, function (int $tenantId, ?int $me) use ($request): Response {
            $to = self::body($request)['to'] ?? null;
            if ($me === null) {
                throw new LookRefused('There is no other look to try.', 404);
            }

            return Response::json(['data' => $this->person->change($tenantId, $me, is_string($to) ? $to : '')]);
        });
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        return $this->operator($request, fn (): Response => Response::json(['data' => $this->comparisons->list()]));
    }

    /** @param array<string, string> $params */
    public function preview(Request $request, array $params = []): Response
    {
        return $this->operator($request, fn (): Response => Response::json(['data' => $this->comparisons->preview(self::body($request))]));
    }

    /** @param array<string, string> $params */
    public function start(Request $request, array $params = []): Response
    {
        return $this->operator($request, function (?int $me) use ($request): Response {
            $comparison = $this->comparisons->start(self::body($request), $me);
            $this->record('look_comparison.started', $me, $comparison);

            return Response::json(['data' => $comparison], 201);
        });
    }

    /** @param array<string, string> $params */
    public function stop(Request $request, array $params): Response
    {
        return $this->operator($request, function (?int $me) use ($params): Response {
            $comparison = $this->comparisons->stop((int) $params['id']);
            $this->record('look_comparison.stopped', $me, $comparison);

            return Response::json(['data' => $comparison]);
        });
    }

    /** @param array<string, string> $params */
    public function choose(Request $request, array $params): Response
    {
        return $this->operator($request, function (?int $me) use ($request, $params): Response {
            $skin = self::body($request)['skin'] ?? null;
            $comparison = $this->comparisons->choose((int) $params['id'], is_string($skin) ? $skin : '');
            $this->record('look_comparison.chosen', $me, $comparison);

            return Response::json(['data' => $comparison]);
        });
    }

    /** @param array<string, mixed> $comparison */
    private function record(string $action, ?int $me, array $comparison): void
    {
        $this->audit?->record($action, [
            'tenant_id' => SettingsService::SYSTEM_TENANT_ID, 'actor_user_id' => $me, 'target_type' => 'look_comparison', 'target_id' => $comparison['id'],
            'metadata' => array_intersect_key($comparison, array_flip(['tenant_ids', 'starts_on', 'ends_on', 'chosen_skin'])) + ['looks' => array_column($comparison['looks'], 'share', 'skin')],
        ]);
    }

    /** @return array<array-key, mixed> */
    private static function body(Request $request): array
    {
        $body = json_decode($request->getBody() !== '' ? $request->getBody() : '{}', true);
        if (!is_array($body)) {
            throw new LookRefused('Send a JSON object.', 400);
        }

        return $body;
    }

    /** @param callable(?int): Response $work */
    private function operator(Request $request, callable $work): Response
    {
        return $this->run($request, static function (int $tenantId, ?int $me) use ($work): Response {
            if ($tenantId !== SettingsService::SYSTEM_TENANT_ID) {
                throw new LookRefused('Only the operator of this installation can compare looks.', 403);
            }

            return $work($me);
        });
    }

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null) {
                return Response::error('Choose a workspace first.', 403);
            }
            $user = $request->user;

            return $work($tenantId, is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null);
        } catch (LookRefused $e) {
            return Response::error($e->clientMessage, $e->status, $e->fields === [] ? [] : ['fields' => $e->fields]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[LooksApiHandler]', $e);

            return Response::error('Something went wrong with the looks. Try again.', 500);
        }
    }
}
