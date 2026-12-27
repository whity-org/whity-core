<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\DatabaseNotificationRenderer;
use Whity\Core\Notification\HostPluginNotifier;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Notification\NotificationPreferenceResolver;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\NotificationTemplateRepository;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Sdk\Notification\PluginNotifier;

/**
 * The per-plugin host services that need nothing but the database, registered
 * once here and called from each entry point (web, CLI, queue worker), so a
 * plugin's job reaches the same service as its routes.
 */
final class HostPluginServices
{
    private function __construct()
    {
    }

    /**
     * @param (\Closure(): list<array{plugin: string, theme: array<string, mixed>}>)|null $pluginThemes
     *        The themes plugins ship (PluginLoader::getPluginThemes), where the
     *        entry point has a loader; without it plugins read Whity's own and
     *        imported themes only.
     * @param \Whity\Core\Skin\SkinLibrary|null $skins The skins plugins ship (WHIT-1722), likewise.
     */
    public static function register(PDO $pdo, AuditLoggerInterface $audit, ?LoggerInterface $logger = null, ?\Closure $pluginThemes = null, ?\Whity\Core\Skin\SkinLibrary $skins = null): void
    {
        // SDK 1.125 (WHIT-1225): the workspace's theme, read-only, for plugin
        // code everywhere it runs. The workspace comes from the context (D2).
        // A later call without the plugin themes (an entry point that boots
        // the web wiring first, then registers again) keeps the binding that
        // has them, so jobs and commands see the same themes as the web.
        if ($pluginThemes !== null || !isset($GLOBALS['whity_services'][\Whity\Sdk\Theme\WorkspaceTheme::class])) {
            $settings = new \Whity\Core\Settings\SettingsService(
                new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                new \Whity\Core\Settings\TenantSettingsRepository($pdo),
            );
            $themes = new \Whity\Core\Theme\ThemeRepository($pdo);
            $branding = new \Whity\Core\Branding\BrandingService($settings, entitlements: new \Whity\Core\Entitlement\EntitlementService(new \Whity\Core\Entitlement\TenantEntitlementRepository($pdo)), themes: $themes, pluginThemes: $pluginThemes, skins: $skins);
            // SDK 1.238 (WHIT-1722): the same look with every colour filled in.
            \Whity\register_service(\Whity\Sdk\Skin\WorkspaceSkin::class, new \Whity\Core\Skin\HostWorkspaceSkin($branding));
            \Whity\register_service(\Whity\Sdk\Theme\WorkspaceTheme::class, new \Whity\Core\Theme\HostWorkspaceTheme(
                $branding,
                $settings,
                new \Whity\Core\Theme\ThemeLibrary($themes, $pluginThemes),
            ));
        }
        // SDK 1.262 (WHIT-1837): the workspace's country and Arabic month names;
        // SDK 1.273 (WHIT-1951): its time zone and today's date.
        $dateSettings = new \Whity\Core\Settings\SettingsService(
            new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
            new \Whity\Core\Settings\TenantSettingsRepository($pdo),
        );
        \Whity\register_service(\Whity\Sdk\I18n\WorkspaceDates::class, new \Whity\Core\i18n\HostWorkspaceDates(
            new \Whity\Core\i18n\WorkspaceCountry($dateSettings),
            new \Whity\Core\i18n\WorkspaceTimeZone($dateSettings),
        ));
        // SDK 1.152 (#1686): where a plugin's $ctx->log() writes, scrubbed.
        if ($logger !== null) {
            \Whity\register_service(LoggerInterface::class, $logger);
        }
        // SDK 1.124 (D3): the one entry point; it reaches the factories below
        // and the ones each entry point binds itself, at call time.
        \Whity\register_service(\Whity\Sdk\PluginContext::class, new HostPluginContext());
        // SDK 1.222 (WHIT-1631): ask an AI model with the workspace's key or
        // the operator's. Without a key ring (no ENCRYPTION_KEY outside
        // development) there are no stored keys to read, so no service.
        try {
            $env = \Whity\Core\Ai\AiServices::environment();
            \Whity\register_service(\Whity\Sdk\Ai\Models::class, \Whity\Core\Ai\AiServices::build(
                $pdo,
                \Whity\Core\Security\EncryptedSecretStore::fromEnv($env),
                $audit,
                $env,
            )->models);
        } catch (\RuntimeException | \InvalidArgumentException) {
            // Left unregistered: \Whity\app(Models::class) answers null, as on an older host.
        }
        // SDK 1.224 (#2863): a plugin keeps its own calendar of terms or
        // fiscal years in step, for KPIs counted by the workspace's periods.
        \Whity\register_service(\Whity\Sdk\Metrics\PeriodCalendars::class, new \Whity\Core\Goals\HostPeriodCalendars(
            new \Whity\Core\Goals\KpiPeriodCalendars(
                new \Whity\Core\Inventory\InventoryDb($pdo),
                static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            ),
        ));
        // SDK 1.84: plans and prices need only the database, so every entry
        // point has them (a billing plugin's renewal job runs in the worker).
        \Whity\register_service(\Whity\Sdk\Billing\PlanCatalogue::class, new \Whity\Core\Plan\HostPlanCatalogue($pdo));
        \Whity\register_service(\Whity\Sdk\Audit\PluginAudit::class, new \Whity\Core\Audit\HostPluginAudit($pdo, $audit));
        \Whity\register_service(\Whity\Sdk\Jobs\PluginJobQueue::class, new \Whity\Core\Queue\HostPluginJobQueue(new \Whity\Core\Queue\JobRepository($pdo)));
        $activation = new \Whity\Core\Plugin\Workspace\CodePluginActivation($pdo);
        // #2209: plugin notices may go by email, through the same gate as
        // core's (the workspace's email switch, then the person's choice).
        $notificationSettings = new \Whity\Core\Settings\SettingsService(
            new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
            new \Whity\Core\Settings\TenantSettingsRepository($pdo),
        );
        \Whity\register_service(PluginNotifier::class, new HostPluginNotifier(
            $pdo,
            new NotificationDispatcher(
                new NotificationRepository($pdo),
                CoreTransports::make($logger),
                new QueueService(new JobRepository($pdo)),
                new DatabaseNotificationRenderer(new NotificationTemplateRepository($pdo)),
                $logger,
                new NotificationPreferenceResolver(new NotificationPreferenceRepository($pdo)),
                $audit,
                new \Whity\Core\Mail\EmailGate($notificationSettings, $pdo),
            ),
            $logger,
            null,
            // WHIT-1123: read fresh on every send, so a worker that outlives
            // the switch never sends for a plugin a workspace turned off.
            static function (string $plugin, int $tenantId) use ($activation): bool {
                $activation->resetRequest();

                return !$activation->isOn($plugin, $tenantId);
            },
            static function (int $tenantId) use ($notificationSettings): string {
                $locale = (string) ($notificationSettings->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::LOCALE] ?? 'en');

                return str_starts_with(strtolower(trim($locale)), 'ar') ? 'ar' : 'en';
            },
        ));
    }
}
