<?php

declare(strict_types=1);

namespace Whity\Core\ApiKeys;

/**
 * The API key the current request came with, if it came with one (WHIT-1497).
 *
 * Request-scoped: {@see \Whity\Http\Middleware\EnforceTenantIsolation} sets it
 * once the key is checked, and the kernel clears it after every request. While
 * it is set, {@see \Whity\Auth\RoleChecker} answers about the key's person or
 * service account with only the permissions the key's scopes let through, so a
 * check inside a handler is narrowed exactly like the one on the route.
 */
final class ActiveApiKey
{
    private static ?self $current = null;

    /** @param array<string, string> $scopes area => read|write */
    public function __construct(
        public readonly int $keyId,
        public readonly int $tenantId,
        public readonly int $profileId,
        public readonly string $kind,
        public readonly string $name,
        public readonly array $scopes,
        public readonly ?string $expiresAt,
    ) {
    }

    public static function set(self $key): void
    {
        self::$current = $key;
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    public static function reset(): void
    {
        self::$current = null;
    }

    /**
     * Narrows a set of permissions to the active key's scopes, when it is the
     * key's own person or service account in the key's workspace they belong to.
     *
     * @param array<int, string> $permissions
     * @return array<int, string>
     */
    public static function narrow(int $profileId, int $tenantId, array $permissions): array
    {
        $key = self::$current;
        if ($key === null || $key->profileId !== $profileId || $key->tenantId !== $tenantId) {
            return $permissions;
        }

        return array_values(array_filter($permissions, static fn (string $p): bool => ApiKeyScopes::covers($key->scopes, $p)));
    }
}
