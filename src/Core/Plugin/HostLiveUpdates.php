<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use Whity\Core\Realtime\PluginLiveTopics;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Sdk\Live\LiveTopic;
use Whity\Sdk\Live\LiveUpdates;

/**
 * One plugin's nudges on the live-updates line (SDK 1.223, #2862).
 *
 * The workspace is the one the call runs in, read at the moment of the call
 * (D2), so a plugin can never name another. The hub delivers the nudge only to
 * tokens that open the topic, which {@see PluginLiveTopics::readableBy()} gives
 * to people holding its permission where the plugin is on.
 */
final class HostLiveUpdates implements LiveUpdates
{
    /**
     * @param array<string, mixed>                $declared  what the plugin's `getLiveTopics()` returned
     * @param \Closure(): ?RealtimeHub            $hub       the hub, or null where there is none
     * @param \Closure(): ?PluginLiveTopics       $topics    the accepted topics, or null where they aren't kept
     * @param \Closure(): ?int                    $workspace the workspace this call runs in
     */
    public function __construct(
        private readonly ?string $pluginSlug,
        private readonly array $declared,
        private readonly \Closure $hub,
        private readonly \Closure $topics,
        private readonly \Closure $workspace,
    ) {
    }

    public function changed(string $topic, string|int|null $scope = null): void
    {
        if (!array_key_exists($topic, $this->declared) || !LiveTopic::isName($topic)) {
            throw new \InvalidArgumentException("Live topic '{$topic}' is not one this plugin declares in getLiveTopics().");
        }
        $scope = $scope === null ? null : (string) $scope;
        if ($scope !== null && !LiveTopic::isScope($scope)) {
            throw new \InvalidArgumentException('A live-updates scope is an id: up to 64 letters, digits and _ . : -');
        }

        $tenantId = ($this->workspace)();
        if ($tenantId === null || $tenantId <= 0 || $this->pluginSlug === null) {
            return;
        }
        // Left out when the plugin loaded (a bad permission): nobody can hear it.
        $accepted = ($this->topics)();
        if ($accepted === null || $accepted->permissionFor($this->pluginSlug, $topic) === null) {
            return;
        }
        $hub = ($this->hub)();
        if ($hub === null) {
            return;
        }

        $data = ['plugin' => $this->pluginSlug, 'topic' => $topic];
        if ($scope !== null) {
            $data['scope'] = $scope;
        }
        $hub->toPluginTopic($tenantId, $this->pluginSlug, $topic, $data);
    }
}
