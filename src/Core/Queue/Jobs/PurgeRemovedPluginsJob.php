<?php

declare(strict_types=1);

namespace Whity\Core\Queue\Jobs;

use PDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Plugin\PluginCoreGrants;
use Whity\Core\Plugin\PluginRecords;
use Whity\Core\Plugin\PluginStoredData;
use Whity\Core\PluginLoader;
use Whity\Core\PluginMigrationRollback;
use Whity\Core\PluginMigrationRunner;
use Whity\Sdk\JobInterface;

/**
 * Ends the 30-day keep on uninstalled plugins (S.7, WHIT-870).
 *
 * For each removal whose time is up: run the plugin's migrations' down(), delete
 * what core stored for it (files and secrets), then remove its code and forget it. A plugin whose down() fails is left as it is,
 * with the reason on its row, and is tried again on the next run: half-deleted
 * data with no code left to finish the job is the worst place to stop.
 */
final class PurgeRemovedPluginsJob implements JobInterface
{
    public const NAME = 'core.plugins.purge_removed';

    /**
     * @param \Closure(): ?PluginLoader $loader The worker's loader, once it has one.
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly \Closure $loader,
        private readonly ?AuditLogger $auditLogger = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?PluginStoredData $stored = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $loader = ($this->loader)();
        if ($loader === null) {
            throw new \RuntimeException('The plugin loader is not available in this worker.');
        }

        return $this->purge($loader);
    }

    /** @return array{purged: list<string>, failed: list<string>} */
    public function purge(PluginLoader $loader, ?string $now = null): array
    {
        $records = new PluginRecords($this->pdo);
        $stored = $this->stored ?? PluginStoredData::forInstallation($this->pdo);
        $purged = [];
        $failed = [];

        foreach ($records->dueRemovals($now) as $removal) {
            $name = (string) $removal['plugin_name'];
            $key = (string) $removal['plugin_key'];

            try {
                $plugin = $loader->getPluginInstance($key);
                if ($plugin !== null) {
                    (new PluginMigrationRunner($this->pdo))->rollBackForPlugin($plugin);
                }
                (new PluginMigrationRollback($this->pdo))->rollback($name);
                // Before the code goes: a storage that doesn't answer is tried again on the next run.
                $gone = $stored->remove($name, $this->others($name, $records, $loader));
                $result = $loader->uninstallPlugin($key, $this->pdo);
                if ($result['errors'] !== []) {
                    throw new \RuntimeException(implode('; ', $result['errors']));
                }
                (new PluginCoreGrants($this->pdo))->removeEverywhere($name);
            } catch (\Throwable $e) {
                $this->logger->error('[plugins] purge failed', ['plugin' => $name, 'error' => $e->getMessage()]);
                $records->notePurgeError($name, 'The plugin could not remove its data.');
                $failed[] = $name;
                continue;
            }

            $records->forgetRemoval($name);
            $records->forgetInstall($name);
            $this->auditLogger?->record('plugin.purged', [
                'tenant_id' => 0,
                'target_type' => 'plugin',
                'metadata' => ['plugin' => $name, 'version' => $removal['version'] ?? null, 'files' => $gone['files'], 'secrets' => $gone['secrets']],
            ]);
            foreach ($gone['left'] as $workspace => $left) {
                $this->logger->warning('[plugins] left in place: another plugin or Whity itself uses the same name', ['plugin' => $name, 'tenant_id' => $workspace] + $left);
            }
            $purged[] = $name;
        }

        return ['purged' => $purged, 'failed' => $failed];
    }

    /** @return list<string> every other plugin this installation has, also those off or uninstalled */
    private function others(string $name, PluginRecords $records, PluginLoader $loader): array
    {
        $names = [
            ...array_keys($records->installs()),
            ...array_column($records->removals(), 'plugin_name'),
            ...array_column($loader->getPluginMetadata(), 'name'),
        ];

        return array_values(array_filter(array_map(strval(...), $names), static fn (string $other): bool => $other !== $name));
    }
}
