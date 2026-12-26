<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteFinalisationRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteSeen;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Form\CertificateReadyEmail;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * An application was approved, somebody prints and signs its certificate, and
 * then tells the applicant where to collect it (WHIT-1866).
 *
 * That is whoever could decide on it, or somebody they cover for; and whoever
 * manages forms, so it never waits for a person who left. It is done once, and
 * works whether or not the easy pages are still on for the design.
 */
final class RouteCertificates
{
    public const MAX_PLACE = 500;

    public function __construct(
        private readonly PDO $db,
        private readonly RouteCertificateRepository $rows,
        private readonly RouteRepository $routes,
        private readonly RouteEventRepository $events,
        private readonly RouteRecipientRepository $recipients,
        private readonly RouteFinalisationRepository $finalisations,
        private readonly FormSubmissionRepository $submissions,
        private readonly RoleChecker $roles,
        private readonly CertificateReadyEmail $email,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * For everybody who reads the route: null unless it ends with one.
     *
     * @param array<string, mixed> $route
     * @return array{approved: bool, told_at: string|null, told_by: int|null, place: string|null, can_tell: bool}|null
     */
    public function onRoute(int $tenantId, int $callerId, array $route): ?array
    {
        $row = $this->rows->find($tenantId, (int) $route['id']);
        if ($row === null) {
            return null;
        }
        $approved = $this->approved($tenantId, $route);

        return ['approved' => $approved] + $row + ['can_tell' => $approved && $row['told_at'] === null && $this->may($tenantId, $callerId, $route)];
    }

    /**
     * The page where they print it, and the email they read before it is sent.
     * Null for anybody who may not say it is ready.
     *
     * @return array{document: string, place: string, told: array{at: string, by: string|null, place: string}|null, emailed: bool, email: array<string, string>|null}|null
     */
    public function page(int $tenantId, int $callerId, int $routeId): ?array
    {
        $route = $this->routes->findById($routeId, $tenantId);
        $row = $route !== null ? $this->rows->find($tenantId, $routeId) : null;
        if ($route === null || $row === null || !$this->approved($tenantId, $route) || !$this->may($tenantId, $callerId, $route)) {
            return null;
        }
        $letter = $this->email->preview($tenantId, $route);

        return [
            'document' => match ($this->finalisations->findForRoute($tenantId, $routeId)['status'] ?? null) {
                RouteFinalisationRepository::DONE => 'ready',
                RouteFinalisationRepository::FAILED => 'failed',
                null => 'none',
                default => 'waiting',
            },
            'place' => $this->rows->lastPlace($tenantId, $route['template_id']),
            'told' => $row['told_at'] === null ? null : [
                'at' => $row['told_at'],
                'by' => $row['told_by'] !== null ? $this->recipients->memberName($tenantId, $row['told_by']) : null,
                'place' => (string) $row['place'],
            ],
            'emailed' => $letter['emailed'] ?? false,
            'email' => $letter['email'] ?? null,
        ];
    }

    /**
     * Tell the applicant. The first one does it, with one email.
     *
     * @param int|null $seen the route's `state` when they read it
     * @return array{told: bool, emailed: bool}|null `told` is false when somebody did it before; null when they may not
     *
     * @throws RoutingRejectedException when it was changed after they read it
     */
    public function tell(int $tenantId, int $callerId, int $routeId, string $place, ?int $seen): ?array
    {
        $route = $this->routes->findById($routeId, $tenantId);
        if ($route === null || $this->rows->find($tenantId, $routeId) === null
            || !$this->approved($tenantId, $route) || !$this->may($tenantId, $callerId, $route)) {
            return null;
        }
        (new RouteSeen($this->db))->assertCurrent($tenantId, $routeId, $callerId, null, $seen);
        if (!$this->rows->tell($tenantId, $routeId, $callerId, $place)) {
            return ['told' => false, 'emailed' => false];
        }
        $this->audit->record('forms.certificate_ready', [
            'tenant_id' => $tenantId,
            'target_type' => 'form_submission',
            'target_id' => (int) $route['subject_id'],
            'metadata' => ['profile_id' => $callerId, 'route_id' => $routeId],
        ]);
        try {
            $emailed = $this->email->send($tenantId, $route, $place);
        } catch (\Throwable $e) {
            // They are told in the app; the caller hears that no email went.
            ScrubbedErrorLog::failure('[reviews] certificate email failed', $e);
            $emailed = false;
        }

        return ['told' => true, 'emailed' => $emailed];
    }

    /** @param array<string, mixed> $route */
    private function approved(int $tenantId, array $route): bool
    {
        return ($route['superseded_by_route_id'] ?? null) === null
            && $this->events->latestVerdictOnRoute((int) $route['id'], $tenantId) === RouteVerdict::APPROVED
            && ($this->submissions->find($tenantId, (int) $route['subject_id'])['state'] ?? null) === 'completed';
    }

    /** @param array<string, mixed> $route */
    private function may(int $tenantId, int $callerId, array $route): bool
    {
        if ($this->rows->decidingSteps($tenantId, (int) $route['id'], [$callerId]) !== []) {
            return true;
        }
        foreach ($this->rows->decidingSteps($tenantId, (int) $route['id'], $this->recipients->coveredBy($tenantId, $callerId)) as $stepId) {
            if (!$this->recipients->leavesOut($tenantId, $stepId, $callerId)) {
                return true;
            }
        }

        return ($this->roles->hasPermissionForProfile($callerId, CorePermissions::FORMS_MANAGE, $tenantId)
                && McpCallerScope::permits(McpCallerScope::active(), CorePermissions::FORMS_MANAGE, false));
    }
}
