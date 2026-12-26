<?php

declare(strict_types=1);

namespace Whity\Core\Queue\Jobs;

use PDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Plugin\PluginCoreGrants;
use Whity\Core\Plugin\PluginDataRemoval;
use Whity\Core\Plugin\PluginRecords;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\PluginLoader;
use Whity\Core\PluginMigrationRollback;
use Whity\Core\PluginMigrationRunner;
use Whity\Sdk\JobInterface;

/**
 * Ends the 30-day keep on uninstalled plugins (S.7, WHIT-870).
 *
 * For each removal whose time is up: run the plugin's migrations' down(), then
 * remove its files and forget it. A plugin whose down() fails, or whose code
 * can't be loaded while its migrations are still recorded, is left as it is,
 * with the reason on its row, and is tried again on the next run: half-deleted
 * data with no code left to finish the job is the worst place to stop.
 *
 * A plugin Whity has blocked never runs, not even its down(): its files and
 * records stay, the reason is noted once, and it is looked at again once a day
 * ({@see PluginRecords::purgeWindow()}) until a version that may run is there.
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
        $purged = [];
        $failed = [];

        foreach ($records->dueRemovals($now) as $removal) {
            $name = (string) $removal['plugin_name'];
            $key = (string) $removal['plugin_key'];

            // Asked afresh: this worker may have loaded the plugin before the block.
            if ((new CodePluginActivation($this->pdo))->isKilled($name)) {
                if ($removal['purge_error'] !== PluginRecords::PURGE_BLOCKED) {
                    $this->logger->error('[plugins] purge not possible', ['plugin' => $name, 'error' => PluginRecords::PURGE_BLOCKED]);
                    $records->notePurgeError($name, PluginRecords::PURGE_BLOCKED);
                }
                $failed[] = $name;
                continue;
            }

            $rollback = new PluginMigrationRollback($this->pdo);

            try {
                $plugin = $loader->getPluginInstance($key);
                if ($plugin !== null) {
                    // The one place that tells a plugin its data goes for good (WHIT-2087).
                    PluginDataRemoval::during(
                        $plugin->getName(),
                        fn (): array => (new PluginMigrationRunner($this->pdo))->rollBackForPlugin($plugin),
                    );
                } elseif ($rollback->listMigrationsForPlugin($name) !== []) {
                    // Forgetting it now would leave its data behind with nobody told.
                    throw new \RuntimeException('The plugin could not be loaded, so its down() did not run.');
                }
                $rollback->rollback($name);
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
                'metadata' => ['plugin' => $name, 'version' => $removal['version'] ?? null],
            ]);
            $purged[] = $name;
        }

        return ['purged' => $purged, 'failed' => $failed];
    }
}
