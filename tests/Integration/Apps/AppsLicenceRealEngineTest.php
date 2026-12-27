<?php

declare(strict_types=1);

namespace Tests\Integration\Apps;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AppsLicenceApiHandler;
use Whity\Auth\TokenValidator;
use Whity\Core\Apps\AppsLicence;
use Whity\Core\Apps\AppsLicenceFacts;
use Whity\Core\Plugin\Store\WhityStoreConnector;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Tenant\TenantContext;

/**
 * The Whity Apps licence on a core (whity-desktop ADR 0005, WHIT-1602): fetched from Whity ID,
 * cached, served, with the licence file of an air-gapped install. Real app_settings and a real
 * schema for the staff count; Whity ID is a fake.
 */
final class AppsLicenceRealEngineTest extends TestCase
{
    private const KEY = 'unit-test-encryption-key-please-ignore-0123456789';
    private const CLOUD = 'cloud-bearer-for-tests-0123456789abcdef';

    private \PDO $pdo;
    private GlobalSettingsRepository $globals;
    private EncryptedSecretStore $secrets;
    private int $now = 2_000_000_000;

    /** @var list<array{url: string, body: array<string, mixed>, headers: array<string, string>}> */
    private array $calls = [];

    /** @var array<mixed>|null what Whity ID answers next; null = unreachable */
    private ?array $answer = null;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->globals = new GlobalSettingsRepository($this->pdo);
        $this->secrets = new EncryptedSecretStore(['v1' => self::KEY], 'v1');
    }

    private function connector(bool $connected = true): WhityStoreConnector
    {
        if ($connected) {
            $this->globals->set(WhityStoreConnector::CONNECTION_KEY, (string) json_encode([
                'store_host' => 'store.whity.test',
                'issuer' => 'https://id.whity.test',
                'client_id' => 'wid_dyn_bakery',
                'resource' => 'https://store.whity.test/api/v1/plugin-store',
                'token_endpoint' => 'https://id.whity.test/oauth/token',
                'revocation_endpoint' => null,
                'account' => ['sub' => 's', 'name' => 'Rania', 'email' => 'rania@example-bakery.test'],
                'connected_at' => $this->now,
                'connected_by' => 1,
                'needs_reconnect' => false,
            ]));
            $this->globals->set(WhityStoreConnector::REFRESH_TOKEN_KEY, $this->secrets->encrypt('refresh'));
            $this->globals->set(WhityStoreConnector::ACCESS_TOKEN_KEY, $this->secrets->encrypt((string) json_encode([
                'token' => 'store-access', 'expires_at' => $this->now + 10 * 86400, 'client_id' => 'wid_dyn_bakery',
            ])));
        }

        return new WhityStoreConnector(
            $this->globals,
            $this->secrets,
            ['https://id.whity.test'],
            'https://bakery.example.test/admin/plugins/store/connect',
            'Whity (bakery)',
            static fn (): ?array => null,
            static fn (): ?array => null,
            static fn (): ?array => null,
            fn (): int => $this->now,
        );
    }

    private function licence(?string $cloudToken = null, bool $connected = true): AppsLicence
    {
        return new AppsLicence(
            $this->globals,
            $this->connector($connected),
            function (string $url, array $body, array $headers): ?array {
                $this->calls[] = ['url' => $url, 'body' => $body, 'headers' => $headers];

                return $this->answer;
            },
            static fn (?int $tenantId): int => $tenantId === null ? 30 : 4,
            static fn (?int $tenantId): array => $tenantId === null ? ['https://erp.example.com'] : ['https://app.whity.test'],
            $cloudToken,
            'https://id.whity.test',
            fn (): int => $this->now,
        );
    }

    /** @param array<string, mixed> $claims */
    private static function jws(array $claims): string
    {
        $b64 = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

        return $b64('{"alg":"EdDSA"}') . '.' . $b64((string) json_encode($claims)) . '.' . $b64('signature');
    }

    /** @param array<string, mixed> $extra */
    private function statement(array $extra = []): string
    {
        return self::jws($extra + [
            'product' => 'whity-apps', 'state' => 'licensed', 'band' => 25,
            'valid_until' => gmdate('c', $this->now + 30 * 86400), 'iat' => $this->now, 'exp' => $this->now + 86400,
        ]);
    }

    public function testAnInstallationFetchesWithItsStoreTokenAndServesTheCachedStatement(): void
    {
        $jws = $this->statement();
        $this->answer = ['licence' => $jws, 'state' => 'licensed'];
        $licence = $this->licence();

        $first = $licence->forWorkspace(3);

        self::assertSame($jws, $first['licence']);
        self::assertSame('whity_id', $first['source']);
        self::assertSame(['licensed', 25, 30, true], [$first['state'], $first['band'], $first['staff'], $first['over_band']]);
        self::assertSame('https://id.whity.test/apps/licence', $this->calls[0]['url']);
        self::assertSame(['hosts' => ['https://erp.example.com'], 'staff' => 30], $this->calls[0]['body']);
        self::assertSame('Bearer store-access', $this->calls[0]['headers']['Authorization']);

        // Another workspace on the same installation: the same licence, from the cache.
        $this->now += 600;
        self::assertSame($jws, $licence->forWorkspace(9)['licence']);
        self::assertCount(1, $this->calls);

        // After an hour it is fetched again.
        $this->now += 3600;
        $licence->forWorkspace(3);
        self::assertCount(2, $this->calls);
    }

    public function testWhenWhityIdCannotBeReachedTheLastGoodStatementIsServedAndRetriedEveryFiveMinutes(): void
    {
        $jws = $this->statement();
        $this->answer = ['licence' => $jws];
        $licence = $this->licence();
        $licence->forWorkspace(1);

        $this->answer = null;
        $this->now += 3700;
        $answer = $licence->forWorkspace(1);
        self::assertSame($jws, $answer['licence']);
        self::assertSame('unreachable', $answer['problem']);
        self::assertCount(2, $this->calls);

        $this->now += 60;
        self::assertSame('retrying', $licence->forWorkspace(1)['problem']);
        self::assertCount(2, $this->calls);

        $this->now += 300;
        $licence->forWorkspace(1);
        self::assertCount(3, $this->calls);
    }

    public function testNotConnectedToTheStoreGivesNoStatementAndSaysWhy(): void
    {
        $answer = $this->licence(null, false)->forWorkspace(1);

        self::assertNull($answer['licence']);
        self::assertSame('none', $answer['source']);
        self::assertSame('not_connected', $answer['problem']);
        self::assertSame([], $this->calls);
    }

    public function testARefusalOrSomethingThatIsNotALicenceIsNeverCached(): void
    {
        $this->answer = ['error' => 'invalid_token'];
        self::assertSame('invalid_token', $this->licence()->forWorkspace(1)['problem']);

        $this->answer = ['licence' => self::jws(['product' => 'something-else', 'exp' => $this->now + 60])];
        $this->now += 400;
        self::assertNull($this->licence()->forWorkspace(1)['licence']);
        self::assertNull($this->globals->get(AppsLicence::INSTALLATION_KEY));
    }

    public function testWhityCloudAsksPerWorkspaceWithTheCloudBearer(): void
    {
        $this->answer = ['licence' => $this->statement(['band' => 100])];
        $licence = $this->licence(self::CLOUD);

        $answer = $licence->forWorkspace(12);

        self::assertSame(['band' => 100, 'staff' => 4, 'over_band' => false], ['band' => $answer['band'], 'staff' => $answer['staff'], 'over_band' => $answer['over_band']]);
        self::assertSame(['workspace' => 12, 'hosts' => ['https://app.whity.test'], 'staff' => 4], $this->calls[0]['body']);
        self::assertSame('Bearer ' . self::CLOUD, $this->calls[0]['headers']['Authorization']);
        self::assertNotNull($this->globals->get(AppsLicence::TENANT_PREFIX . '12'));

        $licence->forWorkspace(13);
        self::assertCount(2, $this->calls, 'Each Cloud workspace has its own licence.');
    }

    public function testALicenceFileIsServedInsteadOfFetchingUntilItsExp(): void
    {
        $licence = $this->licence();
        $file = $this->statement(['exp' => $this->now + 200 * 86400, 'band' => 100]);

        $stored = $licence->storeFile($file);
        self::assertSame(100, $stored['band']);

        $answer = $licence->forWorkspace(1);
        self::assertSame('file', $answer['source']);
        self::assertSame($file, $answer['licence']);
        self::assertSame([], $this->calls);

        $this->now += 201 * 86400;
        $this->answer = null;
        self::assertSame('none', $licence->forWorkspace(1)['source']);
    }

    /** One file serves every workspace, so a workspace's own administrator can't change it. */
    public function testOnlyTheOperatorKeepsOrRemovesTheLicenceFile(): void
    {
        $licence = $this->licence();
        $kept = $this->statement(['exp' => $this->now + 200 * 86400]);
        $licence->storeFile($kept);
        $handler = new AppsLicenceApiHandler($this->createStub(TokenValidator::class), $licence);
        $other = $this->statement(['exp' => $this->now + 300 * 86400]);
        $upload = static fn (): Response => $handler->uploadFile(new Request('POST', '/api/apps/licence-file', [], (string) json_encode(['licence' => $other])));
        $remove = static fn (): Response => $handler->removeFile(new Request('DELETE', '/api/apps/licence-file'));

        TenantContext::reset();
        try {
            TenantContext::setTenantId(5);
            self::assertSame(403, $upload()->getStatusCode());
            self::assertSame(403, $remove()->getStatusCode());
            self::assertSame($kept, $this->globals->get(AppsLicence::FILE_KEY));

            TenantContext::reset();
            TenantContext::setTenantId(0);
            self::assertSame(200, $upload()->getStatusCode());
            self::assertSame($other, $this->globals->get(AppsLicence::FILE_KEY));
            self::assertSame(204, $remove()->getStatusCode());
            self::assertNull($this->globals->get(AppsLicence::FILE_KEY));
        } finally {
            TenantContext::reset();
        }
    }

    public function testAnExpiredOrForeignFileIsRefused(): void
    {
        $licence = $this->licence();

        $this->expectException(\InvalidArgumentException::class);
        $licence->storeFile($this->statement(['exp' => $this->now - 1]));
    }

    public function testStaffAreMembersNotCustomersCountedOncePerPerson(): void
    {
        $before = (new AppsLicenceFacts($this->pdo, []))->staff(null);
        $this->pdo->exec("DELETE FROM tenants WHERE branding_host IS NOT NULL");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug, branding_host) VALUES (51, 'Bakery', 'bakery-51', 'erp.example-bakery.com'), (52, 'Cafe', 'cafe-52', NULL)");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'staff', '', NULL, CURRENT_TIMESTAMP)");
        foreach ([101 => 'local', 102 => 'local', 103 => 'local', 104 => 'service'] as $id => $method) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, auth_method, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                VALUES ({$id}, 'P{$id}', 'x', '{$method}', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        // 101 is staff in both workspaces; 102 in one; 103 is a customer; 104 is a service account.
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES
            (101, 51, 901, 'active', 'member', CURRENT_TIMESTAMP), (101, 52, 901, 'active', 'member', CURRENT_TIMESTAMP),
            (102, 51, 901, 'active', 'member', CURRENT_TIMESTAMP), (103, 51, 901, 'active', 'customer', CURRENT_TIMESTAMP),
            (104, 51, 901, 'active', 'member', CURRENT_TIMESTAMP)");

        $facts = new AppsLicenceFacts($this->pdo, ['https://bakery.example.test/some/path', 'http://erp.example.com', '']);

        self::assertSame($before + 2, $facts->staff(null));
        self::assertSame(2, $facts->staff(51));
        self::assertSame(1, $facts->staff(52));
        self::assertSame(['https://bakery.example.test', 'https://erp.example-bakery.com'], $facts->hosts(null));
        self::assertSame(['https://bakery.example.test'], $facts->hosts(52));
    }
}
