<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use Whity\Core\Printing\PluginPrints;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Printing\Printing;
use Whity\Sdk\Printing\PrintStatus;
use Whity\Sdk\Printing\Receipt;

/** {@see PluginPrints} pinned to the workspace the call runs in (SDK 1.291). */
final class HostPrinting implements Printing
{
    use PinnedWorkspace;

    private const SERVICE = 'Printing';

    /**
     * @param string $plugin the loader's slug for the plugin
     * @param \Closure(): ?int $workspace
     */
    public function __construct(private readonly PluginPrints $prints, private readonly string $plugin, \Closure $workspace)
    {
        $this->workspace = $workspace;
    }

    public function printers(?Request $request, string $purpose): array
    {
        return $this->prints->printers($this->workspace(), $this->plugin, $request, $purpose);
    }

    public function receipt(?Request $request, Receipt $receipt, string $key, int $copies = 1, ?int $printer = null): PrintStatus
    {
        return $this->prints->receipt($this->workspace(), $this->plugin, $request, $receipt, $key, $copies, $printer);
    }

    public function labels(?Request $request, array $labels, string $key, int $copies = 1, ?int $printer = null): PrintStatus
    {
        return $this->prints->labels($this->workspace(), $this->plugin, $request, $labels, $key, $copies, $printer);
    }

    public function status(?Request $request, string $key): ?PrintStatus
    {
        return $this->prints->status($this->workspace(), $this->plugin, $request, $key);
    }
}
