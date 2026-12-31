<?php

declare(strict_types=1);

namespace Whity\Core\Sales;

use Whity\Core\Document\RouteTemplate\RouteTemplateInstantiation;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Settings\SettingsRegistry;

/**
 * The route a quote travels before it goes out, when the workspace chose one
 * in Flows (`sales.quote_route_template_id`, WHIT-1321, QT.4): conditions such
 * as "total above $500" live in the template's own rules (FL.1). With none
 * chosen there is nothing to approve.
 */
final class QuoteRoutes implements QuoteApprovals
{
    /** @param \Closure(int): array<string, mixed> $settings the workspace's effective settings */
    public function __construct(
        private readonly DocumentRouter $router,
        private readonly RouteTemplateRepository $templates,
        private readonly \Closure $settings,
    ) {
    }

    public function issue(int $tenantId, ?int $actor, array $quote): ?int
    {
        $templateId = (int) (($this->settings)($tenantId)[SettingsRegistry::SALES_QUOTE_ROUTE_TEMPLATE_ID] ?? 0);
        if ($templateId <= 0) {
            return null;
        }
        $template = $this->templates->findById($templateId, $tenantId);
        if ($template === null) {
            // #2672: fail closed rather than silently auto-approving when a
            // configured approval route template is unavailable.
            throw new SalesRejectedException('The configured quote approval route template is unavailable', 409, ['code' => 'route_missing']);
        }
        $steps = RouteTemplateInstantiation::toRouteSteps(
            $this->templates->stepsFor((int) $template['id'], $tenantId),
            $this->templates->edgesFor((int) $template['id'], $tenantId),
        );
        $title = 'Quote ' . ($quote['number'] ?? '') . ($quote['contact_name'] !== '' ? ' for ' . $quote['contact_name'] : '');
        try {
            $issued = $this->router->issueOnSubject(
                $tenantId,
                $actor,
                QuoteRouteSubject::TYPE,
                (int) $quote['id'],
                null,
                trim(preg_replace('/\s+/', ' ', $title) ?? $title),
                $steps,
                (int) $template['id'],
                (string) $template['name'],
            );
        } catch (RoutingRejectedException $e) {
            // Said to whoever sends it, who can then ask for somebody to be put there (WHIT-1373).
            throw new SalesRejectedException($e->clientMessage, 422, $e->nobodyAt === null ? [] : ['code' => 'nobody_at_step', 'step' => $e->nobodyAt]);
        }

        return (int) $issued['route']['id'];
    }
}
