<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;

/**
 * Says what happened in learning (SDK 1.272, design 57 section 10). Called
 * once the change is saved; a listener never undoes it. No payload names a
 * learner's results: a submitted test says how many questions, not how well.
 */
final class LearningEvents
{
    public function __construct(private readonly HookManager $hooks)
    {
    }

    public function itemPublished(int $tenantId, int $courseId, int $itemId, int $versionId, ?int $actor): void
    {
        $this->tell(Events::LEARN_ITEM_PUBLISHED, ['tenant_id' => $tenantId, 'course_id' => $courseId, 'item_id' => $itemId, 'version_id' => $versionId, 'acting_profile_id' => $actor]);
    }

    public function sessionSubmitted(int $tenantId, int $courseId, int $sessionId, string $mode, int $questions): void
    {
        $this->tell(Events::LEARN_SESSION_SUBMITTED, ['tenant_id' => $tenantId, 'course_id' => $courseId, 'session_id' => $sessionId, 'mode' => $mode, 'questions' => $questions]);
    }

    public function enrolmentCreated(int $tenantId, int $courseId, int $contactId, ?string $group, ?int $actor): void
    {
        $this->tell(Events::LEARN_ENROLMENT_CREATED, ['tenant_id' => $tenantId, 'course_id' => $courseId, 'contact_id' => $contactId, 'group' => $group, 'acting_profile_id' => $actor]);
    }

    /** @param array<string, mixed> $payload */
    private function tell(string $event, array $payload): void
    {
        try {
            $this->hooks->dispatch($event, $payload);
            $this->hooks->dispatchAsync($event . '.async', $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[learning] ' . $event . ' could not be told', $e);
        }
    }
}
