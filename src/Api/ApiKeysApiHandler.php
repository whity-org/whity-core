<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\ApiKeys\ApiKeys;
use Whity\Core\ApiKeys\ApiKeyScopes;
use Whity\Core\ApiKeys\ServiceAccounts;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Identity\AssignableRole;
use Whity\Core\Keys\KeySecret;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Settings › Connections (WHIT-1497, design section 46 §3, §9, CN.6). Every
 * route but the last needs `api_keys:use`.
 *
 *   GET   /api/connections                     the API's address, the areas and roles a key can have
 *   GET   /api/connections/keys                keys: your own, or every key with `api_keys:manage`
 *   POST  /api/connections/keys                make a key; the key itself is in this answer only
 *   GET   /api/connections/keys/{id}           a key, its 30 days of calls, what it can do now
 *   PATCH /api/connections/keys/{id}           rename it, or change its service account's role
 *   POST  /api/connections/keys/{id}/revoke    revoke it, for good
 *   GET   /api/connections/this-key            asked WITH a key: the workspace and what the key is for
 *
 * A personal key acts as its maker. A service key acts as a service account
 * with a role of its own, and needs `api_keys:manage`, as do keys that never
 * expire and everyone else's keys. The role is held to the same rule as giving
 * it to a person: nobody gives a role with permissions they do not hold.
 * Agents and API keys never make, see or change keys.
 */
final class ApiKeysApiHandler
{
    private const NAME_MAX = 120;

    /** @param \Closure(int): string $todayFor the workspace's date today, `Y-m-d` */
    public function __construct(
        private readonly PDO $db,
        private readonly ApiKeys $keys,
        private readonly ServiceAccounts $accounts,
        private readonly RoleChecker $roles,
        private readonly RoleGrantGuard $grants,
        private readonly \Closure $todayFor,
        private readonly ?AuditLoggerInterface $audit,
    ) {
    }

    public function overview(Request $request): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId, $manage] = $ctx;
        $mine = $this->roles->getEffectivePermissionsForProfile($profileId, $tenantId);

        return Response::json(['data' => [
            'address' => self::address($request),
            'can_manage' => $manage,
            'expiries' => $manage ? KeySecret::EXPIRIES : [KeySecret::EXPIRY_90_DAYS, KeySecret::EXPIRY_1_YEAR],
            'areas' => array_map(static fn (string $area): array => [
                'key' => $area,
                'title' => ApiKeyScopes::title($area),
                'mine' => self::level($area, $mine),
            ], ApiKeyScopes::areas()),
            'roles' => $manage ? $this->assignableRoles($tenantId, $profileId) : [],
            'service_accounts' => $manage ? $this->accounts->list($tenantId) : [],
        ]]);
    }

    public function list(Request $request): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId, $manage] = $ctx;
        $rows = $this->keys->list($tenantId, $manage ? null : $profileId, ($this->todayFor)($tenantId));
        $accounts = $this->accountsById($tenantId);

        return Response::json([
            'data' => array_map(fn (array $k): array => $this->present($k, $accounts), $rows),
            'meta' => ['all' => $manage],
        ]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId, $manage] = $ctx;
        $body = JsonBody::parsed($request);

        $name = self::name($body['name'] ?? null);
        if ($name === null) {
            return Response::error('Give the key a name of up to 120 characters, such as "Website forms".', 422, ['field' => 'name']);
        }
        $kind = $body['kind'] ?? ApiKeys::PERSONAL;
        if (!in_array($kind, ApiKeys::KINDS, true)) {
            return Response::error('kind is personal or service', 422, ['field' => 'kind']);
        }
        if ($kind === ApiKeys::SERVICE && !$manage) {
            return Response::error('Only someone who manages API keys can make a key for a service account.', 403, ['field' => 'kind']);
        }
        $expiry = $body['expiry'] ?? KeySecret::EXPIRY_1_YEAR;
        if (!in_array($expiry, KeySecret::EXPIRIES, true)) {
            return Response::error('expiry is 90d, 1y or never', 422, ['field' => 'expiry']);
        }
        if ($expiry === KeySecret::EXPIRY_NEVER && !$manage) {
            return Response::error('Only an owner or an admin can make a key that never expires. Choose 90 days or a year.', 422, ['field' => 'expiry']);
        }
        $scopes = ApiKeyScopes::parse($body['scopes'] ?? null);
        if ($scopes === null) {
            return Response::error('Choose at least one thing the key is for, with read or write.', 422, ['field' => 'scopes']);
        }

        // Who the key acts as, and what they may do: the scopes must be within it.
        $accountId = null;
        $accountName = '';
        $roleId = 0;
        if ($kind === ApiKeys::PERSONAL) {
            $permissions = $this->roles->getEffectivePermissionsForProfile($profileId, $tenantId);
        } else {
            $service = is_array($body['service_account'] ?? null) ? $body['service_account'] : [];
            if (isset($service['id'])) {
                $account = is_int($service['id']) ? $this->accounts->get($tenantId, $service['id']) : null;
                if ($account === null) {
                    return Response::error('Choose a service account of this workspace.', 422, ['field' => 'service_account']);
                }
                $accountId = $account['id'];
                $roleId = $account['role']['id'];
            } else {
                $accountName = self::name($service['name'] ?? null) ?? '';
                $roleId = is_int($service['role_id'] ?? null) ? $service['role_id'] : 0;
                if ($accountName === '') {
                    return Response::error('Give the service account a name of up to 120 characters.', 422, ['field' => 'service_account']);
                }
            }
            $refused = $this->refuseRole($tenantId, $profileId, $roleId);
            if ($refused !== null) {
                return $refused;
            }
            $permissions = $this->roles->getEffectivePermissionsForRole($roleId, $tenantId);
        }
        foreach ($scopes as $area => $level) {
            $can = self::level($area, $permissions);
            if ($can === null || ($level === ApiKeyScopes::WRITE && $can !== ApiKeyScopes::WRITE)) {
                return Response::error(self::outOfReach($area, $kind === ApiKeys::PERSONAL, $can), 422, ['field' => 'scopes', 'area' => $area]);
            }
        }

        $this->db->beginTransaction();
        try {
            $actsAs = $kind === ApiKeys::PERSONAL ? $profileId : ($accountId ?? $this->accounts->create($tenantId, $accountName, $roleId));
            $made = $this->keys->create($tenantId, $actsAs, $kind, $profileId, $name, $scopes, $expiry);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->record('api_key.created', $tenantId, $profileId, $made['key'], [
            'kind' => $kind,
            'acts_as_profile_id' => $actsAs,
            'scopes' => $scopes,
            'expiry' => $expiry,
        ]);

        return Response::json(['data' => $this->present($made['key'], $this->accountsById($tenantId)) + [
            'secret' => $made['secret'],
            'address' => self::address($request),
        ]], 201);
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId, $manage] = $ctx;
        $key = $this->visible($tenantId, $profileId, $manage, (int) ($params['id'] ?? 0));
        if ($key === null) {
            return Response::error('Key not found', 404);
        }
        $today = ($this->todayFor)($tenantId);
        $from = (new \DateTimeImmutable($today))->modify('-29 days');
        $used = $this->keys->usage($tenantId, (int) $key['id'], $from->format('Y-m-d'));
        $usage = [];
        for ($d = $from; $d->format('Y-m-d') <= $today; $d = $d->modify('+1 day')) {
            $usage[] = ['day' => $d->format('Y-m-d'), 'calls' => $used[$d->format('Y-m-d')] ?? 0];
        }

        return Response::json(['data' => $this->present($key, $this->accountsById($tenantId)) + [
            'usage' => $usage,
            'address' => self::address($request),
            'roles' => $manage && $key['kind'] === ApiKeys::SERVICE ? $this->assignableRoles($tenantId, $profileId) : [],
        ]]);
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId, $manage] = $ctx;
        $key = $this->visible($tenantId, $profileId, $manage, (int) ($params['id'] ?? 0));
        if ($key === null) {
            return Response::error('Key not found', 404);
        }
        $body = JsonBody::parsed($request);
        $changes = [];
        if (array_key_exists('name', $body)) {
            $name = self::name($body['name']);
            if ($name === null) {
                return Response::error('Give the key a name of up to 120 characters.', 422, ['field' => 'name']);
            }
            if ($name !== $key['name']) {
                $changes['name'] = ['from' => $key['name'], 'to' => $name];
            }
        }
        if (array_key_exists('role_id', $body)) {
            $account = $key['kind'] === ApiKeys::SERVICE ? $this->accounts->get($tenantId, (int) $key['profile_id']) : null;
            if ($account === null || !$manage) {
                return Response::error('Only a service account\'s role can be changed here.', 422, ['field' => 'role_id']);
            }
            $refused = $this->refuseRole($tenantId, $profileId, $body['role_id']);
            if ($refused !== null) {
                return $refused;
            }
            if ($body['role_id'] !== $account['role']['id']) {
                $changes['role_id'] = ['from' => $account['role']['id'], 'to' => $body['role_id']];
            }
        }
        if (isset($changes['name'])) {
            $this->keys->rename($tenantId, (int) $key['id'], (string) $changes['name']['to']);
        }
        if (isset($changes['role_id'])) {
            $this->accounts->setRole($tenantId, (int) $key['profile_id'], (int) $changes['role_id']['to']);
            RoleChecker::clearCache();
        }
        $after = $this->keys->get($tenantId, (int) $key['id']) ?? $key;
        if ($changes !== []) {
            $this->record('api_key.changed', $tenantId, $profileId, $after, ['changes' => $changes]);
        }

        return Response::json(['data' => $this->present($after, $this->accountsById($tenantId))]);
    }

    /** @param array<string, string> $params */
    public function revoke(Request $request, array $params): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId, $manage] = $ctx;
        $key = $this->visible($tenantId, $profileId, $manage, (int) ($params['id'] ?? 0));
        if ($key === null) {
            return Response::error('Key not found', 404);
        }
        if ($this->keys->revoke($tenantId, (int) $key['id'], $profileId)) {
            $this->record('api_key.revoked', $tenantId, $profileId, $key, ['acts_as_profile_id' => $key['profile_id']]);
        }

        return Response::json(['data' => $this->present($this->keys->get($tenantId, (int) $key['id']) ?? $key, $this->accountsById($tenantId))]);
    }

    /** What a program asks first: does my key work, where, and for what. */
    public function thisKey(Request $request): Response
    {
        $key = ActiveApiKey::current();
        if ($key === null) {
            return Response::error('Call this address with an API key.', 404);
        }
        $stmt = $this->db->prepare('SELECT name FROM tenants WHERE id = :id');
        $stmt->execute([':id' => $key->tenantId]);

        return Response::json(['data' => [
            'id' => $key->keyId,
            'name' => $key->name,
            'kind' => $key->kind,
            'workspace' => ['id' => $key->tenantId, 'name' => (string) $stmt->fetchColumn()],
            'scopes' => $key->scopes,
            'can_now' => self::canNow($key->scopes, $this->roles->getEffectivePermissionsForProfile($key->profileId, $key->tenantId)),
            'expires_at' => self::iso($key->expiresAt),
        ]]);
    }

    // ── helpers ────────────────────────────────────────────────────────

    private static function address(Request $request): string
    {
        return ODataFeedHandler::origin($request) . '/api/v1';
    }

    private static function name(mixed $value): ?string
    {
        $name = is_string($value) ? trim($value) : '';

        return $name === '' || mb_strlen($name) > self::NAME_MAX ? null : $name;
    }

    private static function outOfReach(string $area, bool $personal, ?string $can): string
    {
        $title = ApiKeyScopes::title($area)['en'];
        if ($personal) {
            return $can === null
                ? "You cannot see {$title} here, so your key cannot either."
                : "You can only read {$title} here, so your key can only read it too.";
        }

        return $can === null
            ? "The service account's role does not cover {$title}."
            : "The service account's role can only read {$title}.";
    }

    /**
     * How far a set of permissions goes in an area: `write`, `read` or null.
     *
     * @param array<int, string> $permissions
     */
    private static function level(string $area, array $permissions): ?string
    {
        $read = ApiKeyScopes::permissions($area, ApiKeyScopes::READ);
        if (array_intersect(array_diff(ApiKeyScopes::permissions($area, ApiKeyScopes::WRITE), $read), $permissions) !== []) {
            return ApiKeyScopes::WRITE;
        }

        return array_intersect($read, $permissions) !== [] ? ApiKeyScopes::READ : null;
    }

    /**
     * What each scope comes to with the permissions as they stand.
     *
     * @param array<string, string> $scopes
     * @param array<int, string>    $permissions
     * @return array<string, string|null> area => write, read or null
     */
    private static function canNow(array $scopes, array $permissions): array
    {
        $out = [];
        foreach ($scopes as $area => $level) {
            $can = self::level($area, $permissions);
            $out[$area] = $level === ApiKeyScopes::READ && $can !== null ? ApiKeyScopes::READ : $can;
        }

        return $out;
    }

    /** @return list<array{id: int, name: string, areas: array<string, string|null>}> */
    private function assignableRoles(int $tenantId, int $actor): array
    {
        $stmt = $this->db->prepare('SELECT id, name FROM roles WHERE tenant_id = :tenant_id OR tenant_id IS NULL ORDER BY LOWER(name), id');
        $stmt->execute([':tenant_id' => $tenantId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            if ($this->grants->roleNotHeld($actor, $tenantId, $id) !== []) {
                continue;
            }
            $permissions = $this->roles->getEffectivePermissionsForRole($id, $tenantId);
            $areas = [];
            foreach (ApiKeyScopes::areas() as $area) {
                $areas[$area] = self::level($area, $permissions);
            }
            // A role that opens nothing a key can be for is not a choice.
            if (array_filter($areas) !== []) {
                $out[] = ['id' => $id, 'name' => (string) $row['name'], 'areas' => $areas];
            }
        }

        return $out;
    }

    private function refuseRole(int $tenantId, int $actor, mixed $roleId): ?Response
    {
        if (!is_int($roleId) || !(new AssignableRole($this->db))->isAssignable($roleId, $tenantId)) {
            return Response::error('Choose a role for the service account.', 422, ['field' => 'role_id']);
        }
        $missing = $this->grants->roleNotHeld($actor, $tenantId, $roleId);

        return $missing === [] ? null : RoleGrantGuard::refusal($missing);
    }

    /** @return array<string, mixed>|null */
    private function visible(int $tenantId, int $profileId, bool $manage, int $id): ?array
    {
        $key = $id > 0 ? $this->keys->get($tenantId, $id) : null;
        if ($key === null) {
            return null;
        }

        return $manage || ($key['kind'] === ApiKeys::PERSONAL && $key['profile_id'] === $profileId) ? $key : null;
    }

    /** @return array<int, array{id: int, name: string, role: array{id: int, name: string}}> */
    private function accountsById(int $tenantId): array
    {
        return array_column($this->accounts->list($tenantId), null, 'id');
    }

    /**
     * @param array<string, mixed> $key
     * @param array<int, array{id: int, name: string, role: array{id: int, name: string}}> $accounts
     * @return array<string, mixed>
     */
    private function present(array $key, array $accounts): array
    {
        $tenantId = (int) $key['tenant_id'];
        $actsAs = (int) $key['profile_id'];
        $permissions = $this->roles->getEffectivePermissionsForProfile($actsAs, $tenantId);
        $stands = $key['kind'] === ApiKeys::PERSONAL
            ? in_array(CorePermissions::API_KEYS_USE, $permissions, true)
            : isset($accounts[$actsAs]);
        $status = match (true) {
            $key['revoked_at'] !== null => 'revoked',
            $key['expires_at'] !== null && (string) $key['expires_at'] <= gmdate('Y-m-d H:i:s') => 'expired',
            !$stands => 'stopped',
            default => 'active',
        };
        /** @var array<string, string> $scopes */
        $scopes = $key['scopes'];

        return [
            'id' => $key['id'],
            'name' => $key['name'],
            'prefix' => $key['prefix'],
            'kind' => $key['kind'],
            'acts_as' => ['profile_id' => $actsAs, 'name' => $key['acts_as']],
            'role' => $accounts[$actsAs]['role'] ?? null,
            'made_by' => $key['created_by'] === null ? null : ['profile_id' => $key['created_by'], 'name' => $key['made_by']],
            'scopes' => $scopes,
            'can_now' => $stands ? self::canNow($scopes, $permissions) : array_fill_keys(array_keys($scopes), null),
            'expires_at' => self::iso($key['expires_at']),
            'last_used_at' => self::iso($key['last_used_at']),
            'last_used_agent' => is_string($key['last_used_agent']) ? mb_substr($key['last_used_agent'], 0, 60) : null,
            'calls_today' => $key['calls_today'],
            'revoked_at' => self::iso($key['revoked_at']),
            'revoked_by' => $key['revoked_by_name'],
            'created_at' => self::iso($key['created_at']),
            'status' => $status,
        ];
    }

    /**
     * @param array<string, mixed> $key
     * @param array<string, mixed> $metadata
     */
    private function record(string $action, int $tenantId, int $actor, array $key, array $metadata): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId,
            'actor_user_id' => $actor,
            'target_type' => 'api_key',
            'target_id' => (int) $key['id'],
            'metadata' => ['name' => $key['name'], 'prefix' => $key['prefix']] + $metadata,
        ]);
    }

    private static function iso(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? str_replace(' ', 'T', substr($value, 0, 19)) . 'Z' : null;
    }

    /** @return array{0: int, 1: int, 2: bool}|Response workspace, person, whether they manage keys */
    private function context(Request $request): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $tenantId === 0 || $profileId === null) {
            return Response::error('Authentication required', 401);
        }
        // Agents and keys never make or see keys (section 46 §9): not through
        // MCP, not with an agent's own credential, and not with another key.
        if (\Whity\Mcp\Auth\McpCallerScope::active() !== null || $request->isAgent() || ActiveApiKey::current() !== null
            || in_array($actor->type ?? null, ['mcp', ApiKeyGate::CLAIM_TYPE], true)) {
            return Response::error('Forbidden', 403);
        }
        if (!$this->roles->hasPermissionForProfile($profileId, CorePermissions::API_KEYS_USE, $tenantId)) {
            return Response::error('Forbidden', 403);
        }

        return [$tenantId, $profileId, $this->roles->hasPermissionForProfile($profileId, CorePermissions::API_KEYS_MANAGE, $tenantId)];
    }
}
