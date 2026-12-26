<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteContentSheet;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Document\Routing\RouteSubjectApprovedInterface;
use Whity\Core\Document\Routing\RouteSubjectContentInterface;
use Whity\Core\Document\Routing\RouteSubjectProviderInterface;
use Whity\Core\Document\Routing\RouteSubjectRejectedInterface;
use Whity\Core\Document\RouteTemplate\RouteTemplateInstantiation;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Settings\SettingsRegistry;

/**
 * A win waiting for a manager (WHIT-1459, design section 42 §10.1): route
 * subject `crm.deal_won`, off unless the workspace chose a route
 * (`crm.won_route_template_id`). Conditions such as "value above $5,000.00"
 * live in the template's own rules (FL.1). Approved, the deal is won as the
 * person who decided; turned down or sent back, it is simply open again.
 */
final class DealWonRouteSubject implements RouteSubjectProviderInterface, RouteSubjectContentInterface, RouteSubjectApprovedInterface, RouteSubjectRejectedInterface
{
    public const TYPE = 'crm.deal_won';

    public function __construct(
        private readonly InventoryDb $db,
        private readonly Deals $deals,
    ) {
    }

    /**
     * The closure {@see Deals::useWinRoutes()} takes: it starts the route a
     * win travels, or answers null when the workspace has none.
     *
     * @param \Closure(int): array<string, mixed> $settings the workspace's effective settings
     * @return \Closure(int, ?int, array<string, mixed>, int): ?int
     */
    public static function routes(DocumentRouter $router, RouteTemplateRepository $templates, \Closure $settings): \Closure
    {
        return static function (int $tenantId, ?int $actor, array $deal, int $value) use ($router, $templates, $settings): ?int {
            $templateId = (int) ($settings($tenantId)[SettingsRegistry::CRM_WON_ROUTE_TEMPLATE_ID] ?? 0);
            if ($templateId <= 0) {
                return null;
            }
            $template = $templates->findById($templateId, $tenantId);
            if ($template === null) {
                // Chosen but no longer there is not "none chosen", as for quotes.
                throw new CrmRejectedException('The approval route chosen in the settings no longer exists. Choose another one, or none, and try again.', 409, ['code' => 'route_gone']);
            }
            $steps = RouteTemplateInstantiation::toRouteSteps(
                $templates->stepsFor((int) $template['id'], $tenantId),
                $templates->edgesFor((int) $template['id'], $tenantId),
            );
            try {
                $issued = $router->issueOnSubject(
                    $tenantId,
                    $actor,
                    self::TYPE,
                    (int) $deal['id'],
                    null,
                    trim('Won: ' . $deal['title']),
                    $steps,
                    (int) $template['id'],
                    (string) $template['name'],
                );
            } catch (RoutingRejectedException $e) {
                // Said to whoever sends it, who can then ask for somebody to be put there (WHIT-1373).
                throw new CrmRejectedException($e->clientMessage, 422, $e->nobodyAt === null ? [] : ['code' => 'nobody_at_step', 'step' => $e->nobodyAt]);
            }
            unset($value);

            return (int) $issued['route']['id'];
        };
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function title(int $tenantId, int $subjectId): ?string
    {
        $row = $this->deals->row($tenantId, $subjectId);

        return $row === null ? null : 'Won: ' . $row['title'];
    }

    public function documentId(int $tenantId, int $subjectId): ?int
    {
        return null;
    }

    public function author(int $tenantId, int $subjectId): ?int
    {
        return InventoryDb::int($this->deals->row($tenantId, $subjectId)['owner_profile_id'] ?? null);
    }

    public function snapshot(int $tenantId, int $subjectId): ?array
    {
        $row = $this->deals->row($tenantId, $subjectId);
        if ($row === null) {
            return null;
        }

        return [
            'number' => (string) $row['number'],
            'title' => (string) $row['title'],
            'customer' => $row['company_name'] ?? $row['contact_name'] ?? null,
            'currency' => (string) $row['currency'],
            'value_minor' => InventoryDb::int($row['win_value_minor']) ?? (int) $row['value_minor'],
            'owner_profile_id' => InventoryDb::int($row['owner_profile_id']),
        ];
    }

    public function valuePermission(): ?string
    {
        return null;
    }

    public function describe(int $tenantId, array $recorded, RouteContentSheet $sheet): void
    {
        $sheet
            ->row('number', $recorded['number'] ?? null)
            ->row('deal', $recorded['title'] ?? null)
            ->row('customer', $recorded['customer'] ?? null)
            ->money('value', $recorded['value_minor'] ?? null, $recorded['currency'] ?? null);
    }

    public function editableWhenSentBack(): bool
    {
        return false;
    }

    public function isWithdrawn(int $tenantId, int $subjectId): bool
    {
        $row = $this->deals->row($tenantId, $subjectId);

        return $row === null || $row['status'] !== 'open' || $row['win_route_id'] === null;
    }

    public function approved(int $tenantId, int $subjectId, int $routeId): void
    {
        $this->deals->approveWin($tenantId, $subjectId, $routeId, $this->decidedBy($tenantId, $routeId));
    }

    public function rejected(int $tenantId, int $subjectId, int $routeId): void
    {
        $this->deals->clearWin($tenantId, $subjectId, $routeId);
    }

    private function decidedBy(int $tenantId, int $routeId): ?int
    {
        return InventoryDb::int($this->db->one(
            'SELECT actor_profile_id FROM document_route_events
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND verdict IS NOT NULL
              ORDER BY id DESC LIMIT 1',
            [':tenant_id' => $tenantId, ':route_id' => $routeId]
        )['actor_profile_id'] ?? null);
    }
}
