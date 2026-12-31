<?php

declare(strict_types=1);

namespace Whity\Storage;

use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Storage\S3\S3Config;
use Whity\Sdk\Http\Outbound\AddressPolicy;

/**
 * Resolves the {@see StorageDriverInterface} to use for a given tenant
 * (WC-storage).
 *
 * A tenant uses its OWN configured object-storage backend only when BOTH:
 *   1. it holds the `storage.custom_backend` entitlement, AND
 *   2. it has a `tenant_storage_config` row.
 * Otherwise it falls back to the platform-default driver (the one built once at
 * boot from the global storage settings). So an unconfigured or unentitled
 * tenant is indistinguishable from today — this is behaviour-preserving until a
 * tenant is both entitled and configured.
 *
 * Which storage counts is read every time (issue 3473): with the choice kept
 * for a worker's lifetime, files of one workspace went to two places for a
 * while after its settings changed. Only the opened connections are kept, each
 * until its row changes. The secret is decrypted only by
 * {@see StorageConnector}, never surfaced to any API.
 *
 * {@see self::forTenant()} is where new files go. To read, write or delete a
 * file use {@see self::filesOf()}, which also knows the places used earlier.
 */
final class TenantStorageResolver
{
    private StorageDriverInterface $default;
    private TenantStorageConfigRepository $configs;
    private EntitlementService $entitlements;
    private StorageConnector $connector;

    /** @var array<int, array{0: string, 1: StorageDriverInterface}> connection => its row's mark, and the driver opened for it */
    private array $opened = [];

    /** @param (\Closure(S3Config): StorageDriverInterface)|null $connect how a connection is opened; over the network unless a test says otherwise */
    public function __construct(
        StorageDriverInterface $default,
        TenantStorageConfigRepository $configs,
        EntitlementService $entitlements,
        EncryptedSecretStore $secrets,
        // WHIT-1284 (#2240): a workspace's own endpoint is a person's input,
        // unlike the operator's: public addresses only. Null: that default.
        ?AddressPolicy $endpoints = null,
        ?\Closure $connect = null,
    ) {
        $this->default = $default;
        $this->configs = $configs;
        $this->entitlements = $entitlements;
        $this->connector = new StorageConnector($secrets, $endpoints, $connect);
    }

    /**
     * The storage driver for the given tenant — its own backend when entitled and
     * configured, else the platform default.
     *
     * @throws StorageException When the tenant is entitled and configured but the
     *         config is unusable (e.g. missing secret) — failing loudly rather
     *         than silently splitting reads/writes across backends.
     */
    public function forTenant(int $tenantId): StorageDriverInterface
    {
        [$places, $rows] = $this->places($tenantId);

        return $this->open($places[0], $rows);
    }

    /** All files of the workspace, wherever each is. New ones go to {@see self::forTenant()}. */
    public function filesOf(int $tenantId): WorkspaceStorageDriver
    {
        [$places, $rows] = $this->places($tenantId);

        return new WorkspaceStorageDriver(
            $tenantId,
            $places,
            fn (int $place): StorageDriverInterface => $this->open($place, $rows),
            $this->configs->places(),
        );
    }

    /**
     * Where the workspace's files can be, the place in use now first. The one
     * its plan no longer includes counts as an earlier one: files in it can
     * still be opened, new ones go to the installation's storage.
     *
     * @return array{0: non-empty-list<int>, 1: array<int, array<string, mixed>>} the places in the order to look, and the row of each connection
     */
    private function places(int $tenantId): array
    {
        // A non-positive tenant id (system / unresolved) always uses the default.
        $rows = [];
        foreach ($tenantId <= 0 ? [] : $this->configs->connections($tenantId) as $row) {
            // Another kind than S3 isn't supported yet: the default, rather than a guess.
            if ($row['driver'] === 's3') {
                $rows[(int) $row['id']] = $row;
            }
        }
        $first = array_key_first($rows);
        if ($first === null) {
            return [[WorkspaceStorageDriver::INSTALLATION], []];
        }
        $places = array_keys($rows);
        $uses = $rows[$first]['retired_at'] === null
            && $this->entitlements->isGranted($tenantId, EntitlementRegistry::STORAGE_CUSTOM_BACKEND);

        return [$uses ? [...$places, WorkspaceStorageDriver::INSTALLATION] : [WorkspaceStorageDriver::INSTALLATION, ...$places], $rows];
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function open(int $place, array $rows): StorageDriverInterface
    {
        if ($place === WorkspaceStorageDriver::INSTALLATION) {
            return $this->default;
        }
        $mark = hash('sha256', serialize($rows[$place]));
        if (($this->opened[$place][0] ?? null) !== $mark) {
            $this->opened[$place] = [$mark, $this->connector->open($rows[$place])];
        }

        return $this->opened[$place][1];
    }
}
