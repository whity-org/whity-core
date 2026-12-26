<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Closure;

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
    ) {
    }

    /**
     * The keys an approval card gets.
     *
     * @param array<string, mixed> $proposal as {@see AgentProposalRepository} answers it
     * @return array{kind: ?string, holdSeconds: ?int, amount: ?array<string, mixed>}
     */
    public function of(array $proposal): array
    {
        return [
            'kind'        => $this->kind($proposal),
            'holdSeconds' => $this->mayWait($proposal) ? ProposalKind::HOLD_SECONDS : null,
            // Only while somebody still decides: afterwards it would compare with itself.
            'amount'      => $proposal['item_list'] === null && $proposal['status'] === AgentProposalRepository::WAITING
                ? $this->amounts->of((int) $proposal['tenant_id'], ($this->routeOf)((string) $proposal['tool']), (array) $proposal['arguments'])
                : null,
        ];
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
    public function mismatch(int $tenantId, string $tool, array $calls): ?array
    {
        $path = ($this->routeOf)($tool);
        foreach ($calls as $arguments) {
            $found = $this->amounts->of($tenantId, $path, $arguments)['mismatch'] ?? null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $proposal */
    public function unusual(array $proposal): bool
    {
        return ($this->amounts->of((int) $proposal['tenant_id'], ($this->routeOf)((string) $proposal['tool']), (array) $proposal['arguments'])['unusual'] ?? []) !== [];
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
