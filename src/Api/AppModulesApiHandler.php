<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Events\PublicEvents;
use Whity\Core\Plugin\PluginIdentity;
use Whity\Core\PluginLoader;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Scheduler\PluginSchedules;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Jobs\PluginScheduledJobsInterface;
use Whity\Sdk\PluginInterface;

/**
 * `GET /api/v1/app-modules`: the business modules the signed-in person or
 * device may use in the phone and desktop apps (WHIT-1608).
 *
 * The shape is the module contract whity-mobile (ARCHITECTURE.md §5.10) and
 * whity-desktop (ADR 0004) share, the same one desktop's local
 * `/__whity/modules` serves. Nothing new is asked of a plugin: a module is
 * assembled from what it already declares.
 *
 *  - `destinations`: its screens, exactly those `GET /api/v1/frontend/features`
 *    serves this caller. That handler is the one gate: the plugin is on for
 *    the workspace, the caller holds each screen's permission, a block tree is
 *    valid. `blocks` and `action` screens keep their kind; `embed`, `crud` and
 *    `custom` are `web`, to open in the workspace's web app.
 *  - `actions`: its `action` screens with no fields, which run with one tap.
 *  - `jobs`: what it runs on a schedule, by the key the plugin declares
 *    (cron in UTC). The server runs them;
 *    phones never do, desktop may while it is open.
 *  - `events`: the public events ({@see PublicEvents}) it listens to that this
 *    caller may see.
 *
 * Core's own screens are not modules (each app has them built in), and a
 * plugin with nothing for this caller is left out. A workspace's own
 * Builder plugins are modules with screens only.
 *
 * The answer depends on who asks, so it is `private, no-cache` with an ETag;
 * a matching If-None-Match gets a 304.
 *
 * Holds no request state; safe for a FrankenPHP worker.
 */
final class AppModulesApiHandler
{
    private const CORE = 'core';

    /**
     * An action path the apps can post to as it is: no `{placeholder}`, which
     * neither app can fill. The same rule as desktop's local host.
     */
    private const ACTION_PATH = '#^/api/[a-z0-9][a-z0-9/_-]*$#';

    /** A plain-string label is English; only `{en, ar}` names more. */
    private const ENGLISH = 'en';

    public function __construct(
        private readonly FrontendFeaturesApiHandler $features,
        private readonly PluginLoader $plugins,
        private readonly RoleChecker $roleChecker,
        private readonly Router $router,
    ) {
    }

    public function list(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        $actor = $request->user;
        $userId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($userId === null) {
            return Response::error('Authentication required', 403);
        }

        try {
            $served = $this->features->list($request);
            if ($served->getStatusCode() !== 200) {
                return $served;
            }
            $decoded = json_decode($served->getBody(), true);
            $features = is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [];

            $modules = $this->modules($features, $tenantId, $userId);
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[AppModulesApiHandler] list failed', $e);

            return Response::error('The modules could not be listed right now.', 500);
        }

        $etag = '"' . substr(hash('sha256', (string) json_encode($modules)), 0, 32) . '"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, no-cache', 'Vary' => 'Cookie, Authorization'];
        if (self::matches($request->getHeader('If-None-Match'), $etag)) {
            return new Response(304, '', $headers);
        }

        return Response::json(['data' => $modules], 200)->withHeaders($headers);
    }

    /**
     * @param array<mixed> $features what the frontend-features gate served this caller
     * @return list<array<string, mixed>>
     */
    private function modules(array $features, int $tenantId, int $userId): array
    {
        $rawLabels = [];
        foreach ($this->plugins->getFrontendFeatures() as $raw) {
            if (isset($raw['id']) && is_string($raw['id'])) {
                $rawLabels[$raw['id']] = $raw['label'] ?? null;
            }
        }

        // Screens by plugin, in the order the gate served them.
        $byPlugin = [];
        foreach ($features as $feature) {
            if (!is_array($feature)) {
                continue;
            }
            $plugin = (string) ($feature['plugin'] ?? '');
            if ($plugin === '' || $plugin === self::CORE) {
                continue;
            }
            $byPlugin[$plugin][] = $feature;
        }

        $loaded = [];
        foreach ($this->plugins->getPluginsOnForWorkspace($tenantId) as $plugin) {
            $loaded[$plugin->getName()] = $plugin;
        }

        $modules = [];
        foreach (array_unique([...array_keys($loaded), ...array_keys($byPlugin)]) as $name) {
            $name = (string) $name;
            $plugin = $loaded[$name] ?? null;
            [$destinations, $actions] = $this->screens($byPlugin[$name] ?? [], $rawLabels, $this->ownWrites($name));
            $jobs = $plugin !== null ? $this->jobs($plugin) : [];
            $events = $plugin !== null ? $this->events($plugin, $userId, $tenantId) : [];
            if ($destinations === [] && $actions === []) {
                // Jobs and events alone give a person nothing to open or tap,
                // and a plugin they hold no screen of is not theirs to see.
                continue;
            }

            $modules[] = [
                'id' => $name,
                'names' => $plugin !== null ? $this->displayNames($plugin) : [self::ENGLISH => $name],
                'version' => $plugin?->getVersion(),
                'requires' => ['plugin' => $name],
                'destinations' => $destinations,
                'actions' => $actions,
                'jobs' => $jobs,
                'events' => $events,
            ];
        }

        return $modules;
    }

    /**
     * @param list<array<string, mixed>> $features
     * @param array<string, mixed> $rawLabels feature id => the label as declared
     * @param array<string, ?string> $ownWrites the plugin's own POST and PUT routes, `METHOD path` => permission
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function screens(array $features, array $rawLabels, array $ownWrites): array
    {
        $destinations = [];
        $actions = [];
        foreach ($features as $feature) {
            $id = (string) ($feature['id'] ?? '');
            $names = self::names($rawLabels[$id] ?? null, (string) ($feature['label'] ?? ''));
            $screen = (string) ($feature['screen'] ?? 'custom');
            $action = is_array($feature['action'] ?? null) ? $feature['action'] : null;
            $permission = (string) ($feature['requiredPermission'] ?? '');

            $form = null;
            if ($screen === 'action') {
                // The host rule: an action is served only when it posts to the
                // plugin's own POST or PUT route, under this screen's
                // permission. Anything else is left out, with its screen.
                $form = $action !== null ? self::form($action, $permission, $ownWrites) : null;
                if ($form === null) {
                    continue;
                }
                if ($form['fields'] === []) {
                    $actions[] = [
                        'id' => $id,
                        'names' => $names,
                        'method' => $form['method'],
                        'path' => $form['path'],
                        'permission' => $permission,
                    ];
                    continue;
                }
            }

            $destination = [
                'id' => $id,
                'names' => $names,
                'icon' => is_string($feature['icon'] ?? null) ? $feature['icon'] : null,
                'kind' => in_array($screen, ['blocks', 'action'], true) ? $screen : 'web',
                'permission' => $permission,
                'order' => (int) ($feature['order'] ?? 100),
            ];
            if ($screen === 'blocks' && is_array($feature['blocks'] ?? null)) {
                $destination['blocks'] = $feature['blocks'];
            }
            if ($form !== null) {
                $destination['action'] = $form;
            }
            $destinations[] = $destination;
        }

        return [$destinations, $actions];
    }

    /**
     * An action form in the module contract's words (whity-desktop ADR 0004,
     * whity-mobile §5.10): `fields[{name, names, kind, required}]` and
     * `submitNames`, built here rather than passed through. Null when the form
     * does not post to one of the plugin's own POST or PUT routes under the
     * screen's permission; the method is never assumed.
     *
     * @param array<mixed> $action as the frontend-features gate served it
     * @param array<string, ?string> $ownWrites `METHOD path` => permission
     * @return array{method: string, path: string, submitNames: array<string, string>|null, fields: list<array{name: string, names: array<string, string>, kind: string, required: bool}>}|null
     */
    private static function form(array $action, string $permission, array $ownWrites): ?array
    {
        $method = is_string($action['method'] ?? null) ? strtoupper($action['method']) : '';
        $path = is_string($action['path'] ?? null) ? $action['path'] : '';
        if (!in_array($method, ['POST', 'PUT'], true) || preg_match(self::ACTION_PATH, $path) !== 1) {
            return null;
        }
        $key = self::routeKey($method, $path);
        if (!array_key_exists($key, $ownWrites) || $ownWrites[$key] !== $permission) {
            return null;
        }

        $fields = [];
        foreach (is_array($action['fields'] ?? null) ? $action['fields'] : [] as $field) {
            if (!is_array($field) || !is_string($field['name'] ?? null) || $field['name'] === '') {
                continue;
            }
            $name = $field['name'];
            $label = $field['label'] ?? null;
            $fields[] = [
                'name' => $name,
                'names' => self::names($label, is_string($label) && trim($label) !== '' ? $label : $name),
                'kind' => (string) ($field['kind'] ?? 'text'),
                'required' => ($field['required'] ?? false) === true,
            ];
        }
        $submit = $action['submitLabel'] ?? null;

        return [
            'method' => $method,
            'path' => $path,
            'submitNames' => is_array($submit) || is_string($submit) && trim($submit) !== ''
                ? self::names($submit, is_string($submit) ? $submit : '')
                : null,
            'fields' => $fields,
        ];
    }

    /**
     * The plugin's own POST and PUT routes, `METHOD path` => the permission
     * each is registered under.
     *
     * @return array<string, ?string>
     */
    private function ownWrites(string $pluginName): array
    {
        $namespace = $this->plugins->namespaceOf($pluginName);
        if ($namespace === null || $namespace === '') {
            return [];
        }
        $own = [];
        foreach ($this->router->getRoutes() as $route) {
            if (($route['namespacePrefix'] ?? null) !== $namespace || !in_array($route['method'], ['POST', 'PUT'], true)) {
                continue;
            }
            $own[self::routeKey($route['method'], $route['path'])] = $route['requiredPermission'];
        }

        return $own;
    }

    /** `METHOD path` with every `{param}` alike and any `/api/v1` read as `/api`. */
    private static function routeKey(string $method, string $path): string
    {
        $path = (string) preg_replace('#^/api/v1/#', '/api/', $path);

        return strtoupper($method) . ' ' . (string) preg_replace('#\{[^}]*\}#', '{}', $path);
    }

    /**
     * A label as declared: `{en, ar}` keeps both; a plain string is English.
     *
     * @return array<string, string>
     */
    private static function names(mixed $declared, string $served): array
    {
        if (is_array($declared)) {
            $out = [];
            foreach ($declared as $code => $text) {
                if (is_string($code) && is_string($text) && trim($text) !== '') {
                    $out[$code] = $text;
                }
            }
            if ($out !== []) {
                return $out;
            }
        }

        return [self::ENGLISH => $served];
    }

    /** @return array<string, string> */
    private function displayNames(PluginInterface $plugin): array
    {
        if ($plugin instanceof \Whity\Sdk\PluginDisplayNameInterface) {
            try {
                $names = self::names($plugin->getDisplayName(), '');
                if (array_filter($names, static fn (string $n): bool => $n !== '') !== []) {
                    return $names;
                }
            } catch (\Throwable) {
                // The id below, as everywhere a display name can't be read.
            }
        }

        return [self::ENGLISH => $plugin->getName()];
    }

    /**
     * What the plugin runs on a schedule, as the server's scheduler reads it.
     *
     * @return list<array{id: string, cron: string}>
     */
    private function jobs(PluginInterface $plugin): array
    {
        if (!$plugin instanceof PluginScheduledJobsInterface) {
            return [];
        }
        try {
            // Read as the server's scheduler reads them, so a malformed
            // declaration it refuses is not advertised either.
            PluginSchedules::of($plugin, PluginIdentity::slugOf($plugin));
            $declared = $plugin->getScheduledJobs();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($declared as $job => $cron) {
            // The key exactly as the plugin declares it; the module id names the plugin.
            $out[] = ['id' => (string) $job, 'cron' => (string) $cron];
        }

        return $out;
    }

    /**
     * The public events the plugin listens to (by name, or by the hook an
     * event follows), that this caller may see.
     *
     * @return list<string>
     */
    private function events(PluginInterface $plugin, int $userId, int $tenantId): array
    {
        try {
            $hooks = $plugin->getHooks();
        } catch (\Throwable) {
            return [];
        }
        $listened = array_flip(array_filter(array_keys($hooks), 'is_string'));
        $out = [];
        foreach (PublicEvents::ALL as $name => $event) {
            $hook = $event['hook'];
            $follows = isset($listened[$name]) || isset($listened[$hook])
                || (str_ends_with($hook, '.async') && isset($listened[substr($hook, 0, -6)]));
            if ($follows && $this->roleChecker->hasPermissionForProfile($userId, $event['permission'], $tenantId)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    private static function matches(?string $ifNoneMatch, string $etag): bool
    {
        if ($ifNoneMatch === null || trim($ifNoneMatch) === '') {
            return false;
        }
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $candidate === $etag || $candidate === 'W/' . $etag) {
                return true;
            }
        }

        return false;
    }
}
