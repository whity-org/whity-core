<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

/**
 * A plugin was put on hold for one workspace after repeated faults (WHIT-1994),
 * for the operator's error list. The last fault is `getPrevious()`.
 */
final class PluginOnHold extends \RuntimeException
{
    public function __construct(string $plugin, public readonly ?int $workspace, int $seconds, ?\Throwable $fault = null)
    {
        // The name is not in quotes: the error list groups texts that differ only
        // in quotes or numbers, and each plugin needs its own line and alert.
        parent::__construct(sprintf(
            'Plugin %s is on hold for %s: %d faults in a row. It is tried again after %d seconds.',
            $plugin,
            $workspace === null ? 'work outside a workspace' : 'workspace ' . $workspace,
            \Whity\Core\PluginLifecycle::MAX_CONSECUTIVE_ERRORS,
            $seconds
        ), 0, $fault);
    }
}
