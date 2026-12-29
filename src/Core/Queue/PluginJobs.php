<?php

declare(strict_types=1);

namespace Whity\Core\Queue;

use Psr\Log\LoggerInterface;
use Throwable;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Plugin\PluginTopologyEpoch;
use Whity\Core\PluginLoader;
use Whity\Core\Router;

/**
 * Registers the PLUGIN-contributed job handlers into a {@see JobRegistry} — the
 * plugin-side sibling of {@see CoreJobs}.
 *
 * Used by callers that have no plugin loader of their own: the `queue:work`
 * worker is a bare CLI process that serves no HTTP and wires no registries, but
 * it is the process that actually RUNS queued work, so it is precisely where a
 * plugin's handlers have to be known. An entry point that already holds a
 * fully-wired loader (public/index.php) calls
 * {@see PluginLoader::collectJobs()} on THAT loader instead — a second, throwaway
 * loader there would re-run every plugin's constructor and answer from a
 * different lifecycle state than the one serving requests.
 *
 * The plugins register into a throwaway Router with no permission registry and
 * no role seeder: nothing in the worker process serves HTTP, so routes and role
 * seeding are not capabilities it needs.
 *
 * A HOOK MANAGER, however, is not an HTTP concern and the worker does need one
 * (#935). Job handlers dispatch events — core CRUD through the hook map
 * {@see AuditLogger::subscribe()} binds, plugins through their declared events
 * ({@see \Whity\Sdk\PluginEventsInterface}) — and with no manager wired here
 * those dispatches reached no listener, so a job wrote no audit row at all.
 * Silently: a dispatch nobody listens to is indistinguishable from one whose
 * listeners did nothing, and a job runs unattended, so there is nobody present
 * to notice the row that never appeared.
 */
final class PluginJobs
{
    /**
     * @param string|null      $pluginDir   Defaults to the host's own plugins directory.
     * @param HookManager|null $hooks       The worker's hook manager, so a job's
     *                                      events reach their listeners (#935).
     * @param AuditLogger|null $auditLogger Writer that plugin-declared events are
     *                                      subscribed to. Wired together with the
     *                                      hook manager or not at all — a logger
     *                                      with no manager has nothing to hear.
     * @param array{slots: \Whity\Core\Document\Slots\TemplateSlotRegistry, fields: \Whity\Core\Document\Fields\DocumentFieldRegistry}|null $documentRegistries
     *                                      The worker's document registries (WHIT-742).
     * @param \Whity\Core\Messaging\MessageChannelRegistry|null $messageChannels
     *                                      The worker's channels, so a plugin's channel
     *                                      can send what Messages queued (ADR 0016).
     * @param (\Closure(string): bool)|null $killSwitch
     *                                      Which plugins a signed revocation list
     *                                      killed, so their code is never loaded (WHIT-1338).
     * @param \Whity\Core\Settings\PluginSettingsRegistry|null $pluginSettings
     *                                      Where the plugins' declared settings go, so a
     *                                      job can read its own plugin's (WHIT-1526).
     * @param \Whity\Core\Loyalty\WalletIssuers|null $walletIssuers
     *                                      The worker's, so a plugin's issuer can update
     *                                      customers' loyalty cards (WHIT-1525).
     * @param \Whity\Core\Goals\MetricRegistry|null $metrics
     *                                      The worker's, so a plugin's metrics are
     *                                      counted at night (WHIT-1511).
     * @param \Whity\Core\Plugin\Workspace\CodePluginActivation|null $activation
     *                                      Which plugins are on in which workspace, the
     *                                      same object a request asks: a plugin hears
     *                                      only the workspaces where it is on (WHIT-2042).
     * @return PluginLoader|null The loader, or null when plugins couldn't load.
     */
    public static function register(
        JobRegistry $registry,
        ?string $pluginDir = null,
        ?LoggerInterface $logger = null,
        ?HookManager $hooks = null,
        ?AuditLogger $auditLogger = null,
        ?array $documentRegistries = null,
        ?\Whity\Core\Messaging\MessageChannelRegistry $messageChannels = null,
        ?\Closure $killSwitch = null,
        ?\Whity\Core\Settings\PluginSettingsRegistry $pluginSettings = null,
        ?\Whity\Core\Loyalty\WalletIssuers $walletIssuers = null,
        ?\Whity\Core\Goals\MetricRegistry $metrics = null,
        ?\Whity\Core\Plugin\Workspace\CodePluginActivation $activation = null,
    ): ?PluginLoader {
        $pluginDir ??= dirname(__DIR__, 3) . '/plugins';

        // A worker that cannot load plugins must still run CORE's jobs —
        // notification delivery and error alerting among them. Discovery failing
        // is a degraded worker, never a dead one.
        try {
            $loader = new PluginLoader(
                $pluginDir,
                new Router(''),
                null,
                $hooks,
                $logger,
                null,
                null,
                null,
                null,
                null,
                $pluginSettings,
                $auditLogger
            );
            if ($documentRegistries !== null) {
                $loader->setDocumentRegistries($documentRegistries['slots'], $documentRegistries['fields']);
            }
            if ($messageChannels !== null) {
                $loader->setMessageChannels($messageChannels);
            }
            if ($walletIssuers !== null) {
                $walletIssuers->setWorkspaceGate($loader);
                $loader->setWalletIssuers($walletIssuers);
            }
            if ($metrics !== null) {
                $loader->setMetrics($metrics);
            }
            // WHIT-1338: a killed plugin's code doesn't run in the queue worker.
            if ($killSwitch !== null) {
                $loader->setKillSwitch($killSwitch);
            }
            if ($activation !== null) {
                $loader->setWorkspaceActivation($activation);
            }
            $loader->load();
            $loader->collectJobs($registry);

            return $loader;
        } catch (Throwable $e) {
            $message = '[queue] plugin jobs unavailable, running core handlers only: ' . $e->getMessage();
            if ($logger !== null) {
                $logger->error($message, ['exception' => $e::class]);
            } else {
                error_log($message);
            }
        }

        return null;
    }

    /**
     * Whether a long-running process holds plugins that are no longer the ones
     * on disk: one was switched on or off for everybody, added, removed or
     * updated (WHIT-2042). The process then starts again: PHP can't load a class
     * twice, so an updated plugin would go on with its old code, and one that
     * was switched off with its listeners. The same for one a signed list has
     * blocked since: that changes no file and moves no counter.
     *
     * The files are looked at only when the counter the web processes use moved
     * past `$loadedAt`. A plugin that writes `.php` files of its own while it
     * runs doesn't move the counter, so it can't end one process after another:
     * each new one reads the counter again before it loads the plugins.
     *
     * @param \Closure(): int $epoch reads the counter, {@see PluginTopologyEpoch::current()}
     * @param int $loadedAt the counter just before the plugins were loaded
     * @return \Closure(): bool
     */
    public static function outdated(\Closure $epoch, PluginLoader $loader, int $loadedAt, ?LoggerInterface $logger = null): \Closure
    {
        $seen = $loadedAt;
        // Blocked and loaded all the same: the next process would load it too.
        $blocked = $loader->killedPluginsHeld();

        return static function () use ($epoch, $loader, $logger, $blocked, &$seen): bool {
            $new = array_values(array_diff($loader->killedPluginsHeld(), $blocked));
            if ($new !== []) {
                $logger?->warning('[plugins] blocked since they were loaded', ['plugins' => $new]);

                return true;
            }
            $now = $epoch();
            if ($now <= $seen) {
                return false;
            }
            $changed = $loader->changedOnDisk();
            if ($changed !== []) {
                $logger?->warning('[plugins] files changed since they were loaded', ['plugins' => $changed]);

                return true;
            }
            $seen = $now;

            return false;
        };
    }
}
