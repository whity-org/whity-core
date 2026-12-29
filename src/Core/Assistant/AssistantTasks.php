<?php

declare(strict_types=1);

namespace Whity\Core\Assistant;

use Closure;
use PDO;
use Throwable;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Agent\AgentDefinition;
use Whity\Core\Agent\AgentPresetRegistry;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentRepository;
use Whity\Core\RBAC\CorePermissions;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\McpScope;

/**
 * Work a person hands to their assistant in the Whity app (WHIT-1633).
 *
 * THE ASSISTANT IS A WORKSPACE AGENT. Its definition comes from the
 * `core.whity-assistant` preset, and each person who uses it has an
 * assignment with their own grant, exactly like any agent they connect from
 * an AI app. Each hand-off is a list of operation calls made as that agent
 * through {@see \Whity\Mcp\Tools\ToolsCallHandler::callAsAgent()}, so nothing
 * new decides what may run:
 *
 *  - Off refuses the call;
 *  - Ask first leaves a proposal in the person's Approvals (web and app);
 *  - Allowed runs it, with undo where the operation has one;
 *  - RBAC still applies: the agent never does more than its person may.
 *
 * This class only keeps one hand-off's calls together, in `assistant_tasks`,
 * and reads back where each stands from the proposals.
 */
final class AssistantTasks
{
    public const PRESET = 'core.whity-assistant';

    /** M1's one hand-off: email each overdue invoice to its customer again. */
    public const RESEND_OVERDUE = 'invoices.resend_overdue';

    public const KINDS = [self::RESEND_OVERDUE];

    /** What the person needs for each kind: what it reads, and what it does. */
    private const NEEDS = [
        self::RESEND_OVERDUE => [CorePermissions::INVOICES_READ, CorePermissions::INVOICES_WRITE],
    ];

    /** At most this many calls per hand-off. */
    private const MAX_STEPS = 50;

    /**
     * @param Closure(int, int, string): bool                       $may        tenant, profile, permission
     * @param Closure(McpPrincipal, string, array<string, mixed>): mixed $call  ToolsCallHandler::callAsAgent
     * @param Closure(string, string): ?string                      $toolName   method, path => tool name
     * @param Closure(int, int): list<array<string, mixed>>          $overdue    tenant, profile => the overdue sale invoices they may send
     * @param Closure(int, int): ?string                            $address    tenant, invoice => customer email
     * @param Closure(int): string                                  $language   tenant => 'en' | 'ar'
     */
    public function __construct(
        private readonly PDO $db,
        private readonly AgentRepository $agents,
        private readonly AgentAssignmentRepository $assignments,
        private readonly AgentPresetRegistry $presets,
        private readonly AgentProposalRepository $proposals,
        private readonly Closure $may,
        private readonly Closure $call,
        private readonly Closure $toolName,
        private readonly Closure $overdue,
        private readonly Closure $address,
        private readonly Closure $language,
    ) {
    }

    /**
     * Hand `$kind` over and run it now. Answers the task as {@see present()}.
     *
     * @return array<string, mixed>
     * @throws AssistantRefusedException when it can't start (unknown kind, not theirs to do, no assistant)
     */
    public function start(int $tenantId, int $profileId, string $kind): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new AssistantRefusedException('Whity can\'t do that yet.', 422);
        }
        foreach (self::NEEDS[$kind] as $permission) {
            if (!($this->may)($tenantId, $profileId, $permission)) {
                throw new AssistantRefusedException('You don\'t have permission to do this in this workspace.', 403);
            }
        }
        $agent = $this->principal($tenantId, $profileId);

        $id = $this->insert($tenantId, $profileId, $agent->agentPrincipalId(), $kind);
        try {
            [$steps, $message] = $this->resendOverdue($tenantId, $agent);
        } catch (Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure("[AssistantTasks] {$kind} failed (tenant {$tenantId})", $e);
            [$steps, $message] = [[], 'Whity couldn\'t finish this.'];
        }
        $this->save($id, $tenantId, $steps, self::statusOf($steps, $message), $message);

        return $this->find($id, $tenantId, $profileId) ?? [];
    }

    /** @return list<array<string, mixed>> the person's hand-offs, newest first */
    public function list(int $tenantId, int $profileId, int $limit = 20): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM assistant_tasks WHERE tenant_id = :tenant_id AND profile_id = :profile
              ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(100, $limit))
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile' => $profileId]);

        return array_values(array_map(fn (array $row): array => $this->present($this->refresh($row)), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, int $tenantId, int $profileId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM assistant_tasks WHERE id = :id AND tenant_id = :tenant_id AND profile_id = :profile');
        $stmt->execute([':id' => $id, ':tenant_id' => $tenantId, ':profile' => $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->present($this->refresh($row)) : null;
    }

    // ── the assistant agent ─────────────────────────────────────────────

    /**
     * The person's assistant, as an agent principal built from their
     * assignment as it is now. Adds the workspace's assistant from the preset
     * the first time someone who may manage agents uses it, and assigns it to
     * the person on their first hand-off, with the grant they would start with
     * under My agents. Someone who stopped using it turns it on again there.
     *
     * @throws AssistantRefusedException
     */
    private function principal(int $tenantId, int $profileId): McpPrincipal
    {
        if (!$this->assignments->areFor($profileId, $tenantId)) {
            throw new AssistantRefusedException('Whity\'s assistant isn\'t available to you in this workspace.', 409);
        }
        $agent = $this->workspaceAssistant($tenantId);
        if ($agent === null) {
            if (!($this->may)($tenantId, $profileId, CorePermissions::AGENTS_MANAGE)) {
                throw new AssistantRefusedException('Whity\'s assistant isn\'t on in this workspace yet. Ask someone who manages agents to turn it on.', 409);
            }
            $agent = $this->addAssistant($tenantId, $profileId);
        }

        $assignment = $this->assignments->findFor((int) $agent['id'], $profileId, $tenantId);
        if ($assignment !== null && $assignment['revoked_at'] !== null) {
            throw new AssistantRefusedException('You stopped using Whity\'s assistant. Turn it on again in My agents first.', 409);
        }
        if ($assignment === null) {
            $this->assignments->assign((int) $agent['id'], $profileId, $tenantId, AgentDefinition::startingGrant(
                $agent['grant'],
                fn (string $permission): bool => ($this->may)($tenantId, $profileId, $permission),
            ));
        }
        $active = $this->assignments->activeScopeBySlug((string) $agent['slug'], $tenantId, $profileId);
        if ($active === null) {
            throw new AssistantRefusedException('Whity\'s assistant is paused in this workspace.', 409);
        }

        return new McpPrincipal(
            profileId: $profileId,
            userId: $profileId,
            tenantId: $tenantId,
            principalKind: AgentScopeGrant::AGENT_KIND,
            scope: [McpScope::TOOLS_CALL, ...$active['entries']],
            jti: (string) $active['principalId'],
            agentId: (string) $active['principalId'],
            agentSlug: (string) $active['slug'],
            agentName: (string) $active['name'],
        );
    }

    /** @return array<string, mixed>|null the active agent made from the preset */
    private function workspaceAssistant(int $tenantId): ?array
    {
        foreach ($this->agents->list($tenantId) as $agent) {
            if (($agent['preset_key'] ?? null) === self::PRESET && ($agent['status'] ?? null) === AgentRepository::ACTIVE) {
                return $agent;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function addAssistant(int $tenantId, int $profileId): array
    {
        $preset = $this->presets->find($tenantId, self::PRESET);
        if ($preset === null) {
            throw new AssistantRefusedException('Whity\'s assistant isn\'t available here.', 409);
        }
        [$fields, $errors] = AgentDefinition::validate(array_intersect_key($preset, array_flip([
            'name', 'name_ar', 'role', 'role_ar', 'instructions', 'instructions_ar', 'tone', 'language', 'toolsets', 'grant',
        ])));
        if ($errors !== []) {
            throw new AssistantRefusedException('Whity\'s assistant could not be added: ' . implode('; ', $errors), 500);
        }
        $fields['slug'] = $this->agents->freeSlug($tenantId, 'whity');
        $id = $this->agents->create($tenantId, $fields, $profileId, self::PRESET, (int) $preset['version']);

        return $this->agents->find($id, $tenantId) ?? throw new AssistantRefusedException('Whity\'s assistant could not be added.', 500);
    }

    // ── kinds ───────────────────────────────────────────────────────────

    /**
     * Each overdue invoice with a customer email, sent again as the agent.
     *
     * @return array{0: list<array<string, mixed>>, 1: ?string}
     */
    private function resendOverdue(int $tenantId, McpPrincipal $agent): array
    {
        $tool = ($this->toolName)('POST', '/api/accounting/invoices/{id:\d+}/send');
        if ($tool === null) {
            return [[], 'Sending invoices isn\'t available here.'];
        }
        $lang = ($this->language)($tenantId);
        $steps = [];
        foreach (array_slice(($this->overdue)($tenantId, $agent->profileId), 0, self::MAX_STEPS) as $invoice) {
            $invoiceId = (int) $invoice['id'];
            $to = ($this->address)($tenantId, $invoiceId);
            $ref = (string) ($invoice['number'] ?? $invoiceId);
            if ($to === null || $to === '') {
                $steps[] = ['ref' => $ref, 'tool' => $tool, 'proposal_id' => null, 'status' => 'failed', 'error' => 'no_email'];
                continue;
            }
            $steps[] = ['ref' => $ref, 'tool' => $tool] + $this->callOne($agent, $tool, ['id' => $invoiceId, 'to' => $to, 'lang' => $lang]);
        }

        return [$steps, null];
    }

    /**
     * One call as the agent, as a step: waiting (a proposal), done, or failed.
     *
     * @param array<string, mixed> $arguments
     * @return array{proposal_id: ?int, status: string, error: ?string}
     */
    private function callOne(McpPrincipal $agent, string $tool, array $arguments): array
    {
        try {
            $result = ($this->call)($agent, $tool, $arguments);
        } catch (Throwable $e) {
            return ['proposal_id' => null, 'status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
        if (is_array($result) && ($result['isError'] ?? false) === true) {
            return ['proposal_id' => null, 'status' => 'failed', 'error' => mb_substr(self::text($result), 0, 300)];
        }
        $decoded = json_decode(self::text($result), true);
        if (is_array($decoded) && is_array($decoded['proposal'] ?? null) && is_int($decoded['proposal']['id'] ?? null)) {
            return ['proposal_id' => $decoded['proposal']['id'], 'status' => 'waiting', 'error' => null];
        }

        return ['proposal_id' => null, 'status' => 'done', 'error' => null];
    }

    private static function text(mixed $result): string
    {
        $content = is_array($result) ? ($result['content'][0]['text'] ?? '') : '';

        return is_string($content) ? $content : '';
    }

    // ── status ──────────────────────────────────────────────────────────

    /**
     * Steps that waited for approval take their proposal's outcome: approved
     * and run is done, approved but failed is failed, declined or expired is
     * declined.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function refresh(array $row): array
    {
        $steps = self::decode($row['steps'] ?? '[]');
        if (!in_array('waiting', array_column($steps, 'status'), true)) {
            return $row;
        }
        $changed = false;
        foreach ($steps as $i => $step) {
            if (($step['status'] ?? null) !== 'waiting' || !is_int($step['proposal_id'] ?? null)) {
                continue;
            }
            $proposal = $this->proposals->find($step['proposal_id'], (int) $row['tenant_id']);
            // WHIT-2154: approved, and it hasn't gone yet.
            $goesLater = ($proposal['run_after'] ?? null) !== null && ($proposal['result'] ?? null) === null;
            $next = $goesLater ? 'waiting' : match ($proposal['status'] ?? null) {
                AgentProposalRepository::APPROVED, AgentProposalRepository::UNDONE => is_array($proposal['result'] ?? null) && ($proposal['result']['isError'] ?? false) === true ? 'failed' : 'done',
                AgentProposalRepository::DECLINED, AgentProposalRepository::EXPIRED => 'declined',
                default => 'waiting',
            };
            if ($next !== 'waiting') {
                $steps[$i]['status'] = $next;
                $changed = true;
            }
        }
        if ($changed) {
            $status = self::statusOf($steps, $row['message'] ?? null);
            $this->save((int) $row['id'], (int) $row['tenant_id'], $steps, $status, $row['message'] ?? null);
            $row['steps'] = json_encode($steps);
            $row['status'] = $status;
        }

        return $row;
    }

    /** @param list<array<string, mixed>> $steps */
    public static function statusOf(array $steps, ?string $message): string
    {
        if ($steps === []) {
            return $message === null ? 'nothing_to_do' : 'failed';
        }
        $count = array_count_values(array_map(static fn (array $s): string => (string) ($s['status'] ?? ''), $steps));
        $total = count($steps);
        $refusedByGrant = array_filter($steps, static fn (array $s): bool => str_contains((string) ($s['error'] ?? ''), 'is not granted this operation'));

        return match (true) {
            ($count['waiting'] ?? 0) > 0 => 'waiting',
            ($count['done'] ?? 0) === $total => 'done',
            ($count['declined'] ?? 0) === $total => 'declined',
            count($refusedByGrant) === $total => 'off',
            ($count['done'] ?? 0) > 0 => 'partly_done',
            default => 'failed',
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $steps = self::decode($row['steps'] ?? '[]');
        $count = array_count_values(array_map(static fn (array $s): string => (string) ($s['status'] ?? ''), $steps));

        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'status' => (string) $row['status'],
            'message' => $row['message'] ?? null,
            'counts' => [
                'total' => count($steps),
                'waiting' => $count['waiting'] ?? 0,
                'done' => $count['done'] ?? 0,
                'failed' => $count['failed'] ?? 0,
                'declined' => $count['declined'] ?? 0,
            ],
            'steps' => array_map(static fn (array $s): array => [
                'ref' => $s['ref'] ?? null,
                'proposal_id' => $s['proposal_id'] ?? null,
                'status' => $s['status'] ?? null,
                'error' => $s['error'] ?? null,
            ], $steps),
            'created_at' => self::utc((string) $row['created_at']),
            'updated_at' => self::utc((string) $row['updated_at']),
        ];
    }

    // ── storage ─────────────────────────────────────────────────────────

    private function insert(int $tenantId, int $profileId, string $principalId, string $kind): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO assistant_tasks (tenant_id, profile_id, agent_principal_id, kind, status, steps, created_at, updated_at)
             VALUES (:tenant_id, :profile, :agent, :kind, 'running', '[]', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile' => $profileId, ':agent' => $principalId, ':kind' => $kind]);

        return (int) $this->db->lastInsertId();
    }

    /** @param list<array<string, mixed>> $steps */
    private function save(int $id, int $tenantId, array $steps, string $status, ?string $message): void
    {
        $stmt = $this->db->prepare(
            'UPDATE assistant_tasks SET steps = :steps, status = :status, message = :message, updated_at = CURRENT_TIMESTAMP
              WHERE id = :id AND tenant_id = :tenant_id'
        );
        $stmt->execute([
            ':steps' => (string) json_encode($steps, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':status' => $status,
            ':message' => $message,
            ':id' => $id,
            ':tenant_id' => $tenantId,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private static function decode(mixed $json): array
    {
        $out = is_string($json) ? json_decode($json, true) : null;

        return is_array($out) ? array_values(array_filter($out, 'is_array')) : [];
    }

    private static function utc(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        } catch (\Exception) {
            return null;
        }
    }
}
