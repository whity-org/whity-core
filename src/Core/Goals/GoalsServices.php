<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Http\HttpFetcher;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Taskaat\TaskaatClient;
use Whity\Core\Taskaat\TaskaatConnection;

/**
 * Builds the KPI services the same way for a request, a command and the
 * worker (WHIT-1511). The registry of metrics is registered as a service in
 * each, because the plugin loader adds to it.
 */
final class GoalsServices
{
    public static function metrics(PDO $pdo, SettingsService $settings): MetricRegistry
    {
        return new MetricRegistry(CoreMetrics::all(
            $pdo,
            static fn (int $tenantId): array => $settings->effective($tenantId),
            static fn (): TaskaatClient => self::taskaat($pdo),
        ));
    }

    public static function kpis(PDO $pdo, SettingsService $settings, MetricRegistry $metrics, ?AuditLogger $audit = null): Kpis
    {
        return new Kpis(new InventoryDb($pdo), $metrics, static fn (int $tenantId): array => $settings->effective($tenantId), self::clock(), $audit);
    }

    /** WHIT-1512: the goals, the same way for a request and the worker. */
    public static function goals(PDO $pdo, SettingsService $settings, ?AuditLogger $audit = null): Goals
    {
        return new Goals(new InventoryDb($pdo), static fn (int $tenantId): array => $settings->effective($tenantId), self::clock(), $audit);
    }

    public static function counter(PDO $pdo, Kpis $kpis, MetricRegistry $metrics, ?LoggerInterface $logger = null): KpiCounter
    {
        return new KpiCounter(new InventoryDb($pdo), $kpis, $metrics, self::clock(), $logger);
    }

    /** @return \Closure(): \DateTimeImmutable */
    private static function clock(): \Closure
    {
        return static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private static function taskaat(PDO $pdo): TaskaatClient
    {
        $urls = FrontendUrls::fromEnv();
        $http = static fn (int $seconds = 10): HttpFetcher => new HttpFetcher(timeoutSeconds: $seconds, maxBytes: 4194304);

        return new TaskaatClient(new TaskaatConnection(
            new TenantSettingsRepository($pdo),
            EncryptedSecretStore::fromEnv($_ENV),
            TaskaatConnection::originFromEnv(),
            $urls->link(FrontendUrls::TASKAAT_CONNECT),
            'Whity (' . ((string) parse_url($urls->base(), PHP_URL_HOST) ?: 'installation') . ')',
            static fn (string $url, array $headers = []): ?array => $http()->getJson($url, $headers),
            static fn (string $url, array $params): ?array => $http()->postForm($url, $params),
            static fn (string $url, array $payload): ?array => $http()->postJson($url, $payload),
        ), static fn (string $url, array $payload, array $headers): ?array => $http(TaskaatClient::TIMEOUT_SECONDS)->postJson($url, $payload, $headers));
    }
}
