<?php

declare(strict_types=1);

namespace Whity\Sdk\Jobs;

use Whity\Sdk\PluginInterface;

/**
 * A plugin's job writes as the plugin itself (SDK 1.215, WHIT-1592).
 *
 * SDK writes take an `actingProfileId`: the person the write is for, who must
 * hold the permission it needs. A queued or scheduled job has no person behind
 * it, so it acts as the plugin instead:
 *
 *     $actor = \Whity\app(\Whity\Sdk\Jobs\PluginActor::class);
 *     $actor->act($plugin, 'foodics-sync', function (int $me) use ($listings, $data): void {
 *         $listings->create($data, $me);
 *     });
 *
 * THE ROLE is one this plugin created through
 * {@see \Whity\Sdk\Contribute\PluginRolesInterface}. In the workspace the call
 * runs in, the plugin acts with exactly that role's permissions: its own, and
 * the core ones an operator approved for the role
 * ({@see \Whity\Sdk\Contribute\CorePermissionRequestsInterface}). Nothing else:
 * a write that needs a permission the operator did not grant is refused by the
 * service, as it would be for a person without it.
 *
 * THE ACTOR is a service account named after the plugin, made the first time
 * the plugin acts in the workspace: it never signs in, takes no seat and is on
 * no people list. What it writes carries the plugin's name, and audit and
 * history show the plugin, not a person, while `$work` runs.
 *
 * A call a person starts passes that person's id, as before; use this only
 * where nobody is behind the work.
 *
 * THE PLUGIN is the object the host loaded, never a new one: `new MyPlugin()`
 * is refused as {@see PluginActorRefused::NOT_LOADED}. A job is not the plugin,
 * so hand it the plugin. A plugin that builds its jobs in `getJobs()` passes
 * `$this` to them; a {@see \Whity\Sdk\Manifest\ManifestPlugin} gives itself to
 * a handler whose constructor's first parameter takes it (SDK 1.219):
 *
 *     public function __construct(private readonly PluginInterface $plugin) {}
 *
 *     public function handle(array $payload): array
 *     {
 *         \Whity\app(PluginActor::class)->act($this->plugin, 'foodics-sync', fn (int $me) => ...);
 *         return [];
 *     }
 *
 * In tests use {@see \Whity\Sdk\Testing\FakePluginActor}. Absent (null from
 * the container) on a host older than 1.215.
 */
interface PluginActor
{
    /**
     * Run `$work` as the plugin, and answer what it answers.
     *
     * @template T
     * @param callable(int): T $work receives the profile id to pass as `actingProfileId`
     * @return T
     * @throws PluginActorRefused when there is no workspace, the plugin was not
     *         loaded by the host, or the role is not one the plugin created here
     */
    public function act(PluginInterface $plugin, string $role, callable $work): mixed;
}
