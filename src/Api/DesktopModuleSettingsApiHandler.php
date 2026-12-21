<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Core\DesktopPlugins\DesktopModuleDefaults;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Settings › Desktop app (WHIT-1699): where each of the workspace's desktop
 * modules starts on people's computers, until they choose for themselves.
 *
 * Read with `settings:read`, written with `settings:write`, always for the
 * caller's own workspace. The modules are the plugins with a desktop release
 * that are loaded here and on for this workspace; a stored choice for any other
 * name is kept but never listed. The device reads the result as `moduleDefault`
 * on {@see DesktopPluginsApiHandler::catalog()}.
 */
final class DesktopModuleSettingsApiHandler
{
    /**
     * @param \Closure(string): bool $onHere whether the plugin is on for the caller's workspace
     * @param \Closure(): array<string, array<string, string>> $displayNames the loaded plugins' names, per language
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly DesktopModuleDefaults $defaults,
        private readonly \Closure $onHere,
        private readonly \Closure $displayNames,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            return Response::error('Open a workspace first.', 404);
        }

        return $this->answer($tenantId, $this->modules());
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            return Response::error('Open a workspace first.', 404);
        }
        $sent = JsonBody::parsed($request)['modules'] ?? null;
        if (!is_array($sent)) {
            return Response::error('Say which modules to change.', 422, ['field' => 'modules']);
        }
        $modules = $this->modules();
        $changes = [];
        foreach ($sent as $name => $start) {
            if ($start !== null && !in_array($start, SettingsRegistry::DESKTOP_MODULE_STARTS, true)) {
                return Response::error('A module can start Off, Ask first or Allowed.', 422, ['field' => 'modules', 'module' => (string) $name]);
            }
            // A module removed since the page was opened is not an error.
            if (isset($modules[$name])) {
                $changes[(string) $name] = $start;
            }
        }
        if ($changes !== []) {
            $this->defaults->change($tenantId, $changes);
        }

        return $this->answer($tenantId, $modules);
    }

    /** @param array<string, array<string, string>> $modules */
    private function answer(int $tenantId, array $modules): Response
    {
        $starts = $this->defaults->of($tenantId);
        $list = [];
        foreach ($modules as $name => $label) {
            $list[] = ['name' => (string) $name, 'label' => $label, 'start' => $starts[$name] ?? null];
        }

        return Response::json(['data' => ['modules' => $list]]);
    }

    /** @return array<string, array<string, string>> plugin name => its names, in name order */
    private function modules(): array
    {
        // The release catalogue is one per instance; which plugins are on is the workspace's.
        $statement = $this->pdo->prepare('SELECT DISTINCT plugin_name FROM desktop_plugin_releases ORDER BY plugin_name');
        $statement->execute();
        $names = ($this->displayNames)();
        $modules = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $name = (string) $name;
            if (isset($names[$name]) && ($this->onHere)($name)) {
                $modules[$name] = $names[$name];
            }
        }

        return $modules;
    }
}
