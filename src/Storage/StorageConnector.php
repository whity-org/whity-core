<?php

declare(strict_types=1);

namespace Whity\Storage;

use Whity\Core\Db\DbBool;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Sdk\Http\Outbound\AddressPolicy;
use Whity\Storage\S3\S3Config;
use Whity\Storage\S3\S3StorageDriver;
use Whity\Storage\S3\StreamObjectHttpTransport;

/**
 * Opens a workspace's own storage from its row in `tenant_storage_config`: the
 * one place the secret is decrypted. It never reaches an API.
 */
final class StorageConnector
{
    private readonly AddressPolicy $endpoints;

    /** @param (\Closure(S3Config): StorageDriverInterface)|null $open over the network, unless a test says otherwise */
    public function __construct(
        private readonly EncryptedSecretStore $secrets,
        // WHIT-1284 (#2240): a workspace's own endpoint is a person's input,
        // unlike the operator's: public addresses only. Null: that default.
        ?AddressPolicy $endpoints = null,
        private readonly ?\Closure $open = null,
    ) {
        $this->endpoints = $endpoints ?? AddressPolicy::publicOnly();
    }

    /**
     * @param array<string, mixed> $row the connection, with its `secret_encrypted`
     *
     * @throws StorageException When it has no secret: failing loudly rather than using another storage in its place.
     */
    public function open(array $row): StorageDriverInterface
    {
        $ciphertext = (string) ($row['secret_encrypted'] ?? '');
        if ($ciphertext === '') {
            throw new StorageException('A workspace has a custom storage backend but no secret; refusing to fall back.');
        }
        $publicBaseUrl = $row['public_base_url'] ?? null;
        $s3 = new S3Config(
            endpoint: (string) $row['endpoint'],
            region: (string) $row['region'],
            bucket: (string) $row['bucket'],
            accessKey: (string) $row['access_key'],
            secretKey: $this->secrets->decrypt($ciphertext),
            pathStyle: DbBool::of($row['path_style']),
            publicBaseUrl: is_string($publicBaseUrl) && $publicBaseUrl !== '' ? $publicBaseUrl : null,
        );

        return $this->open !== null
            ? ($this->open)($s3)
            : new S3StorageDriver($s3, new StreamObjectHttpTransport(addressPolicy: $this->endpoints));
    }

    /**
     * Whether files can be saved there: writes a small test file, reads it
     * back and deletes it. Null when all of it worked, else the step that didn't.
     *
     * @return 'write'|'read'|'delete'|null
     */
    public static function tryOut(StorageDriverInterface $storage, int $tenantId): ?string
    {
        $key = StorageKey::build($tenantId, 'storage-check', bin2hex(random_bytes(16)) . '.txt');
        $words = 'Whity wrote this file to try your storage. You can delete it.';
        $step = 'write';
        try {
            $storage->put($key, $words, ['ContentType' => 'text/plain']);
            $step = 'read';
            $read = $storage->exists($key) && $storage->get($key) === $words;
            $step = $read ? 'delete' : 'read';
            $storage->delete($key);

            return $read && !$storage->exists($key) ? null : $step;
        } catch (StorageException $e) {
            // The reason is for the log: it names the installation's view of an address a person typed.
            ScrubbedErrorLog::failure('[storage-config] the test file failed at "' . $step . '"', $e);

            return $step;
        }
    }
}
