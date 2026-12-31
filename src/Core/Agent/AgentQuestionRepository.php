<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Mcp\Auth\ConnectedApps;

/**
 * Questions assistants ask the person they act for (WHIT-2274, migration 528).
 *
 * WHAT AN ANSWER IS. Words for the assistant to read, and no more. Nothing runs
 * because of it, no answer is never a yes, and what an assistant wants to change
 * still waits in Approvals.
 *
 * WHO. Every read and write names the workspace. The person's side also names the
 * person; the assistant's side names both the person and the asker, so an
 * assistant sees only what it asked itself. Assistants that share a connection
 * are kept apart by the name each gave itself ({@see AskerName}, migration 532). Only {@see self::answer()} and
 * {@see self::later()} write for the person, and only
 * {@see \Whity\Api\AgentQuestionsApiHandler} calls them, for somebody signed in.
 *
 * TOGETHER. Each change is one conditional UPDATE, so an answer and the
 * assistant reading it can't cross: either the assistant read the new answer, or
 * the person is told it was read already.
 *
 * GONE. A question whose assistant can't read the answer any more (its access was
 * removed, its key ended) stops waiting. It comes back if the access does.
 */
final class AgentQuestionRepository
{
    public const OPEN = 'open';
    public const ANSWERED = 'answered';
    public const TAKEN_BACK = 'taken_back';

    /** The most one assistant may have waiting for one person: one name on a connection, or all without a name. */
    public const MOST_OPEN = 3;

    /** The most one connection may have waiting for one person, whatever names it uses. */
    public const MOST_OPEN_TOGETHER = 60;

    /** The most of one person's open questions that are read at once. */
    private const READ = 300;

    private const COLUMNS = 'id, tenant_id, agent_principal_id, asked_as, asker_key, profile_id, question, reason, options, suggested, suggested_why, not_checked,
                             reason_against, link, due_at, urgent, status, answer, note, answered_at, read_at, snoozed_until, announced_at, created_at';

    public function __construct(private readonly PDO $db, private readonly ?\Closure $clock = null)
    {
    }

    /**
     * Keep a question. Null when this assistant has three open for this person
     * already, or its connection sixty: the unique indexes decide that, also for
     * many asked at once.
     */
    public function ask(int $tenantId, string $asker, int $profileId, AgentQuestionDraft $draft, ?AskerName $name = null): ?int
    {
        $name ??= AskerName::none();
        $stmt = $this->db->prepare(
            'INSERT INTO agent_questions
                 (tenant_id, agent_principal_id, asked_as, asker_key, profile_id, question, reason, options, suggested, suggested_why, not_checked,
                  reason_against, link, due_at, urgent, status, open_slot, connection_slot, created_at)
             VALUES (:tenant_id, :asker, :asked_as, :key, :profile, :question, :reason, :options, :suggested, :why, :not_checked,
                  :against, :link, :due, :urgent, :open, :slot, :connection_slot, :now)
             ON CONFLICT DO NOTHING'
        );
        // Each time a place is lost, another question took it, so this ends.
        for ($try = 0; $try <= self::MOST_OPEN_TOGETHER; $try++) {
            $taken = $this->taken($tenantId, $asker, $profileId, $name);
            $slot = array_values(array_diff(range(1, self::MOST_OPEN), $taken['name']))[0] ?? null;
            $left = array_values(array_diff(range(1, self::MOST_OPEN_TOGETHER), $taken['connection']));
            if ($slot === null || $left === []) {
                return null;
            }
            // Any free place will do. A different one each keeps many at once out of each other's way.
            $together = $try === 0 ? $left[0] : $left[random_int(0, count($left) - 1)];
            $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
            $stmt->bindValue(':asker', $asker);
            $stmt->bindValue(':asked_as', $name->shown);
            $stmt->bindValue(':key', $name->key);
            $stmt->bindValue(':profile', $profileId, PDO::PARAM_INT);
            $stmt->bindValue(':question', $draft->question);
            $stmt->bindValue(':reason', $draft->reason);
            $stmt->bindValue(':options', self::encode($draft->options));
            $stmt->bindValue(':suggested', $draft->suggested, PDO::PARAM_INT);
            $stmt->bindValue(':why', $draft->suggestedWhy);
            $stmt->bindValue(':not_checked', $draft->notChecked);
            $stmt->bindValue(':against', $draft->against);
            $stmt->bindValue(':link', $draft->link);
            $stmt->bindValue(':due', $draft->dueAt);
            $stmt->bindValue(':urgent', $draft->urgent, PDO::PARAM_BOOL);
            $stmt->bindValue(':open', self::OPEN);
            $stmt->bindValue(':slot', $slot, PDO::PARAM_INT);
            $stmt->bindValue(':connection_slot', $together, PDO::PARAM_INT);
            $stmt->bindValue(':now', $this->now());
            $stmt->execute();
            if ($stmt->rowCount() === 1) {
                return (int) $this->db->lastInsertId();
            }
        }

        return null;
    }

    /**
     * The places the open questions of a connection hold: for this name, and for all of them.
     *
     * @return array{name: list<int>, connection: list<int>}
     */
    private function taken(int $tenantId, string $asker, int $profileId, AskerName $name): array
    {
        $stmt = $this->db->prepare(
            'SELECT asker_key, open_slot, connection_slot FROM agent_questions
              WHERE tenant_id = :tenant_id AND agent_principal_id = :asker AND profile_id = :profile AND connection_slot IS NOT NULL'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':asker' => $asker, ':profile' => $profileId]);
        $taken = ['name' => [], 'connection' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $taken['connection'][] = (int) $row['connection_slot'];
            if ((string) $row['asker_key'] === $name->key) {
                $taken['name'][] = (int) $row['open_slot'];
            }
        }

        return $taken;
    }

    /** Whether the connection has all its places taken, whoever on it asked. */
    public function connectionIsFull(int $tenantId, string $asker, int $profileId): bool
    {
        return count($this->taken($tenantId, $asker, $profileId, AskerName::none())['connection']) >= self::MOST_OPEN_TOGETHER;
    }

    /**
     * What a connection has under names, for a reader that gave none: how many
     * wait, and how many answers nobody has read.
     *
     * @return array{waiting: int, answered: int}
     */
    public function underNames(int $tenantId, string $asker, int $profileId): array
    {
        $stmt = $this->db->prepare(
            "SELECT status, COUNT(*) AS many FROM agent_questions
              WHERE tenant_id = :tenant_id AND agent_principal_id = :asker AND profile_id = :profile AND asker_key <> ''
                AND (status = :open OR (status = :answered AND read_at IS NULL))
              GROUP BY status"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':asker' => $asker, ':profile' => $profileId, ':open' => self::OPEN, ':answered' => self::ANSWERED]);
        $many = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'many', 'status');

        return ['waiting' => (int) ($many[self::OPEN] ?? 0), 'answered' => (int) ($many[self::ANSWERED] ?? 0)];
    }

    /** The open question this assistant asked in the same words, for a call that is sent twice. */
    public function openLike(int $tenantId, string $asker, int $profileId, AgentQuestionDraft $draft, ?AskerName $name = null): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM agent_questions
              WHERE tenant_id = :tenant_id AND agent_principal_id = :asker AND asker_key = :key AND profile_id = :profile AND status = :open
                AND question = :question AND options = :options
              ORDER BY id LIMIT 1'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId, ':asker' => $asker, ':profile' => $profileId, ':open' => self::OPEN,
            ':key' => ($name ?? AskerName::none())->key, ':question' => $draft->question, ':options' => self::encode($draft->options),
        ]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * The person's own question, whatever became of it; null when it is not theirs here.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $tenantId, int $profileId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM agent_questions WHERE id = :id AND tenant_id = :tenant_id AND profile_id = :profile');
        $stmt->execute([':id' => $id, ':tenant_id' => $tenantId, ':profile' => $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->normalize($row) : null;
    }

    /**
     * What waits for the person now, urgent first and then the newest: open, not
     * put off, and from an assistant that can still read the answer.
     *
     * @return list<array<string, mixed>>
     */
    public function waitingFor(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM agent_questions
              WHERE tenant_id = :tenant_id AND profile_id = :profile AND status = :open
                AND (snoozed_until IS NULL OR snoozed_until <= :now)
              ORDER BY urgent DESC, created_at DESC, id DESC LIMIT ' . self::READ
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile' => $profileId, ':open' => self::OPEN, ':now' => $this->now()]);
        $rows = array_map($this->normalize(...), array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
        $gone = $this->gone($tenantId, $profileId, array_column($rows, 'agent_principal_id'));

        return array_values(array_filter($rows, static fn (array $row): bool => !in_array($row['agent_principal_id'], $gone, true)));
    }

    /**
     * What the person answered, the newest question first.
     *
     * @return list<array<string, mixed>>
     */
    public function answeredBy(int $tenantId, int $profileId, int $limit, int $offset): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM agent_questions
              WHERE tenant_id = :tenant_id AND profile_id = :profile AND status = :answered
              ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':profile', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':answered', self::ANSWERED);
        $stmt->bindValue(':limit', max(0, $limit), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        return array_map($this->normalize(...), array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function countAnswered(int $tenantId, int $profileId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM agent_questions WHERE tenant_id = :tenant_id AND profile_id = :profile AND status = :answered');
        $stmt->execute([':tenant_id' => $tenantId, ':profile' => $profileId, ':answered' => self::ANSWERED]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Keep the person's answer, or another one in its place while the assistant
     * hasn't read it. False when it was read, taken back, or is not theirs.
     *
     * @param int $option which one, counted from 0; the caller checked that it exists
     */
    public function answer(int $tenantId, int $profileId, int $id, int $option, ?string $note): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE agent_questions
                SET status = :answered, answer = :option, note = :note, answered_at = :now, open_slot = NULL, connection_slot = NULL, snoozed_until = NULL
              WHERE id = :id AND tenant_id = :tenant_id AND profile_id = :profile
                AND status IN (:open, :answered2) AND read_at IS NULL'
        );
        $stmt->execute([
            ':answered' => self::ANSWERED, ':answered2' => self::ANSWERED, ':open' => self::OPEN, ':option' => $option, ':note' => $note,
            ':now' => $this->now(), ':id' => $id, ':tenant_id' => $tenantId, ':profile' => $profileId,
        ]);

        return $stmt->rowCount() === 1;
    }

    /** Out of the person's list until $until (UTC). False when it no longer waits for them. */
    public function later(int $tenantId, int $profileId, int $id, string $until): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE agent_questions SET snoozed_until = :until
              WHERE id = :id AND tenant_id = :tenant_id AND profile_id = :profile AND status = :open'
        );
        $stmt->execute([':until' => $until, ':id' => $id, ':tenant_id' => $tenantId, ':profile' => $profileId, ':open' => self::OPEN]);

        return $stmt->rowCount() === 1;
    }

    /**
     * What an assistant sees of its own questions, newest first: what waits, and
     * every answer it has not read yet. With $id, that one question whatever its
     * state. Only what was asked under the same name. Reading an answer marks it as read, before it is handed over.
     *
     * @return list<array<string, mixed>>
     */
    public function readOwn(int $tenantId, string $asker, int $profileId, ?int $id = null, ?AskerName $name = null): array
    {
        $own = 'tenant_id = :tenant_id AND agent_principal_id = :asker AND asker_key = :key AND profile_id = :profile' . ($id !== null ? ' AND id = :id' : '');
        $who = [':tenant_id' => $tenantId, ':asker' => $asker, ':key' => ($name ?? AskerName::none())->key, ':profile' => $profileId] + ($id !== null ? [':id' => $id] : []);

        $read = $this->db->prepare('UPDATE agent_questions SET read_at = :now WHERE ' . $own . ' AND status = :answered AND read_at IS NULL RETURNING id');
        $read->execute($who + [':now' => $this->now(), ':answered' => self::ANSWERED]);
        $new = array_map(intval(...), $read->fetchAll(PDO::FETCH_COLUMN));

        // Only now: from here on an answer that was marked can't change any more.
        $sql = 'SELECT ' . self::COLUMNS . ' FROM agent_questions WHERE ' . $own;
        if ($id === null) {
            $sql .= ' AND (status = :open' . ($new !== [] ? ' OR id IN (' . implode(', ', $new) . ')' : '') . ')';
            $who[':open'] = self::OPEN;
        }
        $stmt = $this->db->prepare($sql . ' ORDER BY id DESC');
        $stmt->execute($who);

        return array_map($this->normalize(...), array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** The assistant takes its own open question back. False when it no longer waits, or is not its own. */
    public function takeBack(int $tenantId, string $asker, int $profileId, int $id, ?AskerName $name = null): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE agent_questions SET status = :taken_back, open_slot = NULL, connection_slot = NULL
              WHERE id = :id AND tenant_id = :tenant_id AND agent_principal_id = :asker AND asker_key = :key AND profile_id = :profile AND status = :open'
        );
        $stmt->execute([':taken_back' => self::TAKEN_BACK, ':key' => ($name ?? AskerName::none())->key, ':id' => $id, ':tenant_id' => $tenantId, ':asker' => $asker, ':profile' => $profileId, ':open' => self::OPEN]);

        return $stmt->rowCount() === 1;
    }

    /** Whether the assistant behind a question can't read its answer any more. */
    public function askerIsGone(int $tenantId, int $profileId, string $asker): bool
    {
        return $this->gone($tenantId, $profileId, [$asker]) !== [];
    }

    /**
     * Mark what waits as counted by the notification about to go. Null when every
     * one was counted before, so nothing new is to be said.
     *
     * @return list<array<string, mixed>>|null what waits, for that notification
     */
    public function announce(int $tenantId, int $profileId): ?array
    {
        $waiting = $this->waitingFor($tenantId, $profileId);
        $new = array_column(array_filter($waiting, static fn (array $row): bool => $row['announced_at'] === null), 'id');
        if ($new === []) {
            return null;
        }
        $stmt = $this->db->prepare(
            'UPDATE agent_questions SET announced_at = :now
              WHERE tenant_id = :tenant_id AND profile_id = :profile AND announced_at IS NULL AND id IN (' . implode(', ', $new) . ')'
        );
        $stmt->execute([':now' => $this->now(), ':tenant_id' => $tenantId, ':profile' => $profileId]);

        return $stmt->rowCount() > 0 ? $waiting : null;
    }

    /** When a notification last counted a question of this person here (Unix time), or null. */
    public function lastAnnouncedAt(int $tenantId, int $profileId): ?int
    {
        $stmt = $this->db->prepare('SELECT MAX(announced_at) FROM agent_questions WHERE tenant_id = :tenant_id AND profile_id = :profile');
        $stmt->execute([':tenant_id' => $tenantId, ':profile' => $profileId]);
        $at = $stmt->fetchColumn();

        return is_string($at) ? (strtotime($at . ' UTC') ?: null) : null;
    }

    /**
     * Of these askers, those that can't read an answer any more: an agent the
     * person stopped using or the workspace archived, an app whose access was removed, a key that ended.
     *
     * @param list<string> $askers
     * @return list<string>
     */
    private function gone(int $tenantId, int $profileId, array $askers): array
    {
        $apps = new ConnectedApps($this->db);

        return array_values(array_filter(array_unique($askers), function (string $asker) use ($tenantId, $profileId, $apps): bool {
            $assignment = AgentAssignmentRepository::idFromPrincipal($asker);
            if ($assignment !== null) {
                $stmt = $this->db->prepare(
                    "SELECT 1 FROM agent_assignments a JOIN agents g ON g.id = a.agent_id AND g.tenant_id = a.tenant_id
                      WHERE a.id = :id AND a.tenant_id = :tenant_id AND a.profile_id = :profile AND a.revoked_at IS NULL AND g.status = 'active'"
                );
                $stmt->execute([':id' => $assignment, ':tenant_id' => $tenantId, ':profile' => $profileId]);

                return $stmt->fetchColumn() === false;
            }
            if ($apps->isRemoved($tenantId, $profileId, $asker)) {
                return true;
            }
            $stmt = $this->db->prepare(
                'SELECT 1 FROM mcp_tokens t
                  WHERE t.tenant_id = :tenant_id AND t.jti = :jti
                    AND (t.expires_at <= :now OR EXISTS (SELECT 1 FROM revoked_tokens r WHERE r.jti = t.jti))'
            );
            $stmt->execute([':tenant_id' => $tenantId, ':jti' => $asker, ':now' => $this->now()]);

            return $stmt->fetchColumn() !== false;
        }));
    }

    /** @param list<string> $options */
    private static function encode(array $options): string
    {
        return (string) json_encode($options, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', $this->clock !== null ? ($this->clock)() : time());
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalize(array $row): array
    {
        $text = static fn (string $column): ?string => $row[$column] === null ? null : (string) $row[$column];

        return [
            'id'                 => (int) $row['id'],
            'tenant_id'          => (int) $row['tenant_id'],
            'agent_principal_id' => (string) $row['agent_principal_id'],
            'asked_as'           => (string) $row['asked_as'],
            'profile_id'         => (int) $row['profile_id'],
            'question'           => (string) $row['question'],
            'reason'             => $text('reason'),
            'options'            => array_values(array_filter((array) json_decode((string) $row['options'], true), 'is_string')),
            'suggested'          => (int) $row['suggested'],
            'suggested_why'      => $text('suggested_why'),
            'not_checked'        => $text('not_checked'),
            'reason_against'     => $text('reason_against'),
            'link'               => $text('link'),
            'due_at'             => $text('due_at'),
            'urgent'             => DbBool::of($row['urgent']),
            'status'             => (string) $row['status'],
            'answer'             => $row['answer'] === null ? null : (int) $row['answer'],
            'note'               => $text('note'),
            'answered_at'        => $text('answered_at'),
            'read_at'            => $text('read_at'),
            'snoozed_until'      => $text('snoozed_until'),
            'announced_at'       => $text('announced_at'),
            'created_at'         => (string) $row['created_at'],
        ];
    }
}
