<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Psr\Log\LoggerInterface;
use Whity\Core\Queue\QueueService;
use Whity\Sdk\JobInterface;

/**
 * Finds approvals that were to go and never did (WHIT-2154). One is approved
 * first and queued after, so a server that stops in between, or a job that used
 * up its tries, would leave it behind while the person believes it went.
 * `schedule:run` queues this every five minutes.
 *
 * Each one found gets a job of its own again, so one that fails never holds up
 * the others. That job makes every check anew and claims the row first: it goes
 * once at most, one that was cut off ends as "we don't know", and one that is
 * far too late goes back to the person.
 */
final class HeldProposalSweepJob implements JobInterface
{
    public const NAME = 'core.agents.held_proposal_sweep';

    /** Left alone this long: a job's own three tries are over in about five minutes. */
    public const LATE_SECONDS = 600;

    /** The most queued in one round; the oldest come first and the rest in the next round. */
    public const LIMIT = 100;

    /** @param \Closure(): AgentProposalRepository $proposals built on the first run */
    public function __construct(private readonly \Closure $proposals, private readonly QueueService $queue, private readonly LoggerInterface $logger)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{queued: int, more: bool}
     */
    public function handle(array $payload): array
    {
        $found = ($this->proposals)()->leftBehind(self::LATE_SECONDS, self::LIMIT + 1);
        $more  = count($found) > self::LIMIT;
        // One new job in ten minutes for each, however often this runs.
        $round  = (string) intdiv(time(), self::LATE_SECONDS);
        $queued = 0;
        foreach (array_slice($found, 0, self::LIMIT) as $one) {
            try {
                if (HeldProposalJob::scheduleAgain($this->queue, $one['tenant_id'], $one['id'], $one['run_after'], $round)) {
                    $queued++;
                    $this->logger->warning('[agents] an approval that was to go never did; it is queued again', ['proposal_id' => $one['id'], 'tenant_id' => $one['tenant_id'], 'run_after' => $one['run_after']]);
                }
            } catch (\Throwable $e) {
                // The others still go; this one is found again next round.
                $this->logger->error('[agents] an approval that was left behind could not be queued', ['proposal_id' => $one['id'], 'tenant_id' => $one['tenant_id'], 'error' => $e::class]);
            }
        }
        if ($more) {
            $this->logger->warning('[agents] more approvals were left behind than one round takes; the rest wait for the next', ['limit' => self::LIMIT]);
        }

        return ['queued' => $queued, 'more' => $more];
    }
}
