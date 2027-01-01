<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedDatasetRegistry;
use Whity\Core\Report\Feed\Keys\FeedKeys;
use Whity\Core\Report\FeedDataset;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Settings › Connect a tool (WHIT-1470, design section 43 §6.4, §7.1, DF.13,
 * DF.14, DF.16). Every route needs `feed:use`.
 *
 *   GET   /api/feed                     the feed's address, whether it is on, the datasets
 *   PUT   /api/feed/settings            turn the workspace's feed on or off (settings:write)
 *   GET   /api/feed/keys                keys: your own, or every key for an owner
 *   POST  /api/feed/keys                make a key; the key itself is in this answer only
 *   GET   /api/feed/keys/{id}           a key, its 30 days of use, the datasets it reads now
 *   PATCH /api/feed/keys/{id}           rename it
 *   POST  /api/feed/keys/{id}/revoke    revoke it, for good
 *
 * A person sees and revokes their own keys; an owner sees and revokes every
 * key in the workspace. A key that is neither answers 404. "Never expires" is
 * for owners and admins only (`settings:write`). Making and revoking a key
 * are written to the audit log; so is its first use each day, by the feed.
 */
final class FeedKeysApiHandler
{
    private const NAME_MAX = 120;

    /**
     * @param \Closure(int, int): callable $permissionsFor (profile, workspace) => capability closure
     * @param \Closure(int, int): bool     $isOwner        (workspace, profile)
     * @param \Closure(int): string        $todayFor       the workspace's date today
     * @param \Closure(int): bool          $workspaceFeedOn whether the workspace's `feed.enabled` is on
     * @param \Closure(int, bool): void    $setWorkspaceFeed turns `feed.enabled` on or off
     */
    public function __construct(
        private readonly FeedKeys $keys,
        private readonly FeedDatasetRegistry $datasets,
        private readonly \Closure $workspaceFeedOn,
        private readonly \Closure $setWorkspaceFeed,
        private readonly \Closure $permissionsFor,
        private readonly \Closure $isOwner,
        private readonly \Closure $todayFor,
        private readonly ?AuditLoggerInterface $audit,
        private readonly bool $deploymentEnabled = true,
    ) {
    }

    public function overview(Request $request): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId, $can] = $ctx;
        $enabled = ($this->workspaceFeedOn)($tenantId);

        return Response::json(['data' => [
            // No trailing slash: the web tier answers `/odata/v1/` with a 308 to
            // `/odata/v1`, so show the address that answers directly (WHIT-1537).
            'address' => ODataFeedHandler::baseUrl($request),
            'enabled' => $enabled && $this->deploymentEnabled,
            'deployment_enabled' => $this->deploymentEnabled,
            'can_turn_off' => $can(CorePermissions::SETTINGS_WRITE),
            'is_owner' => ($this->isOwner)($tenantId, $profileId),
            'expiries' => $can(CorePermissions::SETTINGS_WRITE) ? FeedKeys::EXPIRIES : [FeedKeys::EXPIRY_90_DAYS, FeedKeys::EXPIRY_1_YEAR],
            'datasets' => array_map(static fn (FeedDataset $d): array => [
                'name' => $d->entitySet(),
                'title' => ['en' => $d->label('en'), 'ar' => $d->label('ar')],
                'readable' => $can($d->requiredPermission()),
            ], array_values(array_filter($this->datasets->all(), static fn (FeedDataset $d): bool => FeedDatasetRegistry::isIn($d, $tenantId)))),
        ]]);
    }

    public function updateSettings(Request $request): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, , $can] = $ctx;
        if (!$can(CorePermissions::SETTINGS_WRITE)) {
            return Response::error('Only an owner or an admin can turn the data feed on or off.', 403, ['code' => 'feed_owner_only']);
        }
        $body = JsonBody::parsed($request);
        if (!is_bool($body['enabled'] ?? null)) {
            return Response::error('enabled is true or false', 422, ['field' => 'enabled']);
        }
        ($this->setWorkspaceFeed)($tenantId, $body['enabled']);
        $this->audit?->record($body['enabled'] ? 'feed.enabled' : 'feed.disabled', ['tenant_id' => $tenantId]);

        return Response::json(['data' => ['enabled' => $body['enabled']]]);
    }

    public function list(Request $request): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId] = $ctx;
        $owner = ($this->isOwner)($tenantId, $profileId);
        $rows = $this->keys->list($tenantId, $owner ? null : $profileId, ($this->todayFor)($tenantId));

        return Response::json(['data' => array_map(fn (array $k): array => $this->present($k), $rows), 'meta' => ['all' => $owner]]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId, $can] = $ctx;
        $body = JsonBody::parsed($request);

        $name = trim(is_string($body['name'] ?? null) ? $body['name'] : '');
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            return Response::error('Give the key a name of up to 120 characters, such as "Finance Power BI".', 422, ['field' => 'name', 'code' => 'key_name']);
        }
        $expiry = is_string($body['expiry'] ?? null) ? $body['expiry'] : FeedKeys::EXPIRY_1_YEAR;
        if (!in_array($expiry, FeedKeys::EXPIRIES, true)) {
            return Response::error('expiry is 90d, 1y or never', 422, ['field' => 'expiry']);
        }
        if ($expiry === FeedKeys::EXPIRY_NEVER && !$can(CorePermissions::SETTINGS_WRITE)) {
            return Response::error('Only an owner or an admin can make a key that never expires. Choose 90 days or a year.', 422, ['field' => 'expiry', 'code' => 'key_forever']);
        }
        $datasets = null;
        if (array_key_exists('datasets', $body) && $body['datasets'] !== null && $body['datasets'] !== '*') {
            if (!is_array($body['datasets']) || $body['datasets'] === []) {
                return Response::error('datasets is "*" or a list of dataset names', 422, ['field' => 'datasets', 'code' => 'datasets_wrong']);
            }
            $datasets = [];
            foreach ($body['datasets'] as $name0) {
                $dataset = is_string($name0) ? $this->datasets->get($name0) : null;
                if ($dataset === null || !$can($dataset->requiredPermission())) {
                    return Response::error('Choose datasets you can read.', 422, ['field' => 'datasets', 'code' => 'datasets_wrong']);
                }
                $datasets[] = $dataset->entitySet();
            }
            $datasets = array_values(array_unique($datasets));
        }

        // #2673: cap active keys per user to prevent unbounded key minting.
        $existing = $this->keys->list($tenantId, $profileId, ($this->todayFor)($tenantId));
        $activeCount = count(array_filter($existing, static fn (array $k): bool => ($k['revoked_at'] ?? null) === null));
        if ($activeCount >= 25) {
            return Response::error('You have reached the maximum of 25 active feed keys. Revoke an unused key before creating another.', 409, ['code' => 'keys_many', 'max' => 25]);
        }

        $made = $this->keys->create($tenantId, $profileId, $name, $datasets, $expiry);
        $this->audit?->record('feed.key.created', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $profileId,
            'target_type' => 'feed_key',
            'target_id' => (int) $made['key']['id'],
            'metadata' => ['name' => $name, 'prefix' => $made['key']['prefix'], 'datasets' => $datasets ?? '*', 'expiry' => $expiry],
        ]);

        return Response::json(['data' => $this->present($made['key']) + [
            'secret' => $made['secret'],
            // No trailing slash: the web tier answers `/odata/v1/` with a 308 to
            // `/odata/v1`, so show the address that answers directly (WHIT-1537).
            'address' => ODataFeedHandler::baseUrl($request),
        ]], 201);
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId] = $ctx;
        $key = $this->visible($tenantId, $profileId, (int) ($params['id'] ?? 0));
        if ($key === null) {
            return Response::error('Key not found', 404, ['code' => 'key_gone']);
        }
        $today = ($this->todayFor)($tenantId);
        $from = (new \DateTimeImmutable($today))->modify('-29 days')->format('Y-m-d');
        $used = [];
        foreach ($this->keys->usage($tenantId, (int) $key['id'], $from) as $day) {
            $used[$day['day']] = $day;
        }
        $usage = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $today; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            $usage[] = ['day' => $day, 'requests' => $used[$day]['requests'] ?? 0, 'rows' => $used[$day]['rows'] ?? 0];
        }
        // What the key reads NOW: its person's permissions as they stand, within
        // the datasets it was made for. A lost permission shows here.
        $personCan = ($this->permissionsFor)((int) $key['profile_id'], $tenantId);
        $readable = [];
        foreach ($this->datasets->all() as $dataset) {
            $covered = $key['datasets'] === null || in_array($dataset->entitySet(), $key['datasets'], true);
            if (!$covered || !FeedDatasetRegistry::isIn($dataset, $tenantId)) {
                continue;
            }
            $readable[] = [
                'name' => $dataset->entitySet(),
                'title' => ['en' => $dataset->label('en'), 'ar' => $dataset->label('ar')],
                'readable' => $personCan($dataset->requiredPermission()) && $personCan(CorePermissions::FEED_USE),
            ];
        }

        return Response::json(['data' => $this->present($key) + [
            'usage' => $usage,
            'datasets_now' => $readable,
            // No trailing slash: the web tier answers `/odata/v1/` with a 308 to
            // `/odata/v1`, so show the address that answers directly (WHIT-1537).
            'address' => ODataFeedHandler::baseUrl($request),
        ]]);
    }

    /** @param array<string, string> $params */
    public function rename(Request $request, array $params): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId] = $ctx;
        $key = $this->visible($tenantId, $profileId, (int) ($params['id'] ?? 0));
        if ($key === null) {
            return Response::error('Key not found', 404, ['code' => 'key_gone']);
        }
        $body = JsonBody::parsed($request);
        $name = trim(is_string($body['name'] ?? null) ? $body['name'] : '');
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            return Response::error('Give the key a name of up to 120 characters.', 422, ['field' => 'name', 'code' => 'key_name']);
        }
        $this->keys->rename($tenantId, (int) $key['id'], $name);

        return Response::json(['data' => $this->present($this->keys->get($tenantId, (int) $key['id']) ?? $key)]);
    }

    /** @param array<string, string> $params */
    public function revoke(Request $request, array $params): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId] = $ctx;
        $key = $this->visible($tenantId, $profileId, (int) ($params['id'] ?? 0));
        if ($key === null) {
            return Response::error('Key not found', 404, ['code' => 'key_gone']);
        }
        if ($this->keys->revoke($tenantId, (int) $key['id'], $profileId)) {
            $this->audit?->record('feed.key.revoked', [
                'tenant_id' => $tenantId,
                'actor_user_id' => $profileId,
                'target_type' => 'feed_key',
                'target_id' => (int) $key['id'],
                'metadata' => ['name' => $key['name'], 'prefix' => $key['prefix'], 'owner_profile_id' => $key['profile_id']],
            ]);
        }

        return Response::json(['data' => $this->present($this->keys->get($tenantId, (int) $key['id']) ?? $key)]);
    }

    // ── helpers ────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    private function visible(int $tenantId, int $profileId, int $id): ?array
    {
        $key = $id > 0 ? $this->keys->get($tenantId, $id) : null;
        if ($key === null) {
            return null;
        }

        return $key['profile_id'] === $profileId || ($this->isOwner)($tenantId, $profileId) ? $key : null;
    }

    /**
     * @param array<string, mixed> $key
     * @return array<string, mixed>
     */
    private function present(array $key): array
    {
        $expires = $key['expires_at'];
        $status = $key['revoked_at'] !== null
            ? 'revoked'
            : ($expires !== null && (string) $expires <= gmdate('Y-m-d H:i:s') ? 'expired' : 'active');

        return [
            'id' => $key['id'],
            'name' => $key['name'],
            'prefix' => $key['prefix'],
            'made_by' => ['profile_id' => $key['profile_id'], 'name' => $key['made_by']],
            'datasets' => $key['datasets'] ?? FeedKeys::ALL_DATASETS,
            'expires_at' => self::iso($expires),
            'last_used_at' => self::iso($key['last_used_at']),
            'last_used_tool' => self::tool(is_string($key['last_used_agent']) ? $key['last_used_agent'] : null),
            'requests_today' => $key['requests_today'],
            'revoked_at' => self::iso($key['revoked_at']),
            'revoked_by' => $key['revoked_by_name'],
            'created_at' => self::iso($key['created_at']),
            'status' => $status,
        ];
    }

    /** A user agent as a person reads it: "Power BI", "Excel", "Tableau". */
    public static function tool(?string $agent): ?string
    {
        if ($agent === null || $agent === '') {
            return null;
        }
        foreach (['PowerBI' => 'Power BI', 'Microsoft.Data.Mashup' => 'Power BI or Excel', 'Excel' => 'Excel', 'Tableau' => 'Tableau', 'Qlik' => 'Qlik', 'LibreOffice' => 'LibreOffice'] as $needle => $name) {
            if (stripos($agent, $needle) !== false) {
                return $name;
            }
        }

        return mb_substr($agent, 0, 40);
    }

    private static function iso(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return str_replace(' ', 'T', substr($value, 0, 19)) . 'Z';
    }

    /**
     * @return array{0: int, 1: int, 2: callable(string, int|null=): bool}|Response
     */
    private function context(Request $request): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $tenantId === 0 || $profileId === null) {
            return Response::error('Authentication required', 401);
        }
        // Agents never make or see feed keys (section 43 §8): not through MCP,
        // and not with an agent's own credential.
        if (\Whity\Mcp\Auth\McpCallerScope::active() !== null || $request->isAgent()
            || ($actor->type ?? null) === 'mcp') {
            return Response::error('Forbidden', 403);
        }
        $can = ($this->permissionsFor)($profileId, $tenantId);
        if (!$can(CorePermissions::FEED_USE)) {
            return Response::error('Forbidden', 403);
        }

        return [$tenantId, $profileId, $can];
    }
}
