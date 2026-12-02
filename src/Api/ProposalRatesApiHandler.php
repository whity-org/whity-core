<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\Calibration;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\Rates;
use Whity\Core\Proposals\RateWorking;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\TimeLog\TimeLogRejectedException;
use Whity\Http\JsonBody;

/**
 * Working out the hourly rate, and default hours that learn from finished
 * projects (WHIT-1484, design section 44 §7, §8).
 *
 * Routes check `proposals:rates` for deciding and `proposals:read` for the
 * hours. A rate's working shows salary totals, so it also needs
 * `accounting:read`, checked here. An agent's change is a suggestion its
 * person accepts (no write declares an undo).
 */
final class ProposalRatesApiHandler
{
    /** @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace */
    public function __construct(
        private readonly Rates $rates,
        private readonly RateWorking $working,
        private readonly Calibration $calibration,
        private readonly \Closure $hasPermission,
    ) {
    }

    /** @param array<string, string> $params */
    public function working(Request $request, array $params): Response
    {
        return $this->books($request, function (int $tenantId) use ($request, $params): Response {
            $q = self::query($request);
            $estimate = array_filter(array_intersect_key($q, ['people' => 1, 'hours_a_week' => 1, 'weeks' => 1, 'billable_share_bp' => 1]), static fn (string $v): bool => $v !== '');

            return Response::json(['data' => $this->working->work($tenantId, (int) $params['id'], [
                'from' => $q['from'] ?? null, 'to' => $q['to'] ?? null,
                'estimate' => $estimate === [] ? null : array_map(static fn (string $v): int|string => ctype_digit($v) && strlen($v) < 10 ? (int) $v : $v, $estimate),
            ])]);
        });
    }

    /** @param array<string, string> $params */
    public function saveSetup(Request $request, array $params): Response
    {
        return $this->books($request, function (int $tenantId) use ($request, $params): Response {
            $setup = $this->working->saveSetup($tenantId, (int) $params['id'], JsonBody::parsed($request));

            return Response::json(['data' => ['margin_bp' => $setup['margin_bp'], 'step_minor' => $setup['step_minor'], 'accounts' => (object) $setup['accounts']]]);
        });
    }

    /** @param array<string, string> $params */
    public function approveWorking(Request $request, array $params): Response
    {
        return $this->books($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $work = $this->working->work($tenantId, (int) $params['id'], $body);
            if ($work['rate_minor'] === null) {
                throw ProposalsRejectedException::conflict('The rate can\'t be worked out yet. Look at what is missing.', 'not_worked_out');
            }
            if (($body['rate_minor'] ?? null) !== $work['rate_minor']) {
                throw ProposalsRejectedException::conflict('The costs or the hours changed since you looked. Look at the rate again.', 'changed');
            }

            return Response::json(['data' => $this->rates->approve($tenantId, (int) $params['id'], $body, $actor, $work)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function rateWorking(Request $request, array $params): Response
    {
        return $this->books($request, fn (int $tenantId): Response => Response::json(['data' => $this->rates->working($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function approveProposed(Request $request, array $params): Response
    {
        return $this->books($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->rates->approveProposed($tenantId, (int) $params['id'], $actor)]));
    }

    /** @param array<string, string> $params */
    public function dismissProposed(Request $request, array $params): Response
    {
        return $this->books($request, function (int $tenantId, ?int $actor) use ($params): Response {
            $this->rates->dismiss($tenantId, (int) $params['id'], $actor);

            return Response::json(['data' => ['dismissed' => true]]);
        });
    }

    public function calibration(Request $request): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): Response {
            $catalog = self::query($request)['catalog_id'] ?? '';

            return Response::json(['data' => $this->calibration->options($tenantId, ctype_digit($catalog) ? (int) $catalog : null)]);
        });
    }

    /** @param array<string, string> $params */
    public function acceptHours(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $minutes = JsonBody::parsed($request)['minutes'] ?? null;
            if (!is_int($minutes)) {
                throw ProposalsRejectedException::field('minutes', 'minutes is the suggested time you looked at');
            }

            return Response::json(['data' => $this->calibration->accept($tenantId, (int) $params['id'], $minutes, $actor)]);
        });
    }

    /** @param array<string, string> $params */
    public function dismissHours(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($params): Response {
            $this->calibration->dismiss($tenantId, (int) $params['id'], $actor);

            return Response::json(['data' => ['dismissed' => true]]);
        });
    }

    /** @param array<string, string> $params */
    public function project(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->calibration->project($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function finishItem(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($request, $params): Response {
            $finished = JsonBody::parsed($request)['finished'] ?? null;
            if (!is_bool($finished)) {
                throw ProposalsRejectedException::field('finished', 'finished is true or false');
            }

            return Response::json(['data' => $this->calibration->finish($tenantId, (int) $params['id'], (int) $params['itemId'], $finished)]);
        });
    }

    /**
     * For what shows or is made from the books' salary totals.
     *
     * @param callable(int, ?int): Response $work
     */
    private function books(Request $request, callable $work): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => $actor !== null && ($this->hasPermission)($actor, CorePermissions::ACCOUNTING_READ, $tenantId)
            ? $work($tenantId, $actor)
            : Response::error('Seeing how the rate is made needs access to the books', 403, ['code' => 'needs_books']));
    }

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for proposals', 403);
            }
            $user = $request->user;

            return $work($tenantId, is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null);
        } catch (ProposalsRejectedException | TimeLogRejectedException | AccountingRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[ProposalRatesApiHandler] failed', $e);

            return Response::error('Something went wrong with the rate. Try again.', 500);
        }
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
