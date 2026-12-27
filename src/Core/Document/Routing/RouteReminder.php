<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;
use Throwable;
use Whity\Core\Audience\ActiveMemberFilter;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Settings\SettingsService;
use Whity\Sdk\Routing\ResolvedRecipient;

/** An administrator's reminder to whoever an item waits for (WHIT-2133). */
final class RouteReminder
{
    public const TYPE = 'document.routing.reminder';

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $notifications,
        private readonly SettingsService $settings,
    ) {
    }

    /**
     * The person who has it, or whoever answers for them while they are away. Never
     * a stand-in the step leaves out, such as whoever sent it: then the person
     * hears themselves. Null when neither has access.
     *
     * @param array<string, mixed> $item a row of document_route_recipients
     * @return array{id: int, name: string}|null
     */
    public function whoHears(int $tenantId, array $item): ?array
    {
        $repository = new RouteRecipientRepository($this->db);
        $holder = (int) $item['profile_id'];
        if (ActiveMemberFilter::apply($this->db, $tenantId, [new ResolvedRecipient($holder, null)]) === []) {
            return null;
        }
        $id = (int) $item['id'];
        $hears = $repository->heardByStandIn($tenantId, [['id' => $id, 'route_id' => (int) $item['route_id'], 'step_id' => (int) $item['step_id'], 'profile_id' => $holder]])[$id] ?? $holder;

        return ['id' => $hears, 'name' => $repository->memberName($tenantId, $hears)];
    }

    /** @param array<string, mixed> $route */
    public function send(int $tenantId, int $by, array $route, int $to): bool
    {
        try {
            // Asked for by a person, so it is told in Whity whatever else is switched off.
            $channels = RoutingNotifications::channelsFor($this->settings, $tenantId) ?: ['in_app'];
            $form = RouteAdministrators::isForm((string) $route['subject_type']);
            $id = (int) $route['subject_id'];
            $title = trim((string) ($route['title'] ?? ''));
            $names = $form ? ((new SubmissionNames($this->db))->forms($tenantId, [$id])[$id] ?? []) : [];
            $byName = (new RouteRecipientRepository($this->db))->memberName($tenantId, $by);
            $what = $title !== '' ? $title : ($form ? 'A form' : 'A document');
            $whatAr = $title !== '' ? SubmissionNames::inArabic($title, $names) : ($form ? 'نموذج' : 'مستند');
            $this->notifications->dispatch($tenantId, $to, self::TYPE, [
                'channels' => $channels,
                'subject' => mb_substr("Reminder: {$what}", 0, 250),
                'body' => "It waits for your answer. {$byName} sent this reminder.",
                'data' => [
                    'url' => '/admin/routes/' . $route['subject_type'] . '/' . $id,
                    'subject_type' => (string) $route['subject_type'],
                    'subject_id' => $id,
                    'route_id' => (int) $route['id'],
                    'subjectAr' => mb_substr("تذكير: {$whatAr}", 0, 250),
                    'bodyAr' => "بانتظار ردّك. أرسل {$byName} هذا التذكير.",
                ],
            ]);

            return true;
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[routing] sending a reminder failed', $e);

            return false;
        }
    }
}
