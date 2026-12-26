<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Whity\Core\Notification\NotificationDispatcher;

/**
 * Tells the person that something they approved, and that waited half an hour,
 * did not go (WHIT-2154). They have left the page by then, so without this they
 * would believe it went.
 */
final class NotSentNotice
{
    public const TYPE = 'agent.not_sent';

    public function __construct(
        private readonly NotificationDispatcher $notifications,
        private readonly ProposalSubjects $subjects,
    ) {
    }

    /** @param array<string, mixed> $proposal */
    public function tell(int $tenantId, int $profileId, array $proposal): void
    {
        $what = $this->subjects->one($tenantId, $proposal);
        $this->notifications->dispatch($tenantId, $profileId, self::TYPE, [
            'channels' => ['in_app', 'email'],
            'subject'  => $what !== null ? "Something you approved did not go: {$what}" : 'Something you approved did not go',
            'body'     => 'It was about to go, and it was stopped or cut off. Open it to see why before you try again.',
            'data'     => [
                'subjectAr'   => $what !== null ? "لم يُرسل شيء وافقتَ عليه: \u{2068}{$what}\u{2069}" : 'لم يُرسل شيء وافقتَ عليه',
                'bodyAr'      => 'كان على وشك الإرسال، ثم توقّف أو انقطع. افتحه لترى السبب قبل أن تحاول مرة أخرى.',
                'url'         => '/admin/approvals',
                'proposal_id' => (int) $proposal['id'],
            ],
        ]);
    }
}
