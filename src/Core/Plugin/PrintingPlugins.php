<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use Whity\Core\PluginLoader;
use Whity\Sdk\Context\Service;

/** The plugins on in a workspace that said they print, for the admin who chooses their printers (SDK 1.291). */
final class PrintingPlugins
{
    /** @return list<array{key: string, name: array{en: string, ar: string}}> */
    public static function on(PluginLoader $loader, int $tenantId): array
    {
        $names = $loader->getDisplayNames();
        $out = [];
        foreach ($loader->getPluginsOnForWorkspace($tenantId) as $plugin) {
            if (in_array(Service::PRINTING, PluginCapabilities::forPlugin($plugin)['services'] ?? [], true)) {
                $name = $names[$plugin->getName()] ?? [];
                $out[] = ['key' => PluginIdentity::slugOf($plugin), 'name' => ['en' => $name['en'] ?? $plugin->getName(), 'ar' => $name['ar'] ?? $plugin->getName()]];
            }
        }

        return $out;
    }
}
