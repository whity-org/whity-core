<?php

declare(strict_types=1);

namespace Whity\Core\Taskaat;

use Closure;
use Whity\Core\Agent\ProposalDoubts;
use Whity\Mcp\Tools\ProposalDiffRegistry;

/**
 * What a new task says and where it goes, for the person who approves it
 * (WHIT-2294). The project goes by the name Taskaat has for it, never by what
 * the assistant calls it; when Taskaat doesn't say, the row is left out and the
 * task can still be decided. Everything the call sends is on the card as well.
 *
 * Not a plugin's preview: those run in a transaction that is taken back, and
 * reading from Taskaat may renew the workspace's connection, which must be kept.
 */
final class TaskProposalPreviews
{
    public const TOOL    = 'taskaat_create_task';
    public const PROJECT = 'project';

    /** Seconds the boards of one workspace are remembered: a list asks once for each of its tasks. */
    private const REMEMBER = 30;

    /** @var array{tenant: int, at: int, boards: array<array-key, mixed>}|null the last workspace's only */
    private ?array $last = null;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @param (Closure(): int)|null $clock seconds; the time by default */
    public function __construct(private readonly TaskaatClient $client, ?Closure $clock = null)
    {
        $this->clock = $clock ?? time(...);
    }

    public function registerOn(ProposalDiffRegistry $previews): void
    {
        $previews->register(self::TOOL, fn (array $arguments, int $tenantId): ?array => $this->newTask($arguments, $tenantId));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return list<array{label: string, after: string}>|null
     */
    public function newTask(array $arguments, int $tenantId): ?array
    {
        // Plain text: no controls, and no marks that turn the direction of what stands after them.
        $title = ProposalDoubts::line($arguments['text'] ?? null);
        if ($title === null) {
            return null;
        }
        $project = is_string($arguments['project_id'] ?? null) ? $this->projectName($tenantId, trim($arguments['project_id'])) : null;

        return [['label' => 'title', 'after' => $title], ...($project === null ? [] : [['label' => self::PROJECT, 'after' => $project]])];
    }

    /**
     * The one project all of a list's tasks go to, or null.
     *
     * @param array<array-key, mixed> $diffs one per item
     */
    public static function placeOf(string $tool, array $diffs): ?string
    {
        if ($tool !== self::TOOL || $diffs === []) {
            return null;
        }
        $names = [];
        foreach ($diffs as $diff) {
            $row     = is_array($diff) ? ($diff[1] ?? null) : null;
            $names[] = is_array($row) && ($row['label'] ?? null) === self::PROJECT && is_string($row['after'] ?? null) ? $row['after'] : null;
        }

        return count(array_unique($names, SORT_REGULAR)) === 1 ? $names[0] : null;
    }

    private function projectName(int $tenantId, string $project): ?string
    {
        if ($project === '') {
            return null;
        }
        foreach ($this->boards($tenantId) as $board) {
            if (!is_array($board) || !is_string($board['name'] ?? null) || trim($board['name']) === '') {
                continue;
            }
            foreach (['id', 'prefix', 'slug'] as $key) {
                if (is_string($board[$key] ?? null) && strcasecmp($board[$key], $project) === 0) {
                    return trim($board['name']);
                }
            }
        }

        return null;
    }

    /** @return array<array-key, mixed> */
    private function boards(int $tenantId): array
    {
        $now = ($this->clock)();
        if ($this->last === null || $this->last['tenant'] !== $tenantId || $now - $this->last['at'] >= self::REMEMBER) {
            try {
                $answer = $this->client->callJson($tenantId, 'list_boards', []);
                $boards = $answer['boards'] ?? $answer['projects'] ?? [];
            } catch (TaskaatException) {
                $boards = [];
            }
            $this->last = ['tenant' => $tenantId, 'at' => $now, 'boards' => is_array($boards) ? $boards : []];
        }

        return $this->last['boards'];
    }
}
