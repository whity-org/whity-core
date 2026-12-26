<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;
use Throwable;
use Whity\Core\Audience\ActiveMemberFilter;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Routing\ResolvedRecipient;

/**
 * Who hears that an administrator moved an approval (WHIT-2133), once each: the
 * person it was with and whoever sent it. The new person hears that it waits for
 * them ({@see RoutingNotifications}).
 *
 * Whoever moves one to themselves is seen doing it: the sender is told so, and
 * the other administrators get one notice. That one names no title, because an
 * administrator may not be allowed to read the item.
 *
 * The reason is on the record, never in a notice. Whoever sent a form reads who
 * has it only where the workspace shows reviewers' names. Best-effort: never
 * fails the move it reports.
 */
final class HandedOverNotice
{
    public const TYPE_MOVED_AWAY = 'document.routing.moved_away';
    public const TYPE_NOW_WITH = 'document.routing.now_with';
    public const TYPE_TOOK_OVER = 'document.routing.took_over';

    public const PAGE = '/admin/waiting-approvals';

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $notifications,
        private readonly SettingsService $settings,
        private readonly WorkspaceRecipients $recipients,
    ) {
    }

    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen(Events::DOCUMENT_ROUTE_ACTED, function (array $data, array $context = []): array {
            if (($data['action'] ?? null) === RouteAction::HANDED_ON && ($data['actor_profile_id'] ?? null) !== null) {
                try {
                    $this->tell($data);
                } catch (Throwable $e) {
                    ScrubbedErrorLog::failure('[routing] telling people that an approval moved failed', $e);
                }
            }

            return $data;
        });
    }

    /** @param array<string, mixed> $data */
    private function tell(array $data): void
    {
        $tenantId = (int) $data['tenant_id'];
        $by = (int) $data['actor_profile_id'];
        $from = isset($data['handed_from']) ? (int) $data['handed_from'] : null;
        $to = (int) ($data['recipients'][0]['profile_id'] ?? 0);
        $toChange = $from === null && $this->toChange($tenantId, (int) ($data['recipients'][0]['recipient_id'] ?? 0));
        $channels = RoutingNotifications::channelsFor($this->settings, $tenantId);
        // Nobody could answer and an administrator chose somebody: only the new person hears.
        if ($to === 0 || $channels === [] || $toChange || ($from === null && $to !== $by)) {
            return;
        }
        $repository = new RouteRecipientRepository($this->db);
        $form = RouteAdministrators::isForm((string) $data['subject_type']);
        $subject = ['subject_type' => (string) $data['subject_type'], 'subject_id' => (int) $data['subject_id'], 'route_id' => (int) $data['route_id']];
        $title = trim((string) ($data['title'] ?? ''));
        $what = $title !== '' ? $title : ($form ? 'A form' : 'A document');
        $forms = $form ? ((new SubmissionNames($this->db))->forms($tenantId, [(int) $data['subject_id']])[(int) $data['subject_id']] ?? []) : [];
        $whatAr = $title !== '' ? SubmissionNames::inArabic($title, $forms) : ($form ? 'نموذج' : 'مستند');
        $byName = $repository->memberName($tenantId, $by);
        $toName = $repository->memberName($tenantId, $to);

        if ($from !== null && $from !== $by && $this->active($tenantId, $from)) {
            $this->send($tenantId, $from, self::TYPE_MOVED_AWAY, $channels, $subject, [
                "Moved to somebody else: {$what}",
                ($to === $by ? "{$byName} moved it from you to themselves." : "{$byName} moved it from you to {$toName}.") . ' There is nothing you need to do.',
                "نُقل إلى شخص آخر: {$whatAr}",
                ($to === $by ? "نقله {$byName} منك إلى نفسه." : "نقله {$byName} منك إلى {$toName}.") . ' لا يلزمك شيء.',
            ]);
        }

        // Whoever sent a form sees stages, not who reviews it, unless the workspace shows the names.
        $named = !$form || ($this->settings->effective($tenantId)[SettingsRegistry::FORMS_SHOW_REVIEWER_NAMES] ?? 'false') === 'true';
        foreach ((array) ($data['sent_by'] ?? []) as $sender) {
            if ((int) $sender === $by || (int) $sender === $from || !$this->active($tenantId, (int) $sender)) {
                continue;
            }
            [$line, $lineAr] = match (true) {
                $to === $by && $named => ["{$byName} moved this to themselves, to answer it.", "نقله {$byName} إلى نفسه ليجيب عنه."],
                $to === $by => ['An administrator moved this to themselves, to answer it.', 'نقله أحد المسؤولين إلى نفسه ليجيب عنه.'],
                $named => ["{$byName} moved it. It is with {$toName} now.", "نقله {$byName}. هو الآن لدى {$toName}."],
                default => ['An administrator moved it to somebody else, who answers it now.', 'نقله أحد المسؤولين إلى شخص آخر يجيب عنه الآن.'],
            };
            $this->send($tenantId, (int) $sender, self::TYPE_NOW_WITH, $channels, $subject + ($form ? ['url' => '/forms/responses/' . $subject['subject_id']] : []), [
                "Somebody else answers it now: {$what}",
                $line . ' You don’t need to do anything.',
                "يجيب عنه الآن شخص آخر: {$whatAr}",
                $lineAr . ' لا يلزمك شيء.',
            ]);
        }

        if ($to !== $by) {
            return;
        }
        foreach (RouteAdministrators::people($this->db, $this->recipients, $tenantId, $form) as $administrator) {
            // Whoever had it or sent it has heard already.
            if ($administrator === $by || $administrator === $from || in_array($administrator, array_map(intval(...), (array) ($data['sent_by'] ?? [])), true)) {
                continue;
            }
            $this->send($tenantId, $administrator, self::TYPE_TOOK_OVER, $channels, ['url' => self::PAGE], [
                "{$byName} moved an approval to themselves",
                ($form ? 'It is a form' : 'It is a document') . ' that waited for somebody else. The reason is on its record.',
                "نقل {$byName} موافقة إلى نفسه",
                ($form ? 'هي على نموذج' : 'هي على مستند') . ' كان بانتظار شخص آخر. السبب محفوظ في سجلّه.',
            ]);
        }
    }

    /**
     * @param list<string> $channels
     * @param array<string, mixed> $data
     * @param array{0: string, 1: string, 2: string, 3: string} $words subject and body, English then Arabic
     */
    private function send(int $tenantId, int $profileId, string $type, array $channels, array $data, array $words): void
    {
        $this->notifications->dispatch($tenantId, $profileId, $type, [
            'channels' => $channels,
            // The column holds 255 characters, and a title can be long.
            'subject' => mb_substr($words[0], 0, 250),
            'body' => $words[1],
            'data' => $data + ['subjectAr' => mb_substr($words[2], 0, 250), 'bodyAr' => $words[3]],
        ]);
    }

    private function active(int $tenantId, int $profileId): bool
    {
        return ActiveMemberFilter::apply($this->db, $tenantId, [new ResolvedRecipient($profileId, null)]) !== [];
    }

    /** Given to change instead of whoever sent it, which is no approval (WHIT-2132). */
    private function toChange(int $tenantId, int $recipientId): bool
    {
        return ((new RouteRecipientRepository($this->db))->findById($recipientId, $tenantId)['role'] ?? null) === RouteRecipientRepository::ROLE_AUTHOR;
    }
}
