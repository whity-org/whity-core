<?php

declare(strict_types=1);

namespace Whity\Core\Notification;

use Psr\Log\LoggerInterface;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Notification\Push\PushTransport;
use Whity\Sdk\Hooks\Events;

/**
 * Tells the person's phone or browser that something waits for their approval,
 * beside the email ({@see AgentEmailNotifier}) and under the same kind
 * (`agent.needs_approval`), so "Agents asking you first" in Preferences ›
 * Notifications turns it off on push.
 *
 * - **Only opens the app**, on the request itself, or on the list when more
 *   than one waits. Nothing is approved from the notification.
 * - **One per workspace on the device.** The newest replaces the last and says
 *   how many wait. A sign-in approval stands alone: it can't wait its turn.
 * - The workspace's push switch, quiet hours and the limit on a burst are the
 *   dispatcher's and {@see PushTransport}'s, as for every kind.
 *
 * Push only: what waits is already in the Inbox's Waiting for me, so a person
 * with no device on gets no notice. Never breaks the proposal that caused it.
 */
final class AgentPushNotifier
{
    public const PAGE = '/admin/approvals';

    public function __construct(
        private readonly NotificationDispatcher $dispatcher,
        private readonly AgentProposalRepository $proposals,
        private readonly PushTransport $push,
        private readonly ?LoggerInterface $logger = null,
        /** @var (\Closure(string): ?string)|null an operation's name in Arabic, by its tool */
        private readonly ?\Closure $arabicNameOf = null,
    ) {
    }

    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen(Events::AGENT_PROPOSAL_CREATED, function (array $data, array $context = []): array {
            $this->proposalCreated($data);

            return $data;
        });
    }

    /** @param array<string, mixed> $data The `agent.proposal.created` payload. */
    public function proposalCreated(array $data): void
    {
        try {
            $this->notify(
                (int) ($data['tenant_id'] ?? 0),
                (int) ($data['proposal_id'] ?? 0),
                (int) ($data['on_behalf_of_profile_id'] ?? 0),
            );
        } catch (\Throwable $e) {
            $this->logger?->warning('[agents] needs-approval push failed: ' . $e->getMessage());
        }
    }

    private function notify(int $tenantId, int $proposalId, int $profileId): void
    {
        if ($tenantId <= 0 || $proposalId <= 0 || $profileId <= 0 || !$this->push->hasDevice($tenantId, $profileId)) {
            return;
        }
        $proposal = $this->proposals->find($proposalId, $tenantId);
        if ($proposal === null) {
            return;
        }
        $principal = (string) $proposal['agent_principal_id'];
        $tool = (string) $proposal['tool'];
        $agent = $this->proposals->agentNames($tenantId, [$principal])[$principal] ?? null;
        $name = (string) ($agent['name'] ?? 'An agent');
        $nameAr = (string) ($agent['nameAr'] ?? $agent['name'] ?? 'مساعد');

        $summary = trim((string) ($proposal['summary'] ?? ''));
        $what = $summary !== '' ? $summary : $tool;
        $whatAr = $this->arabicNameOf !== null ? (string) ($this->arabicNameOf)($tool) : '';
        if ($whatAr === '') {
            $whatAr = $what;
        } elseif (is_array($proposal['item_list']['items'] ?? null)) {
            $whatAr .= ' × ' . count($proposal['item_list']['items']);
        }

        $signIn = AgentEmailNotifier::isSignInApproval($tool);
        $waiting = $signIn ? 1 : max(1, $this->proposals->countWaiting($tenantId, $profileId));
        $this->dispatcher->dispatch($tenantId, $profileId, AgentEmailNotifier::TYPE_NEEDS_APPROVAL, [
            'channels' => [PushTransport::CHANNEL],
            'subject'  => $waiting > 1 ? "{$waiting} requests need your approval" : "{$name} needs your approval",
            'body'     => $waiting > 1 ? "{$name}: {$what}" : $what,
            'data'     => [
                'subjectAr'   => $waiting > 1 ? "طلبات تحتاج موافقتك: {$waiting}" : "طلب من \u{2068}{$nameAr}\u{2069} يحتاج موافقتك",
                'bodyAr'      => $waiting > 1 ? "\u{2068}{$nameAr}\u{2069}: {$whatAr}" : $whatAr,
                'url'         => $waiting > 1 ? self::PAGE : self::PAGE . '?proposal=' . $proposalId,
                'push_tag'    => $signIn ? 'approval' . $proposalId : 'approvals' . $tenantId,
                'proposal_id' => $proposalId,
            ],
        ]);
    }
}
