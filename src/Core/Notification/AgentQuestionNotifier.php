<?php

declare(strict_types=1);

namespace Whity\Core\Notification;

use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentQuestionRepository;
use Whity\Core\Agent\AskerName;
use Whity\Core\Notification\Push\PushTransport;
use Whity\Core\Queue\QueueService;
use Whity\Core\Store\SharedStoreInterface;

/**
 * Tells the person's phone or browser that an assistant asked them something
 * (WHIT-2274).
 *
 * - **One for half an hour.** The first question is told at once. What is asked
 *   in the half hour after it, by any assistant in the workspace, waits for its
 *   end and is told together: "3 questions wait for you".
 * - **Only opens the app**, on the question it names. Nothing is answered from it.
 * - Its own kind, `agent.question`, so "Questions from assistants" in
 *   Preferences turns it off alone. The workspace's push switch and quiet hours
 *   are the dispatcher's and {@see PushTransport}'s, as for every kind.
 *
 * Push only: the question is already in the Inbox.
 */
final class AgentQuestionNotifier
{
    public const TYPE = 'agent.question';
    public const PAGE = '/admin/inbox';
    public const TOGETHER_SECONDS = 1800;

    public function __construct(
        private readonly NotificationDispatcher $dispatcher,
        private readonly AgentQuestionRepository $questions,
        /** For the names of the assistants. */
        private readonly AgentProposalRepository $proposals,
        private readonly PushTransport $push,
        private readonly SharedStoreInterface $store,
        private readonly QueueService $queue,
    ) {
    }

    /** Something was asked: tell now, or with the others when the half hour is over. */
    public function asked(int $tenantId, int $profileId): void
    {
        if (!$this->push->hasDevice($tenantId, $profileId)) {
            return;
        }
        if ($this->store->increment(self::key($tenantId, $profileId), self::TOGETHER_SECONDS) === 1) {
            $this->tell($tenantId, $profileId);

            return;
        }
        // One job when this half hour is over, however many are asked in it.
        $last = $this->questions->lastAnnouncedAt($tenantId, $profileId) ?? time();
        $this->queue->dispatch(AgentQuestionsTogetherJob::NAME, ['tenant_id' => $tenantId, 'profile_id' => $profileId], [
            'tenant_id'       => $tenantId,
            // A little after, so the half hour is over for the counter as well.
            'delay'           => max(0, $last + self::TOGETHER_SECONDS - time()) + 5,
            'idempotency_key' => 'agent-questions:' . $tenantId . ':' . $profileId . ':' . $last,
        ]);
    }

    /** The half hour is over: tell what came in it, and start the next one. */
    public function together(int $tenantId, int $profileId): bool
    {
        // Another half hour began meanwhile. What told it told these too, and a newer one has its own job.
        if ($this->store->count(self::key($tenantId, $profileId)) > 0 || !$this->push->hasDevice($tenantId, $profileId) || !$this->tell($tenantId, $profileId)) {
            return false;
        }
        $this->store->increment(self::key($tenantId, $profileId), self::TOGETHER_SECONDS);

        return true;
    }

    /** What waits and no notification has counted, in one. Nothing when there is none. */
    private function tell(int $tenantId, int $profileId): bool
    {
        $waiting = $this->questions->announce($tenantId, $profileId);
        if ($waiting === null) {
            return false;
        }
        // The one to answer first: urgent, then the newest of those not told before.
        $new = array_values(array_filter($waiting, static fn (array $row): bool => $row['announced_at'] === null));
        $question = $new[0];
        $asker = $question['agent_principal_id'];
        $agent = $this->proposals->agentNames($tenantId, [$asker])[$asker] ?? null;
        $name = AskerName::beside((string) ($agent['name'] ?? 'An assistant'), $question['asked_as']);
        $nameAr = AskerName::beside((string) ($agent['nameAr'] ?? $agent['name'] ?? 'مساعد'), $question['asked_as'], true);
        $many = count($waiting);

        $this->dispatcher->dispatch($tenantId, $profileId, self::TYPE, [
            'channels' => [PushTransport::CHANNEL],
            'subject'  => $many > 1 ? "{$many} questions wait for you" : "{$name} asks you",
            'body'     => $many > 1 ? "{$name}: {$question['question']}" : $question['question'],
            'data'     => [
                'subjectAr'   => $many > 1 ? self::manyAr($many) : "سؤال من \u{2068}{$nameAr}\u{2069}",
                'bodyAr'      => $many > 1 ? "\u{2068}{$nameAr}\u{2069}: \u{2068}{$question['question']}\u{2069}" : $question['question'],
                'url'         => self::PAGE . '?question=' . $question['id'],
                'push_tag'    => 'questions' . $tenantId,
                'question_id' => $question['id'],
            ],
        ]);

        return true;
    }

    private static function manyAr(int $many): string
    {
        $last = $many % 100;

        return match (true) {
            $many === 2 => 'سؤالان بانتظارك',
            $last >= 3 && $last <= 10 => "{$many} أسئلة بانتظارك",
            $last >= 11 => "{$many} سؤالًا بانتظارك",
            default => "{$many} سؤال بانتظارك",
        };
    }

    private static function key(int $tenantId, int $profileId): string
    {
        return 'agent-questions:' . $tenantId . ':' . $profileId;
    }
}
