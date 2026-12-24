<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Form\FormSentBackEmail;

/**
 * What the applicant is sent when an application goes back to them for changes
 * (WHIT-1865), for whoever is about to send it back on the easy review pages.
 */
final class GuidedSendBack
{
    public function __construct(
        private readonly GuidedReviewEmail $guided,
        private readonly RouteStepRepository $steps,
        private readonly RouteRecipientRepository $recipients,
        private readonly FormSentBackEmail $email,
    ) {
    }

    /**
     * Null unless this person holds a stage that may send it back: the engine
     * lets nobody do it for somebody away.
     *
     * @return array{emailed: bool, email: array<string, string|null>}|null
     */
    public function preview(int $tenantId, int $callerId, int $routeId): ?array
    {
        $route = $this->guided->route($tenantId, $routeId);
        $item = $route !== null ? $this->recipients->findOpenForProfile($tenantId, $routeId, $callerId) : null;
        if ($route === null || $item === null || $item['role'] === RouteRecipientRepository::ROLE_AUTHOR
            || ($this->steps->findById((int) $item['step_id'], $tenantId)['allow_send_back'] ?? true) !== true) {
            return null;
        }

        return $this->email->preview($tenantId, (int) $route['subject_id']);
    }
}
