<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\MemoryStorage;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\TenantStorageConfigApiHandler;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Entitlement\TenantEntitlementRepository;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Storage\S3\S3Config;
use Whity\Storage\StoredFilePlaces;

/**
 * Real-engine tests for {@see TenantStorageConfigApiHandler} (WC-storage): the
 * plan gate (storage.custom_backend entitlement), secret encryption-at-rest +
 * never-returned, keep-secret-on-update, input validation, and tenant scoping via
 * TenantContext. (Route-level RBAC on storage:manage is enforced by middleware.)
 */
final class TenantStorageConfigApiHandlerRealEngineTest extends TestCase
{
    private const KEY = 'storage_cfg_key_0123456789abcdef0123456789';

    private PDO $pdo;
    private EncryptedSecretStore $secrets;
    private EntitlementService $entitlements;
    private TenantStorageConfigApiHandler $handler;
    private int $tenantId;

    /** @var array<string, MemoryStorage> */
    private array $buckets = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->secrets = new EncryptedSecretStore(['v1' => self::KEY], 'v1');
        $this->entitlements = new EntitlementService(new TenantEntitlementRepository($this->pdo));
        // Name resolution without the network: s3.example.com is public,
        // the others are on the deployment's own network.
        $this->handler = new TenantStorageConfigApiHandler($this->pdo, $this->secrets, $this->entitlements, self::endpoints(), fn (S3Config $s3): MemoryStorage => $this->buckets[$s3->bucket] ??= new MemoryStorage());

        $stmt = $this->pdo->prepare('INSERT INTO tenants (name, slug, created_at) VALUES (:n, :s, NOW())');
        self::assertNotFalse($stmt);
        $stmt->execute([':n' => 'Acme', ':s' => 'acme']);
        $this->tenantId = (int) $this->pdo->lastInsertId();
        TenantContext::setTenantId($this->tenantId);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    private function entitle(): void
    {
        $this->entitlements->set($this->tenantId, EntitlementRegistry::STORAGE_CUSTOM_BACKEND, 'true', null);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function validBody(array $overrides = []): array
    {
        return array_merge([
            'driver'      => 's3',
            'endpoint'    => 'https://s3.example.com',
            'region'      => 'us-east-1',
            'bucket'      => 'acme-bucket',
            'access_key'  => 'AKIAEXAMPLE',
            'secret'      => 'super-secret-value',
            'path_style'  => true,
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function put(array $body): \Whity\Sdk\Http\Response
    {
        return $this->handler->put(new Request('PUT', '/api/storage-config', [], (string) json_encode($body)));
    }

    private function get(): \Whity\Sdk\Http\Response
    {
        return $this->handler->get(new Request('GET', '/api/storage-config', [], ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(\Whity\Sdk\Http\Response $res): array
    {
        $d = json_decode($res->getBody(), true);
        self::assertIsArray($d, $res->getBody());
        return $d;
    }

    public function testGetReturnsNullConfigAndNotEntitledByDefault(): void
    {
        $data = $this->decode($this->get())['data'];
        self::assertNull($data['config']);
        self::assertFalse($data['entitled']);
        self::assertContains('s3', $data['drivers']);
    }

    public function testPutRejectedWhenNotEntitled(): void
    {
        $res = $this->put($this->validBody());
        self::assertSame(403, $res->getStatusCode(), $res->getBody());
        // Nothing persisted.
        self::assertNull($this->decode($this->get())['data']['config']);
    }

    public function testPutSucceedsWhenEntitledAndEncryptsSecretNeverReturningIt(): void
    {
        $this->entitle();
        $res = $this->put($this->validBody());
        self::assertSame(200, $res->getStatusCode(), $res->getBody());

        $config = $this->decode($res)['data'];
        self::assertTrue($config['has_secret']);
        self::assertSame('acme-bucket', $config['bucket']);
        self::assertStringNotContainsString('super-secret-value', $res->getBody());
        self::assertArrayNotHasKey('secret', $config);
        self::assertArrayNotHasKey('secret_encrypted', $config);

        // Stored at rest as ciphertext that decrypts back to the plaintext.
        $stmt = $this->pdo->query('SELECT secret_encrypted FROM tenant_storage_config LIMIT 1');
        self::assertNotFalse($stmt);
        $ciphertext = (string) $stmt->fetchColumn();
        self::assertStringNotContainsString('super-secret-value', $ciphertext);
        self::assertSame('super-secret-value', $this->secrets->decrypt($ciphertext));

        // GET now reflects it + entitled.
        $data = $this->decode($this->get())['data'];
        self::assertNotNull($data['config']);
        self::assertTrue($data['entitled']);
    }

    public function testPutRejectsNonHttpsEndpoint(): void
    {
        $this->entitle();
        self::assertSame(422, $this->put($this->validBody(['endpoint' => 'http://insecure.example']))->getStatusCode());
    }

    /**
     * WHIT-1284 (#2240): the server itself talks to a workspace's endpoint,
     * so one on the deployment's own network is refused.
     */
    public function testPutRefusesAnEndpointThatIsNotOnThePublicInternet(): void
    {
        $this->entitle();
        foreach ([
            'https://minio.internal',
            'https://127.0.0.1',
            'https://169.254.169.254',
            'https://[::ffff:10.0.0.1]',
            'https://kubernetes.default.svc:443',
            'https://unresolvable.example',
            'https://AKIA:secret@s3.example.com',
        ] as $endpoint) {
            self::assertSame(422, $this->put($this->validBody(['endpoint' => $endpoint]))->getStatusCode(), $endpoint);
        }
        self::assertSame(200, $this->put($this->validBody())->getStatusCode());
    }

    public static function endpoints(): \Whity\Sdk\Http\Outbound\AddressPolicy
    {
        return \Whity\Sdk\Http\Outbound\AddressPolicy::publicOnly(static fn (string $host): array => match ($host) {
            's3.example.com', 's3.orbit.example' => ['93.184.215.14'],
            'minio.internal' => ['10.0.0.7'],
            'kubernetes.default.svc' => ['10.96.0.1'],
            default => [],
        });
    }

    public function testPutRequiresCoreFields(): void
    {
        $this->entitle();
        self::assertSame(422, $this->put($this->validBody(['region' => '']))->getStatusCode());
        self::assertSame(422, $this->put($this->validBody(['bucket' => '']))->getStatusCode());
        self::assertSame(422, $this->put($this->validBody(['access_key' => '']))->getStatusCode());
    }

    public function testPutRejectsUnknownDriver(): void
    {
        $this->entitle();
        self::assertSame(422, $this->put($this->validBody(['driver' => 'gcs']))->getStatusCode());
    }

    public function testFirstConfigRequiresSecret(): void
    {
        $this->entitle();
        $body = $this->validBody();
        unset($body['secret']);
        self::assertSame(422, $this->put($body)->getStatusCode());
    }

    public function testUpdateWithoutSecretKeepsStoredSecret(): void
    {
        $this->entitle();
        self::assertSame(200, $this->put($this->validBody())->getStatusCode());

        // Change the bucket, omit the secret → the stored secret must survive.
        $body = $this->validBody(['bucket' => 'acme-bucket-2']);
        unset($body['secret']);
        $res = $this->put($body);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        self::assertSame('acme-bucket-2', $this->decode($res)['data']['bucket']);

        $stmt = $this->pdo->query('SELECT secret_encrypted FROM tenant_storage_config LIMIT 1');
        self::assertNotFalse($stmt);
        self::assertSame('super-secret-value', $this->secrets->decrypt((string) $stmt->fetchColumn()));
    }

    public function testANewEndpointAsksForTheSecretAgain(): void
    {
        $this->entitle();
        self::assertSame(200, $this->put($this->validBody())->getStatusCode());

        foreach (['https://s3.example.com:8443', 'https://s3.orbit.example'] as $endpoint) {
            foreach ([null, '', ' '] as $empty) {
                $res = $this->put($this->validBody(['endpoint' => $endpoint, 'secret' => $empty]));
                self::assertSame(422, $res->getStatusCode(), $endpoint);
                self::assertSame('secret', $this->decode($res)['details']['field']);
            }
        }
        self::assertSame('https://s3.example.com', $this->decode($this->get())['data']['config']['endpoint']);

        $res = $this->put($this->validBody(['endpoint' => 'https://s3.orbit.example', 'secret' => 'the-new-one']));
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
    }

    public function testDeleteRemovesConfigThen404(): void
    {
        $this->entitle();
        $this->put($this->validBody());

        $del = $this->handler->delete(new Request('DELETE', '/api/storage-config', [], ''));
        self::assertSame(204, $del->getStatusCode());
        self::assertNull($this->decode($this->get())['data']['config']);

        $again = $this->handler->delete(new Request('DELETE', '/api/storage-config', [], ''));
        self::assertSame(404, $again->getStatusCode());
    }

    public function testTenantContextRequired(): void
    {
        TenantContext::reset();
        self::assertSame(400, $this->get()->getStatusCode());
    }

    public function testSettingsThatDoNotWorkAreNotSaved(): void
    {
        $this->entitle();
        self::assertSame(200, $this->put($this->validBody())->getStatusCode());

        foreach (['write', 'read', 'delete'] as $step) {
            $this->buckets['other'] = new MemoryStorage(refuses: $step);
            $res = $this->put($this->validBody(['bucket' => 'other']));

            self::assertSame(422, $res->getStatusCode(), $step);
            self::assertSame(['code' => 'storage_not_working', 'step' => $step], $this->decode($res)['details']);
            self::assertSame('acme-bucket', $this->decode($this->get())['data']['config']['bucket']);
            self::assertSame([], $this->decode($this->get())['data']['earlier']);
        }
        self::assertSame([], $this->buckets['acme-bucket']->files, 'the test file is gone');
    }

    public function testAStorageWithFilesIsKeptWhenAnotherIsSetAndOneBackInUseKeepsItsNumber(): void
    {
        $this->entitle();
        $first = $this->decode($this->put($this->validBody()))['data']['id'];
        $this->put($this->validBody(['bucket' => 'second']));

        $data = $this->decode($this->get())['data'];
        self::assertSame('second', $data['config']['bucket']);
        self::assertSame([$first], array_column($data['earlier'], 'id'));
        self::assertStringNotContainsString('secret_encrypted', $this->get()->getBody());

        self::assertSame($first, $this->decode($this->put($this->validBody()))['data']['id']);
        self::assertSame(['second'], array_column($this->decode($this->get())['data']['earlier'], 'bucket'));
    }

    public function testRemovingAnEarlierStorageSaysHowManyFilesFirst(): void
    {
        $this->entitle();
        $id = (int) $this->decode($this->put($this->validBody()))['data']['id'];
        foreach (['a', 'b', 'c'] as $name) {
            $this->buckets['acme-bucket']->put("tenants/{$this->tenantId}/documents/{$name}.pdf", $name);
        }
        // Another workspace's file in the same bucket, and one that was written anew elsewhere.
        $this->buckets['acme-bucket']->put('tenants/9' . $this->tenantId . '/documents/a.pdf', 'not ours');
        (new StoredFilePlaces($this->pdo))->written($this->tenantId, "tenants/{$this->tenantId}/documents/c.pdf", 0);
        self::assertSame(404, $this->forget($id)->getStatusCode(), 'the one in use is not an earlier one');

        self::assertSame(204, $this->handler->delete(new Request('DELETE', '/api/storage-config', [], ''))->getStatusCode());
        self::assertSame([$id], array_column($this->decode($this->get())['data']['earlier'], 'id'));

        $res = $this->forget($id);
        self::assertSame(409, $res->getStatusCode());
        self::assertSame(['code' => 'storage_holds_files', 'files' => 2, 'sure' => true], $this->decode($res)['details']);
        self::assertSame(409, $this->forget($id, '1')->getStatusCode(), 'another number is no yes');

        self::assertSame(204, $this->forget($id, '2')->getStatusCode());
        self::assertSame([], $this->decode($this->get())['data']['earlier']);
        self::assertCount(4, $this->buckets['acme-bucket']->files, 'the files stay in the storage');
    }

    public function testAnEarlierStorageThatDoesNotAnswerSaysHowManyItCanBe(): void
    {
        $this->entitle();
        $id = (int) $this->decode($this->put($this->validBody()))['data']['id'];
        (new StoredFilePlaces($this->pdo))->written($this->tenantId, "tenants/{$this->tenantId}/documents/a.pdf", $id);
        $this->pdo->exec("INSERT INTO stored_files (tenant_id, kind, storage_key, content_type, byte_size) VALUES ({$this->tenantId}, 'form_upload', 'tenants/{$this->tenantId}/old.pdf', 'application/pdf', 1)");
        $this->buckets['acme-bucket']->down = true;
        self::assertSame(204, $this->handler->delete(new Request('DELETE', '/api/storage-config', [], ''))->getStatusCode());

        self::assertSame(['code' => 'storage_holds_files', 'files' => 2, 'sure' => false], $this->decode($this->forget($id))['details']);
        self::assertSame(204, $this->forget($id, '2')->getStatusCode());
    }

    public function testAnotherWorkspacesEarlierStorageIsNotThere(): void
    {
        $this->entitle();
        $id = (int) $this->decode($this->put($this->validBody()))['data']['id'];
        $this->put($this->validBody(['bucket' => 'second']));
        $this->pdo->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Other', 'other', NOW())");
        TenantContext::reset();
        TenantContext::setTenantId((int) $this->pdo->lastInsertId());

        self::assertSame(404, $this->forget($id)->getStatusCode());
        self::assertSame([], $this->decode($this->get())['data']['earlier']);
    }

    private function forget(int $id, ?string $files = null): \Whity\Sdk\Http\Response
    {
        // As over HTTP: the query is not on the path.
        $_GET = $files === null ? [] : ['files' => $files];
        try {
            return $this->handler->forgetEarlier(new Request('DELETE', "/api/storage-config/earlier/{$id}", [], ''), ['id' => (string) $id]);
        } finally {
            $_GET = [];
        }
    }
}
