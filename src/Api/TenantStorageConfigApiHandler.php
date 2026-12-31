<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Security\SecretAddress;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Sdk\Http\Outbound\AddressPolicy;
use Whity\Sdk\Http\Outbound\HttpFailure;
use Whity\Storage\S3\S3Config;
use Whity\Storage\StorageConnector;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;
use Whity\Storage\TenantStorageConfigRepository;

/**
 * Per-tenant storage backend self-service CRUD (WC-storage).
 *
 * Routes (registered in public/index.php), tenant-scoped via TenantContext and
 * gated on `storage:manage`:
 *   GET    /api/storage-config → get()    — this tenant's config (+ entitlement)
 *   PUT    /api/storage-config → put()    — set/replace the config
 *   DELETE /api/storage-config → delete() — stop using it (new files go to the platform default)
 *   DELETE /api/storage-config/earlier/{id} → forgetEarlier() — remove one used before
 *
 * No file is lost by changing or stopping the storage (issue 3473): the one used
 * until then is kept as an earlier one while files are in it, and they still
 * open. Only removing an earlier one puts its files out of reach, and that says
 * how many first. New settings are tried with a small test file before they are
 * saved.
 *
 * The plan gate: a write additionally requires the `storage.custom_backend`
 * ENTITLEMENT (403 otherwise), so a tenant may only configure a custom backend
 * when its subscription includes it. The resolver enforces the same entitlement
 * for new files, so those of a tenant that later loses it go to the default;
 * the files it has in its own storage still open.
 *
 * The secret is accepted as plaintext on write, encrypted at rest via
 * {@see EncryptedSecretStore}, and NEVER returned (reads expose only `has_secret`).
 * A PUT that omits the secret keeps the stored one, and is refused when it
 * changes the endpoint. Error bodies are generic.
 */
final class TenantStorageConfigApiHandler
{
    /** The object-storage backend kinds a tenant may configure today. */
    private const ALLOWED_DRIVERS = ['s3'];

    /**
     * Backing-column widths — an over-long value is a 422 here rather than a
     * Postgres 22001 → generic 500.
     *
     * @var array<string, int>
     */
    private const MAX_LENGTHS = [
        'endpoint'        => 512,
        'region'          => 128,
        'bucket'          => 255,
        'access_key'      => 512,
        'public_base_url' => 512,
    ];

    private TenantStorageConfigRepository $repo;
    private readonly StorageConnector $connector;

    /** @param (\Closure(S3Config): StorageDriverInterface)|null $connect how a storage is opened; over the network unless a test says otherwise */
    public function __construct(
        PDO $db,
        private readonly EncryptedSecretStore $secrets,
        private readonly EntitlementService $entitlements,
        // WHIT-1284 (#2240): where a workspace's own object store may be.
        // Null: the public internet only.
        ?AddressPolicy $endpoints = null,
        ?\Closure $connect = null,
    ) {
        $this->repo = new TenantStorageConfigRepository($db);
        $this->endpoints = $endpoints ?? AddressPolicy::publicOnly();
        $this->connector = new StorageConnector($secrets, $this->endpoints, $connect);
    }

    private readonly AddressPolicy $endpoints;

    public function get(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }

        return Response::json([
            'data' => [
                'config'  => $this->repo->findForTenant($tenantId),
                'entitled' => $this->entitlements->isGranted($tenantId, EntitlementRegistry::STORAGE_CUSTOM_BACKEND),
                'drivers' => self::ALLOWED_DRIVERS,
                'earlier' => $this->repo->earlier($tenantId),
            ],
        ]);
    }

    public function put(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }

        // Plan gate: configuring a custom backend requires the entitlement.
        if (!$this->entitlements->isGranted($tenantId, EntitlementRegistry::STORAGE_CUSTOM_BACKEND)) {
            return Response::error('A custom storage backend is not included in your plan', 403);
        }

        $body = JsonBody::parsed($request);

        $driver = strtolower(trim((string) ($body['driver'] ?? 's3')));
        if (!in_array($driver, self::ALLOWED_DRIVERS, true)) {
            return Response::error('driver must be one of: ' . implode(', ', self::ALLOWED_DRIVERS), 422);
        }

        $endpoint  = trim((string) ($body['endpoint'] ?? ''));
        $region    = trim((string) ($body['region'] ?? ''));
        $bucket    = trim((string) ($body['bucket'] ?? ''));
        $accessKey = trim((string) ($body['access_key'] ?? ''));
        if ($endpoint === '' || $region === '' || $bucket === '' || $accessKey === '') {
            return Response::error('endpoint, region, bucket and access_key are required', 422);
        }
        foreach ([$endpoint, $region, $bucket, $accessKey] as $fieldVal) {
            if (preg_match('/[\x00-\x1F\x7F]/', $fieldVal) === 1) {
                return Response::error('Storage configuration fields must not contain control characters', 422);
            }
        }
        if (!$this->isHttpsUrl($endpoint)) {
            return Response::error('endpoint must be an https URL', 422);
        }
        // WHIT-1284 (#2240): the server itself talks to this address, so it
        // must be on the public internet, not the deployment's own network.
        // The transport checks again on every request (DNS can change).
        $endpointParts = parse_url($endpoint);
        if (!is_array($endpointParts) || isset($endpointParts['user']) || isset($endpointParts['pass'])) {
            return Response::error('endpoint must be an https URL without a user name or password', 422);
        }
        try {
            $this->endpoints->resolve((string) ($endpointParts['host'] ?? ''));
        } catch (HttpFailure) {
            return Response::error('endpoint must be an address on the public internet', 422);
        }

        $publicBaseUrl = isset($body['public_base_url']) ? trim((string) $body['public_base_url']) : '';
        if ($publicBaseUrl !== '' && !$this->isHttpsUrl($publicBaseUrl)) {
            return Response::error('public_base_url must be an https URL', 422);
        }

        $current = $this->repo->findForTenant($tenantId);
        if ($current !== null && !self::isTyped($body['secret'] ?? null) && SecretAddress::moved($current, ['endpoint' => $endpoint])) {
            return SecretAddress::askAgain('Enter the secret again to change the storage address.', 'secret');
        }

        // Secret: use the newly-supplied one, else keep the stored one; a brand-new
        // config with no secret is rejected (an S3 backend cannot work without it).
        $secretEncrypted = $this->resolveSecret($tenantId, $body['secret'] ?? null);
        if ($secretEncrypted === null) {
            return Response::error('secret is required', 422);
        }

        $data = [
            'driver'           => $driver,
            'endpoint'         => $endpoint,
            'region'           => $region,
            'bucket'           => $bucket,
            'access_key'       => $accessKey,
            'secret_encrypted' => $secretEncrypted,
            'path_style'       => !isset($body['path_style']) || (bool) $body['path_style'],
            'public_base_url'  => $publicBaseUrl !== '' ? $publicBaseUrl : null,
        ];

        $lengthError = $this->lengthViolation($data);
        if ($lengthError !== null) {
            return Response::error($lengthError, 422);
        }

        // Settings that don't work would send every new file nowhere.
        $failed = StorageConnector::tryOut($this->connector->open($data), $tenantId);
        if ($failed !== null) {
            return Response::error(match ($failed) {
                'write' => 'A test file could not be saved in this storage. Check the address, the bucket and the keys. Nothing was changed.',
                'read' => 'A test file was saved in this storage but could not be read back. Check what the keys may do. Nothing was changed.',
                'delete' => 'A test file was saved in this storage but could not be deleted. Check what the keys may do. Nothing was changed.',
            }, 422, ['code' => 'storage_not_working', 'step' => $failed]);
        }

        try {
            $this->repo->upsert($tenantId, $data);
        } catch (\PDOException $e) {
            error_log('[storage-config] upsert failed: ' . $e->getMessage());
            return Response::error('Failed to save storage configuration', 500);
        }

        return Response::json(['data' => $this->repo->findForTenant($tenantId)]);
    }

    public function delete(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }

        $current = $this->repo->findForTenant($tenantId);
        if ($current === null || $this->repo->retire($tenantId) === 0) {
            return Response::error('No storage configuration to remove', 404);
        }
        // Without files in it, there is nothing to keep its keys for.
        if ($this->filesIn($tenantId, (int) $current['id']) === ['files' => 0, 'sure' => true]) {
            $this->repo->remove($tenantId, (int) $current['id']);
        }

        return Response::json([], 204);
    }

    /**
     * Remove a storage used earlier. With files in it that only it leads to,
     * the answer is a 409 with their number, and the request must be sent
     * again with that number as `files`: nobody loses files without having
     * read how many.
     *
     * @param array<string, string> $params
     */
    public function forgetEarlier(Request $request, array $params): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }
        $id = (int) ($params['id'] ?? 0);
        if (!in_array($id, array_column($this->repo->earlier($tenantId), 'id'), true)) {
            return Response::error('This is not a storage you used earlier', 404, ['code' => 'storage_not_found']);
        }

        ['files' => $files, 'sure' => $sure] = $this->filesIn($tenantId, $id);
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
        if (($files > 0 || !$sure) && ($query['files'] ?? null) !== (string) $files) {
            $many = $files === 1 ? '1 file' : "{$files} files";

            return Response::error(
                $sure
                    ? "{$many} in this storage could not be opened in Whity any more. The files themselves stay in the storage."
                    : "This storage does not answer. Up to {$many} could not be opened in Whity any more.",
                409,
                ['code' => 'storage_holds_files', 'files' => $files, 'sure' => $sure],
            );
        }
        $this->repo->remove($tenantId, $id);

        return Response::json([], 204);
    }

    /** @return array{files: int, sure: bool} */
    private function filesIn(int $tenantId, int $id): array
    {
        return $this->repo->filesIn($tenantId, $id, function () use ($tenantId, $id): StorageDriverInterface {
            foreach ($this->repo->connections($tenantId) as $row) {
                if ((int) $row['id'] === $id) {
                    return $this->connector->open($row);
                }
            }
            throw new StorageException('No such storage');
        });
    }

    /**
     * Resolve the secret ciphertext to store: encrypt a freshly-supplied secret,
     * or fall back to the currently-stored ciphertext. Returns null when neither
     * is available (a new config with no secret).
     */
    private function resolveSecret(int $tenantId, mixed $submitted): ?string
    {
        if (self::isTyped($submitted)) {
            return $this->secrets->encrypt($submitted);
        }

        $existing = $this->repo->findSecretCiphertext($tenantId);
        return ($existing !== null && $existing !== '') ? $existing : null;
    }

    /** @phpstan-assert-if-true string $secret */
    private static function isTyped(mixed $secret): bool
    {
        return is_string($secret) && trim($secret) !== '';
    }

    /**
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

    private function isHttpsUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && str_starts_with(strtolower($url), 'https://');
    }
}
