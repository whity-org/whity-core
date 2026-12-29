<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Accounting\BranchedInvoices;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\Calibration;
use Whity\Core\Proposals\ProposalProjects;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\ProposalWork;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\TimeLog\TimeLogRejectedException;
use Whity\Http\JsonBody;

/**
 * The work after a customer accepts (WHIT-1484, WHIT-1486, design section 44
 * §8, §11): estimated against logged hours, the Taskaat project and its tasks,
 * the phases delivered and their invoices.
 *
 * Routes check `proposals:read` and `proposals:write`. Making tasks also needs
 * `tasks:write`, and the invoices show to who may read invoices.
 */
final class ProposalWorkApiHandler
{
    /** @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Calibration $calibration,
        private readonly ProposalWork $work,
        private readonly ProposalProjects $projects,
        private readonly \Closure $hasPermission,
        private readonly ?BranchedInvoices $invoices = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => $this->answer($tenantId, (int) $params['id'], $actor));
    }

    /** @param array<string, string> $params */
    public function finishItem(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $this->calibration->finish($tenantId, (int) $params['id'], (int) $params['itemId'], self::flag($request, 'finished'));

            return $this->answer($tenantId, (int) $params['id'], $actor);
        });
    }

    /** @param array<string, string> $params */
    public function deliver(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $this->work->deliver($tenantId, (int) $params['id'], (int) $params['phaseId'], self::flag($request, 'delivered'), $actor);

            return $this->answer($tenantId, (int) $params['id'], $actor);
        });
    }

    /** @param array<string, string> $params */
    public function makeTasks(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($params): Response {
            if (!$this->may($tenantId, $actor, CorePermissions::TASKS_WRITE)) {
                return Response::error('Making tasks needs access to tasks', 403, ['code' => 'needs_tasks']);
            }
            $state = $this->projects->make($tenantId, (int) $params['id']);
            if (!$state['connected']) {
                throw ProposalsRejectedException::conflict('Connect Taskaat first, on the Tasks page', 'not_connected');
            }

            return $this->answer($tenantId, (int) $params['id'], $actor);
        });
    }

    private function answer(int $tenantId, int $id, ?int $actor): Response
    {
        $hours = $this->calibration->project($tenantId, $id);
        $invoices = null;
        if ($this->may($tenantId, $actor, CorePermissions::INVOICES_READ)) {
            $invoices = [];
            $theirs = $actor === null ? '' : ($this->invoices?->readable($tenantId, $actor, 'n') ?? '');
            foreach ($this->db->all(
                "SELECT f.id AS phase_id, n.id, n.number, n.status, n.total_minor, n.paid_minor, n.currency, n.issue_date, n.external_ref
                   FROM prop_phase_quotes f JOIN acc_invoices n ON n.tenant_id = f.tenant_id AND n.quote_id = f.quote_id
                  WHERE f.tenant_id = :tenant_id AND f.proposal_id = :id AND n.kind = 'sale' AND n.status <> 'cancelled'{$theirs} ORDER BY f.position, n.id",
                [':tenant_id' => $tenantId, ':id' => $id]
            ) as $n) {
                $invoices[(int) $n['phase_id']][] = [
                    'id' => (int) $n['id'], 'number' => is_string($n['number']) ? $n['number'] : null, 'status' => (string) $n['status'], 'total_minor' => (int) $n['total_minor'],
                    'paid_minor' => (int) $n['paid_minor'], 'currency' => (string) $n['currency'], 'issue_date' => substr((string) $n['issue_date'], 0, 10),
                    'on_delivery' => str_ends_with((string) $n['external_ref'], ':delivery'),
                ];
            }
        }
        $phases = array_map(static fn (array $f): array => [
            'phase_id' => (int) $f['id'], 'delivered_at' => is_string($f['delivered_at']) ? $f['delivered_at'] : null,
            'delivered_by_name' => is_string($f['delivered_by_name']) ? $f['delivered_by_name'] : null, 'invoices' => $invoices === null ? null : ($invoices[(int) $f['id']] ?? []),
        ], $this->db->all(
            'SELECT f.id, f.delivered_at, w.display_name AS delivered_by_name FROM prop_phase_quotes f LEFT JOIN profiles w ON w.id = f.delivered_by_profile_id
              WHERE f.tenant_id = :tenant_id AND f.proposal_id = :id AND f.accepted_at IS NOT NULL ORDER BY f.position, f.id',
            [':tenant_id' => $tenantId, ':id' => $id]
        ));

        return Response::json(['data' => $hours + [
            'phases' => $phases, 'taskaat' => $this->projects->state($tenantId, $id) + ['may_make' => $this->may($tenantId, $actor, CorePermissions::TASKS_WRITE)],
        ]]);
    }

    private function may(int $tenantId, ?int $actor, string $permission): bool
    {
        return $actor !== null && ($this->hasPermission)($actor, $permission, $tenantId);
    }

    private static function flag(Request $request, string $field): bool
    {
        $value = JsonBody::parsed($request)[$field] ?? null;

        return is_bool($value) ? $value : throw ProposalsRejectedException::field($field, $field . ' is true or false');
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
            ScrubbedErrorLog::failure('[ProposalWorkApiHandler] failed', $e);

            return Response::error('Something went wrong with the proposal\'s work. Try again.', 500);
        }
    }
}
