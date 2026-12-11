<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Events\PublicEvents;
use Whity\Core\Plugin\PluginIdentity;
use Whity\Core\PluginLoader;
use Whity\Core\Request;
use Whity\Core\Response;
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
 *  - `jobs`: what it runs on a schedule (cron in UTC). The server runs them;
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

    public function __construct(
        private readonly FrontendFeaturesApiHandler $features,
        private readonly PluginLoader $plugins,
        private readonly RoleChecker $roleChecker,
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

            $modules = $this->modules($features, $tenantId, $userId, $request->getLanguage());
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
    private function modules(array $features, int $tenantId, int $userId, string $language): array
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
            [$destinations, $actions] = $this->screens($byPlugin[$name] ?? [], $rawLabels, $language);
            $jobs = $plugin !== null ? $this->jobs($plugin) : [];
            $events = $plugin !== null ? $this->events($plugin, $userId, $tenantId) : [];
            if ($destinations === [] && $actions === []) {
                // Jobs and events alone give a person nothing to open or tap,
                // and a plugin they hold no screen of is not theirs to see.
                continue;
            }

            $modules[] = [
                'id' => $name,
                'names' => $plugin !== null ? $this->displayNames($plugin, $language) : [$language => $name],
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
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function screens(array $features, array $rawLabels, string $language): array
    {
        $destinations = [];
        $actions = [];
        foreach ($features as $feature) {
            $id = (string) ($feature['id'] ?? '');
            $names = self::names($rawLabels[$id] ?? null, (string) ($feature['label'] ?? ''), $language);
            $screen = (string) ($feature['screen'] ?? 'custom');
            $action = is_array($feature['action'] ?? null) ? $feature['action'] : null;
            $permission = (string) ($feature['requiredPermission'] ?? '');

            if ($screen === 'action' && $action !== null && ($action['fields'] ?? []) === []) {
                $actions[] = [
                    'id' => $id,
                    'names' => $names,
                    'method' => (string) ($action['method'] ?? 'POST'),
                    'path' => (string) ($action['path'] ?? ''),
                    'permission' => $permission,
                ];
                continue;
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
            if ($screen === 'action' && $action !== null) {
                $destination['action'] = self::form($action, $language);
            }
            $destinations[] = $destination;
        }

        return [$destinations, $actions];
    }

    /**
     * An action form in the module contract's words (whity-desktop #45,
     * whity-mobile §5.10): each field's `label` is `names`, and the button's
     * `submitLabel` is `submitNames`, both language => text.
     *
     * @param array<mixed> $action as the frontend-features gate served it
     * @return array{method: string, path: string, submitNames: array<string, string>|null, fields: list<array{name: string, names: array<string, string>, kind: string, accept: string|null, required: bool}>}
     */
    private static function form(array $action, string $language): array
    {
        $fields = [];
        foreach (is_array($action['fields'] ?? null) ? $action['fields'] : [] as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = (string) ($field['name'] ?? '');
            $label = $field['label'] ?? null;
            $fields[] = [
                'name' => $name,
                'names' => self::names($label, is_string($label) && trim($label) !== '' ? $label : $name, $language),
                'kind' => (string) ($field['kind'] ?? 'text'),
                'accept' => is_string($field['accept'] ?? null) ? $field['accept'] : null,
                'required' => ($field['required'] ?? false) === true,
            ];
        }
        $submit = $action['submitLabel'] ?? null;

        return [
            'method' => (string) ($action['method'] ?? 'POST'),
            'path' => (string) ($action['path'] ?? ''),
            'submitNames' => is_string($submit) && trim($submit) !== '' || is_array($submit)
                ? self::names($submit, is_string($submit) ? $submit : '', $language)
                : null,
            'fields' => $fields,
        ];
    }

    /**
     * A label as declared: `{en, ar}` keeps both; one string is in the
     * caller's language.
     *
     * @return array<string, string>
     */
    private static function names(mixed $declared, string $served, string $language): array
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

        return [$language => $served];
    }

    /** @return array<string, string> */
    private function displayNames(PluginInterface $plugin, string $language): array
    {
        if ($plugin instanceof \Whity\Sdk\PluginDisplayNameInterface) {
            try {
                $names = self::names($plugin->getDisplayName(), '', $language);
                if (array_filter($names, static fn (string $n): bool => $n !== '') !== []) {
                    return $names;
                }
            } catch (\Throwable) {
                // The id below, as everywhere a display name can't be read.
            }
        }

        return [$language => $plugin->getName()];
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
            $schedules = PluginSchedules::of($plugin, PluginIdentity::slugOf($plugin));
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($schedules as $job => $cron) {
            $out[] = ['id' => (string) $job, 'cron' => $cron];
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
