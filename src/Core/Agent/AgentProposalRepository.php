<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use PDO;
use Whity\Core\Audit\SecretFields;
use Whity\Mcp\Auth\ConnectedApps;

/**
 * Storage for agent proposals (WHIT-784, migration 176): an agent's Ask-first
 * call, waiting for the person who granted it.
 *
 * Every read and write is scoped to the tenant, and every decision to the
 * granting person. A decision is a single conditional UPDATE from `waiting`, so
 * two clicks, two tabs or two workers can't both approve one proposal: exactly
 * one of them wins, and only the winner runs it.
 */
final class AgentProposalRepository
{
    /** What `diff` holds when the tool's preview failed (WHIT-1641); read back as `preview_failed`. */
    private const NO_PREVIEW = ['previewFailed' => true];

    public const WAITING  = 'waiting';
    public const APPROVED = 'approved';
    public const DECLINED = 'declined';
    public const EXPIRED  = 'expired';
    public const UNDONE   = 'undone';

    /** How long a person can take a decline back: the toast's ten seconds, and a slow connection. */
    public const TAKE_BACK_SECONDS = 120;

    /** A waiting proposal expires after 7 days (owner decision 10). */
    public const LIFETIME_SECONDS = 7 * 24 * 3600;

    private const COLUMNS = 'id, tenant_id, agent_principal_id, on_behalf_of_profile_id, tool, arguments, diff, scope,
                             permissions, summary, undo_window_seconds, status, result, decided_by_profile_id,
                             decided_at, expires_at, created_at, decline_reason, item_list, item_version, emptied_at,
                             run_after, run_started_at, held, came_back, principal_kind, not_checked, reason_against,
                             (SELECT name FROM tenants WHERE tenants.id = agent_proposals.tenant_id) AS workspace_name';

    /** The agent may have asked for the same again meanwhile, and only one waiting call may hold a hash. */
    private const HASH_AGAIN = "arguments_hash = CASE WHEN EXISTS (
                        SELECT 1 FROM agent_proposals again
                         WHERE again.tenant_id = agent_proposals.tenant_id AND again.agent_principal_id = agent_proposals.agent_principal_id
                           AND again.on_behalf_of_profile_id = agent_proposals.on_behalf_of_profile_id AND again.tool = agent_proposals.tool
                           AND again.arguments_hash = agent_proposals.arguments_hash AND again.status = 'waiting'
                    ) THEN NULL ELSE arguments_hash END";

    public function __construct(
        private readonly PDO $db,
        // WHIT-991: proposal events for plugins. Null: none (tests, the CLI).
        private readonly ?AgentProposalEvents $events = null,
        // WHIT-2052: the fields an operation's own description marks as secret, by its name.
        private readonly ?\Closure $secretFields = null,
    ) {
    }

    /** @return array{id: int, name: string} the workspace, as a proposal made there names it */
    public function workspace(int $tenantId): array
    {
        $name = $this->db->prepare('SELECT name FROM tenants WHERE id = ?');
        $name->execute([$tenantId]);

        return ['id' => $tenantId, 'name' => (string) $name->fetchColumn()];
    }

    /** Where the proposal events go, for the handlers that decide and undo (WHIT-991). */
    public function events(): ?AgentProposalEvents
    {
        return $this->events;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $scope
     * @param list<string>         $permissions
     * @param array<array-key, mixed>|null $diff
     * @param array{app: ?string, appName: ?string, items: list<array<string, mixed>>}|null $itemList
     */
    public function create(
        int $tenantId,
        string $agentPrincipalId,
        int $onBehalfOfProfileId,
        string $tool,
        array $arguments,
        array $scope,
        array $permissions,
        string $summary,
        ?int $undoWindowSeconds = null,
        // WHIT-833: what the call would change, from the tool's preview.
        ?array $diff = null,
        // WHIT-931: the call's arguments hash ({@see \Whity\Mcp\Tools\McpCallKeys::hashArguments()}).
        // With one, an identical proposal already waiting wins: nothing is
        // stored and 0 is returned, so the caller answers with that one.
        ?string $argumentsHash = null,
        // WHIT-1766: the calls of a list, and the app that asked: `{app, appName, items}`.
        ?array $itemList = null,
        // SDK 1.249: the version of what the call acts on, when its plugin names one.
        ?string $itemVersion = null,
        // WHIT-1641: the tool has a preview and it could not be shown.
        bool $previewFailed = false,
        // WHIT-1892: the kind of the person's own app that asked, which the approved call runs as; null: an agent.
        ?string $principalKind = null,
        // WHIT-2192: what the assistant says it didn't check, and its reason against.
        ?ProposalDoubts $doubts = null,
    ): int {
        // A secret the call carries is covered on the card, so also where its own words repeat it.
        $marked = $this->secretFields !== null ? ($this->secretFields)($tool) : [];
        $said   = static fn (?string $text): ?string => $text === null ? null
            : (string) SecretFields::without($text, ['call' => $arguments, 'items' => array_column($itemList['items'] ?? [], 'arguments')], $marked);
        $stmt = $this->db->prepare(
            'INSERT INTO agent_proposals
                 (tenant_id, agent_principal_id, on_behalf_of_profile_id, tool, arguments, diff, scope, permissions,
                  summary, undo_window_seconds, status, expires_at, created_at, arguments_hash, item_list, item_version, covered_fields, principal_kind, not_checked, reason_against)
             VALUES (:tenant_id, :agent, :profile, :tool, :arguments, :diff, :scope, :permissions,
                  :summary, :undo, :status, :expires_at, NOW(), :arguments_hash, :item_list, :item_version, :covered_fields, :principal_kind, :not_checked, :reason_against)'
            . ($argumentsHash !== null
                ? " ON CONFLICT (tenant_id, agent_principal_id, on_behalf_of_profile_id, tool, arguments_hash)
                    WHERE status = 'waiting' AND arguments_hash IS NOT NULL DO NOTHING"
                : '')
        );
        $stmt->execute([
            ':arguments_hash' => $argumentsHash,
            ':item_version' => $itemVersion,
            ':principal_kind' => $principalKind,
            // WHIT-2092: for the hourly job, which has no list of operations.
            ':covered_fields' => self::encode($marked),
            ':not_checked' => $said($doubts?->notChecked),
            ':reason_against' => $said($doubts?->against),
            ':item_list'   => $itemList !== null ? self::encode($itemList) : null,
            ':tenant_id'   => $tenantId,
            ':agent'       => $agentPrincipalId,
            ':profile'     => $onBehalfOfProfileId,
            ':tool'        => $tool,
            ':arguments'   => self::encode($arguments === [] ? new \stdClass() : $arguments),
            ':diff'        => $previewFailed ? self::encode(self::NO_PREVIEW) : ($diff !== null ? self::encode($diff) : null),
            ':scope'       => self::encode($scope),
            ':permissions' => self::encode($permissions),
            ':summary'     => $summary,
            ':undo'        => $undoWindowSeconds,
            ':status'      => self::WAITING,
            ':expires_at'  => gmdate('Y-m-d H:i:s', time() + self::LIFETIME_SECONDS),
        ]);

        if ($argumentsHash !== null && $stmt->rowCount() === 0) {
            return 0;
        }

        $id = (int) $this->db->lastInsertId();
        $this->events?->created($tenantId, $id, $agentPrincipalId, $onBehalfOfProfileId, $tool);

        return $id;
    }

    /**
     * The proposal still waiting for the same call (WHIT-931): this agent, for
     * this person, this tool, these arguments. Expired ones are marked first,
     * so one past its 7 days is never handed back.
     *
     * @return array<string, mixed>|null
     */
    public function findWaitingCall(int $tenantId, string $agentPrincipalId, int $onBehalfOfProfileId, string $tool, string $argumentsHash): ?array
    {
        $this->expireDue($tenantId);
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM agent_proposals
              WHERE tenant_id = :tenant_id AND agent_principal_id = :agent AND on_behalf_of_profile_id = :profile
                AND tool = :tool AND arguments_hash = :hash AND status = :waiting
              ORDER BY id LIMIT 1'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':agent'     => $agentPrincipalId,
            ':profile'   => $onBehalfOfProfileId,
            ':tool'      => $tool,
            ':hash'      => $argumentsHash,
            ':waiting'   => self::WAITING,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->normalize($row) : null;
    }

    /**
     * The list still waiting that this app asked for with the same calls
     * (WHIT-1766). An app that signs in again gets a new id, so the app itself
     * counts as well.
     *
     * @return array<string, mixed>|null
     */
    public function findWaitingList(int $tenantId, string $agentPrincipalId, ?string $app, int $onBehalfOfProfileId, string $tool, string $argumentsHash): ?array
    {
        $this->expireDue($tenantId);
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM agent_proposals
              WHERE tenant_id = :tenant_id AND on_behalf_of_profile_id = :profile AND tool = :tool
                AND arguments_hash = :hash AND status = :waiting AND item_list IS NOT NULL
              ORDER BY id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile' => $onBehalfOfProfileId, ':tool' => $tool, ':hash' => $argumentsHash, ':waiting' => self::WAITING]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $proposal = $this->normalize($row);
            if (self::askedBy($proposal, $agentPrincipalId, $app)) {
                return $proposal;
            }
        }

        return null;
    }

    /**
     * Whether this caller asked for the proposal.
     *
     * @param array<string, mixed> $proposal
     */
    public static function askedBy(array $proposal, string $agentPrincipalId, ?string $app): bool
    {
        return $proposal['agent_principal_id'] === $agentPrincipalId
            || ($app !== null && ($proposal['item_list']['app'] ?? null) === $app);
    }

    /**
     * Record what became of a list's items.
     *
     * @param array<string, mixed> $itemList
     */
    public function saveItems(int $id, int $tenantId, array $itemList): void
    {
        $stmt = $this->db->prepare('UPDATE agent_proposals SET item_list = :list WHERE id = :id AND tenant_id = :tenant_id AND emptied_at IS NULL');
        $stmt->execute([':list' => self::encode($itemList), ':id' => $id, ':tenant_id' => $tenantId]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, int $tenantId): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM agent_proposals WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute([':id' => $id, ':tenant_id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->normalize($row) : null;
    }

    /**
     * A person's proposals, newest first, with waiting ones past their expiry
     * marked expired first so the list never offers what can't be approved.
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(int $tenantId, int $profileId, ?string $status = null, int $limit = 50, ?string $principalId = null): array
    {
        $this->expireDue($tenantId);

        $sql    = 'SELECT ' . self::COLUMNS . ' FROM agent_proposals WHERE tenant_id = :tenant_id AND on_behalf_of_profile_id = :profile';
        $params = [':tenant_id' => $tenantId, ':profile' => $profileId];
        if ($status !== null) {
            $sql .= ' AND status = :status';
            $params[':status'] = $status;
        }
        if ($principalId !== null) {
            $sql .= ' AND agent_principal_id = :principal';
            $params[':principal'] = $principalId;
        }
        $stmt = $this->db->prepare($sql . ' ORDER BY id DESC LIMIT :limit');
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', max(1, min($limit, 200)), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map($this->normalize(...), $rows);
    }

    /**
     * How many proposals wait for this person (WHIT-872).
     */
    public function countWaiting(int $tenantId, int $profileId): int
    {
        $this->expireDue($tenantId);

        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM agent_proposals WHERE tenant_id = :tenant_id AND on_behalf_of_profile_id = :profile AND status = :status'
        );
        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':profile', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':status', self::WAITING, PDO::PARAM_STR);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /** Every proposal this person was ever asked, whatever became of it (WHIT-1816). */
    public function countAll(int $tenantId, int $profileId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM agent_proposals WHERE tenant_id = :tenant_id AND on_behalf_of_profile_id = :profile'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile' => $profileId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * A page of this person's proposals, newest first (WHIT-1816).
     *
     * @return list<array<string, mixed>>
     */
    public function newestFor(int $tenantId, int $profileId, bool $waitingOnly, int $limit, int $offset): array
    {
        $this->expireDue($tenantId);

        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM agent_proposals WHERE tenant_id = :tenant_id AND on_behalf_of_profile_id = :profile'
            . ($waitingOnly ? ' AND status = :status' : '') . ' ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':profile', $profileId, PDO::PARAM_INT);
        if ($waitingOnly) {
            $stmt->bindValue(':status', self::WAITING, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', max(1, min($limit, 200)), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map($this->normalize(...), $rows);
    }

    /**
     * The proposals that have waited longest for this person (WHIT-872).
     *
     * @return list<array<string, mixed>>
     */
    public function oldestWaiting(int $tenantId, int $profileId, int $limit): array
    {
        $this->expireDue($tenantId);

        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM agent_proposals WHERE tenant_id = :tenant_id AND on_behalf_of_profile_id = :profile AND status = :status ORDER BY id ASC LIMIT :limit'
        );
        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':profile', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':status', self::WAITING, PDO::PARAM_STR);
        $stmt->bindValue(':limit', max(1, min($limit, 200)), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map($this->normalize(...), $rows);
    }

    /**
     * What the approvals card calls each agent that asked, by principal id. A
     * credential (`jti`) goes by the name its person gave it. A workspace agent
     * (`agent:<assignmentId>`, WHIT-816) goes by its definition, in both
     * languages, even once the assignment is revoked or the agent archived:
     * history keeps naming who asked. An id that resolves to nothing is absent.
     *
     * @param list<string> $principalIds
     * @return array<string, array{name: string, nameAr: ?string}>
     */
    public function agentNames(int $tenantId, array $principalIds): array
    {
        $principalIds = array_values(array_unique(array_filter($principalIds, static fn ($id): bool => $id !== '')));

        $assignments = [];
        $jtis        = [];
        $apps        = [];
        foreach ($principalIds as $principalId) {
            $assignmentId = AgentAssignmentRepository::idFromPrincipal($principalId);
            if ($assignmentId !== null) {
                $assignments[] = $assignmentId;
            } elseif (($key = ConnectedApps::keyOfAsker($principalId)) !== null) {
                $apps[$key] = $principalId;
            } else {
                $jtis[] = $principalId;
            }
        }

        $names = [];
        foreach ($apps as $key => $principalId) {
            // One app is named the same for everyone it asks.
            $stmt = $this->db->prepare('SELECT name FROM mcp_connected_apps WHERE tenant_id = :tenant_id AND app_key = :key ORDER BY last_used_at DESC, id DESC LIMIT 1');
            $stmt->execute([':tenant_id' => $tenantId, ':key' => $key]);
            $name = $stmt->fetchColumn();
            if (is_string($name) && $name !== '') {
                $names[$principalId] = ['name' => $name, 'nameAr' => null];
            }
        }
        if ($jtis !== []) {
            $placeholders = implode(', ', array_map(static fn (int $i): string => ':jti' . $i, array_keys($jtis)));
            $stmt = $this->db->prepare(
                'SELECT jti, name FROM mcp_tokens WHERE tenant_id = :tenant_id AND jti IN (' . $placeholders . ')'
            );
            $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
            foreach ($jtis as $i => $jti) {
                $stmt->bindValue(':jti' . $i, $jti, PDO::PARAM_STR);
            }
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $names[(string) $row['jti']] = ['name' => (string) $row['name'], 'nameAr' => null];
            }
        }

        if ($assignments !== []) {
            $placeholders = implode(', ', array_map(static fn (int $i): string => ':assignment' . $i, array_keys($assignments)));
            $stmt = $this->db->prepare(
                'SELECT assignment.id, agent.name, agent.name_ar
                   FROM agent_assignments assignment
                   JOIN agents agent ON agent.id = assignment.agent_id AND agent.tenant_id = assignment.tenant_id
                  WHERE assignment.tenant_id = :tenant_id AND assignment.id IN (' . $placeholders . ')'
            );
            $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
            foreach ($assignments as $i => $assignmentId) {
                $stmt->bindValue(':assignment' . $i, $assignmentId, PDO::PARAM_INT);
            }
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $nameAr = (string) $row['name_ar'];
                $names[AgentAssignmentRepository::principalId((int) $row['id'])] = [
                    'name'   => (string) $row['name'],
                    'nameAr' => $nameAr !== '' ? $nameAr : null,
                ];
            }
        }

        return $names;
    }

    /**
     * Move a waiting, unexpired proposal of $profileId's to $status, recording
     * who decided and, for an edit, the new arguments; for a decline, why, when
     * the person said (WHIT-1042). True only for the one caller that made the move.
     *
     * With $held the approval waits before it runs (WHIT-2154): until when, and
     * what the person decided, for {@see self::startHeld()} to hand back.
     *
     * @param array<string, mixed>|null $arguments
     * @param array{until: string, with: array<string, mixed>}|null $held
     */
    public function decide(int $id, int $tenantId, int $profileId, string $status, ?array $arguments = null, ?string $declineReason = null, ?array $held = null): bool
    {
        $sql = 'UPDATE agent_proposals
                   SET status = :status, decided_by_profile_id = :profile, decided_at = NOW(), came_back = NULL'
            . ($arguments !== null ? ', arguments = :arguments' : '')
            . ($declineReason !== null ? ', decline_reason = :reason' : '')
            . ($held !== null ? ', run_after = :run_after, held = :held' : '') . '
                 WHERE id = :id AND tenant_id = :tenant_id AND on_behalf_of_profile_id = :profile
                   AND status = :waiting AND expires_at > :now AND emptied_at IS NULL';
        $params = [
            ':status'    => $status,
            ':profile'   => $profileId,
            ':id'        => $id,
            ':tenant_id' => $tenantId,
            ':waiting'   => self::WAITING,
            ':now'       => gmdate('Y-m-d H:i:s'),
        ];
        if ($arguments !== null) {
            $params[':arguments'] = self::encode($arguments === [] ? new \stdClass() : $arguments);
        }
        if ($declineReason !== null) {
            $params[':reason'] = $declineReason;
        }
        if ($held !== null) {
            $params[':run_after'] = $held['until'];
            $params[':held']      = self::encode($held['with'] === [] ? new \stdClass() : $held['with']);
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() === 1;
    }

    /**
     * Take a decline back: the proposal waits again, as if not answered. Only
     * the person who declined it, only within {@see self::TAKE_BACK_SECONDS},
     * and never once it has run out of time. True when it waits again.
     */
    public function takeBackDecline(int $id, int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE agent_proposals
                SET status = :waiting, decided_by_profile_id = NULL, decided_at = NULL, decline_reason = NULL
              WHERE id = :id AND tenant_id = :tenant_id AND on_behalf_of_profile_id = :profile
                AND decided_by_profile_id = :profile2 AND status = :declined
                AND decided_at > :since AND expires_at > :now AND emptied_at IS NULL'
        );
        $stmt->execute([
            ':waiting' => self::WAITING, ':declined' => self::DECLINED, ':id' => $id, ':tenant_id' => $tenantId,
            ':profile' => $profileId, ':profile2' => $profileId,
            ':since' => gmdate('Y-m-d H:i:s', time() - self::TAKE_BACK_SECONDS), ':now' => gmdate('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Take an approval back while it still waits before it runs (WHIT-2154): the
     * proposal waits for the person again, with a day at least to decide. True
     * only when nothing of it had begun; {@see self::startHeld()} takes the same
     * row, so exactly one of the two wins.
     */
    public function takeBackHeld(int $id, int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE agent_proposals
                SET status = :waiting, decided_by_profile_id = NULL, decided_at = NULL, run_after = NULL, held = NULL,
                    ' . self::HASH_AGAIN . ',
                    expires_at = CASE WHEN expires_at < :soon THEN :soon2 ELSE expires_at END
              WHERE id = :id AND tenant_id = :tenant_id AND on_behalf_of_profile_id = :profile
                AND status = :approved AND run_after IS NOT NULL AND run_started_at IS NULL AND emptied_at IS NULL'
        );
        $soon = gmdate('Y-m-d H:i:s', time() + 86400);
        $stmt->execute([
            ':waiting' => self::WAITING, ':approved' => self::APPROVED, ':id' => $id, ':tenant_id' => $tenantId,
            ':profile' => $profileId, ':soon' => $soon, ':soon2' => $soon,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Give a claimed approval back to the person because it may not run any more:
     * they lost the right, or it is no longer what they approved. Nothing of it has
     * run, and `came_back` says why until they decide again. False when its outcome
     * is known already or its hidden values are gone, so it can't wait again.
     */
    public function sendBackHeld(int $id, int $tenantId, string $reason): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE agent_proposals
                SET status = :waiting, decided_by_profile_id = NULL, decided_at = NULL, run_after = NULL, run_started_at = NULL, held = NULL,
                    came_back = :reason, ' . self::HASH_AGAIN . ',
                    expires_at = CASE WHEN expires_at < :soon THEN :soon2 ELSE expires_at END
              WHERE id = :id AND tenant_id = :tenant_id AND status = :approved
                AND run_started_at IS NOT NULL AND result IS NULL AND emptied_at IS NULL'
        );
        $soon = gmdate('Y-m-d H:i:s', time() + 86400);
        $stmt->execute([
            ':waiting' => self::WAITING, ':approved' => self::APPROVED, ':reason' => $reason, ':id' => $id, ':tenant_id' => $tenantId,
            ':soon' => $soon, ':soon2' => $soon,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Claim an approval whose wait is over, to run it. True only for the one
     * caller that made the move, so it goes out once at most. What the person
     * decided is read before, and forgotten here.
     */
    public function startHeld(int $id, int $tenantId): bool
    {
        $now  = gmdate('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            'UPDATE agent_proposals SET run_started_at = :started, held = NULL
              WHERE id = :id AND tenant_id = :tenant_id AND status = :approved
                AND run_after <= :now AND run_started_at IS NULL'
        );
        $stmt->execute([':started' => $now, ':now' => $now, ':id' => $id, ':tenant_id' => $tenantId, ':approved' => self::APPROVED]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Approvals of every workspace that were to go more than $lateSeconds ago and
     * have no outcome: never begun, or cut off that long ago. The oldest first.
     *
     * @return list<array{id: int, tenant_id: int, run_after: string}>
     */
    public function leftBehind(int $lateSeconds, int $limit): array
    {
        $late = gmdate('Y-m-d H:i:s', time() - $lateSeconds);
        // @tenant-guard-ignore: the regular look for approvals left behind, over every workspace; it reads no content, and each one is run by a job bound to its own workspace
        $stmt = $this->db->prepare(
            'SELECT id, tenant_id, run_after FROM agent_proposals
              WHERE status = :approved AND run_after IS NOT NULL AND result IS NULL
                AND run_after <= :late AND (run_started_at IS NULL OR run_started_at <= :late2)
              ORDER BY run_after, id LIMIT ' . max(1, $limit)
        );
        $stmt->execute([':approved' => self::APPROVED, ':late' => $late, ':late2' => $late]);

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'tenant_id' => (int) $row['tenant_id'], 'run_after' => (string) $row['run_after']],
            array_values($stmt->fetchAll(PDO::FETCH_ASSOC)),
        );
    }

    /**
     * Record how an approval that waited ended, unless that is known already.
     * True for the one caller that recorded it.
     *
     * @param array<string, mixed>|null $arguments what it ran with, when the person edited it
     */
    public function endHeld(int $id, int $tenantId, mixed $result, ?array $arguments = null): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE agent_proposals SET result = :result' . ($arguments !== null ? ', arguments = :arguments' : '') . '
              WHERE id = :id AND tenant_id = :tenant_id AND run_started_at IS NOT NULL AND result IS NULL'
        );
        $stmt->execute([':result' => self::encode($result), ':id' => $id, ':tenant_id' => $tenantId]
            + ($arguments !== null ? [':arguments' => self::encode($arguments === [] ? new \stdClass() : $arguments)] : []));

        return $stmt->rowCount() === 1;
    }

    /**
     * Keep what a preview shows now, for a proposal whose preview failed
     * (WHIT-1641). Only while it waits for this person.
     *
     * @param array<array-key, mixed>|null $diff     for one call
     * @param array<string, mixed>|null    $itemList for a list
     */
    public function savePreview(int $id, int $tenantId, int $profileId, ?array $diff, ?array $itemList): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE agent_proposals SET ' . ($itemList !== null ? 'item_list' : 'diff') . ' = :shown
              WHERE id = :id AND tenant_id = :tenant_id AND on_behalf_of_profile_id = :profile AND status = :waiting AND emptied_at IS NULL'
        );
        $stmt->execute([
            ':shown' => self::encode($itemList ?? $diff), ':id' => $id, ':tenant_id' => $tenantId,
            ':profile' => $profileId, ':waiting' => self::WAITING,
        ]);

        return $stmt->rowCount() === 1;
    }

    /** Record what running an approved proposal answered. */
    public function recordResult(int $id, int $tenantId, mixed $result): void
    {
        $stmt = $this->db->prepare('UPDATE agent_proposals SET result = :result WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute([':result' => self::encode($result), ':id' => $id, ':tenant_id' => $tenantId]);
    }

    /** An approved proposal whose action the person undid (WHIT-812). A list stays approved: only one of its items was undone. */
    public function markUndone(int $id, int $tenantId): void
    {
        $stmt = $this->db->prepare('UPDATE agent_proposals SET status = :undone WHERE id = :id AND tenant_id = :tenant_id AND status = :approved AND item_list IS NULL');
        $stmt->execute([':undone' => self::UNDONE, ':id' => $id, ':tenant_id' => $tenantId, ':approved' => self::APPROVED]);
    }

    /** Mark the tenant's waiting proposals past their expiry as expired ("Ask again"). */
    public function expireDue(int $tenantId): void
    {
        if ($this->events !== null) {
            $this->expireDueOneByOne($tenantId, $this->events);
            return;
        }
        $stmt = $this->db->prepare(
            'UPDATE agent_proposals SET status = :expired
              WHERE tenant_id = :tenant_id AND status = :waiting AND expires_at <= :now'
        );
        $stmt->execute([
            ':expired'   => self::EXPIRED,
            ':tenant_id' => $tenantId,
            ':waiting'   => self::WAITING,
            ':now'       => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Expire each due proposal on its own conditional UPDATE, so exactly one
     * caller expires it and announces it, however many read at once (WHIT-991).
     */
    private function expireDueOneByOne(int $tenantId, AgentProposalEvents $events): void
    {
        $now  = gmdate('Y-m-d H:i:s');
        $due  = $this->db->prepare(
            'SELECT id, on_behalf_of_profile_id, tool FROM agent_proposals
              WHERE tenant_id = :tenant_id AND status = :waiting AND expires_at <= :now'
        );
        $due->execute([':tenant_id' => $tenantId, ':waiting' => self::WAITING, ':now' => $now]);
        $expire = $this->db->prepare(
            'UPDATE agent_proposals SET status = :expired
              WHERE id = :id AND tenant_id = :tenant_id AND status = :waiting'
        );
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $expire->execute([':expired' => self::EXPIRED, ':id' => (int) $row['id'], ':tenant_id' => $tenantId, ':waiting' => self::WAITING]);
            if ($expire->rowCount() === 1) {
                $events->decided($tenantId, (int) $row['id'], AgentProposalEvents::EXPIRED, null, (int) $row['on_behalf_of_profile_id'], (string) $row['tool']);
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalize(array $row): array
    {
        $json = static function (mixed $value, mixed $default): mixed {
            if (!is_string($value) || $value === '') {
                return $default;
            }
            $decoded = json_decode($value, true);
            return $decoded ?? $default;
        };

        $diff  = $json($row['diff'], null);
        $items = $json($row['item_list'] ?? null, null);

        return [
            'id'                      => (int) $row['id'],
            'tenant_id'               => (int) $row['tenant_id'],
            // WHIT-2304: where it was asked for, and the only place it can be decided.
            'workspace'               => ['id' => (int) $row['tenant_id'], 'name' => (string) ($row['workspace_name'] ?? '')],
            'agent_principal_id'      => (string) $row['agent_principal_id'],
            'on_behalf_of_profile_id' => (int) $row['on_behalf_of_profile_id'],
            'tool'                    => (string) $row['tool'],
            'arguments'               => (array) $json($row['arguments'], []),
            'diff'                    => $diff === self::NO_PREVIEW ? null : $diff,
            // WHIT-1641: what it would change could not be shown, for it or for an item of its list.
            'preview_failed'          => $diff === self::NO_PREVIEW || in_array(true, array_column((array) ($items['items'] ?? []), 'previewFailed'), true),
            'scope'                   => array_values(array_filter((array) $json($row['scope'], []), 'is_string')),
            'permissions'             => array_values(array_filter((array) $json($row['permissions'], []), 'is_string')),
            'summary'                 => (string) $row['summary'],
            'undo_window_seconds'     => $row['undo_window_seconds'] === null ? null : (int) $row['undo_window_seconds'],
            'status'                  => (string) $row['status'],
            'result'                  => $json($row['result'], null),
            'decided_by_profile_id'   => $row['decided_by_profile_id'] === null ? null : (int) $row['decided_by_profile_id'],
            'decided_at'              => $row['decided_at'] === null ? null : (string) $row['decided_at'],
            'expires_at'              => (string) $row['expires_at'],
            'created_at'              => (string) $row['created_at'],
            'decline_reason'          => isset($row['decline_reason']) && $row['decline_reason'] !== '' ? (string) $row['decline_reason'] : null,
            // WHIT-1766: the calls of a list; null for a proposal of one call.
            'item_list'               => $items,
            'secret_fields'           => $this->secretFields !== null ? ($this->secretFields)((string) $row['tool']) : [],
            // WHIT-2092: its secret fields were emptied, so it can't run again.
            'emptied'                 => isset($row['emptied_at']),
            'item_version'            => isset($row['item_version']) ? (string) $row['item_version'] : null,
            // WHIT-1892: what the approved call runs as; null: an agent.
            'principal_kind'          => isset($row['principal_kind']) ? (string) $row['principal_kind'] : null,
            // WHIT-2154: approved, and waiting until then before it runs; null for one that ran at once.
            'run_after'               => isset($row['run_after']) ? (string) $row['run_after'] : null,
            'run_started_at'          => isset($row['run_started_at']) ? (string) $row['run_started_at'] : null,
            // WHIT-2154: why an approval that waited came back to the person; null otherwise.
            'came_back'               => isset($row['came_back']) ? (string) $row['came_back'] : null,
            // WHIT-2192: the assistant's own words; null when it said nothing.
            'not_checked'             => isset($row['not_checked']) ? (string) $row['not_checked'] : null,
            'reason_against'          => isset($row['reason_against']) ? (string) $row['reason_against'] : null,
            'held'                    => $json($row['held'] ?? null, null),
        ];
    }

    private static function encode(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
