<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Whity\Core\Queue\QueueService;
use Whity\Sdk\JobInterface;

/**
 * Sends what waited after its approval (WHIT-2154). Queued when the person
 * approves, for the moment they were told. Does nothing when it was taken back
 * meanwhile, or taken back and approved again: that one has its own job.
 */
final class HeldProposalJob implements JobInterface
{
    public const NAME = 'core.agents.held_proposal';

    /** Look again after this long whether a run that was cut off has an outcome. */
    private const LOOK_AGAIN_SECONDS = 660;

    /**
     * @param \Closure(int, int, string): string $run {@see \Whity\Api\AgentProposalsApiHandler::runHeld()}
     */
    public function __construct(private readonly \Closure $run, private readonly QueueService $queue)
    {
    }

    /** @param string $until when it goes, in UTC */
    public static function schedule(QueueService $queue, int $tenantId, int $proposalId, string $until, ?int $delay = null): void
    {
        $queue->dispatch(
            self::NAME,
            ['tenant_id' => $tenantId, 'proposal_id' => $proposalId, 'until' => $until],
            [
                'tenant_id'       => $tenantId,
                'delay'           => $delay ?? max(0, (int) strtotime($until . ' UTC') - time()) + 1,
                'idempotency_key' => 'agent-held:' . $proposalId . ':' . $until . ($delay !== null ? ':again' : ''),
                'max_attempts'    => 3,
            ],
        );
    }

    /**
     * Queue one that was left behind again, for now ({@see HeldProposalSweepJob}).
     *
     * @param string $until when it was to go, in UTC
     * @param string $round at most one new job for each round
     */
    public static function scheduleAgain(QueueService $queue, int $tenantId, int $proposalId, string $until, string $round): bool
    {
        return $queue->dispatch(
            self::NAME,
            ['tenant_id' => $tenantId, 'proposal_id' => $proposalId, 'until' => $until],
            [
                'tenant_id'       => $tenantId,
                'idempotency_key' => 'agent-held:' . $proposalId . ':' . $until . ':left:' . $round,
                'max_attempts'    => 3,
            ],
        ) !== null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $tenantId   = (int) ($payload['tenant_id'] ?? 0);
        $proposalId = (int) ($payload['proposal_id'] ?? 0);
        $until      = is_string($payload['until'] ?? null) ? $payload['until'] : '';
        if ($tenantId <= 0 || $proposalId <= 0 || $until === '') {
            return ['skipped' => 'bad payload'];
        }

        $outcome = ($this->run)($tenantId, $proposalId, $until);
        if ($outcome === 'running') {
            self::schedule($this->queue, $tenantId, $proposalId, $until, self::LOOK_AGAIN_SECONDS);
        }

        return ['outcome' => $outcome];
    }
}
