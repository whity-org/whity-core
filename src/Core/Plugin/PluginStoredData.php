<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use PDO;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Sdk\PluginNamespace;
use Whity\Storage\StorageDriverFactory;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageKey;

/**
 * What core keeps for a plugin outside the plugin's own tables: its files and
 * its secrets, in every workspace (WHIT-2101).
 *
 * A plugin's `down()` gets a database connection and no workspace, so it can't
 * remove these. {@see \Whity\Core\Queue\Jobs\PurgeRemovedPluginsJob} does, once
 * the 30 days are over.
 *
 * Only the installation's storage is cleaned. A workspace's own bucket is the
 * customer's, as in {@see \Whity\Core\Tenant\Deletion\WorkspacePurge}.
 */
final class PluginStoredData
{
    /**
     * Folders of a workspace that core itself writes to. A plugin can share the
     * name of one, and then nobody can tell whose a file is, so all of it stays.
     */
    public const CORE_FOLDERS = ['branding', 'catalogue', 'chat', 'document-sources', 'documents', 'exports', 'form-uploads', 'proposals', 'visits'];

    /** @param \Closure(): StorageDriverInterface $files built on first use; it must fail, not look empty, when the storage is set up wrongly */
    public function __construct(private readonly PDO $pdo, private readonly \Closure $files)
    {
    }

    public static function forInstallation(PDO $pdo): self
    {
        return new self($pdo, static fn (): StorageDriverInterface => StorageDriverFactory::fromSettings(
            new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo)),
            $_ENV,
            getenv('STORAGE_ROOT') ?: dirname(__DIR__, 3) . '/storage',
        ));
    }

    /**
     * Safe to repeat: a run that stopped halfway carries on at the next one.
     *
     * @param list<string> $others Names of the plugins that stay. Two names can come down to one
     *        slug ("Acme" and "acme"), and they then share files and secrets: nothing is removed.
     * @return array{files: int, secrets: int}
     */
    public function remove(string $plugin, array $others): array
    {
        $slug = PluginNamespace::slug($plugin);
        if ($slug === null || in_array($slug, array_map(PluginNamespace::slug(...), $others), true)) {
            return ['files' => 0, 'secrets' => 0];
        }

        $files = in_array($slug, self::CORE_FOLDERS, true) ? 0 : $this->removeFiles($slug);
        // @tenant-guard-ignore: the plugin is gone from the whole installation, so its secrets go in every workspace
        $secrets = $this->pdo->prepare('DELETE FROM plugin_secrets WHERE plugin = :plugin');
        $secrets->execute([':plugin' => $slug]);

        return ['files' => $files, 'secrets' => $secrets->rowCount()];
    }

    private function removeFiles(string $slug): int
    {
        $workspaces = $this->pdo->query('SELECT id FROM tenants WHERE id > 0 ORDER BY id');
        $storage = ($this->files)();
        $removed = 0;
        foreach ($workspaces === false ? [] : $workspaces->fetchAll(PDO::FETCH_COLUMN) as $id) {
            // With its closing slash, so `acme` never means `acme_tools`.
            $prefix = StorageKey::pluginPrefix((int) $id, $slug);
            foreach ($storage->list($prefix) as $key) {
                if (!str_starts_with($key, $prefix) || str_contains($key, '..')) {
                    throw new \UnexpectedValueException('The storage listed a file outside ' . $prefix);
                }
                $storage->delete($key);
                $removed++;
            }
        }

        return $removed;
    }
}
