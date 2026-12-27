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
use Whity\Core\Plugin\PluginRemovalNotifier;
use Whity\Core\Plugin\PluginStoredData;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\PluginLoader;
use Whity\Core\PluginMigrationRollback;
use Whity\Core\PluginMigrationRunner;
use Whity\Sdk\JobInterface;

/**
 * Ends the 30-day keep on uninstalled plugins (S.7, WHIT-870).
 *
 * For each removal whose time is up: run the plugin's migrations' down(), delete
 * what core stored for it (files and secrets), then remove its code and forget it.
 * A plugin whose down() fails, or whose code can't be loaded while its migrations
 * are still recorded, is left as it is, with the reason on its row, and is tried
 * again on the next run: half-deleted data with no code left to finish the job is
 * the worst place to stop.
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
        private readonly ?PluginStoredData $stored = null,
        private readonly ?PluginRemovalNotifier $notices = null,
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

    /**
     * @param ?string $only Clean up this one uninstalled plugin now, whatever its date: the operator asked for it.
     * @param bool $atOnce It was uninstalled in the same step, so its workspaces hear of both together.
     * @return array{purged: list<string>, failed: list<string>, reasons: array<string, string>, removed: array<string, array{files: int, secrets: int, left: array<int, array{files: int, secrets: int}>}>}
     */
    public function purge(PluginLoader $loader, ?string $now = null, ?string $only = null, bool $atOnce = false): array
    {
        $records = new PluginRecords($this->pdo);
        $stored = $this->stored ?? PluginStoredData::forInstallation($this->pdo);
        $notices = $this->notices ?? PluginRemovalNotifier::forInstallation($this->pdo);
        $purged = [];
        $failed = [];
        $reasons = [];
        $removed = [];

        foreach ($only === null ? $records->dueRemovals($now) : array_filter([$records->removal($only)]) as $removal) {
            $name = (string) $removal['plugin_name'];
            $key = (string) $removal['plugin_key'];
            $audience = $notices->audience($removal, $atOnce);

            // Asked afresh: this worker may have loaded the plugin before the block.
            if ((new CodePluginActivation($this->pdo))->isKilled($name)) {
                if ($removal['purge_error'] !== PluginRecords::PURGE_BLOCKED) {
                    $this->logger->error('[plugins] purge not possible', ['plugin' => $name, 'error' => PluginRecords::PURGE_BLOCKED]);
                    $records->notePurgeError($name, PluginRecords::PURGE_BLOCKED);
                }
                $failed[] = $name;
                $reasons[$name] = PluginRecords::PURGE_BLOCKED;
                continue;
            }

            $rollback = new PluginMigrationRollback($this->pdo);

            try {
                $plugin = $loader->getPluginInstance($key);
                $title = $loader->getDisplayNames()[$name] ?? null;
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
                $reasons[$name] = $e->getMessage();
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
            if ($plugin !== null) {
                $notices->gone($audience, $removal, $title, $gone['left'], $atOnce);
            } elseif ($audience !== []) {
                // Its tables are still there, so "deleted" would not be true.
                $this->logger->warning('[plugins] its code did not load, so its tables stay and its workspaces were not told', ['plugin' => $name]);
            }
            $purged[] = $name;
            $removed[$name] = $gone;
        }

        return ['purged' => $purged, 'failed' => $failed, 'reasons' => $reasons, 'removed' => $removed];
    }

    /**
     * What a clean-up would delete, without deleting it.
     *
     * @return array{files: int, secrets: int, left: array<int, array{files: int, secrets: int}>}
     */
    public function preview(PluginLoader $loader, string $name): array
    {
        return ($this->stored ?? PluginStoredData::forInstallation($this->pdo))->remove($name, $this->others($name, new PluginRecords($this->pdo), $loader), false);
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
