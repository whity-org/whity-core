<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Identity\IdentityProviderRepository;
use Whity\Core\Identity\ProviderBrand;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Security\SecretAddress;
use Whity\Core\Settings\SettingWhy;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Per-tenant identity-provider (SSO/OIDC) admin CRUD (WC-e6287).
 *
 * Routes (registered in public/index.php), all gated on `auth_providers:manage`
 * and tenant-scoped via TenantContext:
 *   GET    /api/identity-providers        → list()
 *   POST   /api/identity-providers        → create()
 *   PATCH  /api/identity-providers/{id}   → update()
 *   DELETE /api/identity-providers/{id}   → delete()
 *
 * A provider may carry its own brand (WHIT-1595): `display_names`, a map of
 * language code to name, and `icon_url`, an https address or a path on this
 * site. The sign-in buttons show them; `display_name` stays required as the
 * name older clients read.
 *
 * The client secret is accepted as plaintext on write, encrypted at rest via
 * {@see EncryptedSecretStore}, and NEVER returned (the repository omits it and
 * exposes only `has_secret`). Error bodies are generic; internal detail is logged.
 */
final class IdentityProvidersApiHandler
{
    /**
     * Provider keys we currently support configuring. WHIT-1623: `whity_id`
     * is the provider Connect to Whity ID makes, editable here like the others.
     */
    private const ALLOWED_PROVIDERS = ['google', 'microsoft', 'oidc', 'whity_id'];

    /**
     * Backing-column widths. An over-long value is caught here as a 422 rather
     * than surfacing as a Postgres 22001 → generic 500.
     *
     * @var array<string, int>
     */
    private const MAX_LENGTHS = [
        'provider_key' => 64,
        'display_name' => 255,
        'client_id'    => 512,
        'issuer'       => 512,
        'discovery_url' => 512,
        'scopes'       => 512,
        'domain'       => 253,
    ];

    private IdentityProviderRepository $repo;

    public function __construct(
        PDO $db,
        private readonly EncryptedSecretStore $secrets,
        // READINESS CO-8: who added, changed or removed a sign-in provider.
        // Null in tests that don't look at the trail.
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
        $this->repo = new IdentityProviderRepository($db);
    }

    public function list(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }
        return Response::json(['data' => $this->repo->listForTenant($tenantId)]);
    }

    public function create(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }

        $body = JsonBody::parsed($request);

        $providerKey = strtolower(trim((string) ($body['provider_key'] ?? '')));
        if (!in_array($providerKey, self::ALLOWED_PROVIDERS, true)) {
            return Response::error('provider_key must be one of: ' . implode(', ', self::ALLOWED_PROVIDERS), 422);
        }

        $displayName = trim((string) ($body['display_name'] ?? ''));
        $clientId    = trim((string) ($body['client_id'] ?? ''));
        $issuer      = trim((string) ($body['issuer'] ?? ''));
        if ($displayName === '' || $clientId === '' || $issuer === '') {
            return Response::error('display_name, client_id and issuer are required', 422, ['code' => 'provider_details_missing']);
        }
        if (!$this->isHttpsUrl($issuer)) {
            return Response::error('issuer must be an https URL', 422, ['code' => 'provider_address']);
        }
        $discoveryUrl = isset($body['discovery_url']) ? trim((string) $body['discovery_url']) : '';
        if ($discoveryUrl !== '' && !$this->isHttpsUrl($discoveryUrl)) {
            return Response::error('discovery_url must be an https URL', 422, ['code' => 'provider_address']);
        }

        $brand = $this->brand($body);
        if (is_string($brand)) {
            return Response::error($brand, 422, ['code' => 'provider_brand']);
        }

        $data = $brand + [
            'provider_key'  => $providerKey,
            'display_name'  => $displayName,
            'client_id'     => $clientId,
            'issuer'        => $issuer,
            'discovery_url' => $discoveryUrl !== '' ? $discoveryUrl : null,
            'scopes'        => $this->normalizeScopes($body['scopes'] ?? null),
            'domain'        => $this->normalizeDomain($body['domain'] ?? null),
            'enabled'       => !isset($body['enabled']) || (bool) $body['enabled'],
            'client_secret_encrypted' => $this->encryptSecretOrNull($body['client_secret'] ?? null),
        ];

        $lengthError = $this->lengthViolation($data);
        if ($lengthError !== null) {
            return Response::error($lengthError, 422, SettingWhy::of($lengthError) ?? []);
        }

        try {
            $id = $this->repo->insert($tenantId, $data);
        } catch (\PDOException $e) {
            if (stripos($e->getMessage(), 'unique') !== false) {
                return Response::error('This provider is already configured for your tenant', 409, ['code' => 'provider_exists']);
            }
            \Whity\Core\Log\ScrubbedErrorLog::failure('[identity-providers] create failed', $e);
            return Response::error('Failed to create identity provider', 500);
        }

        $row = $this->repo->findById($id, $tenantId);
        $this->audited('auth.identity_provider.created', $tenantId, $id, $row, $data);

        return Response::json(['data' => $row], 201);
    }

    /**
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return Response::error('Invalid id', 400);
        }

        $body = JsonBody::parsed($request);
        $data = [];

        if (array_key_exists('provider_key', $body)) {
            $providerKey = strtolower(trim((string) $body['provider_key']));
            if (!in_array($providerKey, self::ALLOWED_PROVIDERS, true)) {
                return Response::error('provider_key must be one of: ' . implode(', ', self::ALLOWED_PROVIDERS), 422);
            }
            $data['provider_key'] = $providerKey;
        }
        foreach (['display_name', 'client_id'] as $field) {
            if (array_key_exists($field, $body)) {
                $value = trim((string) $body[$field]);
                if ($value === '') {
                    return Response::error("{$field} cannot be empty", 422, ['code' => 'provider_details_missing']);
                }
                $data[$field] = $value;
            }
        }
        foreach (['issuer', 'discovery_url'] as $urlField) {
            if (array_key_exists($urlField, $body)) {
                $value = trim((string) $body[$urlField]);
                if ($value !== '' && !$this->isHttpsUrl($value)) {
                    return Response::error("{$urlField} must be an https URL", 422, ['code' => 'provider_address']);
                }
                $data[$urlField] = $value !== '' ? $value : null;
            }
        }
        if (array_key_exists('scopes', $body)) {
            $data['scopes'] = $this->normalizeScopes($body['scopes']);
        }
        if (array_key_exists('domain', $body)) {
            $data['domain'] = $this->normalizeDomain($body['domain']);
        }
        if (array_key_exists('enabled', $body)) {
            $data['enabled'] = (bool) $body['enabled'];
        }
        $brand = $this->brand($body);
        if (is_string($brand)) {
            return Response::error($brand, 422, ['code' => 'provider_brand']);
        }
        $data += $brand;
        // Only re-encrypt/replace the secret when the caller actually sends one.
        if (array_key_exists('client_secret', $body)) {
            $data['client_secret_encrypted'] = $this->encryptSecretOrNull($body['client_secret']);
        }

        if ($data === []) {
            return Response::error('No updatable fields supplied', 422);
        }

        $lengthError = $this->lengthViolation($data);
        if ($lengthError !== null) {
            return Response::error($lengthError, 422, SettingWhy::of($lengthError) ?? []);
        }

        // The stored secret belongs to the address it was typed for, and is sent
        // to whatever address the provider has.
        $current = $this->repo->findById($id, $tenantId);
        if ($current !== null && ($current['has_secret'] ?? false) === true && ($data['client_secret_encrypted'] ?? null) === null
            && SecretAddress::moved($current, array_intersect_key($data, ['issuer' => true, 'discovery_url' => true]))) {
            return SecretAddress::askAgain('Enter the client secret again to change the provider\'s address.', 'client_secret');
        }

        try {
            $affected = $this->repo->update($id, $tenantId, $data);
        } catch (\PDOException $e) {
            if (stripos($e->getMessage(), 'unique') !== false) {
                return Response::error('This provider is already configured for your tenant', 409, ['code' => 'provider_exists']);
            }
            \Whity\Core\Log\ScrubbedErrorLog::failure('[identity-providers] update failed', $e);
            return Response::error('Failed to update identity provider', 500);
        }

        if ($affected === 0) {
            return Response::error('Identity provider not found', 404, ['code' => 'provider_gone']);
        }
        $row = $this->repo->findById($id, $tenantId);
        $this->audited('auth.identity_provider.updated', $tenantId, $id, $row, $data);

        return Response::json(['data' => $row]);
    }

    /**
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return Response::error('Invalid id', 400);
        }

        $row = $this->repo->findById($id, $tenantId);
        if ($this->repo->delete($id, $tenantId) === 0) {
            return Response::error('Identity provider not found', 404, ['code' => 'provider_gone']);
        }
        $this->audited('auth.identity_provider.deleted', $tenantId, $id, $row, []);

        return Response::json([], 204);
    }

    /**
     * Which provider and which fields changed; never a value, so a client
     * secret can't reach the trail.
     *
     * @param array<string, mixed>|null $row
     * @param array<string, mixed>      $data
     */
    private function audited(string $action, int $tenantId, int $id, ?array $row, array $data): void
    {
        $this->audit?->record($action, [
            'tenant_id'   => $tenantId,
            'target_type' => 'identity_provider',
            'target_id'   => $id,
            'metadata'    => [
                'provider' => is_array($row) ? ($row['provider'] ?? null) : null,
                'fields'   => array_map('strval', array_keys($data)),
            ],
        ]);
    }

    /**
     * Return a 422 message if any length-bounded field exceeds its column width,
     * or null when all are within bounds. Ignores non-string / encrypted values.
     *
     * @param array<string, mixed> $data
     */
    private function lengthViolation(array $data): ?string
    {
        foreach (self::MAX_LENGTHS as $field => $max) {
            $value = $data[$field] ?? null;
            if (is_string($value) && strlen($value) > $max) {
                return "{$field} must be {$max} characters or fewer";
            }
        }
        return null;
    }

    /**
     * WHIT-1595: the provider's name per language and its icon, for the
     * columns the body touches; a refusal as text.
     *
     * @param array<string, mixed> $body
     * @return array{display_names?: ?string, icon_url?: ?string}|string
     */
    private function brand(array $body): array|string
    {
        $out = [];
        if (array_key_exists('display_names', $body)) {
            $names = ProviderBrand::names($body['display_names']);
            if (is_string($names)) {
                return $names;
            }
            $out['display_names'] = ProviderBrand::encodeNames($names);
        }
        if (array_key_exists('icon_url', $body)) {
            $icon = ProviderBrand::iconUrl($body['icon_url']);
            if (is_string($icon)) {
                return $icon;
            }
            $out['icon_url'] = $icon[0];
        }

        return $out;
    }

    private function encryptSecretOrNull(mixed $secret): ?string
    {
        if (!is_string($secret) || trim($secret) === '') {
            return null;
        }
        return $this->secrets->encrypt($secret);
    }

    private function normalizeScopes(mixed $scopes): string
    {
        if (is_array($scopes)) {
            $scopes = implode(' ', array_map(static fn($s): string => trim((string) $s), $scopes));
        }
        $scopes = trim((string) $scopes);
        return $scopes !== '' ? $scopes : 'openid email profile';
    }

    private function normalizeDomain(mixed $domain): ?string
    {
        $domain = strtolower(trim((string) $domain));
        return $domain !== '' ? $domain : null;
    }

    private function isHttpsUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && str_starts_with(strtolower($url), 'https://');
    }
}
