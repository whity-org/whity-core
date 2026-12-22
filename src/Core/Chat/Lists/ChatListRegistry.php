<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Lists;

use Whity\Core\Container\HostWiredService;
use Whity\Core\Plugin\Workspace\PluginWorkspaceGate;
use Whity\Core\Support\SourceSlug;
use Whity\Sdk\Chat\ChatListSource;

/**
 * The kinds of list plugins supply for private chats (SDK 1.243, WHIT-1741).
 *
 * A type belongs to the plugin whose slug it starts with, as the loader names
 * the plugin, so no plugin can answer for another one's lists. A plugin that is
 * off for a workspace supplies nothing there, at once.
 *
 * {@see HostWiredService}: an improvised empty registry would say that no list
 * is open, and close every private chat without a word.
 */
final class ChatListRegistry implements HostWiredService
{
    /** @var array<string, array{source: ChatListSource, plugin: string}> */
    private array $sources = [];

    private ?PluginWorkspaceGate $gate = null;

    public function setWorkspaceGate(PluginWorkspaceGate $gate): void
    {
        $this->gate = $gate;
    }

    /**
     * Take a plugin's sources; registering again (a reload) replaces its own.
     * The whole batch is checked before any of it is kept.
     *
     * @param array<mixed, mixed> $sources
     * @throws \InvalidArgumentException
     */
    public function register(string $plugin, array $sources): void
    {
        $slug = SourceSlug::from($plugin);
        if ($slug === null) {
            throw new \InvalidArgumentException('the plugin has no usable name');
        }
        $batch = [];
        foreach ($sources as $source) {
            if (!$source instanceof ChatListSource) {
                throw new \InvalidArgumentException('every entry is a ChatListSource');
            }
            $type = $source->type();
            if (preg_match('/^' . preg_quote($slug, '/') . ':[a-z][a-z0-9_]{0,39}$/D', $type) !== 1 || strlen($type) > 90) {
                throw new \InvalidArgumentException("the type is \"{$slug}:\" and a short name in lowercase");
            }
            if (isset($batch[$type])) {
                throw new \InvalidArgumentException("two sources for {$type}");
            }
            $batch[$type] = ['source' => $source, 'plugin' => $plugin];
        }
        $this->sources = array_filter($this->sources, static fn (array $one): bool => $one['plugin'] !== $plugin) + $batch;
    }

    /** Whether some plugin supplies this type, on or off for the workspace. */
    public function knows(string $type): bool
    {
        return isset($this->sources[$type]);
    }

    /** The source, or null when no plugin that is on for this workspace supplies the type. */
    public function source(string $type, int $tenantId): ?ChatListSource
    {
        $one = $this->sources[$type] ?? null;

        return $one === null || $this->gate?->isPluginOffForWorkspace($one['plugin'], $tenantId) === true ? null : $one['source'];
    }

    /** @return list<string> the types this workspace has now */
    public function types(int $tenantId): array
    {
        return array_values(array_filter(array_keys($this->sources), fn (string $type): bool => $this->source($type, $tenantId) !== null));
    }

    public function isEmpty(): bool
    {
        return $this->sources === [];
    }
}
