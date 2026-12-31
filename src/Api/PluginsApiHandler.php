<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\PluginLoader;
use Whity\Core\PluginInstaller;
use Whity\Core\PluginMigrationRunner;
use Whity\Core\PluginRoleSeeder;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Db\DbBool;
use Whity\Core\Exception\PluginAlreadyInstalled;
use Whity\Core\Exception\PluginEnableMigrationFailed;
use Whity\Core\Exception\PluginExtractionUnsafe;
use Whity\Core\Exception\PluginIncompatible;
use Whity\Core\Exception\PluginInstallException;
use Whity\Core\Exception\PluginNameUnsafe;
use Whity\Core\Exception\PluginPackageInvalid;
use Whity\Core\Exception\PluginPersistenceException;
use Whity\Core\Plugin\PluginCoreGrants;
use Whity\Core\Plugin\PluginOperatorGate;
use Whity\Core\Plugin\PluginRecords;
use Whity\Core\Plugin\PluginRemovalNotifier;
use Whity\Core\Plugin\PluginStoredData;
use Whity\Core\Queue\Jobs\PurgeRemovedPluginsJob;
use Whity\Sdk\Tenant\PluginTablesInterface;
use Whity\Core\Plugin\StoreCatalogueEntry;
use Whity\Core\Plugin\Store\StoreMarks;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Database\LongWork;
use Whity\Database\QueryLimits;
use Whity\Sdk\PluginRolesInterface;

/**
 * Plugins API Handler
 *
 * Handles plugin discovery, enabling, and disabling at the filesystem level, and
 * - when a PluginLoader is wired in - exposes per-plugin lifecycle state plus a
 * manual re-enable action for plugins that have been auto-disabled after
 * repeated failures.
 */
class PluginsApiHandler
{
    /**
     * Propagation/staleness indicator surfaced on the plugin list (WC-210).
     *
     * Per-plugin lifecycle state is worker-local (held in each FrankenPHP
     * worker's PluginLoader). Admin enable/disable/uninstall now persist to
     * disk, so other workers converge on their next reload or restart; the
     * failed state and the error counts remain per-worker until the Phase-F
     * shared store. This typed `meta` block tells clients the listing reflects
     * the answering worker only.
     *
     * @var array{worker_local: bool, note: string}
     */
    private const WORKER_LOCAL_META = [
        'worker_local' => true,
        'note' => 'Plugin lifecycle state is per-worker. Admin enable/disable/uninstall '
            . 'persist to disk and converge across workers on reload or worker restart; '
            . 'the failed state and the error counts are per-worker.',
    ];

    private string $pluginDir;

    /**
     * Optional in-memory plugin loader used to read/mutate lifecycle state.
     *
     * Filesystem operations (enable/disable by renaming files) work without it,
     * but lifecycle reporting and re-enable require the live loader instance.
     */
    private ?PluginLoader $pluginLoader;

    /**
     * Optional audit sink for the upload/enable lifecycle records (WC-220).
     *
     * Threaded in so {@see upload()} and {@see enable()} can emit secret-free
     * `plugin.upload` / `plugin.enable` audit rows. Optional so tests that drive
     * the handler without a DB keep working.
     */
    private readonly ?AuditLogger $auditLogger;

    /** The deployment's record of its plugins (S.6, S.7); needs the PDO. */
    private readonly ?PluginRecords $records;

    /** Store-signed Verified marks for code plugins (WHIT-1014); null where not wired. */
    private ?StoreMarks $storeMarks = null;

    /**
     * @param string $pluginDir Directory containing plugin files.
     * @param PluginLoader|null $pluginLoader Optional live loader for lifecycle state.
     * @param \PDO|null $pdo Optional database connection for migration rollback.
     * @param AuditLogger|null $auditLogger Optional audit sink (WC-220 upload/enable).
     */
    private ?PluginStoredData $stored = null;

    public function __construct(
        string $pluginDir,
        ?PluginLoader $pluginLoader = null,
        private readonly ?\PDO $pdo = null,
        ?AuditLogger $auditLogger = null
    ) {
        $this->pluginDir = $pluginDir;
        $this->pluginLoader = $pluginLoader;
        $this->auditLogger = $auditLogger;
        $this->records = $pdo !== null ? new PluginRecords($pdo) : null;
    }

    /** Where a plugin's files and secrets are, for a removal at once. Null: this installation's own. */
    public function setStoredData(?PluginStoredData $stored): void
    {
        $this->stored = $stored;
    }

    public function setStoreMarks(?StoreMarks $storeMarks): void
    {
        $this->storeMarks = $storeMarks;
    }

    /**
     * POST /api/plugins/upload - Stage an uploaded plugin package (lands DISABLED).
     *
     * Reads the multipart `package` file part, hands it to {@see PluginInstaller}
     * which validates (zip-slip / zip-bomb / name allowlist / version gate /
     * collision), commits the artifact to disk marked DISABLED, and converges the
     * loader. NO plugin code is executed and NO migrations run here. Typed
     * installer failures map to uniform envelopes; anything unexpected is logged
     * server-side and returned as a generic 500 (no raw exception text leaks).
     *
     * @param Request $request The incoming multipart/form-data request.
     * @param array<string, string> $params Route parameters (unused).
     * @return Response The staged entry (status: disabled) or an error envelope.
     */
    public function upload(Request $request, array $params = []): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $files = $request->getUploadedFiles();
        } catch (\Throwable $e) {
            // A malformed multipart body / cap violation from the parser.
            error_log('[PluginsApiHandler] upload parse failed: ' . $e->getMessage());
            return Response::error('The uploaded package could not be read.', 400, ['code' => 'package_broken']);
        }

        $package = $files['package'] ?? null;
        if ($package === null) {
            return Response::error('A plugin package file (field "package") is required.', 400);
        }

        $installer = new PluginInstaller($this->pluginDir, $this->pluginLoader, $this->auditLogger);

        try {
            $entry = $installer->installFromUpload($package);
        } catch (PluginPackageInvalid | PluginNameUnsafe | PluginExtractionUnsafe $e) {
            return $this->installError($e, 400);
        } catch (PluginIncompatible $e) {
            return $this->installError($e, 422);
        } catch (PluginAlreadyInstalled $e) {
            return $this->installError($e, 409);
        } catch (\Throwable $e) {
            error_log('[PluginsApiHandler] upload failed: ' . $e->getMessage());
            return Response::error('Failed to install plugin', 500);
        }

        $inspected = $installer->lastInspected();
        if ($inspected !== null) {
            $this->records?->recordInstall(
                $inspected['name'],
                'upload',
                null,
                null,
                $inspected['version'],
                $inspected['sha256'],
                $inspected['permissions'],
                [],
                PluginOperatorGate::actorProfile($request)
            );
        }

        $this->bumpTopologyEpoch();

        return Response::json(['data' => $entry], 200);
    }

    /**
     * Build the uniform error envelope for a typed installer failure.
     *
     * Surfaces only the exception's SAFE client message + details — never a
     * stack trace or internal path (WC-186 / WC-216).
     *
     * @param PluginInstallException $e The typed installer failure.
     * @param int $status The HTTP status to return.
     * @return Response The error envelope.
     */
    private function installError(PluginInstallException $e, int $status): Response
    {
        return Response::error($e->clientMessage(), $status, $e->clientDetails());
    }

    private static function loadingTheNewVersion(): Response
    {
        // This worker holds the old code; the loop replaces it right after this answer.
        return Response::error('Whity is still loading the new version. Try again in a few seconds.', 409, ['reason' => 'plugin_new_version_loading']);
    }

    /**
     * Response for a plugin lifecycle change that applied to THIS worker but could
     * not be persisted for other workers (WC-210 convergence). The raw filesystem
     * reason is logged server-side; the client gets a safe, actionable message.
     */
    private function persistenceFailed(string $verb, PluginPersistenceException $e): Response
    {
        error_log('[PluginsApiHandler] plugin ' . $verb . ' could not be persisted: ' . $e->getMessage());

        return Response::error(
            "The plugin was {$verb} on this node, but the change could not be persisted for other workers "
            . '(check the plugins directory is writable), so it may not take effect fleet-wide. Please retry.',
            500,
            ['code' => 'change_not_kept']
        );
    }

    /**
     * GET /api/plugins - List all plugins
     *
     * Each entry carries the AC #1 contract fields: name, version, status (from
     * the WC-9 lifecycle), routes_count, and permissions_count. The filesystem
     * id/enabled/file fields and the lifecycle error details are also included
     * for backward compatibility. When a loader is available, loaded plugins are
     * enriched with their live metadata and lifecycle state; without a loader the
     * handler falls back to a plain filesystem listing.
     *
     * @param Request $request The incoming request.
     * @return Response
     */
    public function list(Request $request): Response
    {
        try {
            $lifecycleByName = $this->lifecycleStatusByName();
            $metadataByName = $this->metadataByName();

            // Deduplicate by plugin id: a single plugin can transiently have BOTH
            // an enabled `Foo.php` and a stale `Foo.php.disabled` on disk (an
            // interrupted enable/disable, or a leftover), and each would otherwise
            // produce a separate entry with the SAME id — a duplicate the admin UI
            // keys on, breaking rendering. The enabled file is authoritative
            // (presence of `Foo.php` == enabled), so it wins over `.disabled`.
            $byId = [];
            $files = scandir($this->pluginDir);

            if ($files === false) {
                $files = [];
            }

            foreach ($files as $file) {
                // Skip ALL dot-prefixed entries (`.`, `..`, `.gitkeep`, and the
                // installer's atomic-commit temp sibling `.<Name>.tmp_<rand>`):
                // dotfiles/dot-dirs are never plugins and must not be listed
                // (WC-220 minor; subsumes the prior `.gitkeep` special-case).
                if (str_starts_with($file, '.')) {
                    continue;
                }

                $path = $this->pluginDir . '/' . $file;
                $extension = pathinfo($file, PATHINFO_EXTENSION);

                if (is_dir($path) || $extension === 'php' || (strpos($file, '.php.disabled') !== false)) {
                    $id = str_replace(['.php.disabled', '.php'], '', $file);
                    $enabled = is_dir($path)
                        ? !file_exists($path . '/.disabled')
                        : $extension === 'php';

                    $entry = [
                        'id' => $id,
                        'name' => $id,
                        'enabled' => $enabled,
                        'file' => $file,
                    ];

                    $entry += $this->matchLifecycle($id, $lifecycleByName);
                    // A folder's plugin may declare another name (WHIT-437): one entry,
                    // under the name it declares, not one per name.
                    $folderMeta = isset($metadataByName[$id]) ? null : $this->folderMetadata($id);
                    if ($folderMeta !== null) {
                        $entry['name'] = $folderMeta['name'];
                    }
                    $entry += $this->matchMetadata($entry['name'], $metadataByName);
                    $entry += $this->defaultMetadata($enabled);

                    // First entry for this id wins, EXCEPT an enabled file upgrades
                    // a previously-seen disabled one — so a plugin is listed once.
                    $existing = $byId[$id] ?? null;
                    if ($existing === null || ($enabled && $existing['enabled'] !== true)) {
                        $byId[$id] = $entry;
                    }
                }
            }

            $plugins = array_values($byId);

            // Surface any loaded plugins that have no on-disk file entry matched
            // above (e.g. nested plugins whose folder name differs from the id).
            foreach ($this->loaderMetadata() as $meta) {
                if (!$this->metadataAlreadyListed($meta, $plugins)) {
                    $plugins[] = [
                        'id' => $meta['id'],
                        'name' => $meta['name'],
                        'enabled' => $meta['status'] !== 'disabled',
                        'file' => null,
                        'version' => $meta['version'],
                        'status' => $meta['status'],
                        'routes_count' => $meta['routes_count'],
                        'permissions_count' => $meta['permissions_count'],
                    ];
                }
            }

            // #2522: never block GET /api/v1/plugins with synchronous outbound store
            // requests; the 15-minute RefreshStoreMarksJob refreshes cached marks
            // in the background and withRecords() reads from the cache only.
            $plugins = $this->withRecords($plugins);

            // What each plugin declared it uses (SDK 1.151, #1693); null when it
            // declares nothing and so keeps every service until 2.0.
            $plugins = array_map(
                static function (array $plugin): array {
                    $declared = null;
                    foreach ([$plugin['name'] ?? null, $plugin['id'] ?? null] as $key) {
                        if (is_string($key) && $declared === null) {
                            $declared = \Whity\Core\Plugin\PluginCapabilities::of($key);
                        }
                    }
                    $plugin['capabilities'] = $declared;

                    return $plugin;
                },
                $plugins
            );

            // Errors and file names describe the deployment, not the workspace
            // asking: a stack trace can carry paths and other workspaces' data.
            $operator = PluginOperatorGate::isOperator();
            if ($operator && $this->pdo !== null) {
                $use = new CodePluginActivation($this->pdo);
                foreach ($plugins as $i => $plugin) {
                    $plugins[$i]['used_by'] = self::usedBy($use, (string) $plugin['name']);
                }
            }
            if (!$operator) {
                $plugins = array_map(
                    static function (array $plugin): array {
                        unset($plugin['last_error'], $plugin['consecutive_errors'], $plugin['install']);
                        $plugin['file'] = null;

                        return $plugin;
                    },
                    $plugins
                );
            }

            return Response::json([
                'data' => $plugins,
                'meta' => self::WORKER_LOCAL_META + ['can_operate' => $operator],
            ], 200);
        } catch (\Throwable $e) {
            error_log('[PluginsApiHandler] list failed: ' . $e->getMessage());
            return Response::error('Failed to list plugins', 500);
        }
    }

    /**
     * POST /api/plugins/{name}/enable - Enable (or re-enable) a plugin
     *
     * When a loader is wired and the identifier resolves to a loaded plugin, the
     * plugin is re-enabled at runtime (WC-9 re-enable path): its lifecycle
     * returns to active and any routes/hooks torn down by a prior disable are
     * re-registered. Otherwise the handler falls back to the filesystem rename
     * that enables a `.php.disabled` plugin file on disk.
     *
     * @param Request $request The incoming request.
     * @param array<string, string> $params Route parameters (accepts 'name' or 'id').
     * @return Response
     */
    public function enable(Request $request, array $params): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $identifier = $this->identifier($params);
        if ($identifier === null) {
            return Response::error('Plugin identifier required', 400);
        }
        if ($this->isRemoved($identifier)) {
            return Response::error('This plugin was uninstalled. Reinstall it to turn it on.', 409, ['code' => 'plugin_uninstalled']);
        }

        // Prefer the live loader: re-enable a runtime-disabled/failed plugin.
        return $this->withPluginOperationLock($identifier, function () use ($identifier): Response {
            $loader = $this->pluginLoader;
            if ($loader !== null) {
                $key = $this->resolvePluginKey($identifier);
                if ($key !== null) {
                    if ($loader->holdsReplacedCode($key)) {
                        return self::loadingTheNewVersion();
                    }
                    // WC-220: BEFORE the plugin serves traffic, apply its declared
                    // migrations that are not yet recorded. The plugin is still
                    // disabled here, so on a migration FAILURE we leave it disabled
                    // (sentinel intact) and surface a typed 422 — never activating a
                    // plugin whose schema could not be applied. A second enable is a
                    // migration no-op (already-recorded migrations are skipped).
                    try {
                        $this->applyMigrationsOnEnable($key);
                    } catch (PluginEnableMigrationFailed $e) {
                        return $this->installError($e, 422);
                    }

                    try {
                        if (!$loader->reEnablePlugin($key)) {
                            return Response::error('Plugin could not be enabled', 422, ['code' => 'turn_on_failed']);
                        }
                    } catch (PluginPersistenceException $e) {
                        return $this->persistenceFailed('enabled', $e);
                    }
                    $lifecycle = $loader->getLifecycle($key);

                    $this->auditLogger?->record('plugin.enable', [
                        'target_type' => 'plugin',
                        'metadata' => ['plugin' => $identifier, 'result' => 'enabled'],
                    ]);
                    $this->bumpTopologyEpoch();

                    return Response::json([
                        'data' => [
                            'message' => "Plugin {$identifier} enabled",
                            'state' => $lifecycle?->getState()->value,
                        ],
                    ], 200);
                }
            }

            $response = $this->enableOnDisk($identifier);
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $this->bumpTopologyEpoch();
            }

            return $response;
        });
    }

    /**
     * Apply a (currently-disabled) plugin's not-yet-recorded migrations before
     * it is activated (WC-220).
     *
     * Reads the retained plugin instance from the loader (kept across a disable),
     * runs its declared migrations through {@see PluginMigrationRunner} — each in
     * its own transaction, tracked `plugin:<Name>:<Class>`, idempotent — and on
     * ANY failure leaves the plugin disabled, records a
     * `plugin.enable.migrate_failed` audit entry, and throws a typed error. When
     * no PDO is wired, migration-on-enable is a no-op (the lifecycle-only flow
     * used by tests without a database is preserved).
     *
     * @param string $key The plugin's stable identity (original FQCN).
     * @return void
     * @throws PluginEnableMigrationFailed When a migration fails to apply.
     */
    private function applyMigrationsOnEnable(string $key): void
    {
        if ($this->pdo === null || $this->pluginLoader === null) {
            return;
        }

        $plugin = $this->pluginLoader->getPluginInstance($key);
        if ($plugin === null) {
            return;
        }

        try {
            $pdo = $this->pdo;
            QueryLimits::during($pdo, LongWork::PluginMigrations, static fn (): array => (new PluginMigrationRunner($pdo))->applyForPlugin($plugin));
        } catch (\Throwable $e) {
            $this->migrationFailed($plugin, $key, $e);
        }

        // SDK 1.152 (#1686): installed or upgraded, once per version. A failing
        // callback is logged and retried next time; it never blocks the enable.
        try {
            QueryLimits::during($pdo, LongWork::PluginMigrations, static fn () => (new \Whity\Core\Plugin\PluginInstallCallbacks($pdo))->run($plugin));
        } catch (\Throwable $e) {
            error_log('[PluginsApiHandler] install callbacks for ' . $key . ' failed: ' . $e::class);
        }
    }

    private function migrationFailed(\Whity\Sdk\PluginInterface $plugin, string $key, \Throwable $e): never
    {
        // The plugin stays DISABLED (we never reached reEnablePlugin). Log
        // the raw cause server-side; surface only a safe typed error.
        error_log('[PluginsApiHandler] enable migration failed for ' . $key . ': ' . $e->getMessage());

        $this->auditLogger?->record('plugin.enable.migrate_failed', [
            'target_type' => 'plugin',
            'metadata' => ['plugin' => $plugin->getName(), 'result' => 'migrate_failed'],
        ]);

        throw new PluginEnableMigrationFailed(
            'The plugin could not be enabled because its database migration failed.',
            ['plugin' => $plugin->getName()],
            $e
        );
    }

    /**
     * POST /api/plugins/{name}/disable - Disable a plugin
     *
     * When a loader is wired and the identifier resolves to a loaded plugin, the
     * plugin is disabled at runtime: its routes are unregistered (WC-8's
     * {@see \Whity\Core\Router::unregisterByNamespace()}), its hooks are removed,
     * and its lifecycle transitions to 'disabled'. Otherwise the handler falls
     * back to renaming the plugin file on disk to `.php.disabled`.
     *
     * @param Request $request The incoming request.
     * @param array<string, string> $params Route parameters (accepts 'name' or 'id').
     * @return Response
     */
    public function disable(Request $request, array $params): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $identifier = $this->identifier($params);
        if ($identifier === null) {
            return Response::error('Plugin identifier required', 400);
        }

        // Prefer the live loader: tear down the plugin's runtime capabilities.
        return $this->withPluginOperationLock($identifier, function () use ($identifier): Response {
            if ($this->pluginLoader !== null) {
                $key = $this->resolvePluginKey($identifier);
                if ($key !== null) {
                    try {
                        if (!$this->pluginLoader->disablePlugin($key)) {
                            return Response::error('Plugin not found', 404, ['code' => 'plugin_gone']);
                        }
                    } catch (PluginPersistenceException $e) {
                        return $this->persistenceFailed('disabled', $e);
                    }

                    $warning = $this->endCoreAccess($identifier);
                    $lifecycle = $this->pluginLoader->getLifecycle($key);
                    $this->bumpTopologyEpoch();

                    return Response::json([
                        'data' => [
                            'message' => "Plugin {$identifier} disabled",
                            'state' => $lifecycle?->getState()->value,
                        ] + $warning,
                    ], 200);
                }

                // A loader is present but the plugin is not loaded in-memory; only
                // fall through to the filesystem path when a matching file exists.
                if (!$this->hasPluginFile($identifier)) {
                    return Response::error('Plugin not found', 404, ['code' => 'plugin_gone']);
                }
            }

            $response = $this->disableOnDisk($identifier);
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $warning = $this->endCoreAccess($identifier);
                $this->bumpTopologyEpoch();
                if ($warning !== []) {
                    return Response::json(['data' => ['message' => "Plugin {$identifier} disabled"] + $warning], 200);
                }
            }

            return $response;
        });
    }

    /**
     * POST /api/plugins/{id}/re-enable - Clear the failed state of a plugin
     *
     * Returns an auto-disabled (failed) or administratively disabled plugin to
     * the active state with a clean error counter, so it may serve requests
     * again. Identity is the plugin's runtime key (its original FQCN).
     *
     * @param Request $request The incoming request.
     * @param array<string, string> $params Route parameters (expects 'id').
     * @return Response
     */
    public function reEnable(Request $request, array $params): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $id = $params['id'] ?? null;
        if ($id === null || $id === '') {
            return Response::error('Plugin ID required', 400);
        }

        $loader = $this->pluginLoader;
        if ($loader === null) {
            return Response::error('Plugin lifecycle management is unavailable', 503);
        }
        if ($this->isRemoved($id)) {
            return Response::error('This plugin was uninstalled. Reinstall it to turn it on.', 409, ['code' => 'plugin_uninstalled']);
        }

        return $this->withPluginOperationLock($id, function () use ($id, $loader): Response {
            if ($loader->holdsReplacedCode($id)) {
                return self::loadingTheNewVersion();
            }
            // #2520: run pending migrations and install/upgrade callbacks on /re-enable
            // just like /enable so a plugin is never activated without its schema.
            try {
                $this->applyMigrationsOnEnable($id);
            } catch (PluginEnableMigrationFailed $e) {
                return $this->installError($e, 422);
            }

            try {
                if (!$loader->reEnablePlugin($id)) {
                    return Response::error('Plugin not found', 404, ['code' => 'plugin_gone']);
                }
            } catch (PluginPersistenceException $e) {
                return $this->persistenceFailed('re-enabled', $e);
            }

            $lifecycle = $loader->getLifecycle($id);
            $this->bumpTopologyEpoch();

            return Response::json([
                'data' => [
                    'message' => "Plugin {$id} re-enabled",
                    'state' => $lifecycle?->getState()->value,
                ],
            ], 200);
        });
    }

    /**
     * POST /api/plugins/reload - Explicitly rescan the plugins directory.
     *
     * This RBAC-protected admin action is the sanctioned way to pick up
     * added/removed plugin files outside development, where the per-request
     * hot-reload loop is disabled (WC-160). In development the worker loop
     * already reloads each request, so this is usually a no-op there.
     *
     * A MODIFIED already-loaded plugin cannot be redefined in a live worker
     * (WC-212), so the new code is served only after a worker restart — the
     * response surfaces this via `worker_restart_required`, consistent with
     * WC-210's documented worker-restart contract.
     *
     * @param Request $request The incoming request.
     * @return Response
     */
    public function reload(Request $request): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $loader = $this->pluginLoader;
        if ($loader === null) {
            return Response::json(['data' => ['message' => 'Plugin loader unavailable; no reload performed']], 200);
        }

        $changed = $loader->reload();
        if ($changed) {
            $this->bumpTopologyEpoch();
        }

        // A modified already-loaded plugin cannot be hot-swapped in-process; the
        // loader requests a worker recycle instead. Surface that so the operator
        // knows the new code lands only after a worker restart (WC-212). Use the
        // non-clearing peek: the worker loop owns the single authoritative
        // consume, so REPORTING here must not clear the flag and defeat it.
        $workerRestartRequired = $loader->isWorkerRecyclePending();

        return Response::json([
            'data' => [
                'message' => $changed ? 'Plugins reloaded' : 'No plugin changes detected',
                'changed' => $changed,
                'worker_restart_required' => $workerRestartRequired,
            ],
        ], 200);
    }

    /**
     * POST /api/plugins/{id}/uninstall - Uninstall (disable + rollback + remove) a plugin.
     *
     * Accepts an optional JSON body: `{ "dry_run": true, "force": false, "now": true, "confirm": "Name" }`.
     * With `now` the data goes at once, by the same clean-up that ends the 30 days. It needs the
     * plugin's name in `confirm`; without it the answer is a 422 that says what would be deleted.
     * Only a signed-in operator or the CLI may send `now`, never an API key or a connected app.
     * When dry_run is true the method returns the plan without mutating anything.
     * When force is true the directory is removed even if migration rollback had
     * errors.
     *
     * Requires the PluginLoader and a PDO connection to be wired; returns 503
     * when either is absent. Returns 409 when migration rollback fails and force
     * is false.
     *
     * @param Request $request The incoming request.
     * @param array<string, string> $params Route parameters (expects 'id').
     * @return Response
     */
    public function uninstall(Request $request, array $params): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $identifier = $this->identifier($params);
        if ($identifier === null) {
            return Response::error('Plugin identifier required', 400);
        }

        // Parse body options (all optional).
        $body = [];
        $rawBody = $request->getBody();
        if ($rawBody !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                $body = $decoded;
            }
        }

        $dryRun = (bool) ($body['dry_run'] ?? false);
        $force = (bool) ($body['force'] ?? false);
        $now = (bool) ($body['now'] ?? false);

        if ($this->pdo === null) {
            return Response::error('Database connection unavailable for migration rollback', 503);
        }

        // S.7: uninstalling keeps everything for 30 days. Removing at once is an
        // operator's CLI decision (`plugin uninstall --now`), never the pages'.
        if (!$dryRun && !$now) {
            return $this->keepForThirtyDays($request, $identifier);
        }

        // It can't be undone, so an API key or a connected app never does it, whatever its person may do.
        if (!$dryRun && !GivenPermissionsApiHandler::isSignedInPerson($request)) {
            return Response::error('Only a person signed in to Whity, or someone at the server, can remove a plugin and its data at once.', 403, ['code' => 'person_only']);
        }

        if (!$dryRun && ($removal = $this->removalOf($identifier)) !== null) {
            return $this->withPluginOperationLock($identifier, fn (): Response => $this->removeNow($request, $identifier, (string) $removal['plugin_name'], (string) $removal['plugin_key'], $body['confirm'] ?? null));
        }

        // Resolve the plugin's stable FQCN key if a loader is wired.
        $key = null;
        if ($this->pluginLoader !== null) {
            $key = $this->resolvePluginKey($identifier);
        }

        if ($key === null) {
            // Filesystem fallback (plugin on disk but not loaded / no loader).
            // Validate the identifier and resolve EXACTLY ONE concrete target
            // (file OR dir) once, so the reachability gate and the removal
            // target can never diverge. safePluginPath() rejects any identifier
            // that could escape the plugin directory and realpath-anchors the
            // candidate under it.
            $target = $this->safePluginPath($identifier, '.php')          // enabled file
                ?? $this->safePluginPath($identifier, '.php.disabled')    // disabled file
                ?? $this->safePluginPath($identifier);                    // directory plugin

            if ($target === null) {
                // Distinguish a malformed/unsafe identifier (400) from a simply
                // absent one (404): if the identifier itself is invalid, none of
                // the suffix variants could ever resolve, so re-check the bare id.
                if (
                    $identifier === ''
                    || str_contains($identifier, '/')
                    || str_contains($identifier, '\\')
                    || str_contains($identifier, '.')
                ) {
                    return Response::error('Invalid plugin identifier', 400);
                }
                return Response::error('Plugin not found', 404, ['code' => 'plugin_gone']);
            }

            // Plugin is on disk but not in the loader — perform a filesystem-only
            // uninstall: rollback orphaned tracking rows and delete the target.
            $rollbackSvc = new \Whity\Core\PluginMigrationRollback($this->pdo);

            if ($dryRun) {
                $rollbackNames = $rollbackSvc->listMigrationsForPlugin($identifier);

                return Response::json([
                    'data' => [
                        'plugin' => $identifier,
                        'status' => 'unloaded',
                        'migrations_to_roll_back' => $rollbackNames,
                        'directory' => $target,
                        'will_remove_directory' => true,
                    ],
                ], 200);
            }

            if ($this->pluginLoader !== null) {
                return $this->withPluginOperationLock($identifier, fn (): Response => $this->removeNow($request, $identifier, $identifier, $identifier, $body['confirm'] ?? null));
            }

            // No plugins are loaded here, so its own clean-up can't run and its tables can't be known.
            if (($body['confirm'] ?? null) !== $identifier) {
                return $this->askForTheName($identifier, ['tables' => [], 'tables_stay' => true, 'files' => 0, 'secrets' => 0, 'left' => new \stdClass()]);
            }

            $rollbackResult = $rollbackSvc->rollback($identifier);
            $errors = $rollbackResult['errors'];

            if ($errors !== [] && !$force) {
                return Response::json([
                    'data' => [
                        'plugin' => $identifier,
                        'disabled' => false,
                        'migrations_rolled_back' => $rollbackResult['rolled_back'],
                        'directory_removed' => false,
                        'errors' => $errors,
                    ],
                ], 409);
            }

            \Whity\Core\Plugin\PersonalSwitches::forget($this->pdo, $identifier);
            // Remove exactly the target the gate matched.
            $this->removePath($target);
            $warning = $this->endCoreAccess($identifier);
            $this->bumpTopologyEpoch();

            return Response::json([
                'data' => [
                    'plugin' => $identifier,
                    'disabled' => false,
                    'migrations_rolled_back' => $rollbackResult['rolled_back'],
                    'directory_removed' => true,
                    'errors' => $errors,
                ] + $warning,
            ], 200);
        }

        // Plugin is loaded — use PluginLoader's orchestrated uninstall.
        // $key !== null here means $this->pluginLoader !== null (resolvePluginKey
        // is only asked when a loader is wired, and every null-key path returned above).

        $loader = $this->pluginLoader;

        if ($dryRun) {
            $plan = $loader->planUninstall($key);
            if ($plan === null) {
                return Response::error('Plugin not found', 404, ['code' => 'plugin_gone']);
            }

            return Response::json(['data' => $plan], 200);
        }

        $name = $identifier;
        foreach ($this->loaderMetadata() as $meta) {
            if ($meta['id'] === $key) {
                $name = $meta['name'];
            }
        }

        return $this->withPluginOperationLock($identifier, fn (): Response => $this->removeNow($request, $identifier, $name, $key, $body['confirm'] ?? null));
    }

    /**
     * Uninstall and clean up at once (WHIT-2108): the same steps as after the 30 days, so nothing
     * is left that the usual way would delete. A clean-up that fails leaves the plugin uninstalled
     * and kept, and can be asked for again.
     */
    private function removeNow(Request $request, string $identifier, string $name, string $key, mixed $confirm): Response
    {
        $loader = $this->pluginLoader;
        if ($loader === null || $this->pdo === null || $this->records === null) {
            return Response::error('Removing at once needs the plugins to be loaded', 503);
        }
        $job = new PurgeRemovedPluginsJob($this->pdo, static fn (): PluginLoader => $loader, $this->auditLogger, stored: $this->stored);

        if ($confirm !== $name) {
            try {
                $plan = $job->preview($loader, $name);
            } catch (\Throwable) {
                return Response::error("The file storage doesn't answer, so nothing was removed. Try again later.", 503);
            }
            $plugin = $loader->getPluginInstance($key);

            return $this->askForTheName($name, [
                'tables' => $plugin instanceof PluginTablesInterface ? array_keys($plugin->getOwnedTables()) : [],
                'tables_stay' => $plugin === null,
                'files' => $plan['files'],
                'secrets' => $plan['secrets'],
                'left' => (object) $plan['left'],
                ...self::usedBy(new CodePluginActivation($this->pdo), $name),
            ]);
        }

        $atOnce = false;
        if ($this->records->removal($name) === null) {
            $atOnce = true;
            $kept = $this->keepForThirtyDays($request, $identifier, tell: false);
            if ($kept->getStatusCode() !== 200) {
                return $kept;
            }
        }
        // While the loader still knows the plugin's name. Also when it is waiting out its 30 days: a first try may have failed.
        $warning = $this->endCoreAccess($identifier);
        // It runs the plugin's own clean-up, so it may take as long as its migrations do.
        $result = QueryLimits::during($this->pdo, LongWork::PluginMigrations, static fn (): array => $job->purge($loader, only: $name, atOnce: $atOnce));
        $this->bumpTopologyEpoch();
        if ($result['purged'] !== [$name]) {
            error_log('[PluginsApiHandler] uninstall failed: ' . ($result['reasons'][$name] ?? 'not found'));

            return Response::json(['data' => [
                'plugin' => $name,
                'disabled' => true,
                'migrations_rolled_back' => [],
                'directory_removed' => false,
                'errors' => ['The plugin could not remove its data. It is off, and what is left is kept. Run this again, or look in the server log for the reason.'],
            ] + $warning], 409);
        }

        return Response::json(['data' => [
            'plugin' => $name,
            'disabled' => true,
            'migrations_rolled_back' => [],
            'directory_removed' => true,
            'errors' => [],
            'files' => $result['removed'][$name]['files'],
            'secrets' => $result['removed'][$name]['secrets'],
            'left' => (object) $result['removed'][$name]['left'],
        ] + $warning], 200);
    }

    /** @return array{workspaces: int, all: bool} how many workspaces have it on, and whether that is because it is on for everyone */
    private static function usedBy(CodePluginActivation $use, string $name): array
    {
        return ['workspaces' => $use->workspacesUsing($name), 'all' => $use->accessOf($name) === CodePluginActivation::ALL];
    }

    /** @param array<string, mixed> $deletes */
    private function askForTheName(string $name, array $deletes): Response
    {
        return Response::error("This deletes the plugin's data for good. Send its name in `confirm` to go on.", 422, [
            'reason' => 'confirm_name',
            'plugin' => $name,
            'deletes' => $deletes,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function removalOf(string $identifier): ?array
    {
        foreach ($this->records?->removals() ?? [] as $row) {
            if ($row['plugin_name'] === $identifier || $row['plugin_key'] === $identifier) {
                return $row;
            }
        }

        return null;
    }

    /**
     * GET /api/plugins/removed - Plugins kept after uninstalling (S.7).
     *
     * An operator's list: who removed what describes the deployment, so a
     * workspace gets an empty one rather than a 403 on a page it can open.
     */
    public function removed(Request $request): Response
    {
        if ($this->records === null || !PluginOperatorGate::isOperator()) {
            return Response::json(['data' => []], 200);
        }

        $rows = array_map(static fn (array $row): array => [
            'name' => (string) $row['plugin_name'],
            'version' => $row['version'] !== null ? (string) $row['version'] : null,
            'removed_by' => $row['removed_by_name'] !== null ? (string) $row['removed_by_name'] : null,
            'removed_at' => (string) $row['removed_at'],
            'purge_after' => (string) $row['purge_after'],
            'purge_failed' => $row['purge_error'] !== null,
            'purge_blocked' => $row['purge_error'] === PluginRecords::PURGE_BLOCKED,
        ], $this->records->removals());

        return Response::json(['data' => $rows], 200);
    }

    /**
     * POST /api/plugins/{name}/roles/{role}/approve {tenant_id?} - Let a plugin
     * grant its own permissions to an existing role it did not create (#1907).
     *
     * Since migration 221 (GHSA-r4hx-wj99-jw8m) a plugin grants only to roles it
     * created or roles the operator approved for it. Roles a plugin made before
     * 0.2.26 carry no creator, so they need this, one role at a time: there is
     * deliberately no automatic backfill. Operators only, audited, idempotent.
     *
     * The plugin must be loaded and must name the role in its role grants, so an
     * approval always answers a refusal the seeder can make. The plugin's grants
     * are applied at once, still limited to the permissions it declares itself.
     * `tenant_id` picks a workspace's role; without it the global role.
     *
     * @param Request $request The incoming request.
     * @param array<string, string> $params Route parameters ('name', 'role').
     * @return Response
     */
    public function approveRole(Request $request, array $params): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $identifier = $this->identifier($params);
        $roleName = $params['role'] ?? '';
        if ($identifier === null || $roleName === '') {
            return Response::error('Plugin and role are required', 400);
        }
        if ($this->pdo === null || $this->pluginLoader === null) {
            return Response::error('Plugins are not available here', 503);
        }

        $tenantId = PluginRoleSeeder::SYSTEM_TENANT_ID;
        $rawBody = $request->getBody();
        if ($rawBody !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded) && isset($decoded['tenant_id'])) {
                if (!is_int($decoded['tenant_id']) || $decoded['tenant_id'] < 0) {
                    return Response::error('tenant_id must be a workspace id', 400);
                }
                $tenantId = $decoded['tenant_id'];
            }
        }

        $key = $this->resolvePluginKey($identifier);
        $plugin = $key !== null ? $this->pluginLoader->getPluginInstance($key) : null;
        if ($plugin === null) {
            return Response::error("Plugin {$identifier} is not loaded", 404);
        }
        $pluginName = $plugin->getName();

        $declared = [];
        if ($plugin instanceof PluginRolesInterface) {
            try {
                $declared = array_merge(array_keys($plugin->getRoles()), array_keys($plugin->getRolePermissions()));
            } catch (\Throwable) {
                $declared = [];
            }
        }
        if (!in_array($roleName, $declared, true)) {
            return Response::error("Plugin {$pluginName} does not grant permissions to role {$roleName}", 422);
        }

        $seeder = new PluginRoleSeeder($this->pdo);
        $roleId = $seeder->roleId($roleName, $tenantId);
        if ($roleId === null) {
            return Response::error("Role {$roleName} does not exist", 404);
        }

        $createdByPlugin = $seeder->mayGrant($roleId, $pluginName, $tenantId);
        $recorded = $seeder->approveRole($pluginName, $roleId, AuditContext::getActorUserId());

        $this->auditLogger?->record('plugin.role_approve', [
            'target_type' => 'role',
            'target_id' => $roleId,
            'metadata' => [
                'plugin' => $pluginName,
                'role' => $roleName,
                'role_tenant_id' => $tenantId === PluginRoleSeeder::SYSTEM_TENANT_ID ? null : $tenantId,
                'result' => $recorded ? 'approved' : 'already_approved',
            ],
        ]);

        // Apply the plugin's grants now rather than at the next boot.
        $seeder->seed($plugin, $tenantId);

        return Response::json([
            'data' => [
                'plugin' => $pluginName,
                'role' => $roleName,
                'role_id' => $roleId,
                'tenant_id' => $tenantId === PluginRoleSeeder::SYSTEM_TENANT_ID ? null : $tenantId,
                'already_allowed' => $createdByPlugin || !$recorded,
            ],
        ], 200);
    }

    /**
     * POST /api/plugins/{name}/reinstall - Restore a plugin within its 30 days.
     *
     * Its files and tables were never touched, so this is forgetting the removal
     * and returning it to the state it was uninstalled in.
     *
     * @param array<string, string> $params Route parameters (expects 'name').
     */
    public function reinstall(Request $request, array $params): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $name = $params['name'] ?? '';
        $removal = $this->records?->removal($name);
        if ($this->records === null || $removal === null) {
            return Response::error('Plugin not found', 404, ['code' => 'plugin_gone']);
        }

        $this->records->forgetRemoval($name);
        $this->auditLogger?->record('plugin.reinstalled', [
            'target_type' => 'plugin',
            'metadata' => ['plugin' => $name, 'version' => $removal['version'] ?? null],
        ]);

        if (DbBool::of($removal['was_active'])) {
            $enabled = $this->enable($request, ['name' => (string) $removal['plugin_key']]);
            if ($enabled->getStatusCode() === 200 && $this->pdo !== null) {
                PluginRemovalNotifier::forInstallation($this->pdo)->back($removal, $this->pluginLoader?->getDisplayNames()[$name] ?? null);
            }

            return $enabled;
        }

        return Response::json(['data' => ['message' => "Plugin {$name} reinstalled", 'state' => 'disabled']], 200);
    }

    private function keepForThirtyDays(Request $request, string $identifier, bool $tell = true): Response
    {
        if ($this->records === null) {
            return Response::error('Database connection unavailable', 503);
        }

        $key = $this->pluginLoader !== null ? $this->resolvePluginKey($identifier) : null;
        if ($key === null && (str_contains($identifier, '/') || str_contains($identifier, '\\') || str_contains($identifier, '.'))) {
            return Response::error('Invalid plugin identifier', 400);
        }
        $name = $identifier;
        $version = null;
        $wasActive = false;

        if ($key !== null) {
            foreach ($this->loaderMetadata() as $meta) {
                if ($meta['id'] === $key) {
                    $name = $meta['name'];
                    $version = $meta['version'] !== '' ? $meta['version'] : null;
                    $wasActive = $meta['status'] === 'active';
                }
            }
        } elseif (
            $this->safePluginPath($identifier, '.php') === null
            && $this->safePluginPath($identifier, '.php.disabled') === null
            && $this->safePluginPath($identifier) === null
        ) {
            return Response::error('Plugin not found', 404, ['code' => 'plugin_gone']);
        }

        if ($this->records->removal($name) !== null) {
            return Response::error('This plugin was already uninstalled.', 409, ['code' => 'already_uninstalled']);
        }
        $version ??= $this->records->install($name)['version'] ?? null;

        // A key is only resolved when a loader is wired (see above).
        if ($key !== null) {
            try {
                $this->pluginLoader->disablePlugin($key);
            } catch (PluginPersistenceException $e) {
                return $this->persistenceFailed('disabled', $e);
            }
        } elseif ($this->safePluginPath($identifier, '.php') !== null) {
            $wasActive = true;
            $this->disableOnDisk($identifier);
        }
        $warning = $this->endCoreAccess($identifier);

        $this->records->markRemoved($name, $key ?? $identifier, $version, $wasActive, PluginOperatorGate::actorProfile($request));
        if ($tell && $this->pdo !== null) {
            PluginRemovalNotifier::forInstallation($this->pdo)->removed($name, $this->pluginLoader?->getDisplayNames()[$name] ?? null);
        }
        $this->auditLogger?->record('plugin.uninstalled', [
            'target_type' => 'plugin',
            'metadata' => ['plugin' => $name, 'version' => $version, 'kept_days' => PluginRecords::KEEP_DAYS],
        ]);
        $this->bumpTopologyEpoch();

        return Response::json(['data' => [
            'plugin' => $name,
            'disabled' => true,
            'kept_days' => PluginRecords::KEEP_DAYS,
            'migrations_rolled_back' => [],
            'directory_removed' => false,
            'errors' => [],
        ] + $warning], 200);
    }

    private function isRemoved(string $identifier): bool
    {
        return $this->removalOf($identifier) !== null;
    }

    /**
     * Hide what's been uninstalled and add what the deployment knows about each
     * plugin. Trust is "verified" only while {@see StoreMarks} holds a live mark
     * from a pinned store for the exact installed package (WHIT-1014,
     * VERIFIED-PLUGINS-SECURITY.md 4.1); nothing in the plugin, its manifest or a
     * store catalogue field can raise it.
     *
     * @param list<array<string, mixed>> $plugins
     * @return list<array<string, mixed>>
     */
    private function withRecords(array $plugins): array
    {
        $installs = $this->records?->installs() ?? [];
        $removed = [];
        foreach ($this->records?->removals() ?? [] as $row) {
            $removed[(string) $row['plugin_name']] = true;
            $removed[(string) $row['plugin_key']] = true;
        }

        $out = [];
        foreach ($plugins as $plugin) {
            $id = (string) $plugin['id'];
            $name = (string) $plugin['name'];
            $lifecycleId = (string) ($plugin['lifecycle_id'] ?? '');
            if (isset($removed[$id]) || isset($removed[$name]) || isset($removed[$lifecycleId])) {
                continue;
            }

            $mark = $this->storeMarks?->mark($name);
            $plugin['trust'] = $mark === null ? StoreCatalogueEntry::TRUST_UNVERIFIED : 'verified';
            $plugin['mark'] = $mark;
            $install = $installs[$name] ?? $installs[$id] ?? null;
            if ($install !== null) {
                $plugin['install'] = self::installFacts($install);
                // A plugin that's turned off isn't loaded, so the loader can't say.
                if (($plugin['version'] ?? '') === '') {
                    $plugin['version'] = (string) $install['version'];
                }
            }
            $out[] = $plugin;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $install
     * @return array<string, mixed>
     */
    private static function installFacts(array $install): array
    {
        return [
            'source' => (string) $install['source'],
            'store_host' => $install['store_host'] ?? null,
            'installed_by' => $install['installed_by_name'] ?? null,
            'installed_at' => (string) $install['installed_at'],
            'permissions' => PluginRecords::decodeList($install['permissions'] ?? null),
            'outside_domains' => PluginRecords::decodeList($install['outside_domains'] ?? null),
            'update_waiting' => PluginRecords::waiting($install),
        ];
    }

    /**
     * Remove a path recursively (file or directory).
     *
     * @param string $path Absolute path to remove.
     */
    private function removePath(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            return;
        }
        $files = array_diff($entries, ['.', '..']);
        foreach ($files as $file) {
            $this->removePath($path . '/' . (string) $file);
        }

        @rmdir($path);
    }

    /**
     * Get lifecycle status snapshots from the loader, if available.
     *
     * @return array<int, array{id: string, name: string, state: string, consecutive_errors: int, last_error: array{message: string, type: string, trace: string, at: int}|null}>
     */
    private function loaderStatuses(): array
    {
        if ($this->pluginLoader === null) {
            return [];
        }

        return $this->pluginLoader->getPluginStatuses();
    }

    /**
     * Index loader statuses by plugin name for matching against on-disk files.
     *
     * @return array<string, array{id: string, name: string, state: string, consecutive_errors: int, last_error: array{message: string, type: string, trace: string, at: int}|null}>
     */
    private function lifecycleStatusByName(): array
    {
        $byName = [];
        foreach ($this->loaderStatuses() as $status) {
            // A quarantined duplicate must not mask the healthy plugin that
            // actually serves under this name (WC-165 review): the ACTIVE
            // lifecycle wins the by-name slot.
            if (isset($byName[$status['name']]) && $byName[$status['name']]['state'] === 'active') {
                continue;
            }
            $byName[$status['name']] = $status;
        }

        // Fallback index: quarantined plugins whose declared name differs from
        // their folder name would otherwise be invisible in the listing — key
        // them additionally by the namespace root of their FQCN id (which IS
        // the folder name for directory plugins).
        foreach ($this->loaderStatuses() as $status) {
            $namespaceRoot = explode('\\', $status['id'])[0];
            if ($namespaceRoot !== '' && !isset($byName[$namespaceRoot])) {
                $byName[$namespaceRoot] = $status;
            }
        }

        return $byName;
    }

    /**
     * Resolve the lifecycle fields for a filesystem-listed plugin id.
     *
     * @param string $id The filesystem-derived plugin id.
     * @param array<string, array{id: string, name: string, state: string, consecutive_errors: int, last_error: array{message: string, type: string, trace: string, at: int}|null}> $byName
     * @return array{state?: string, consecutive_errors?: int, last_error?: array{message: string, type: string, trace: string, at: int}|null, lifecycle_id?: string}
     */
    private function matchLifecycle(string $id, array $byName): array
    {
        $status = $byName[$id] ?? null;
        if ($status === null) {
            return [];
        }

        return [
            'state' => $status['state'],
            'consecutive_errors' => $status['consecutive_errors'],
            'last_error' => $status['last_error'],
            'lifecycle_id' => $status['id'],
        ];
    }

    /**
     * Get admin-facing plugin metadata from the loader, if available.
     *
     * @return array<int, array{id: string, name: string, version: string, status: string, routes_count: int, permissions_count: int}>
     */
    private function loaderMetadata(): array
    {
        if ($this->pluginLoader === null) {
            return [];
        }

        return $this->pluginLoader->getPluginMetadata();
    }

    /**
     * Index loader metadata by plugin name for matching against on-disk files.
     *
     * @return array<string, array{id: string, name: string, version: string, status: string, routes_count: int, permissions_count: int}>
     */
    private function metadataByName(): array
    {
        $byName = [];
        foreach ($this->loaderMetadata() as $meta) {
            $byName[$meta['name']] = $meta;
        }

        return $byName;
    }

    /**
     * Resolve the AC #1 metadata fields for a filesystem-listed plugin id.
     *
     * @param string $id The filesystem-derived plugin id.
     * @param array<string, array{id: string, name: string, version: string, status: string, routes_count: int, permissions_count: int}> $byName
     * @return array{version?: string, status?: string, routes_count?: int, permissions_count?: int}
     */
    private function matchMetadata(string $id, array $byName): array
    {
        $meta = $byName[$id] ?? null;
        if ($meta === null) {
            return [];
        }

        return [
            'version' => $meta['version'],
            'status' => $meta['status'],
            'routes_count' => $meta['routes_count'],
            'permissions_count' => $meta['permissions_count'],
        ];
    }

    /**
     * Default metadata for plugins with no live loader information.
     *
     * The `+=` merge in {@see list()} means these only fill gaps left by
     * {@see matchMetadata()}/{@see matchLifecycle()}, so a loaded plugin's real
     * values always win. Status defaults to the on-disk enabled/disabled flag.
     *
     * @param bool $enabled Whether the plugin file is enabled on disk.
     * @return array{version: string|null, status: string, routes_count: int|null, permissions_count: int|null}
     */
    private function defaultMetadata(bool $enabled): array
    {
        return [
            'version' => null,
            'status' => $enabled ? 'enabled' : 'disabled',
            'routes_count' => null,
            'permissions_count' => null,
        ];
    }

    /**
     * Determine whether loader metadata was already represented in the listing.
     *
     * @param array{id: string, name: string, version: string, status: string, routes_count: int, permissions_count: int} $meta
     * @param array<int, array<string, mixed>> $plugins
     * @return bool
     */
    private function metadataAlreadyListed(array $meta, array $plugins): bool
    {
        foreach ($plugins as $plugin) {
            if (($plugin['name'] ?? null) === $meta['name']) {
                return true;
            }
            if (($plugin['name'] ?? null) === $meta['id']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract the plugin identifier from route params, accepting 'name' or 'id'.
     *
     * @param array<string, string> $params Route parameters.
     * @return string|null The identifier, or null when absent/empty.
     */
    private function identifier(array $params): ?string
    {
        $identifier = $params['name'] ?? $params['id'] ?? null;

        return ($identifier === null || $identifier === '') ? null : $identifier;
    }

    /**
     * Resolve a human name or FQCN identifier to a loaded plugin's stable key.
     *
     * Matches first by the plugin's runtime key (original FQCN), then by its
     * human-readable name, so admin routes may use either.
     *
     * @param string $identifier The name or FQCN supplied by the caller.
     * @return string|null The plugin's stable key, or null if it is not loaded.
     */
    private function resolvePluginKey(string $identifier): ?string
    {
        foreach ($this->loaderMetadata() as $meta) {
            if ($meta['id'] === $identifier || $meta['name'] === $identifier) {
                return $meta['id'];
            }
        }

        // The listing's id for a folder whose plugin declares another name.
        return $this->folderMetadata($identifier)['id'] ?? null;
    }

    /**
     * The loaded plugin that lives in this plugin folder, whatever name it
     * declares. The folder is the namespace root of its class (PSR-4).
     *
     * @return array{id: string, name: string, version: string, status: string, routes_count: int, permissions_count: int}|null
     */
    private function folderMetadata(string $folder): ?array
    {
        // Single-file plugins share a namespace root that names no folder.
        if (!self::isBareName($folder) || !is_dir($this->pluginDir . '/' . $folder)) {
            return null;
        }
        foreach ($this->loaderMetadata() as $meta) {
            if (str_starts_with($meta['id'], $folder . '\\')) {
                return $meta;
            }
        }

        return null;
    }

    /**
     * Whether an enabled or disabled plugin file exists on disk for the id.
     *
     * @param string $id The filesystem-derived plugin id.
     * @return bool
     */
    private function hasPluginFile(string $id): bool
    {
        return $this->safePluginPath($id, '.php') !== null
            || $this->safePluginPath($id, '.php.disabled') !== null;
    }

    /**
     * Resolve a deletion/lookup candidate path for a plugin identifier, refusing
     * any identifier that could escape the plugin directory.
     *
     * A plugin identifier is a bare class-name segment: it must not be empty,
     * contain a path separator (`/` or `\`), or contain a `.` (which would allow
     * `.`/`..` relative components or dotted traversal). After building the
     * candidate path it is realpath-anchored under the plugin directory so that
     * even symlink/normalisation tricks cannot point outside it. Mirrors the
     * proven guard in PluginLoader::resolvePluginDirectory.
     *
     * @param string $identifier The raw route identifier.
     * @param string $suffix Optional suffix to append (e.g. '.php' or '').
     * @return string|null The validated absolute candidate path, or null when the
     *                     identifier is unsafe OR no such path exists on disk.
     */
    private function safePluginPath(string $identifier, string $suffix = ''): ?string
    {
        // Reject empty, separators, and any dot (no relative components, no
        // dotted traversal). A plugin id is a single bare name segment.
        if (!self::isBareName($identifier)) {
            return null;
        }

        $candidate = $this->pluginDir . '/' . $identifier . $suffix;

        $realPluginDir = realpath($this->pluginDir);
        if ($realPluginDir === false) {
            // Plugin dir does not exist (tests / fresh installs): the dot/separator
            // rejection above already prevents traversal, so fall back to a plain
            // existence check against the constructed candidate.
            return file_exists($candidate) ? $candidate : null;
        }

        $realCandidate = realpath($candidate);
        if ($realCandidate === false) {
            return null;
        }

        // Anchor with a trailing separator so "/var/plugins_evil" cannot pass a
        // prefix check against "/var/plugins".
        $anchor = rtrim($realPluginDir, '/\\') . DIRECTORY_SEPARATOR;
        if (!str_starts_with($realCandidate . DIRECTORY_SEPARATOR, $anchor)) {
            return null;
        }

        return $candidate;
    }

    /**
     * A plugin id that names one thing inside the plugin folder: not empty, no
     * separator, no dot, and no NUL byte (which some filesystem calls cut at).
     */
    private static function isBareName(string $identifier): bool
    {
        return $identifier !== ''
            && !str_contains($identifier, '/')
            && !str_contains($identifier, '\\')
            && !str_contains($identifier, '.')
            && !str_contains($identifier, "\0");
    }

    /**
     * Enable a plugin by renaming its `.php.disabled` file back to `.php`.
     *
     * @param string $id The filesystem-derived plugin id.
     * @return Response
     */
    private function enableOnDisk(string $id): Response
    {
        // WHIT-1273 (#2251): the router percent-decodes `{name}`, so it can
        // carry `/` and `..`. Only a bare name inside the plugin folder.
        if (!self::isBareName($id)) {
            return Response::error('Invalid plugin identifier', 400);
        }
        if ($this->safePluginPath($id, '.php') !== null) {
            return Response::json(['data' => ['message' => 'Plugin already enabled']], 200);
        }

        $disabledPath = $this->safePluginPath($id, '.php.disabled');
        if ($disabledPath === null) {
            return Response::error('Plugin not found', 404, ['code' => 'plugin_gone']);
        }

        if (rename($disabledPath, $this->pluginDir . '/' . $id . '.php')) {
            return Response::json(['data' => ['message' => "Plugin {$id} enabled"]], 200);
        }

        return Response::error('Failed to enable plugin', 500, ['code' => 'turn_on_failed']);
    }

    /**
     * Disable a plugin by renaming its `.php` file to `.php.disabled`.
     *
     * @param string $id The filesystem-derived plugin id.
     * @return Response
     */
    private function disableOnDisk(string $id): Response
    {
        // WHIT-1273 (#2251): see enableOnDisk().
        if (!self::isBareName($id)) {
            return Response::error('Invalid plugin identifier', 400);
        }
        if ($this->safePluginPath($id, '.php.disabled') !== null) {
            return Response::json(['data' => ['message' => 'Plugin already disabled']], 200);
        }

        $enabledPath = $this->safePluginPath($id, '.php');
        if ($enabledPath === null) {
            return Response::error('Plugin not found', 404, ['code' => 'plugin_gone']);
        }

        if (rename($enabledPath, $this->pluginDir . '/' . $id . '.php.disabled')) {
            return Response::json(['data' => ['message' => "Plugin {$id} disabled"]], 200);
        }

        return Response::error('Failed to disable plugin', 500);
    }

    /**
     * Acquire a non-blocking per-plugin PostgreSQL advisory lock around lifecycle
     * write operations so overlapping enable/disable/re-enable/uninstall requests
     * return 409 Conflict instead of racing on DDL or disk sentinels (#2521).
     *
     * @param callable(): Response $operation
     */
    private function withPluginOperationLock(string $identifier, callable $operation): Response
    {
        if ($this->pdo === null || $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return $operation();
        }

        $canonical = strtolower($this->resolvePluginKey($identifier) ?? $identifier);
        $unsigned = crc32($canonical);
        $lockId = $unsigned > 0x7FFFFFFF ? $unsigned - 0x100000000 : $unsigned;
        $lockNs = 0x5748504C; // 'WHPL'

        $tryLock = $this->pdo->prepare('SELECT pg_try_advisory_lock(:ns, :id)');
        $tryLock->bindValue(':ns', $lockNs, \PDO::PARAM_INT);
        $tryLock->bindValue(':id', $lockId, \PDO::PARAM_INT);
        $tryLock->execute();
        if (!DbBool::of($tryLock->fetchColumn())) {
            return Response::error('Another lifecycle operation is already in progress for this plugin.', 409, [
                'reason' => 'plugin_operation_in_progress',
            ]);
        }

        try {
            return $operation();
        } finally {
            try {
                $unlock = $this->pdo->prepare('SELECT pg_advisory_unlock(:ns, :id)');
                $unlock->bindValue(':ns', $lockNs, \PDO::PARAM_INT);
                $unlock->bindValue(':id', $lockId, \PDO::PARAM_INT);
                $unlock->execute();
            } catch (\Throwable) {
                // Connection closing or aborted; PostgreSQL releases session locks on disconnect.
            }
        }
    }

    /**
     * The plugin is off or gone for every workspace, so the core permissions
     * approved for its roles end in every workspace too, whether or not it was
     * loaded. Turning it on again asks for a new approval. When it fails the
     * plugin is still off; the answer says so and the next plugin load tries
     * again ({@see PluginCoreGrants::finishRemovals()}).
     *
     * @return array{warning?: string} What to add to the answer.
     */
    private function endCoreAccess(string $identifier): array
    {
        if ($this->pdo === null) {
            return [];
        }

        // Approvals are kept under the name the plugin declares; the identifier
        // may be its key or its folder.
        $names = [$identifier => true];
        $key = $this->pluginLoader !== null ? $this->resolvePluginKey($identifier) : null;
        foreach ($key !== null ? $this->loaderMetadata() : [] as $meta) {
            if ($meta['id'] === $key) {
                $names[$meta['name']] = true;
            }
        }

        try {
            $grants = new PluginCoreGrants($this->pdo);
            foreach (array_keys($names) as $name) {
                $grants->removeEverywhere((string) $name);
            }
        } catch (\PDOException $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[PluginsApiHandler] core permissions not taken back for ' . $identifier, $e);

            return ['warning' => "The core permissions approved for this plugin could not be taken back yet. Whity tries again the next time it loads its plugins. If the plugin's details still list them afterwards, take them back there."];
        }

        return [];
    }

    /**
     * Advance the shared plugin topology epoch so sibling FrankenPHP workers
     * reload plugin state on their next request (#2519).
     */
    private function bumpTopologyEpoch(): void
    {
        if ($this->pdo === null) {
            return;
        }

        (new \Whity\Core\Plugin\PluginTopologyEpoch($this->pdo))->bump();
    }
}
