<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Agent\AgentActionRepository;
use Whity\Core\Agent\AgentProposalEvents;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\HeldRun;
use Whity\Core\Agent\ProposalChecks;
use Whity\Core\Agent\ProposalKind;
use Whity\Core\Agent\ProposalList;
use Whity\Core\Agent\ProposalSubjects;
use Whity\Core\Agent\ProposalTier;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Audit\SecretFields;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Plugin\Tenant\ManifestImpact;
use Whity\Core\Plugin\Tenant\WorkspacePluginProposalDiffs;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\McpScope;
use Whity\Mcp\Auth\McpTokenService;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\Tools\Discovery\ApprovedResult;
use Whity\Mcp\Tools\ToolsCallHandler;

/**
 * The approvals inbox for agent proposals (WHIT-784; register 7.5a Proposal,
 * 7.5b Approvals inbox; docs/design/MCP-TOOL-SURFACE.md §5.11).
 *
 *   GET  /api/me/agent-proposals                 the caller's proposals (?status=waiting)
 *   POST /api/me/agent-proposals/{id}/identity-check  start "confirm it's you" for a Needs verifying one
 *   POST /api/me/agent-proposals/{id}/approve    run it, optionally with edited `arguments`
 *                                                (and the check's `code` when it is Needs verifying);
 *                                                for a list of calls, the `items` the person kept
 *   POST /api/me/agent-proposals/{id}/decline    don't
 *   POST /api/me/agent-proposals/{id}/take-back  stop an approval that still waits before it goes
 *   POST /api/me/agent-proposals/{id}/preview    show again what it would change, when that failed
 *   POST /api/me/agent-proposals/bulk-approve    several Ordinary (tier-1) ones together (AQ.1)
 *
 * ONLY THE GRANTING PERSON DECIDES (owner decision 10), because approving runs
 * the operation as their delegate. Every query is scoped to the caller's
 * tenant and to proposals made on their behalf; anyone else's id answers 404.
 *
 * These routes are deliberately NOT on the MCP surface: an agent must never be
 * able to approve its own proposal. They carry no route gate and are not in
 * CoreApiSchemas::AGENT_CALLABLE_UNGATED, so the deriver never offers them.
 *
 * Approving re-runs every check through {@see ToolsCallHandler::runApproved()}:
 * exposure, the credential's toolsets and grant as they were when it asked (a
 * grant turned Off since then still wins), and RBAC for the person now. The
 * decision is taken atomically first, so a double click runs the call once.
 */
final class AgentProposalsApiHandler
{
    /** Most proposals approved in one go (AQ.1). */
    public const BULK_LIMIT = 50;

    /** WHIT-1042: the longest reason a decline keeps. */
    public const DECLINE_REASON_MAX = 1000;

    /** WHIT-2154: a run of something that waited, without an outcome after this long, was cut off. */
    public const HELD_CUT_OFF_SECONDS = 600;

    /** WHIT-2154: something that waited and could not go for this long is not sent any more. */
    public const HELD_TOO_LATE_SECONDS = 43200;

    public function __construct(
        private readonly AgentProposalRepository $proposals,
        private readonly ToolsCallHandler $toolsCall,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?AgentAssignmentRepository $assignments = null,
        // WHIT-812: the action an approved proposal ran, for its undo.
        private readonly ?AgentActionRepository $actions = null,
        // WHIT-867: each tool's plain name, for the Arabic screens.
        private readonly ?\Closure $toolInfo = null,
        // AG.1: a Needs verifying (tier 3) proposal is a gated approval.
        private readonly ?GatedApproval $gate = null,
        // READINESS TM-7: a proposal from a plain key runs under the key as it
        // is now, so a key revoked or narrowed since it asked can't run it.
        private readonly ?McpTokenService $mcpTokens = null,
        // WHIT-1641: what each proposal acts on, in one line.
        private readonly ?ProposalSubjects $subjects = null,
        // WHIT-2154: its kind, its amount, and whether it can wait before it goes.
        private readonly ?ProposalChecks $checks = null,
        /** @var (\Closure(int, int, string): void)|null queues the run of an approval that waits: workspace, proposal, until when (UTC) */
        private readonly ?\Closure $queueHeld = null,
        /** @var (\Closure(int, int, array<string, mixed>): void)|null tells the person that what waited did not go: workspace, person, proposal */
        private readonly ?\Closure $tellNotSent = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;

        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
        $status = $query['status'] ?? $_GET['status'] ?? null;
        $status = is_string($status) && in_array($status, [
            AgentProposalRepository::WAITING, AgentProposalRepository::APPROVED, AgentProposalRepository::DECLINED,
            AgentProposalRepository::EXPIRED, AgentProposalRepository::UNDONE,
        ], true) ? $status : null;

        $principal = $query['principal'] ?? $_GET['principal'] ?? null;
        $rows      = $this->proposals->listFor($tenantId, $profileId, $status, principalId: is_string($principal) && $principal !== '' ? $principal : null);
        $principals = array_map(static fn (array $row): string => (string) $row['agent_principal_id'], $rows);
        $names      = $this->proposals->agentNames($tenantId, $principals);
        $actions    = $this->actions?->forProposals($tenantId, array_map(static fn (array $row): int => (int) $row['id'], $rows)) ?? [];
        $paused     = $this->assignments?->pausedPrincipals($principals, $tenantId) ?? [];

        $catalogue = $this->toolInfo !== null ? ($this->toolInfo)() : [];
        $subjects  = $this->subjects?->for($tenantId, $rows) ?? [];

        return Response::json(['data' => array_map(
            fn (array $row): array => self::present($row, $names, $actions[(int) $row['id']] ?? null, in_array((string) $row['agent_principal_id'], $paused, true), $subjects[(int) $row['id']] ?? null, $this->itemNames($tenantId, $row))
                + ['toolInfo' => $catalogue[$row['tool']] ?? null] + $this->checked($row),
            $rows,
        )], 200);
    }

    /** @param array<string, string> $params */
    public function approve(Request $request, array $params = []): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $id = (int) ($params['id'] ?? 0);

        $body      = json_decode($request->getBody(), true);
        $arguments = is_array($body) && array_key_exists('arguments', $body) ? $body['arguments'] : null;
        if ($arguments !== null && !is_array($arguments)) {
            return Response::error('arguments must be an object', 422);
        }

        // WHIT-1042: a destructive impact plan is approved only with the
        // person's tick naming what is lost.
        $acknowledged = is_array($body) && ($body['acknowledgedDestructive'] ?? false) === true;

        // AG.1: a Needs verifying proposal runs only after the person confirms
        // it's them, for this proposal, right now.
        $proposal = $this->proposals->find($id, $tenantId);
        if ($proposal === null || $proposal['on_behalf_of_profile_id'] !== $profileId) {
            return Response::error('Proposal not found', 404);
        }
        // Before the person is asked to prove who they are for nothing.
        $blocked = self::previewRefusal($proposal);
        if ($blocked !== null) {
            return $blocked;
        }
        $method = null;
        if (self::isGated($proposal)) {
            $method = GatedApprovalHttp::confirm($this->gate, $tenantId, $profileId, GatedApproval::AGENT_PROPOSAL, (string) $id, is_array($body) ? $body : []);
            if ($method instanceof Response) {
                return $method;
            }
        }

        // WHIT-1766: a list is approved by naming the items the person kept, so
        // a screen that doesn't show them can't approve what nobody read.
        $kept = null;
        if ($proposal['item_list'] !== null) {
            $kept = is_array($body) && is_array($body['items'] ?? null) ? array_values(array_unique(array_filter($body['items'], 'is_int'))) : [];
            if ($arguments !== null || $kept === [] || min($kept) < 1 || max($kept) > count($proposal['item_list']['items'])) {
                return Response::error('This is a list. Open it in Approvals on the web, choose what to keep, then approve.', 422, ['code' => 'choose_items']);
            }
        }

        // WHIT-2154: what leaves can wait half an hour, so the person can take
        // it back. Only for an app that shows that, so only when it asks.
        $wait = is_array($body) && ($body['hold'] ?? false) === true && $this->queueHeld !== null && $this->checks?->mayWait($proposal) === true;

        $outcome = $this->approveOne($tenantId, $profileId, $id, $arguments, $acknowledged, $method, $kept, $wait);
        if ($outcome instanceof Response) {
            return $outcome;
        }

        return Response::json(['data' => $outcome], 200);
    }

    /**
     * POST /api/me/agent-proposals/{id}/identity-check: what the person confirms
     * with before approving a Needs verifying proposal, and for an emailed code,
     * send it. Any other proposal needs no check (422).
     *
     * @param array<string, string> $params
     */
    public function identityCheck(Request $request, array $params = []): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $id = (int) ($params['id'] ?? 0);

        $proposal = $this->proposals->find($id, $tenantId);
        if ($proposal === null || $proposal['on_behalf_of_profile_id'] !== $profileId) {
            return Response::error('Proposal not found', 404);
        }
        if (!self::isGated($proposal)) {
            return Response::error('This proposal needs no check. Approve it as it is.', 422);
        }

        return GatedApprovalHttp::start($this->gate, $tenantId, $profileId, GatedApproval::AGENT_PROPOSAL, (string) $id);
    }

    /** @param array<string, mixed> $proposal */
    private static function isGated(array $proposal): bool
    {
        return ProposalTier::of($proposal['permissions'], $proposal['undo_window_seconds']) === ProposalTier::NEEDS_VERIFYING;
    }

    /**
     * POST /api/me/agent-proposals/bulk-approve `{ "ids": [..] }` (AQ.1).
     *
     * Approves several Ordinary (tier-1) proposals together, each exactly as a
     * single approval would: its own atomic decision, its own run, its own
     * audit entry and its own Undo. A proposal that is Check first or Needs
     * verifying is never approved here, whatever the screen sent; it is listed
     * under `refused` so it can be opened on its own. The ids are as sent, so
     * the result reads in the order the person ticked them.
     */
    public function bulkApprove(Request $request): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;

        $body = json_decode($request->getBody(), true);
        $ids  = is_array($body) && is_array($body['ids'] ?? null) ? $body['ids'] : null;
        if ($ids === null || $ids === []) {
            return Response::error('ids must be a list of proposal ids', 422);
        }
        $ids = array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric'))));
        if ($ids === [] || count($ids) > self::BULK_LIMIT) {
            return Response::error('Approve between 1 and ' . self::BULK_LIMIT . ' proposals at a time', 422);
        }

        $approved = [];
        $refused  = [];
        foreach ($ids as $id) {
            $proposal = $this->proposals->find($id, $tenantId);
            if ($proposal === null || $proposal['on_behalf_of_profile_id'] !== $profileId) {
                $refused[] = ['id' => $id, 'reason' => 'not_found'];
                continue;
            }
            if (ProposalTier::of($proposal['permissions'], $proposal['undo_window_seconds']) !== ProposalTier::ORDINARY) {
                $refused[] = ['id' => $id, 'reason' => 'open_on_its_own'];
                continue;
            }
            // WHIT-1766: a list is read item by item first.
            if ($proposal['item_list'] !== null) {
                $refused[] = ['id' => $id, 'reason' => 'open_on_its_own'];
                continue;
            }
            // WHIT-1042: an impact plan that failed its tests or deletes data
            // is decided on its own, with its tick.
            $blocked = self::previewRefusal($proposal) ?? self::impactPlanRefusal($proposal, false);
            // WHIT-2154: nor one whose amount is unlike the others.
            if ($blocked !== null || $this->checks?->unusual($proposal) === true) {
                $refused[] = ['id' => $id, 'reason' => 'open_on_its_own'];
                continue;
            }
            $outcome = $this->approveOne($tenantId, $profileId, $id, null);
            if ($outcome instanceof Response) {
                $refused[] = ['id' => $id, 'reason' => $outcome->getStatusCode() === 409 ? 'not_waiting' : 'not_found'];
                continue;
            }
            $approved[] = $outcome;
        }

        return Response::json(['data' => ['approved' => $approved, 'refused' => $refused]], 200);
    }

    /**
     * One approval: re-checks the grant, decides atomically, runs, records.
     *
     * @param array<string, mixed>|null $arguments edited arguments, or null to run as proposed
     * @param string|null $identityCheck how the person confirmed it's them, for a Needs verifying one
     * @param list<int>|null $kept for a list, the items to run, counted from 1
     * @param bool $wait it goes in half an hour, unless it is taken back (WHIT-2154)
     * @return array<string, mixed>|Response the presented proposal, or the refusal
     */
    private function approveOne(int $tenantId, int $profileId, int $id, ?array $arguments, bool $acknowledgedDestructive = false, ?string $identityCheck = null, ?array $kept = null, bool $wait = false): array|Response
    {
        $proposal = $this->proposals->find($id, $tenantId);
        if ($proposal === null || $proposal['on_behalf_of_profile_id'] !== $profileId) {
            return Response::error('Proposal not found', 404);
        }
        // WHIT-2092: never with the dots in place of what was removed.
        if ($proposal['emptied']) {
            return Response::error('Nothing ran. This request is finished and its hidden values were removed. Ask the app to send it again.', 409);
        }
        // Whatever the caller, a Needs verifying proposal never runs without
        // the person's fresh check (AG.1).
        if ($identityCheck === null && self::isGated($proposal)) {
            return Response::error('Confirm it is you first, then approve this on its own.', 403, ['reason' => GatedApprovalHttp::REASON_FAILED]);
        }
        $blocked = self::previewRefusal($proposal) ?? self::impactPlanRefusal($proposal, $acknowledgedDestructive);
        if ($blocked !== null) {
            return $blocked;
        }

        $scope = $this->scopeNow($tenantId, $profileId, $proposal);
        if ($scope instanceof Response) {
            return $scope;
        }

        // WHIT-2052: the person was shown a secret covered; left so, it is the one that was asked for.
        if ($arguments !== null) {
            $arguments = SecretFields::restore($arguments, $proposal['arguments'], $proposal['secret_fields'] ?? []);
            if ($arguments === null) {
                return Response::error('Nothing ran. We can\'t tell which hidden value the dots stand for. Undo your change to that list or field, or type the hidden value again.', 422, ['reason' => 'hidden_value_moved']);
            }
        }

        // WHIT-2154: a person is never the only check for arithmetic.
        $blocked = $this->mismatchRefusal($proposal, $arguments, $kept);
        if ($blocked !== null) {
            return $blocked;
        }

        $held = $wait ? [
            'until' => gmdate('Y-m-d H:i:s', time() + ProposalKind::HOLD_SECONDS),
            'with'  => array_filter(['arguments' => $arguments, 'kept' => $kept, 'identity_check' => $identityCheck], static fn (mixed $v): bool => $v !== null),
        ] : null;

        // Atomic: only the caller that moves it from waiting runs it.
        if (!$this->proposals->decide($id, $tenantId, $profileId, AgentProposalRepository::APPROVED, $held === null ? $arguments : null, held: $held)) {
            return Response::error('This proposal is no longer waiting', 409);
        }

        if ($held !== null) {
            try {
                ($this->queueHeld ?? throw new \LogicException('Nothing runs what waits.'))($tenantId, $id, $held['until']);
            } catch (\Throwable $e) {
                // Approved with nothing to run it would never go: back to the person.
                $this->proposals->takeBackHeld($id, $tenantId, $profileId);
                ScrubbedErrorLog::failure("[AgentProposals] proposal {$id} could not be queued", $e);

                return Response::error('Nothing was approved. It could not be put in line to go. Try again.', 503);
            }
            $this->audit?->record('agent.proposal.held', [
                'tenant_id'   => $tenantId,
                'target_type' => 'agent_proposal',
                'target_id'   => $id,
                'metadata'    => ['tool' => $proposal['tool'], 'edited' => $arguments !== null, 'runs_after' => $held['until']],
            ]);

            return $this->card($tenantId, $this->proposals->find($id, $tenantId) ?? $proposal);
        }

        $result = $this->runDecided($tenantId, $profileId, $proposal, $scope, $arguments, $identityCheck, $kept);
        $this->proposals->recordResult($id, $tenantId, $result);

        return $this->card($tenantId, $this->proposals->find($id, $tenantId) ?? $proposal);
    }

    /**
     * Run an approval whose wait is over (WHIT-2154), for {@see \Whity\Core\Agent\HeldProposalJob}.
     * The agent, its grant and the person's permissions are read as they are NOW,
     * exactly as for one that runs at once. It is claimed first, so it goes out once
     * at most; one that was cut off is never tried again, because it may have gone.
     *
     * @param string $until when it was to go, as it was queued: one taken back and approved again waits for its own time
     * @return string what became of it: `ran`, `not_sent`, `unknown`, `running` (somebody else has it) or `skipped`
     */
    public function runHeld(int $tenantId, int $id, string $until): string
    {
        $proposal = $this->proposals->find($id, $tenantId);
        if ($proposal === null || $proposal['status'] !== AgentProposalRepository::APPROVED || $proposal['run_after'] === null
            || strtotime($proposal['run_after'] . ' UTC') !== strtotime($until . ' UTC') || $proposal['result'] !== null) {
            return 'skipped';
        }
        $profileId = (int) $proposal['on_behalf_of_profile_id'];
        if ($proposal['run_started_at'] !== null) {
            if (strtotime($proposal['run_started_at'] . ' UTC') > time() - self::HELD_CUT_OFF_SECONDS) {
                return 'running';
            }
            $unknown = self::failed('It was cut off while it was being sent, so it may or may not have gone. Look before you send it again.');
            if ($this->proposals->endHeld($id, $tenantId, $unknown)) {
                $this->afterHeld($tenantId, $profileId, $proposal, $unknown);
            }

            return 'unknown';
        }
        $held = (array) ($proposal['held'] ?? []);
        if (!$this->proposals->startHeld($id, $tenantId)) {
            return 'skipped';
        }

        $arguments = is_array($held['arguments'] ?? null) ? $held['arguments'] : null;
        $kept      = is_array($held['kept'] ?? null) ? array_values(array_filter($held['kept'], 'is_int')) : null;
        // Nothing sent for so long, because the server was down: it may no longer be
        // wanted, and its hidden values may be gone. Never with dots in their place.
        $late      = $proposal['emptied'] || strtotime($until . ' UTC') < time() - self::HELD_TOO_LATE_SECONDS;
        $scope     = $late
            ? Response::error('Nothing was sent. It could not go at its time, and that was too long ago. Ask for it again.', 409)
            : $this->scopeNow($tenantId, $profileId, $proposal);
        $refusal   = $scope instanceof Response ? $scope : $this->mismatchRefusal($proposal, $arguments, $kept);
        if ($refusal !== null) {
            $said   = json_decode($refusal->getBody(), true);
            $result = self::failed(is_array($said) && is_string($said['error'] ?? null) ? $said['error'] : 'It was refused when it was about to go.');
        } else {
            /** @var list<string> $scope */
            $result = HeldRun::during(fn (): array|string|null => $this->runDecided(
                $tenantId,
                $profileId,
                $proposal,
                $scope,
                $arguments,
                is_string($held['identity_check'] ?? null) ? $held['identity_check'] : null,
                $kept,
            ));
        }
        $this->proposals->endHeld($id, $tenantId, $result, $arguments);
        $failed = is_array($result) && ($result['isError'] ?? false) === true;
        if ($failed) {
            $this->afterHeld($tenantId, $profileId, $proposal, $result, $refusal !== null);
        }

        return $failed ? 'not_sent' : 'ran';
    }

    /**
     * POST /api/me/agent-proposals/{id}/take-back: stop an approval that still
     * waits before it goes (WHIT-2154). It waits for the same person again.
     *
     * @param array<string, string> $params
     */
    public function takeBackHeld(Request $request, array $params = []): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $id = (int) ($params['id'] ?? 0);

        $proposal = $this->proposals->find($id, $tenantId);
        if ($proposal === null || $proposal['on_behalf_of_profile_id'] !== $profileId) {
            return Response::error('Proposal not found', 404);
        }
        if (!$this->proposals->takeBackHeld($id, $tenantId, $profileId)) {
            return Response::error('It is too late to take this back.', 409, ['code' => 'already_gone']);
        }
        $this->audit?->record('agent.proposal.taken_back', [
            'tenant_id'   => $tenantId,
            'target_type' => 'agent_proposal',
            'target_id'   => $id,
            'metadata'    => ['tool' => $proposal['tool']],
        ]);

        return Response::json(['data' => $this->card($tenantId, $this->proposals->find($id, $tenantId) ?? $proposal)], 200);
    }

    /**
     * What is left to do when something that waited did not go: say so, and
     * where nothing ran, announce and record the decision that never got to.
     *
     * @param array<string, mixed> $proposal
     * @param array<string, mixed> $result
     */
    private function afterHeld(int $tenantId, int $profileId, array $proposal, array $result, bool $record = true): void
    {
        if ($record) {
            $this->record($tenantId, $profileId, $proposal, $result, false, null, []);
        }
        try {
            $this->tellNotSent !== null && ($this->tellNotSent)($tenantId, $profileId, $proposal);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure("[AgentProposals] telling a person about proposal {$proposal['id']} failed", $e);
        }
    }

    /** @return array{content: list<array{type: string, text: string}>, isError: true} */
    private static function failed(string $words): array
    {
        return ['content' => [['type' => 'text', 'text' => $words]], 'isError' => true];
    }

    /**
     * What the agent may do for the person NOW, or why nothing can run.
     *
     * @param array<string, mixed> $proposal
     * @return list<string>|Response
     */
    private function scopeNow(int $tenantId, int $profileId, array $proposal): array|Response
    {
        // WHIT-816: a workspace agent's proposal runs under the person's
        // assignment as it is NOW (its toolsets and grant), not as it was when
        // the agent asked; a revoked assignment or an archived or paused agent
        // can't run. A paused agent's proposal keeps waiting: it can be declined
        // now, and approved once the agent is resumed, unless it expires first.
        $scope        = $proposal['scope'];
        $assignmentId = AgentAssignmentRepository::idFromPrincipal($proposal['agent_principal_id']);
        if ($assignmentId !== null) {
            $active = $this->assignments?->activeScope($assignmentId, $tenantId, $profileId);
            if ($active === null && $this->assignments?->isPaused($assignmentId, $tenantId) === true) {
                return Response::error('This agent is paused, so nothing can run. Resume the agent, then approve this.', 409);
            }
            if ($active === null) {
                return Response::error('This agent is no longer granted for you, so nothing can run', 409);
            }
            $scope = [
                ...array_values(array_filter(
                    $scope,
                    static fn (string $e): bool => !str_starts_with($e, AgentScopeGrant::PREFIX) && !str_starts_with($e, McpScope::TOOLSET_PREFIX),
                )),
                ...$active['entries'],
            ];
        } elseif ($this->mcpTokens !== null && !str_contains((string) $proposal['agent_principal_id'], ':')) {
            // READINESS TM-7: a key not bound to a workspace agent (its id is
            // the token's jti). Its grant and revocation are read NOW: the
            // scope copied when it asked would let a revoked key, or a grant
            // turned Off since, still run what it proposed. A Whity ID agent
            // (`oauth-agent:…`) carries its scope in its own short-lived token.
            $live = $this->mcpTokens->findActive((string) $proposal['agent_principal_id'], $profileId, $tenantId);
            if ($live === null) {
                return Response::error('This connection was disconnected or has expired, so nothing can run. Decline it, or connect again and ask again.', 409);
            }
            $scope = $live['scope'];
        }

        return $scope;
    }

    /**
     * Run what a person decided, and record it. The decision is taken already.
     *
     * @param array<string, mixed>      $proposal
     * @param list<string>              $scope
     * @param array<string, mixed>|null $arguments edited arguments, or null to run as proposed
     * @param list<int>|null            $kept      for a list, the items to run, counted from 1
     */
    private function runDecided(int $tenantId, int $profileId, array $proposal, array $scope, ?array $arguments, ?string $identityCheck, ?array $kept): mixed
    {
        $id = (int) $proposal['id'];
        $agent = new McpPrincipal(
            $profileId,
            $profileId,
            $tenantId,
            AgentScopeGrant::AGENT_KIND,
            $scope,
            $proposal['agent_principal_id'],
        );
        $listed = [];
        if ($proposal['item_list'] !== null) {
            [$result, $listed] = $this->runList($agent, $proposal, $kept ?? []);
        } else {
            try {
                $this->toolsCall->assertUnchanged($agent, $proposal['tool'], $proposal['arguments'], $proposal['item_version']);
                $result = $this->toolsCall->runApproved($agent, $proposal['tool'], $arguments ?? $proposal['arguments'], $id);
            } catch (McpException $e) {
                // A check that passed when the agent asked and fails now (the grant
                // was turned Off, a permission was removed): recorded as the run's
                // outcome, so the card can say what happened.
                $result = ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
            }
        }
        // The operation's own words may repeat a secret it was given.
        $given  = ['asked' => $proposal['arguments'], 'ran' => $arguments ?? []];
        $result = SecretFields::without($result, $given, $proposal['secret_fields'] ?? []);
        $this->record($tenantId, $profileId, $proposal, $result, $arguments !== null, $identityCheck, $listed);

        return $result;
    }

    /**
     * @param array<string, mixed> $proposal
     * @param array<string, mixed> $listed what the audit entry says about a list
     */
    private function record(int $tenantId, int $profileId, array $proposal, mixed $result, bool $edited, ?string $identityCheck, array $listed): void
    {
        $id     = (int) $proposal['id'];
        $failed = is_array($result) && ($result['isError'] ?? false) === true;
        $this->audit?->record('agent.proposal.approved', [
            'tenant_id'   => $tenantId,
            'target_type' => 'agent_proposal',
            'target_id'   => $id,
            'metadata'    => ['tool' => $proposal['tool'], 'edited' => $edited, 'failed' => $failed]
                + ($identityCheck !== null ? ['identity_check' => $identityCheck] : []) + $listed,
        ]);
        $this->proposals->events()?->decided($tenantId, $id, AgentProposalEvents::APPROVED, $profileId, $profileId, (string) $proposal['tool'], $failed);
    }

    /**
     * One proposal as its card, with everything the server says about it.
     *
     * @param array<string, mixed> $proposal
     * @return array<string, mixed>
     */
    private function card(int $tenantId, array $proposal): array
    {
        $id = (int) $proposal['id'];

        return self::present(
            $proposal,
            $this->proposals->agentNames($tenantId, [(string) $proposal['agent_principal_id']]),
            $this->actions?->forProposals($tenantId, [$id])[$id] ?? null,
            subject: $this->subjects?->one($tenantId, $proposal),
            itemNames: $this->itemNames($tenantId, $proposal),
        ) + $this->checked($proposal);
    }

    /**
     * @param array<string, mixed> $proposal
     * @return array<string, mixed>
     */
    private function checked(array $proposal): array
    {
        return $this->checks?->of($proposal) ?? [];
    }

    /**
     * Why nothing can be approved whose total isn't what its lines add up to, or null.
     *
     * @param array<string, mixed>      $proposal
     * @param array<string, mixed>|null $arguments edited arguments
     * @param list<int>|null            $kept      for a list, the items to run, counted from 1
     */
    private function mismatchRefusal(array $proposal, ?array $arguments, ?array $kept): ?Response
    {
        $calls = [$arguments ?? (array) $proposal['arguments']];
        if ($proposal['item_list'] !== null) {
            $calls = [];
            foreach ($proposal['item_list']['items'] as $i => $item) {
                if (in_array($i + 1, $kept ?? [], true)) {
                    $calls[] = (array) $item['arguments'];
                }
            }
        }
        $found = $this->checks?->mismatch((int) $proposal['tenant_id'], (string) $proposal['tool'], $calls);

        return $found === null ? null : Response::error(
            "The total is {$found['total']} but the lines add up to {$found['lines']}, so it can not be approved. Send it back to be corrected.",
            422,
            ['code' => 'total_mismatch'],
        );
    }

    /**
     * Run the items the person kept, one by one (WHIT-1766), each as a single
     * approval would: today's permissions, its own audit entry and its own Undo.
     * One that fails doesn't stop the next; five in a row do. Each is saved as
     * started before it runs, together with what became of the one before, so an
     * item the run was cut short in is never taken for one that did not begin.
     *
     * @param array<string, mixed> $proposal
     * @param list<int>            $kept
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} the result, and what the audit entry says
     */
    private function runList(McpPrincipal $agent, array $proposal, array $kept): array
    {
        $list  = $proposal['item_list'];
        $names = $this->itemNames((int) $proposal['tenant_id'], $proposal);
        $save  = function () use (&$list, $proposal): void {
            $this->proposals->saveItems((int) $proposal['id'], (int) $proposal['tenant_id'], $list);
        };
        foreach ($list['items'] as $i => $item) {
            if (!in_array($i + 1, $kept, true)) {
                $list['items'][$i]['status'] = ProposalList::LEFT_OUT;
            }
        }
        $save();

        // The person may close the page: what they approved still finishes.
        ignore_user_abort(true);
        $failures = 0;
        foreach ($list['items'] as $i => $item) {
            if ($item['status'] === ProposalList::LEFT_OUT) {
                continue;
            }
            if ($failures >= ProposalList::STOP_AFTER) {
                $list['items'][$i]['status'] = ProposalList::NOT_RUN;
                continue;
            }
            $name = $names[$i + 1] ?? $item['name'] ?? null;
            $list['items'][$i] = ['status' => ProposalList::STARTED, 'startedAt' => time()] + $item;
            $save();
            try {
                $this->toolsCall->assertUnchanged($agent, $proposal['tool'], $item['arguments'], $item['version'] ?? null);
                $result = $this->toolsCall->runApproved($agent, $proposal['tool'], $item['arguments'], (int) $proposal['id'], ' · ' . ($name ?? '#' . ($i + 1)));
                $status = is_array($result) && ($result['isError'] ?? false) === true ? ProposalList::REFUSED : ProposalList::DONE;
            } catch (McpException $e) {
                $result = ['content' => [['type' => 'text', 'text' => $e->getMessage()]]];
                $status = $e->errorCode === ErrorCode::INTERNAL_ERROR ? ProposalList::FAILED : ProposalList::REFUSED;
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure("[AgentProposals] item of proposal {$proposal['id']}", $e);
                $result = null;
                $status = ProposalList::FAILED;
            }
            $failures = $status === ProposalList::DONE ? 0 : $failures + 1;
            $list['items'][$i]['status']  = $status;
            $list['items'][$i]['message'] = ProposalList::message(SecretFields::without($result, (array) $item['arguments'], $proposal['secret_fields'] ?? []));
            // The message is cut to a length, so the record's number is taken from the whole answer.
            $list['items'][$i]['record']  = $status === ProposalList::DONE ? ApprovedResult::recordOf($result) : null;
            unset($list['items'][$i]['startedAt']);
        }
        $save();

        $counts  = array_count_values(array_column($list['items'], 'status'));
        $done    = $counts[ProposalList::DONE] ?? 0;
        $leftOut = $counts[ProposalList::LEFT_OUT] ?? 0;
        $notDone = count($list['items']) - $done - $leftOut;
        $which   = static function (callable $wanted) use ($list, $names): array {
            $out = [];
            foreach ($list['items'] as $i => $item) {
                if ($wanted($item['status'])) {
                    $out[] = ['item' => $i + 1, 'name' => $names[$i + 1] ?? $item['name'] ?? null, 'outcome' => $item['status']];
                }
            }

            return $out;
        };

        return [
            ['content' => [['type' => 'text', 'text' => "{$done} done, {$notDone} not done, {$leftOut} left out."]], 'isError' => $done === 0],
            [
                'items'    => count($list['items']),
                'done'     => $done,
                'not_done' => $which(static fn (string $s): bool => !in_array($s, [ProposalList::DONE, ProposalList::LEFT_OUT], true)),
                'left_out' => $which(static fn (string $s): bool => $s === ProposalList::LEFT_OUT),
            ],
        ];
    }

    /**
     * What each item of a list acts on, by position, where core can say.
     *
     * @param array<string, mixed> $proposal
     * @return array<int, string>
     */
    private function itemNames(int $tenantId, array $proposal): array
    {
        if ($this->subjects === null || $proposal['item_list'] === null) {
            return [];
        }
        $calls = [];
        foreach ($proposal['item_list']['items'] as $i => $item) {
            $calls[] = ['id' => $i + 1, 'tool' => $proposal['tool'], 'arguments' => $item['arguments']];
        }

        return $this->subjects->for($tenantId, $calls);
    }

    /** @param array<string, string> $params */
    public function decline(Request $request, array $params = []): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $id = (int) ($params['id'] ?? 0);

        // WHIT-1042: why, for the agent to read back ("Ask Whity Builder to
        // fix it" names the failing tests). Optional; cut to 1000 characters.
        $body   = json_decode($request->getBody(), true);
        $reason = is_array($body) && is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
        $reason = $reason === '' ? null : mb_substr($reason, 0, self::DECLINE_REASON_MAX);

        $proposal = $this->proposals->find($id, $tenantId);
        if ($proposal === null || $proposal['on_behalf_of_profile_id'] !== $profileId) {
            return Response::error('Proposal not found', 404);
        }
        if (!$this->proposals->decide($id, $tenantId, $profileId, AgentProposalRepository::DECLINED, null, $reason)) {
            return Response::error('This proposal is no longer waiting', 409);
        }
        $this->audit?->record('agent.proposal.declined', [
            'tenant_id'   => $tenantId,
            'target_type' => 'agent_proposal',
            'target_id'   => $id,
            'metadata'    => ['tool' => $proposal['tool'], 'with_reason' => $reason !== null],
        ]);
        $this->proposals->events()?->decided($tenantId, $id, AgentProposalEvents::DECLINED, $profileId, $profileId, (string) $proposal['tool']);

        $fresh = $this->proposals->find($id, $tenantId);
        return Response::json(['data' => $fresh !== null ? $this->card($tenantId, $fresh) : null], 200);
    }

    /**
     * Try again to show what a waiting proposal would change (WHIT-1641), when
     * its preview failed. Runs the preview only, never the call.
     *
     * @param array<string, string> $params
     */
    public function previewAgain(Request $request, array $params = []): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $id = (int) ($params['id'] ?? 0);

        $proposal = $this->proposals->find($id, $tenantId);
        if ($proposal === null || $proposal['on_behalf_of_profile_id'] !== $profileId) {
            return Response::error('Proposal not found', 404);
        }
        if ($proposal['status'] !== AgentProposalRepository::WAITING) {
            return Response::error('This proposal is no longer waiting', 409);
        }
        if ($proposal['preview_failed']) {
            $agent = new McpPrincipal($profileId, $profileId, $tenantId, AgentScopeGrant::AGENT_KIND, $proposal['scope'], $proposal['agent_principal_id']);
            $list  = $proposal['item_list'];
            $diff  = null;
            if ($list === null) {
                $diff = $this->toolsCall->previewAgain($agent, $proposal['tool'], $proposal['arguments'], $proposal['permissions']);
            }
            $shown = $diff !== null;
            foreach ($list['items'] ?? [] as $i => $item) {
                if (($item['previewFailed'] ?? false) !== true) {
                    continue;
                }
                $of = $this->toolsCall->previewAgain($agent, $proposal['tool'], (array) $item['arguments'], $proposal['permissions']);
                if ($of === null) {
                    // One that fails is enough to stop the answer: no waiting for the rest.
                    break;
                }
                unset($list['items'][$i]['previewFailed']);
                $list['items'][$i]['diff'] = $of;
                $list['items'][$i]['name'] ??= ProposalList::nameFrom($of);
                $shown = true;
            }
            if ($shown && !$this->proposals->savePreview($id, $tenantId, $profileId, $diff, $list)) {
                return Response::error('This proposal is no longer waiting', 409);
            }
        }

        $fresh = $this->proposals->find($id, $tenantId) ?? $proposal;

        return Response::json(['data' => $this->card($tenantId, $fresh)], 200);
    }

    /**
     * Undo a decline just made (WHIT-1816): the proposal waits for the same
     * person again. Nothing ran when it was declined, and nothing runs now.
     *
     * @param array<string, string> $params
     */
    public function takeBack(Request $request, array $params = []): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $id = (int) ($params['id'] ?? 0);

        $proposal = $this->proposals->find($id, $tenantId);
        if ($proposal === null || $proposal['on_behalf_of_profile_id'] !== $profileId) {
            return Response::error('Proposal not found', 404);
        }
        if (!$this->proposals->takeBackDecline($id, $tenantId, $profileId)) {
            return Response::error('This decline can no longer be undone', 409);
        }
        $this->audit?->record('agent.proposal.decline_undone', [
            'tenant_id'   => $tenantId,
            'target_type' => 'agent_proposal',
            'target_id'   => $id,
            'metadata'    => ['tool' => $proposal['tool']],
        ]);

        $fresh = $this->proposals->find($id, $tenantId);
        return Response::json(['data' => $fresh !== null ? $this->card($tenantId, $fresh) : null], 200);
    }

    /**
     * Nobody approves what could not be shown to them (WHIT-1641).
     *
     * @param array<string, mixed> $proposal
     */
    private static function previewRefusal(array $proposal): ?Response
    {
        return ($proposal['preview_failed'] ?? false) === true
            ? Response::error('What this changes could not be shown, so it can not be approved. Try again to see it, or decline it.', 409, ['code' => 'preview_failed'])
            : null;
    }

    /**
     * Why an impact plan can't be approved as it stands (WHIT-1042,
     * TplImpactPlan), or null. A Whity Builder publish or rollback whose tests
     * failed is refused: the person asks the builder to fix it instead. One
     * that stops serving existing data needs the person's tick naming what is
     * lost. Proposals without an impact plan are untouched.
     *
     * @param array<string, mixed> $proposal
     */
    public static function impactPlanRefusal(array $proposal, bool $acknowledgedDestructive): ?Response
    {
        $plan = WorkspacePluginProposalDiffs::planOf($proposal['tool'] ?? null, $proposal['diff'] ?? null);
        if ($plan === null) {
            return null;
        }
        if (($plan['tests']['failed'] ?? 0) > 0) {
            return Response::error('Its tests failed, so it can not be approved. Decline it, or ask the agent to fix it.', 422, ['code' => 'tests_failed']);
        }
        if ($plan['level'] === ManifestImpact::DESTRUCTIVE && !$acknowledgedDestructive) {
            return Response::error('This stops showing data people entered. Tick that you understand, then approve.', 422, ['code' => 'acknowledge_destructive']);
        }
        return null;
    }

    /** Whether a call shows an impact plan, which is read and decided on its own. */
    public static function hasImpactPlan(string $tool, mixed $diff): bool
    {
        return WorkspacePluginProposalDiffs::planOf($tool, $diff) !== null;
    }

    /** @return array{0: int, 1: int}|Response */
    private function caller(Request $request): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor    = $request->user;
        $profile  = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $profile === null) {
            return Response::error('Unauthenticated', 401);
        }
        return [$tenantId, $profile];
    }

    /**
     * What the inbox card shows. The agent's credential id and its full scope
     * stay server-side; the card needs what will happen, not how the token
     * is built.
     *
     * The agent goes by a name ("Billing assistant"), never by its id
     * (15-agents.md, Words).
     *
     * @param array<string, mixed>                                $proposal
     * @param array<string, array{name: string, nameAr: ?string}> $agentNames by principal id
     * @param array<string, mixed>|null                           $action     the action it ran, when it has run (WHIT-812)
     * @param string|null                                         $subject    what it acts on, in one line (WHIT-1641)
     * @param array<int, string>                                  $itemNames  what each item of a list acts on (WHIT-1766)
     * @return array<string, mixed>
     */
    public static function present(array $proposal, array $agentNames = [], ?array $action = null, bool $agentPaused = false, ?string $subject = null, array $itemNames = []): array
    {
        // An app that signed in has no credential to be named by; its list says which app it was.
        $app = $proposal['item_list']['appName'] ?? null;

        return [
            'id'                => $proposal['id'],
            'agent'             => $agentNames[(string) $proposal['agent_principal_id']] ?? ['name' => is_string($app) && $app !== '' ? $app : null, 'nameAr' => null],
            // WHIT-867: it can't run until the agent is resumed.
            'agentPaused'       => $agentPaused,
            'status'            => $proposal['status'],
            'tool'              => $proposal['tool'],
            // AQ.1: 1 Ordinary, 2 Check first, 3 Needs verifying. Only 1 may be approved together.
            'tier'              => ProposalTier::of($proposal['permissions'], $proposal['undo_window_seconds']),
            'summary'           => $proposal['summary'],
            // WHIT-1641: what it acts on, such as "INV-2026-0002 · $522.00 ·
            // Example Bakery"; null when core can't say. No words, so the same
            // in both languages.
            'subject'           => $subject,
            'arguments'         => SecretFields::cover($proposal['arguments'], $proposal['secret_fields'] ?? []) ?: new \stdClass(),
            'diff'              => SecretFields::coverRows($proposal['diff'], $proposal['secret_fields'] ?? []),
            // WHIT-1641: it could not be shown, so it can be declined or tried again, not approved.
            'previewFailed'     => ($proposal['preview_failed'] ?? false) === true,
            'permissions'       => $proposal['permissions'],
            'undoWindowSeconds' => $proposal['undo_window_seconds'],
            'result'            => $proposal['result'],
            'decidedAt'         => $proposal['decided_at'],
            'expiresAt'         => $proposal['expires_at'],
            // WHIT-2154: approved, and goes then (UTC) unless it is taken back; null once it has begun, or when it ran at once.
            'goesAt'            => ($proposal['run_after'] ?? null) !== null && ($proposal['run_started_at'] ?? null) === null ? $proposal['run_after'] : null,
            'createdAt'         => $proposal['created_at'],
            // WHIT-1042: why the person declined, when they said.
            'declineReason'     => $proposal['decline_reason'] ?? null,
            // WHIT-812: once approved and run, what can be undone and until when.
            // A list has one per item, in the activity, so none here.
            'action'            => $action !== null && ($proposal['item_list'] ?? null) === null ? AgentActionsApiHandler::present($action, $agentNames) : null,
            // WHIT-1766: the calls of a list, each with what became of it; null for one call.
            'items'             => ProposalList::present($proposal, $itemNames),
        ];
    }
}
