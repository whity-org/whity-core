<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Closure;
use Throwable;
use Whity\Core\Audit\SecretFields;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Taskaat\TaskProposalPreviews;

/**
 * What the server says about a proposal beside the call itself (WHIT-2154): its
 * kind, whether it can wait before it goes, and what is known about its amount.
 */
final class ProposalChecks
{
    /** @param Closure(string): ?string $routeOf tool name => the path of the route it runs, or null */
    public function __construct(
        private readonly Closure $routeOf,
        private readonly ProposalAmounts $amounts,
        /** Whether something runs what waited. Without it nothing may wait, and no client may offer it. */
        private readonly bool $canHold = true,
        /** @var (Closure(int, int, string): bool)|null whether a person has a permission now: workspace, person, permission. Without it nothing is compared with earlier records */
        private readonly ?Closure $may = null,
        /** @var (Closure(string): ?string)|null tool name => the method of the route it runs, or null */
        private readonly ?Closure $methodOf = null,
    ) {
    }

    /**
     * The keys an approval card gets.
     *
     * @param array<string, mixed> $proposal as {@see AgentProposalRepository} answers it
     * @return array{kind: ?string, holdSeconds: ?int, amount: ?array<string, mixed>, fingerprint: ?string, listFacts: ?array<string, mixed>}
     */
    public function of(array $proposal): array
    {
        $waiting = $proposal['status'] === AgentProposalRepository::WAITING;
        $calls   = $waiting ? $this->callsRead($proposal) : null;

        return [
            'kind'        => $this->kind($proposal),
            'holdSeconds' => $this->mayWait($proposal) ? ProposalKind::HOLD_SECONDS : null,
            // Only while somebody still decides: afterwards it would compare with itself.
            'amount'      => $proposal['item_list'] === null && $waiting ? $this->amountOf($proposal) : null,
            'fingerprint' => $calls === null ? null : self::hashOf($proposal, $calls),
            'listFacts'   => $waiting && $proposal['item_list'] !== null ? $this->listFacts($proposal, $calls) : null,
        ];
    }

    /**
     * What a list says before its items are read (WHIT-2294), from core's own record
     * of the operation and never from the assistant's words: where all of it goes, and
     * for each item what it does and one value for what the person reads of it. Two
     * different values mean the item, or the record it acts on, is not what they read.
     *
     * @param array<string, mixed>            $proposal
     * @param list<array<string, mixed>>|null $calls
     * @return array{place: ?string, items: list<array<string, mixed>>}
     */
    private function listFacts(array $proposal, ?array $calls): array
    {
        $tool  = (string) $proposal['tool'];
        $path  = ($this->routeOf)($tool);
        $how   = $this->methodOf === null ? null : ($this->methodOf)($tool);
        $items = [];
        foreach (array_values($proposal['item_list']['items']) as $i => $item) {
            $arguments = (array) $item['arguments'];
            $items[]   = ['item' => $i + 1]
                + ProposalEffects::of($tool, $path, $how, $arguments, $proposal['permissions'], $proposal['undo_window_seconds'])
                + [
                    'highPriority' => ProposalEffects::isHighPriority($tool, $arguments),
                    'fingerprint'  => $calls === null ? null : self::hashOf($proposal, [$calls[$i]]),
                ];
        }

        return ['place' => TaskProposalPreviews::placeOf($tool, array_column($proposal['item_list']['items'], 'diff')), 'items' => $items];
    }

    /**
     * One value for what the person reads before they decide: the operation, what
     * it is given, what the card shows it changes, and the record it acts on as it
     * is now. An app sends back the one it showed; another now means the person
     * read something else. Null when that can't be read just now.
     *
     * Secrets are in it as the card shows them, covered: a value an app gets must
     * not be something to try guesses against.
     *
     * @param array<string, mixed> $proposal
     */
    public function fingerprint(array $proposal): ?string
    {
        $calls = $this->callsRead($proposal);

        return $calls === null ? null : self::hashOf($proposal, $calls);
    }

    /**
     * @param array<string, mixed>       $proposal
     * @param list<array<string, mixed>> $calls
     */
    private static function hashOf(array $proposal, array $calls): ?string
    {
        try {
            return RouteSubjectVersionRepository::hash(['tool' => (string) $proposal['tool'], 'calls' => $calls]);
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure("[ProposalChecks] proposal {$proposal['id']}", $e);

            return null;
        }
    }

    /**
     * Each call as the card shows it, with the record it acts on as it is now; null when that can't be read.
     *
     * @param array<string, mixed> $proposal
     * @return list<array<string, mixed>>|null
     */
    private function callsRead(array $proposal): ?array
    {
        $path   = ($this->routeOf)((string) $proposal['tool']);
        $tenant = (int) $proposal['tenant_id'];
        $marked = $proposal['secret_fields'] ?? [];
        $calls  = $proposal['item_list'] === null
            ? [['arguments' => $proposal['arguments'], 'diff' => $proposal['diff'], 'version' => $proposal['item_version']]]
            : $proposal['item_list']['items'];
        try {
            return array_map(fn (array $call): array => [
                'arguments' => SecretFields::cover((array) $call['arguments'], $marked),
                'diff'      => SecretFields::coverRows($call['diff'] ?? null, $marked),
                'asked_for' => $call['version'] ?? null,
                'record'    => $this->amounts->state($tenant, $path, (array) $call['arguments']),
            ], array_values($calls));
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure("[ProposalChecks] proposal {$proposal['id']}", $e);

            return null;
        }
    }

    /** @param array<string, mixed> $proposal */
    public function mayWait(array $proposal): bool
    {
        return $this->canHold && ProposalKind::canWait($this->kind($proposal));
    }

    /**
     * The first total that isn't what its lines add up to, among the calls about to run.
     *
     * @param list<array<string, mixed>> $calls the arguments of each
     * @return array{total: string, lines: string}|null
     */
    public function mismatch(int $tenantId, string $tool, array $calls, ?int $reader = null): ?array
    {
        $path = ($this->routeOf)($tool);
        foreach ($calls as $arguments) {
            $found = $this->amounts->of($tenantId, $path, $arguments, reader: $reader)['mismatch'] ?? null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $proposal */
    public function unusual(array $proposal): bool
    {
        return ($this->amountOf($proposal)['unusual'] ?? []) !== [];
    }

    /**
     * @param array<string, mixed> $proposal
     * @return array<string, mixed>|null
     */
    private function amountOf(array $proposal): ?array
    {
        $tenantId = (int) $proposal['tenant_id'];
        $may      = $this->may;

        return $this->amounts->of(
            $tenantId,
            ($this->routeOf)((string) $proposal['tool']),
            (array) $proposal['arguments'],
            $may === null ? null : static fn (string $permission): bool => $may($tenantId, (int) $proposal['on_behalf_of_profile_id'], $permission),
            (int) $proposal['on_behalf_of_profile_id'],
        );
    }

    /** @param array<string, mixed> $proposal */
    private function kind(array $proposal): ?string
    {
        return ProposalKind::of(
            ($this->routeOf)((string) $proposal['tool']),
            ProposalTier::of($proposal['permissions'], $proposal['undo_window_seconds']),
        );
    }
}
