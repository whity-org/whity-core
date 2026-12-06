<?php

declare(strict_types=1);

namespace Whity\Core\Calendar;

use Psr\Log\LoggerInterface;
use Whity\Core\Payments\BookingDeposits;
use Whity\Sdk\Calendar\BookingPaymentStep;
use Whity\Sdk\PluginCalendarBusyInterface;

/**
 * What plugins add to the calendar (SDK 1.98, ADR 0017 section 4): at most
 * one payment step for the deployment, and any number of busy-time sources.
 * Filled by the plugin loader, read by the booking service at call time.
 */
final class CalendarPlugins
{
    private ?BookingPaymentStep $paymentStep = null;
    private ?string $paymentPlugin = null;
    private ?BookingDeposits $deposits = null;

    /** @var list<ExternalBusySource> */
    private array $busy = [];

    public function __construct(private readonly ?LoggerInterface $logger = null)
    {
    }

    private ?\Whity\Core\Plugin\Workspace\PluginWorkspaceGate $workspaceGate = null;

    /**
     * Plugins switched off for the current workspace (WHIT-1123) add no
     * payment step or busy times there.
     */
    public function setWorkspaceGate(\Whity\Core\Plugin\Workspace\PluginWorkspaceGate $gate): void
    {
        $this->workspaceGate = $gate;
    }

    private function off(?string $plugin): bool
    {
        return $plugin !== null && $this->workspaceGate?->isPluginOffForWorkspace($plugin) === true;
    }

    /** Offer a payment step; a second one is refused. Returns whether it was taken. */
    public function offerPaymentStep(string $plugin, BookingPaymentStep $step): bool
    {
        if ($this->paymentStep !== null) {
            $this->logger?->warning('[calendar] a second booking payment step was refused', ['plugin' => $plugin, 'kept' => $this->paymentPlugin]);

            return false;
        }
        $this->paymentStep = $step;
        $this->paymentPlugin = $plugin;

        return true;
    }

    public function addBusyPlugin(string $plugin, PluginCalendarBusyInterface $source): void
    {
        $this->busy[] = new PluginBusySource($plugin, $source, $this->logger);
    }

    /** WHIT-1518: core's own step, for a workspace that chose a gateway for its deposits. */
    public function setDeposits(BookingDeposits $deposits): void
    {
        $this->deposits = $deposits;
    }

    public function deposits(): ?BookingDeposits
    {
        return $this->deposits;
    }

    /** What takes this workspace's deposits: the gateway it chose, or else the step a plugin gives. */
    public function paymentStep(?int $tenantId = null): ?BookingPaymentStep
    {
        if ($tenantId !== null && $this->deposits?->isChosen($tenantId) === true) {
            return $this->deposits->step($tenantId);
        }

        return $this->pluginPaymentStep();
    }

    public function pluginPaymentStep(): ?BookingPaymentStep
    {
        return $this->off($this->paymentPlugin) ? null : $this->paymentStep;
    }

    /** @return list<ExternalBusySource> */
    public function busySources(): array
    {
        if ($this->workspaceGate === null) {
            return $this->busy;
        }

        return array_values(array_filter(
            $this->busy,
            fn (ExternalBusySource $source): bool => !($source instanceof PluginBusySource && $this->off($source->plugin())),
        ));
    }
}
