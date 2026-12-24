<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Form\FormDecisionEmail;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Settings\SettingsService;
use Whity\Sdk\Hooks\Events;

/**
 * The final decision on the easy review pages (WHIT-1866): what each choice
 * sends, for whoever is about to decide, and the notice to the person who passed
 * it on, once it is decided.
 */
final class GuidedDecision
{
    public function __construct(
        private readonly GuidedReviewEmail $guided,
        private readonly RouteCertificateRepository $certificates,
        private readonly RouteStepRepository $steps,
        private readonly RouteEventRepository $events,
        private readonly RouteRecipientRepository $recipients,
        private readonly FormDecisionEmail $email,
    ) {
    }

    /**
     * Null unless this person decides on it, themselves or for somebody away.
     *
     * @return array{certificate: bool, passed_on_by: string|null, return_to: string|null, emailed: bool, approved: array<string, mixed>|null, refused: array<string, mixed>|null}|null
     */
    public function preview(DocumentRouter $router, int $tenantId, int $callerId, int $routeId): ?array
    {
        $route = $this->guided->route($tenantId, $routeId);
        if ($route === null || !$this->holds($tenantId, $callerId, $routeId)) {
            return null;
        }
        $submissionId = (int) $route['subject_id'];
        $certificate = $this->certificates->find($tenantId, $routeId) !== null;
        $approved = $certificate ? null : $this->email->preview($tenantId, $submissionId, $routeId, true);
        $refused = $this->email->preview($tenantId, $submissionId, $routeId, false);
        $sender = $this->passedOnBy($tenantId, $routeId);
        $returnsTo = $router->returnsTo($tenantId, $callerId, $route);

        return [
            'certificate' => $certificate,
            'passed_on_by' => $sender === null ? null : $this->guided->nameOf($tenantId, $sender, true),
            'return_to' => $returnsTo === null ? null : $this->guided->nameOf($tenantId, $returnsTo, true),
            'emailed' => $refused['emailed'] ?? false,
            'approved' => $approved['email'] ?? null,
            'refused' => $refused['email'] ?? null,
        ];
    }

    /** Tell whoever passed it on what was decided, on the workspace's routing channels. */
    public function subscribe(HookManager $hooks, NotificationDispatcher $notifications, SettingsService $settings, SubmissionNames $names): void
    {
        $hooks->listen(Events::ROUTE_COMPLETED, function (array $data, array $context = []) use ($notifications, $settings, $names): array {
            try {
                $this->tellSender($data, $notifications, $settings, $names);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[reviews] telling who passed it on failed', $e);
            }

            return $data;
        });
    }

    /** @param array<string, mixed> $payload `route.completed` */
    private function tellSender(array $payload, NotificationDispatcher $notifications, SettingsService $settings, SubmissionNames $names): void
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $routeId = (int) ($payload['route_id'] ?? 0);
        $outcome = $payload['outcome'] ?? null;
        $route = in_array($outcome, [RouteVerdict::APPROVED, RouteVerdict::REJECTED], true) ? $this->guided->route($tenantId, $routeId) : null;
        $sender = $route !== null ? $this->passedOnBy($tenantId, $routeId) : null;
        $channels = $sender !== null ? RoutingNotifications::channelsFor($settings, $tenantId) : [];
        if ($route === null || $sender === null || $channels === [] || $sender === (int) ($payload['actor_profile_id'] ?? 0)) {
            return;
        }
        $title = $names->of($tenantId, (int) $route['subject_id'])['title'] ?? (string) $route['title'];
        $approved = $outcome === RouteVerdict::APPROVED;
        $signed = $approved && $this->certificates->find($tenantId, $routeId) !== null;

        $notifications->dispatch($tenantId, $sender, RoutingNotifications::TYPE_DELIVERED, [
            'channels' => $channels,
            'subject' => mb_substr(($approved ? 'Approved: ' : 'Not approved: ') . $title, 0, 250),
            'body' => $signed
                ? 'The applicant is told when the signed certificate is ready. There is nothing you need to do.'
                : 'The applicant was told. There is nothing you need to do.',
            'data' => [
                'subjectAr' => mb_substr(($approved ? 'تمت الموافقة: ' : 'لم تتم الموافقة: ') . $title, 0, 250),
                'bodyAr' => $signed ? 'يُبلَّغ مقدم الطلب حين تجهز الشهادة الموقّعة. لا يلزمك شيء.' : 'أُبلغ مقدم الطلب. لا يلزمك شيء.',
                'document_id' => $route['document_id'],
                'subject_type' => (string) $route['subject_type'],
                'subject_id' => (int) $route['subject_id'],
                'route_id' => $routeId,
                'action' => 'decided',
            ],
        ]);
    }

    private function holds(int $tenantId, int $callerId, int $routeId): bool
    {
        foreach ([$callerId, ...$this->recipients->coveredBy($tenantId, $callerId)] as $profileId) {
            $item = $this->recipients->findOpenForProfile($tenantId, $routeId, $profileId);
            if ($item !== null && $item['role'] === RouteRecipientRepository::ROLE_STEP
                && ($this->steps->findById((int) $item['step_id'], $tenantId)['decision'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /** The last person who passed it on: the coordinator, in most routes. */
    private function passedOnBy(int $tenantId, int $routeId): ?int
    {
        $by = null;
        foreach ($this->events->listForRoute($routeId, $tenantId) as $event) {
            if ($event['action'] === RouteAction::FORWARDED && $event['actor_profile_id'] !== null) {
                $by = (int) $event['actor_profile_id'];
            }
        }

        return $by;
    }
}
