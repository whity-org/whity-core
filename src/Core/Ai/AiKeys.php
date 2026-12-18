<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Sdk\Ai\Models;

/**
 * The AI providers' API keys (WHIT-1631).
 *
 * Two places, and the server's environment behind them:
 *
 * - The OPERATOR's keys, one per provider, in the instance settings. They
 *   serve the system workspace always, and every other workspace only when the
 *   operator turns on {@see self::SHARE_SETTING} (or sets
 *   `WHITY_AI_SHARE_INSTANCE_KEYS=true`): on a hosted Whity the operator's key
 *   is the operator's money.
 * - A WORKSPACE's own keys, in its settings, used before anything else.
 * - The ENVIRONMENT, for self-hosters: `ANTHROPIC_API_KEY`, and
 *   `GEMINI_API_KEY` or `GOOGLE_API_KEY`. It counts as the operator's, under
 *   the same sharing rule, and only when no operator key is stored.
 *
 * Keys are encrypted with the instance key ring and are WRITE-ONLY: what can
 * be read back is whether there is one, its last four characters and where it
 * comes from. Setting, replacing and removing one is audited with the provider
 * and the scope, never the value. Nothing here logs.
 */
final class AiKeys
{
    public const PROVIDERS = [Models::ANTHROPIC, Models::GOOGLE];
    public const SHARE_SETTING = 'ai.share_instance_keys';

    public const WORKSPACE = 'workspace';
    public const INSTANCE = 'instance';
    public const ENVIRONMENT = 'environment';

    private const ENV = [
        Models::ANTHROPIC => ['ANTHROPIC_API_KEY'],
        Models::GOOGLE => ['GEMINI_API_KEY', 'GOOGLE_API_KEY'],
    ];

    /** @param array<string, mixed> $env */
    public function __construct(
        private readonly GlobalSettingsRepository $globals,
        private readonly TenantSettingsRepository $tenants,
        private readonly EncryptedSecretStore $secrets,
        private readonly ?AuditLoggerInterface $audit,
        private readonly array $env,
    ) {
    }

    public static function keySetting(string $provider): string
    {
        return sprintf('ai.%s.key_encrypted', $provider);
    }

    public static function lastFourSetting(string $provider): string
    {
        return 'ai.' . $provider . '.key_last4';
    }

    /** Why a key can't be stored, or null when it can. Never echoes the key. */
    public static function invalid(string $provider, string $key): ?string
    {
        if (!in_array($provider, self::PROVIDERS, true)) {
            return 'Unknown provider.';
        }
        // 4096: a gateway's key (Whity ID's assistant key is a signed JWT) is
        // longer than a provider's.
        if (strlen($key) < 20 || strlen($key) > 4096) {
            return 'That does not look like a whole key: it should be between 20 and 4096 characters.';
        }
        if (preg_match('/^[\x21-\x7E]+$/', $key) !== 1) {
            return 'A key has no spaces or line breaks. Copy it again from the provider.';
        }

        return null;
    }

    /**
     * What a screen may know about the key `$tenantId` (null: the operator's)
     * has stored, and, for the operator, the environment's.
     *
     * @return array{has_key: bool, last4: string|null, source: 'workspace'|'instance'|'environment'|null}
     */
    public function status(?int $tenantId, string $provider): array
    {
        if ($tenantId !== null) {
            $stored = $this->tenants->valuesFor($tenantId, [self::lastFourSetting($provider), self::keySetting($provider)]);
            $has = ($stored[self::keySetting($provider)] ?? '') !== '';

            return ['has_key' => $has, 'last4' => $has ? ($stored[self::lastFourSetting($provider)] ?? null) : null, 'source' => $has ? self::WORKSPACE : null];
        }
        if (($this->globals->get(self::keySetting($provider)) ?? '') !== '') {
            return ['has_key' => true, 'last4' => $this->globals->get(self::lastFourSetting($provider)), 'source' => self::INSTANCE];
        }
        $env = $this->fromEnv($provider);

        return ['has_key' => $env !== null, 'last4' => $env !== null ? substr($env, -4) : null, 'source' => $env !== null ? self::ENVIRONMENT : null];
    }

    /** Store a key for `$tenantId` (null: the operator's), replacing one there. */
    public function set(?int $tenantId, string $provider, string $key): void
    {
        $error = self::invalid($provider, $key);
        if ($error !== null) {
            throw new \InvalidArgumentException($error);
        }
        $had = $this->stored($tenantId, $provider) !== null;
        $this->write($tenantId, self::keySetting($provider), $this->secrets->encrypt($key));
        $this->write($tenantId, self::lastFourSetting($provider), substr($key, -4));
        $this->record($had ? 'ai.key.rotated' : 'ai.key.set', $tenantId, $provider);
    }

    /** Remove the key `$tenantId` (null: the operator's) stored. False when there was none. */
    public function remove(?int $tenantId, string $provider): bool
    {
        if ($this->stored($tenantId, $provider) === null) {
            return false;
        }
        if ($tenantId === null) {
            $this->globals->delete(self::keySetting($provider));
            $this->globals->delete(self::lastFourSetting($provider));
        } else {
            $this->tenants->delete($tenantId, self::keySetting($provider));
            $this->tenants->delete($tenantId, self::lastFourSetting($provider));
        }
        $this->record('ai.key.removed', $tenantId, $provider);

        return true;
    }

    public function sharesInstanceKeys(): bool
    {
        $stored = $this->globals->get(self::SHARE_SETTING);
        if ($stored !== null) {
            return $stored === 'true';
        }

        return in_array(strtolower(trim((string) ($this->env['WHITY_AI_SHARE_INSTANCE_KEYS'] ?? ''))), ['1', 'true', 'yes'], true);
    }

    public function setSharing(bool $share): void
    {
        $this->globals->set(self::SHARE_SETTING, $share ? 'true' : 'false');
        $this->audit?->record('ai.key.sharing_changed', [
            'tenant_id' => SettingsService::SYSTEM_TENANT_ID,
            'metadata' => ['shared_with_workspaces' => $share],
        ]);
    }

    /**
     * The key a call in `$tenantId` uses for `$provider`, and whose it is; null
     * when there is none it may use.
     *
     * @return array{key: string, source: 'workspace'|'instance'|'environment'}|null
     */
    public function resolve(int $tenantId, string $provider): ?array
    {
        $own = $this->stored($tenantId, $provider);
        if ($own !== null) {
            return ['key' => $own, 'source' => self::WORKSPACE];
        }
        if ($tenantId !== SettingsService::SYSTEM_TENANT_ID && !$this->sharesInstanceKeys()) {
            return null;
        }
        $instance = $this->stored(null, $provider);
        if ($instance !== null) {
            return ['key' => $instance, 'source' => self::INSTANCE];
        }
        $env = $this->fromEnv($provider);

        return $env !== null ? ['key' => $env, 'source' => self::ENVIRONMENT] : null;
    }

    /**
     * The stored key of `$tenantId` (null: the operator's), or the
     * environment's for the operator, to test it.
     */
    public function forTest(?int $tenantId, string $provider): ?string
    {
        return $this->stored($tenantId, $provider) ?? ($tenantId === null ? $this->fromEnv($provider) : null);
    }

    private function stored(?int $tenantId, string $provider): ?string
    {
        $cipher = $tenantId === null
            ? $this->globals->get(self::keySetting($provider))
            : ($this->tenants->valuesFor($tenantId, [self::keySetting($provider)])[self::keySetting($provider)] ?? null);
        if (!is_string($cipher) || $cipher === '') {
            return null;
        }
        try {
            return $this->secrets->decrypt($cipher);
        } catch (\RuntimeException) {
            // A key ring that lost the key it was written under: as if none were stored.
            return null;
        }
    }

    private function fromEnv(string $provider): ?string
    {
        foreach (self::ENV[$provider] ?? [] as $name) {
            // Only the map given (the server passes its environment): a test never reads the machine's.
            $value = $this->env[$name] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function write(?int $tenantId, string $setting, string $value): void
    {
        if ($tenantId === null) {
            $this->globals->set($setting, $value);
        } else {
            $this->tenants->set($tenantId, $setting, $value);
        }
    }

    private function record(string $action, ?int $tenantId, string $provider): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId ?? SettingsService::SYSTEM_TENANT_ID,
            'metadata' => ['provider' => $provider, 'scope' => $tenantId === null ? self::INSTANCE : self::WORKSPACE],
        ]);
    }
}
