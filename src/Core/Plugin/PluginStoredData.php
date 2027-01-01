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
 * its secrets, in every workspace (WHIT-2101), and what would let a plugin
 * installed later under the same name carry on where this one stopped: its public
 * addresses, its jobs, and where it was allowed (WHIT-2120).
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
    public const CORE_FOLDERS = ['branding', 'catalogue', 'chat', 'document-sources', 'documents', 'exports', 'form-uploads', 'problem-reports', 'proposals', 'storage-check', 'visits'];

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
     * Where another plugin has the same short name ("Acme" and "acme" are both `acme`), nobody can
     * tell whose a file or secret is, so it stays: everywhere when that plugin is installed for the
     * whole installation, and in one workspace when it is that workspace's own.
     *
     * @param list<string> $others Names of the installation's other plugins, also those off or uninstalled.
     * @param bool $delete False to count only: what would go, and what would stay.
     * @return array{files: int, secrets: int, left: array<int, array{files: int, secrets: int}>}
     *         `left`: what stayed because of a shared name, by workspace.
     */
    public function remove(string $plugin, array $others, bool $delete = true): array
    {
        $done = ['files' => 0, 'secrets' => 0, 'left' => []];
        $slug = PluginNamespace::slug($plugin);
        if ($slug === null) {
            if ($delete) {
                $this->forgetWhereItWasAllowed($plugin);
            }

            return $done; // such a plugin is refused files and secrets
        }
        $shared = in_array($slug, array_map(PluginNamespace::slug(...), $others), true);
        $coreFolder = in_array($slug, self::CORE_FOLDERS, true);
        $own = $this->workspacesWithTheirOwn($slug);
        $workspaces = $this->pdo->query('SELECT id FROM tenants WHERE id > 0 ORDER BY id');
        $storage = ($this->files)();

        foreach ($workspaces === false ? [] : $workspaces->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $id = (int) $id;
            $keep = $shared || isset($own[$id]);
            $files = self::filesOf($storage, $id, $slug);
            if (!$keep && !$coreFolder) {
                foreach ($delete ? $files : [] as $key) {
                    $storage->delete($key);
                }
                $done['files'] += count($files);
                $files = [];
            }
            if ($delete && !isset($own[$id])) {
                $this->run('DELETE FROM public_form_keys WHERE tenant_id = :tenant_id AND plugin = :plugin', [':tenant_id' => $id, ':plugin' => $plugin]);
            }
            if ($delete && !$keep) {
                $this->dropJobs($id, $slug);
            }
            $secrets = $this->secrets($id, $slug, $delete && !$keep);
            $done['secrets'] += $keep ? 0 : $secrets;
            $left = ['files' => count($files), 'secrets' => $keep ? $secrets : 0];
            if (array_sum($left) > 0) {
                $done['left'][$id] = $left;
            }
        }
        if ($delete) {
            if (!$shared) {
                $this->dropJobs(0, $slug);
            }
            $this->forgetWhereItWasAllowed($plugin);
        }

        return $done;
    }

    /** Waiting, failed and finished ones: each carries what the plugin put in it. */
    private function dropJobs(int $workspace, string $slug): void
    {
        $prefix = $slug . PluginNamespace::SEPARATOR;
        $this->run(
            'DELETE FROM jobs WHERE tenant_id = :tenant_id AND SUBSTR(name, 1, ' . strlen($prefix) . ') = :prefix',
            [':tenant_id' => $workspace, ':prefix' => $prefix],
        );
    }

    /**
     * Back to how a new install starts: off until a workspace turns it on, and read by
     * no agent. The rows of the switches stay, as they also say who had a trial already.
     */
    private function forgetWhereItWasAllowed(string $plugin): void
    {
        // @tenant-guard-ignore: the plugin is gone from the whole installation, so it is off in every workspace
        $this->run('UPDATE tenant_code_plugins SET enabled = FALSE WHERE plugin_name = :plugin', [':plugin' => $plugin]);
        $this->run("UPDATE code_plugin_access SET workspace_access = 'choose' WHERE plugin_name = :plugin AND workspace_access = 'all'", [':plugin' => $plugin]);
        $this->run('DELETE FROM plugin_agent_context_grants WHERE plugin_name = :plugin', [':plugin' => $plugin]);
    }

    /** @param array<string, int|string> $values */
    private function run(string $sql, array $values): void
    {
        $this->pdo->prepare($sql)->execute($values);
    }

    /**
     * Workspaces that published a plugin of their own under this short name, also one that is off
     * now. It can be older than the rule that reserves names, or have come while the removed
     * plugin was already uninstalled.
     *
     * @return array<int, true>
     */
    private function workspacesWithTheirOwn(string $slug): array
    {
        // @tenant-guard-ignore: looks for the workspaces whose data must be left alone, so it reads them all
        $rows = $this->pdo->query('SELECT tenant_id, plugin_key FROM plugin_manifest_versions UNION SELECT tenant_id, plugin_key FROM tenant_plugins');
        $found = [];
        foreach ($rows === false ? [] : $rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (PluginNamespace::slug((string) $row['plugin_key']) === $slug) {
                $found[(int) $row['tenant_id']] = true;
            }
        }

        return $found;
    }

    /** @return list<string> */
    private static function filesOf(StorageDriverInterface $storage, int $workspace, string $slug): array
    {
        // With its closing slash, so `acme` never means `acme_tools`.
        $prefix = StorageKey::pluginPrefix($workspace, $slug);
        $keys = $storage->list($prefix);
        foreach ($keys as $key) {
            if (!str_starts_with($key, $prefix) || str_contains($key, '..')) {
                throw new \UnexpectedValueException('The storage listed a file outside ' . $prefix);
            }
        }

        return $keys;
    }

    /** How many secrets there are, or were. */
    private function secrets(int $workspace, string $slug, bool $delete): int
    {
        $stmt = $this->pdo->prepare($delete
            ? 'DELETE FROM plugin_secrets WHERE tenant_id = :tenant_id AND plugin = :plugin'
            : 'SELECT COUNT(*) FROM plugin_secrets WHERE tenant_id = :tenant_id AND plugin = :plugin');
        $stmt->execute([':tenant_id' => $workspace, ':plugin' => $slug]);

        return $delete ? $stmt->rowCount() : (int) $stmt->fetchColumn();
    }
}
