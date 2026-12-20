<?php

declare(strict_types=1);

namespace Whity\Core\Realtime;

use Whity\Core\Container\HostWiredService;
use Whity\Sdk\Live\LiveTopic;

/**
 * The topics plugins publish on the live-updates line, and who may hear each
 * (SDK 1.223, #2862; {@see \Whity\Sdk\Contribute\PluginLiveTopicsInterface}).
 *
 * The hub enforces who hears what: a person's listening token names only the
 * topics {@see readableBy()} gives them, in the one workspace their session is
 * in. So the permission is checked when the token is made, every few minutes,
 * and a nudge never has to be filtered on its way out.
 */
final class PluginLiveTopics implements HostWiredService
{
    /** The most topics one plugin may declare, so a person's token stays small. */
    public const MAX_PER_PLUGIN = 32;

    /** @var array<string, array{topics: array<string, string>, onIn: \Closure(int): bool}> by plugin slug */
    private array $plugins = [];

    /**
     * Adds a plugin's topics. One with a mistake is left out, the rest stay.
     *
     * @param mixed                  $declared         what `getLiveTopics()` returned
     * @param list<string>           $permissions      the plugin's own
     * @param \Closure(string): bool $isCorePermission
     * @param \Closure(int): bool    $onIn             whether the plugin is on in a workspace
     * @return list<string> why each left-out topic was left out
     */
    public function registerPlugin(string $pluginSlug, mixed $declared, array $permissions, \Closure $isCorePermission, \Closure $onIn): array
    {
        if (!is_array($declared)) {
            return ['getLiveTopics() must return an array of topic => permission'];
        }
        $refused = [];
        $topics = [];
        foreach ($declared as $topic => $permission) {
            $topic = (string) $topic;
            if (!LiveTopic::isName($topic)) {
                $refused[] = "topic '{$topic}' is not lowercase letters, digits and underscores, starting with a letter";
                continue;
            }
            if (!is_string($permission) || (!in_array($permission, $permissions, true) && !$isCorePermission($permission))) {
                $refused[] = "topic '{$topic}' is gated on " . (is_string($permission) ? "'{$permission}'" : 'no permission')
                    . ", which is neither the plugin's nor core's";
                continue;
            }
            if (count($topics) >= self::MAX_PER_PLUGIN) {
                $refused[] = "topic '{$topic}' is over the limit of " . self::MAX_PER_PLUGIN . ' topics';
                continue;
            }
            $topics[$topic] = $permission;
        }
        $this->plugins[$pluginSlug] = ['topics' => $topics, 'onIn' => $onIn];

        return $refused;
    }

    /** The permission needed to hear a plugin's topic, or null when it was not accepted. */
    public function permissionFor(string $pluginSlug, string $topic): ?string
    {
        return $this->plugins[$pluginSlug]['topics'][$topic] ?? null;
    }

    /**
     * The topics a person may hear in a workspace: those of plugins that are on
     * there, whose permission they hold.
     *
     * @param \Closure(string): bool $holds whether the person holds a permission in this workspace
     * @return list<array{plugin: string, topic: string}>
     */
    public function readableBy(int $tenantId, \Closure $holds): array
    {
        $out = [];
        $answers = [];
        foreach ($this->plugins as $slug => $plugin) {
            if ($plugin['topics'] === [] || !($plugin['onIn'])($tenantId)) {
                continue;
            }
            foreach ($plugin['topics'] as $topic => $permission) {
                $answers[$permission] ??= $holds($permission);
                if ($answers[$permission]) {
                    $out[] = ['plugin' => (string) $slug, 'topic' => (string) $topic];
                }
            }
        }

        return $out;
    }
}
