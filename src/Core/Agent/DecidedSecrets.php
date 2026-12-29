<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Core\Audit\SecretFields;

/**
 * Empties the secret fields of AI app requests nobody needs them for any more
 * (WHIT-2092). {@see DecidedSecretsJob} runs it hourly.
 *
 * - **Which rows:** a proposal once it was decided or ran out and nothing it did
 *   can be undone, an action once it was undone or its undo time is over, each
 *   an hour later. The conditions stand in the UPDATE too, so a row that
 *   changed since it was read is left alone.
 * - **What goes:** the secret values, wherever the row repeats them. What was
 *   asked, by whom, who decided and when stay. `emptied_at` is the mark: a row
 *   that has it is never run or undone again.
 * - **Cut off or run twice:** every row is one UPDATE of its own, and only the
 *   first of two changes it.
 * - **A row that can't be read or written** is left as it was, without the mark,
 *   and counted; the others go on. A lost connection stops the run.
 */
final class DecidedSecrets
{
    /** Well past the two minutes a decline can be taken back in. */
    private const WAIT_SECONDS = 3600;
    /** An approved request without an outcome, or a list with items left, is still running or stopped halfway: for a day it may go on. */
    private const CUT_OFF_SECONDS = 86400;
    private const BATCH = 200;
    private const MOST_BATCHES = 50;

    private const DUE_PROPOSALS = "agent_proposals.emptied_at IS NULL
        AND ((agent_proposals.status = 'waiting' AND agent_proposals.expires_at <= :ran_out)
          OR (agent_proposals.status IN ('declined', 'expired', 'undone') AND COALESCE(agent_proposals.decided_at, agent_proposals.expires_at) <= :decided)
          OR (agent_proposals.status = 'approved' AND agent_proposals.result IS NOT NULL AND agent_proposals.decided_at <= :ran)
          OR (agent_proposals.status = 'approved' AND agent_proposals.decided_at <= :cut_off))
        AND NOT EXISTS (SELECT 1 FROM agent_actions a
             WHERE a.proposal_id = agent_proposals.id AND a.tenant_id = agent_proposals.tenant_id
               AND a.status = 'done' AND a.undoable_until > :undo)";

    private const DUE_ACTIONS = "agent_actions.emptied_at IS NULL AND agent_actions.created_at <= :made
        AND (agent_actions.undoable_until IS NULL OR agent_actions.undoable_until <= :over
          OR (agent_actions.status = 'undone' AND agent_actions.undone_at <= :undone))";

    public function __construct(private readonly PDO $db, private readonly ?LoggerInterface $logger = null)
    {
    }

    /** @return array{cleared: int, bad: int} how many rows held something secret, and how many could not be done */
    public function clear(): array
    {
        $bad    = 0;
        $before = gmdate('Y-m-d H:i:s', time() - self::WAIT_SECONDS);

        $cleared = $this->each(
            'agent_proposals',
            'arguments, diff, item_list, result, summary, decline_reason',
            self::DUE_PROPOSALS,
            [':ran_out' => $before, ':decided' => $before, ':ran' => $before, ':undo' => $before, ':cut_off' => gmdate('Y-m-d H:i:s', time() - self::CUT_OFF_SECONDS)],
            self::proposal(...),
            $bad,
        ) + $this->each(
            'agent_actions',
            'arguments, inverse, undo_result, summary',
            self::DUE_ACTIONS,
            [':made' => $before, ':over' => $before, ':undone' => $before],
            self::action(...),
            $bad,
        );

        return ['cleared' => $cleared, 'bad' => $bad];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $marked
     * @return array<string, mixed>|null null: not yet
     */
    private static function proposal(array $row, array $marked): ?array
    {
        $list  = $row['item_list'];
        $items = is_array($list) && is_array($list['items'] ?? null) ? $list['items'] : [];
        if ($row['status'] === AgentProposalRepository::APPROVED && $row['decided_at'] > gmdate('Y-m-d H:i:s', time() - self::CUT_OFF_SECONDS)
            && array_intersect(array_column($items, 'status'), [ProposalList::WAITING, ProposalList::STARTED]) !== []) {
            // A list that stopped halfway may be run on.
            return null;
        }
        $given = ['call' => $row['arguments'], 'items' => array_column($items, 'arguments')];
        foreach ($items as $i => $item) {
            $list['items'][$i]['arguments'] = SecretFields::cover((array) ($item['arguments'] ?? []), $marked);
            if (isset($item['diff'])) {
                $list['items'][$i]['diff'] = SecretFields::without(SecretFields::coverRows($item['diff'], $marked), $given, $marked);
            }
            foreach (['name', 'message'] as $text) {
                if (isset($item[$text])) {
                    $list['items'][$i][$text] = SecretFields::without($item[$text], $given, $marked);
                }
            }
        }

        return [
            'arguments'      => SecretFields::cover((array) $row['arguments'], $marked),
            'diff'           => SecretFields::without(SecretFields::coverRows($row['diff'], $marked), $given, $marked),
            'item_list'      => $list,
            'result'         => SecretFields::without($row['result'], $given, $marked),
            'summary'        => SecretFields::without($row['summary'], $given, $marked),
            'decline_reason' => SecretFields::without($row['decline_reason'], $given, $marked),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $marked
     * @return array<string, mixed>
     */
    private static function action(array $row, array $marked): array
    {
        $given   = ['call' => $row['arguments'], 'undo' => $row['inverse']];
        $inverse = is_array($row['inverse']) ? SecretFields::cover($row['inverse'], $marked) : $row['inverse'];
        if (is_array($inverse) && is_array($inverse['watch'] ?? null)) {
            // By path (`/settings/password`), so each part of it is a name.
            foreach ($inverse['watch'] as $path => $value) {
                $names = array_fill_keys(explode('/', trim((string) $path, '/')), $value);
                if (SecretFields::cover($names, $marked) !== $names) {
                    $inverse['watch'][$path] = SecretFields::COVERED;
                    $given['undo'][$path]    = ['password' => $value];
                }
            }
        }

        return [
            'arguments'   => SecretFields::cover((array) $row['arguments'], $marked),
            'inverse'     => SecretFields::without($inverse, $given, $marked),
            'undo_result' => SecretFields::without($row['undo_result'], $given, $marked),
            'summary'     => SecretFields::without($row['summary'], $given, $marked),
        ];
    }

    /**
     * @param array<string, string>                                                   $when
     * @param \Closure(array<string, mixed>, list<string>): (array<string, mixed>|null) $clean the row's columns without their secrets; null: not yet
     */
    private function each(string $table, string $columns, string $isDue, array $when, \Closure $clean, int &$bad): int
    {
        // A clean-up of finished requests across all workspaces; each row is changed in its own.
        $due = $this->db->prepare("SELECT * FROM {$table} WHERE {$isDue} AND id > :after ORDER BY id LIMIT " . self::BATCH);

        $found = 0;
        $after = 0;
        for ($batch = 0; $batch < self::MOST_BATCHES; $batch++) {
            $due->execute([':after' => $after] + $when);
            $rows = $due->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                try {
                    $found += $this->one($table, explode(', ', $columns), $isDue, $when, $row, $clean) ? 1 : 0;
                } catch (\Throwable $e) {
                    // Only a value the database refuses belongs to this row; anything else it says ends the run.
                    if ($e instanceof \PDOException && !in_array(substr((string) $e->getCode(), 0, 2), ['22', '23'], true)) {
                        throw $e;
                    }
                    $bad++;
                    // Which row, and never what it holds: the error's own words may quote it.
                    $this->logger?->warning("[agents] the secret fields of {$table} {$after} could not be emptied");
                }
            }
            if (count($rows) < self::BATCH) {
                break;
            }
        }

        return $found;
    }

    /**
     * @param list<string>          $columns
     * @param array<string, string> $when
     * @param array<string, mixed>  $row
     * @param \Closure(array<string, mixed>, list<string>): (array<string, mixed>|null) $clean
     * @return bool whether it held something secret, and is emptied now
     */
    private function one(string $table, array $columns, string $isDue, array $when, array $row, \Closure $clean): bool
    {
        $was = $row;
        foreach ($columns as $column) {
            if (!self::isText($column) && is_string($row[$column])) {
                $was[$column] = json_decode($row[$column], true, flags: JSON_THROW_ON_ERROR);
            }
        }
        $names   = is_string($row['covered_fields']) ? json_decode($row['covered_fields'], true) : null;
        $emptied = $clean($was, array_values(array_filter(is_array($names) ? $names : [], 'is_string')));
        if ($emptied === null) {
            return false;
        }
        $set    = [];
        $values = [':id' => (int) $row['id'], ':tenant_id' => (int) $row['tenant_id']] + $when;
        foreach ($emptied as $column => $value) {
            // Only what changed is written, so a row without secrets stays as it was, to the letter.
            if ($value !== $was[$column]) {
                $set[]                = "{$column} = :{$column}";
                $values[":{$column}"] = self::isText($column) ? $value : json_encode(
                    self::shaped($value, json_decode((string) $row[$column])),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
                );
            }
        }
        $held = $set !== [];
        if ($held && $table === 'agent_proposals') {
            // A hash of the arguments says something about a short secret.
            $set[] = 'arguments_hash = NULL';
        }
        $set[]  = 'emptied_at = NOW()';
        if ($table === 'agent_proposals') {
            // WHIT-2154: what waited a day and never went doesn't go any more.
            $set[] = 'held = NULL';
        }
        $update = $this->db->prepare("UPDATE {$table} SET " . implode(', ', $set) . " WHERE id = :id AND tenant_id = :tenant_id AND {$isDue}");
        $update->execute($values);

        return $held && $update->rowCount() === 1;
    }

    /** An object stays an object, also an empty one, as it was stored. */
    private static function shaped(mixed $value, mixed $stored): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $of  = is_object($stored) ? get_object_vars($stored) : (is_array($stored) ? $stored : []);
        $out = [];
        foreach ($value as $key => $one) {
            $out[$key] = self::shaped($one, $of[$key] ?? null);
        }

        return is_object($stored) ? (object) $out : $out;
    }

    private static function isText(string $column): bool
    {
        return $column === 'summary' || $column === 'decline_reason';
    }
}
