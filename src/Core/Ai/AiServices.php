<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

use PDO;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * The AI provider layer, built once per entry point (WHIT-1631) from the
 * database and the server's environment, so the web, the CLI and the queue
 * workers ask models the same way.
 *
 * The environment it reads: `ANTHROPIC_API_KEY`, `GEMINI_API_KEY` or
 * `GOOGLE_API_KEY` (fallback keys, see {@see AiKeys}),
 * `WHITY_AI_SHARE_INSTANCE_KEYS`, `WHITY_AI_ANTHROPIC_BASE_URL` and
 * `WHITY_AI_GOOGLE_BASE_URL` (an https gateway that passes that provider's API
 * through, such as Whity ID's assistant gateway; its key then goes as a bearer),
 * `WHITY_AI_LOCAL_COMMAND` and `WHITY_AI_TIMEOUT_SECONDS` (default 120).
 */
final class AiServices
{
    /** @param array<string, Provider> $providers by id */
    private function __construct(
        public readonly AiKeys $keys,
        public readonly array $providers,
        public readonly AiUsageLedger $ledger,
        public readonly HostModels $models,
    ) {
    }

    /** @param array<string, mixed> $env */
    public static function build(PDO $pdo, EncryptedSecretStore $secrets, ?AuditLoggerInterface $audit, array $env, ?AiHttp $http = null, ?LocalProcess $process = null): self
    {
        $tenantSettings = new TenantSettingsRepository($pdo);
        $keys = new AiKeys(new GlobalSettingsRepository($pdo), $tenantSettings, $secrets, $audit, $env);
        $timeout = (int) ($env['WHITY_AI_TIMEOUT_SECONDS'] ?? 120);
        $call = new ProviderCall($http ?? new CurlAiHttp(), $timeout >= 5 ? $timeout : 120);
        $providers = [];
        foreach ([
            new AnthropicProvider($call, is_string($env['WHITY_AI_ANTHROPIC_BASE_URL'] ?? null) ? $env['WHITY_AI_ANTHROPIC_BASE_URL'] : null),
            new GeminiProvider($call, is_string($env['WHITY_AI_GOOGLE_BASE_URL'] ?? null) ? $env['WHITY_AI_GOOGLE_BASE_URL'] : null),
            new LocalRunnerProvider($process ?? new ProcLocalProcess(), is_string($env['WHITY_AI_LOCAL_COMMAND'] ?? null) ? $env['WHITY_AI_LOCAL_COMMAND'] : ''),
        ] as $provider) {
            $providers[$provider->id()] = $provider;
        }
        $ledger = new AiUsageLedger($pdo);

        return new self($keys, $providers, $ledger, new HostModels(array_values($providers), $keys, $ledger, $tenantSettings));
    }

    /**
     * The server's environment as one map: `$_ENV` over `getenv()`, since
     * FrankenPHP and php-fpm fill different ones.
     *
     * @return array<string, mixed>
     */
    public static function environment(): array
    {
        $env = getenv();

        return $_ENV + (is_array($env) ? $env : []);
    }
}
