<?php

declare(strict_types=1);

namespace Whity\Core\Taskaat;

use PDO;
use Whity\Core\Log\ScrubbedErrorLog;

/**
 * Who said what "done" means for a task (WHIT-2200). Taskaat takes every save that comes
 * from Whity for an assistant's, so Whity keeps who it was: one row a task, about the
 * rules exactly as Taskaat gave them back after the save.
 *
 * A person's name is written in two places only: the window's own save, made by a person
 * signed in, and a person's approval of an assistant's request. The tool an assistant
 * calls can say nothing but "assistant". Nothing is written unless what Taskaat holds
 * now is what that save sent, so a save that came between is never put in a person's name.
 *
 * Read with both the fingerprint of the rules and Taskaat's time for them: when either
 * differs, the rules changed since, and nobody is named.
 */
final class TaskRulesSetBy
{
    private const PERSON = 'person';
    private const ASSISTANT = 'assistant';

    public function __construct(
        private readonly PDO $db,
        private readonly TaskaatClient $client,
    ) {
    }

    /**
     * After a person's own save.
     *
     * @param array<string, mixed> $record the task as read back after it
     * @param list<mixed>          $sent   the rules that were saved
     */
    public function person(int $tenantId, int $profileId, array $record, array $sent): void
    {
        $this->save($tenantId, self::PERSON, $profileId, $record, $sent);
    }

    /**
     * After an approved request ran: the person approved these very words.
     *
     * @param array<string, mixed> $arguments what ran
     */
    public function approved(int $tenantId, int $profileId, string $toolName, array $arguments): void
    {
        if (TaskaatTools::setsRules($toolName)) {
            $this->readBack($tenantId, self::PERSON, $profileId, $arguments);
        }
    }

    /**
     * After an assistant's save, approved or not.
     *
     * @param array<string, mixed> $arguments what ran
     */
    public function assistant(int $tenantId, array $arguments): void
    {
        $this->readBack($tenantId, self::ASSISTANT, null, $arguments);
    }

    /**
     * What can be said about the rules a task has now; null when it has none.
     *
     * @param array<string, mixed> $record from get_task_record
     * @return array{state: string, name: string|null, at: string|null}|null
     */
    public function of(int $tenantId, array $record): ?array
    {
        if (array_key_exists('contract', $record) && $record['contract'] === null) {
            return null;
        }
        $rules = self::rulesOf($record);
        if ($rules === null || !is_string($record['id'] ?? null)) {
            return self::state('unreadable');
        }
        if ($rules === []) {
            return null;
        }

        $statement = $this->db->prepare(
            'SELECT r.set_by, r.fingerprint, r.edited_at, r.saved_at, p.display_name
               FROM task_rules_set_by r LEFT JOIN profiles p ON p.id = r.profile_id
              WHERE r.tenant_id = :tid AND r.task_id = :task'
        );
        $statement->execute([':tid' => $tenantId, ':task' => $record['id']]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return self::state('not_recorded');
        }
        if (!hash_equals((string) $row['fingerprint'], self::fingerprint($rules)) || $row['edited_at'] !== self::editedAt($record)) {
            return self::state('changed_since');
        }

        return self::state(
            (string) $row['set_by'],
            $row['set_by'] === self::PERSON && is_string($row['display_name']) ? $row['display_name'] : null,
            gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($row['saved_at'] . ' UTC')),
        );
    }

    /** @return array{state: string, name: string|null, at: string|null} */
    private static function state(string $state, ?string $name = null, ?string $at = null): array
    {
        return ['state' => $state, 'name' => $name, 'at' => $at];
    }

    /** @param array<string, mixed> $arguments */
    private function readBack(int $tenantId, string $by, ?int $profileId, array $arguments): void
    {
        $sent = is_array($arguments['contract'] ?? null) ? ($arguments['contract']['rules'] ?? null) : null;
        if (!is_string($arguments['task_id'] ?? null) || !is_array($sent)) {
            return;
        }
        try {
            $record = $this->client->callJson($tenantId, 'get_task_record', ['task_id' => $arguments['task_id']]);
        } catch (TaskaatException) {
            // The save is made; the rules then read as changed since, or as not recorded.
            return;
        }
        $this->save($tenantId, $by, $profileId, $record, array_values($sent));
    }

    /**
     * @param array<string, mixed> $record
     * @param list<mixed>          $sent
     */
    private function save(int $tenantId, string $by, ?int $profileId, array $record, array $sent): void
    {
        $rules = self::rulesOf($record);
        $editedAt = self::editedAt($record);
        if ($rules === null || $rules === [] || $editedAt === null || !is_string($record['id'] ?? null) || !self::same($sent, $rules)) {
            return;
        }
        try {
            $this->db->prepare(
                'INSERT INTO task_rules_set_by (tenant_id, task_id, set_by, profile_id, fingerprint, edited_at, saved_at)
                 VALUES (:tid, :task, :by, :profile, :print, :edited, :now)
                 ON CONFLICT (tenant_id, task_id) DO UPDATE
                    SET set_by = EXCLUDED.set_by, profile_id = EXCLUDED.profile_id, fingerprint = EXCLUDED.fingerprint,
                        edited_at = EXCLUDED.edited_at, saved_at = EXCLUDED.saved_at'
            )->execute([
                ':tid' => $tenantId, ':task' => $record['id'], ':by' => $by, ':profile' => $profileId,
                ':print' => self::fingerprint($rules), ':edited' => $editedAt, ':now' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // The rules are saved in Taskaat; without the row nobody is named.
            ScrubbedErrorLog::failure('[Taskaat] who set the rules of a task could not be kept', $e);
        }
    }

    /**
     * The rules in one fixed form, or null when Taskaat's answer can't be read.
     *
     * @param array<string, mixed> $record
     * @return list<array<string, string|null>>|null
     */
    private static function rulesOf(array $record): ?array
    {
        $rules = is_array($record['contract'] ?? null) ? ($record['contract']['rules'] ?? null) : null;
        if (!is_array($rules)) {
            return null;
        }
        $out = [];
        foreach ($rules as $rule) {
            if (!is_array($rule) || !is_string($rule['id'] ?? null) || !is_string($rule['rule'] ?? null)) {
                return null;
            }
            $fixed = [];
            foreach (['id', 'label', 'rule', 'description', 'kind', 'severity'] as $key) {
                $value = $rule[$key] ?? null;
                if ($value !== null && !is_string($value)) {
                    return null;
                }
                $fixed[$key] = $value;
            }
            $out[] = $fixed;
        }

        return $out;
    }

    /** @param array<string, mixed> $record */
    private static function editedAt(array $record): ?string
    {
        $at = is_array($record['contract'] ?? null) ? ($record['contract']['edited_at'] ?? null) : null;

        return is_string($at) && $at !== '' && strlen($at) <= 64 ? $at : null;
    }

    /** @param list<array<string, string|null>> $rules */
    private static function fingerprint(array $rules): string
    {
        return hash('sha256', json_encode($rules, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Whether Taskaat holds the rules that were sent. It fills in an id and a label nobody
     * gave: the label with the start of the rule. Anything else that differs is a no.
     *
     * @param list<mixed>                      $sent
     * @param list<array<string, string|null>> $held
     */
    private static function same(array $sent, array $held): bool
    {
        if (count($sent) !== count($held)) {
            return false;
        }
        foreach ($held as $i => $rule) {
            $asked = $sent[$i];
            if (!is_array($asked)) {
                return false;
            }
            $label = ($asked['label'] ?? '') === '' ? null : $asked['label'];
            $id = ($asked['id'] ?? '') === '' ? 'r' . ($i + 1) : $asked['id'];
            if (($asked['rule'] ?? null) !== $rule['rule']
                || $id !== $rule['id']
                || ($label === null ? !str_starts_with((string) $rule['rule'], (string) $rule['label']) : $label !== $rule['label'])
                || (($asked['description'] ?? '') === '' ? null : $asked['description']) !== $rule['description']
                || (($asked['kind'] ?? null) === 'check' ? 'check' : 'judgment') !== $rule['kind']
                || (($asked['severity'] ?? null) === 'warning' ? 'warning' : 'blocker') !== $rule['severity']) {
                return false;
            }
        }

        return true;
    }
}
