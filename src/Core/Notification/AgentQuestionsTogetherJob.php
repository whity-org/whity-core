<?php

declare(strict_types=1);

namespace Whity\Core\Notification;

use Whity\Sdk\JobInterface;

/**
 * Tells a person, in one notification, what assistants asked them in the half
 * hour after the last one (WHIT-2274). Queued by {@see AgentQuestionNotifier}.
 */
final class AgentQuestionsTogetherJob implements JobInterface
{
    public const NAME = 'core.agents.questions_together';

    /** @param \Closure(int, int): bool $tell {@see AgentQuestionNotifier::together()} */
    public function __construct(private readonly \Closure $tell)
    {
    }

    public function handle(array $payload): array
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $profileId = (int) ($payload['profile_id'] ?? 0);
        if ($tenantId <= 0 || $profileId <= 0) {
            return ['status' => 'skipped'];
        }

        return ['status' => ($this->tell)($tenantId, $profileId) ? 'told' : 'nothing new'];
    }
}
