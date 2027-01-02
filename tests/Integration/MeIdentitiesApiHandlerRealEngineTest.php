<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\MeIdentitiesApiHandler;
use Whity\Auth\TokenValidator;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Request;

/**
 * Real-engine tests for {@see MeIdentitiesApiHandler} (WC-f3b17bd2): the caller
 * lists / unlinks their own SSO identities, scoped to their profile, with the
 * last-sign-in-method lockout guard. TokenValidator is mocked to supply claims.
 */
final class MeIdentitiesApiHandlerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private ExternalIdentityRepository $identities;
    private int $profileId;
    private int $otherProfileId;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->identities = new ExternalIdentityRepository($this->pdo);
        $this->profileId = $this->seedProfile('with-pw', password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]));
        $this->otherProfileId = $this->seedProfile('other', password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]));
    }

    /**
     * A profile with (or without) a local credential.
     *
     * `auth_method` is stated, not left to migration 104's 'local' DEFAULT
     * (#917). A fixture that inserts an empty `password_hash` and says nothing
     * else claims to hold a local credential it does not have, and the handler
     * under test now reads the held fact rather than testing the hash for
     * emptiness — so the fixture would quietly disable the very lockout guard
     * these tests exist to pin. Production has the same obligation:
     * FederatedIdentityLinker names 'idp' on its passwordless insert for exactly
     * this reason.
     */
    private function seedProfile(string $name, string $passwordHash): int
    {
        $stmt = $this->pdo->prepare("INSERT INTO profiles
            (display_name, password_hash, auth_method, two_factor_enabled, two_factor_secret,
             two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES (:dn, :ph, :am, false, NULL, 0, 0, NOW(), NOW())");
        if ($stmt === false) {
            self::fail('prepare failed');
        }
        $stmt->execute([
            ':dn' => $name,
            ':ph' => $passwordHash,
            ':am' => $passwordHash === '' ? AuthMethod::IDP : AuthMethod::LOCAL,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function handlerFor(?int $profileId): MeIdentitiesApiHandler
    {
        $tv = $this->createMock(TokenValidator::class);
        $tv->method('validateAccessToken')->willReturn($profileId === null ? null : ['profile_id' => $profileId]);
        return new MeIdentitiesApiHandler($tv, $this->identities, $this->pdo);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(\Whity\Sdk\Http\Response $res): array
    {
        $d = json_decode($res->getBody(), true);
        return is_array($d) ? $d : [];
    }

    public function testListReturnsOnlyCallersIdentitiesWithoutSubject(): void
    {
        $this->identities->link($this->profileId, 'google', 'iss-g', 'sub-g', 'a@b.com');
        $this->identities->link($this->profileId, 'microsoft', 'iss-m', 'sub-m', 'a@corp.com');
        $this->identities->link($this->otherProfileId, 'google', 'iss-g', 'sub-other', 'x@y.com');

        $res = $this->handlerFor($this->profileId)->list(new Request('GET', '/api/me/identities', [], ''));
        self::assertSame(200, $res->getStatusCode());
        $data = $this->decode($res)['data'];
        self::assertCount(2, $data);
        self::assertArrayHasKey('provider_key', $data[0]);
        self::assertArrayNotHasKey('subject', $data[0], 'the opaque subject is not exposed');
    }

    public function testListSaysWhichLinksCameThroughAWorkspacesOwnProvider(): void
    {
        $this->identities->link($this->profileId, 'google', 'iss-g', 'sub-ws', 'a@b.com', 42);
        $this->identities->link($this->profileId, 'google', 'iss-g', 'sub-server', 'a@b.com');

        $data = $this->decode($this->handlerFor($this->profileId)->list(new Request('GET', '/api/me/identities', [], '')))['data'];
        $from = array_column($data, 'from_workspace');
        sort($from);
        self::assertSame([false, true], $from);
    }

    public function testUnauthenticatedIs401(): void
    {
        $res = $this->handlerFor(null)->list(new Request('GET', '/api/me/identities', [], ''));
        self::assertSame(401, $res->getStatusCode());
    }

    public function testUnlinkRemovesOwnIdentity(): void
    {
        $id = $this->identities->link($this->profileId, 'google', 'iss-g', 'sub-g', 'a@b.com');
        $this->identities->link($this->profileId, 'microsoft', 'iss-m', 'sub-m', 'a@corp.com');

        $res = $this->handlerFor($this->profileId)->unlink(
            new Request('DELETE', '/api/me/identities/' . $id, [], ''),
            ['id' => (string) $id]
        );
        self::assertSame(204, $res->getStatusCode());
        self::assertNull($this->identities->findByIssuerSubject('iss-g', 'sub-g'));
    }

    /**
     * WHIT-357: an unlink is on the audit trail with the provider, and nothing
     * that identifies the account at the provider (subject, issuer, email).
     */
    public function testUnlinkIsAuditedWithoutTheAccountDetails(): void
    {
        $id = $this->identities->link($this->profileId, 'google', 'iss-g', 'sub-secret-g', 'private@b.com');
        $tv = $this->createMock(TokenValidator::class);
        $tv->method('validateAccessToken')->willReturn(['profile_id' => $this->profileId]);
        $handler = new MeIdentitiesApiHandler($tv, $this->identities, $this->pdo, null, new \Whity\Core\Audit\AuditLogger($this->pdo));

        $res = $handler->unlink(new Request('DELETE', '/api/me/identities/' . $id, [], ''), ['id' => (string) $id]);
        self::assertSame(204, $res->getStatusCode());

        $stmt = $this->pdo->query("SELECT * FROM audit_log WHERE action = 'auth.identity.unlinked'");
        self::assertNotFalse($stmt);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame($this->profileId, (int) $row['actor_user_id']);
        self::assertSame('external_identity', $row['target_type']);
        self::assertSame($id, (int) $row['target_id']);
        self::assertSame(['provider_key' => 'google'], json_decode((string) $row['metadata'], true));
        $all = json_encode($row);
        self::assertIsString($all);
        foreach (['sub-secret-g', 'iss-g', 'private@b.com'] as $secret) {
            self::assertStringNotContainsString($secret, $all);
        }

        // A refused unlink writes nothing.
        $handler->unlink(new Request('DELETE', '/api/me/identities/999', [], ''), ['id' => '999']);
        $count = $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.identity.unlinked'");
        self::assertNotFalse($count);
        self::assertSame(1, (int) $count->fetchColumn());
    }

    public function testCannotUnlinkAnotherProfilesIdentity(): void
    {
        $foreignId = $this->identities->link($this->otherProfileId, 'google', 'iss-g', 'sub-other', 'x@y.com');

        $res = $this->handlerFor($this->profileId)->unlink(
            new Request('DELETE', '/api/me/identities/' . $foreignId, [], ''),
            ['id' => (string) $foreignId]
        );
        self::assertSame(404, $res->getStatusCode());
        self::assertNotNull($this->identities->findByIssuerSubject('iss-g', 'sub-other'), 'the foreign link survives');
    }

    /**
     * WHIT-1350: with password sign-in off, a password is no way in, so the
     * last link to the server's own provider stays, even on a password account.
     */
    public function testWithPasswordSignInOffTheLastServerProviderLinkStays(): void
    {
        $settings = new \Whity\Core\Settings\SettingsService(
            new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo),
            new \Whity\Core\Settings\TenantSettingsRepository($this->pdo),
        );
        $settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::PASSWORD_SIGN_IN, 'false');
        $tv = $this->createMock(TokenValidator::class);
        $tv->method('validateAccessToken')->willReturn(['profile_id' => $this->profileId]);
        $handler = new MeIdentitiesApiHandler($tv, $this->identities, $this->pdo, $settings);

        $workspaceLink = $this->identities->link($this->profileId, 'google', 'iss-g', 'sub-ws', 'a@b.com', 42);
        $serverLink = $this->identities->link($this->profileId, 'whity_id', 'iss-w', 'sub-w', 'a@b.com');

        $refused = $handler->unlink(new Request('DELETE', '/api/me/identities/' . $serverLink, [], ''), ['id' => (string) $serverLink]);
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame('sign_in_last_link', json_decode($refused->getBody(), true)['details']['code']);
        self::assertNotNull($this->identities->findGlobalByIssuerSubject('iss-w', 'sub-w'));

        // A workspace's own provider link is not the way in to the server: it may go.
        $removed = $handler->unlink(new Request('DELETE', '/api/me/identities/' . $workspaceLink, [], ''), ['id' => (string) $workspaceLink]);
        self::assertSame(204, $removed->getStatusCode());
    }

    /**
     * WHIT-2344: two services are linked. Removing one leaves the other, but a
     * link whose service the operator switched off is no way in.
     */
    public function testOfTwoLinkedServicesTheOneThatStillOpensStays(): void
    {
        $providers = new \Whity\Core\Identity\IdentityProviderRepository($this->pdo);
        $add = static fn (string $key): int => $providers->insert(0, [
            'provider_key' => $key, 'display_name' => $key, 'client_id' => 'c', 'client_secret_encrypted' => null,
            'issuer' => 'https://' . str_replace('_', '-', $key) . '.example.test', 'discovery_url' => null, 'scopes' => 'openid', 'enabled' => true,
        ]);
        $add('google');
        $orbit = $add('whity_id');
        $ssoOnly = $this->seedProfile('two-services', '');
        $google = $this->identities->link($ssoOnly, 'google', 'iss-g', 'sub-g', 's@example.test');
        $second = $this->identities->link($ssoOnly, 'whity_id', 'iss-o', 'sub-o', 's@example.test');
        $unlink = fn (int $id): int => $this->handlerFor($ssoOnly)->unlink(new Request('DELETE', '/api/me/identities/' . $id, [], ''), ['id' => (string) $id])->getStatusCode();

        $providers->update($orbit, 0, ['enabled' => false]);
        self::assertSame(409, $unlink($google), 'the other service is switched off');
        self::assertCount(2, $this->identities->findByProfileId($ssoOnly));

        $providers->update($orbit, 0, ['enabled' => true]);
        self::assertSame(204, $unlink($google));
        self::assertSame([$second], array_map(static fn (array $r): int => (int) $r['id'], array_values($this->identities->findByProfileId($ssoOnly))));
        self::assertSame(409, $unlink($second), 'the last one');
    }

    public function testCannotUnlinkLastIdentityOfPasswordlessAccount(): void
    {
        // Passwordless (SSO-provisioned) profile with a single linked identity.
        $ssoOnly = $this->seedProfile('sso-only', '');
        $id = $this->identities->link($ssoOnly, 'google', 'iss-g', 'sub-sso', 's@sso.com');

        $res = $this->handlerFor($ssoOnly)->unlink(
            new Request('DELETE', '/api/me/identities/' . $id, [], ''),
            ['id' => (string) $id]
        );
        self::assertSame(409, $res->getStatusCode());
        self::assertNotNull($this->identities->findByIssuerSubject('iss-g', 'sub-sso'), 'the only sign-in method is preserved');
    }

    public function testPasswordlessAccountCanUnlinkWhenAnotherIdentityRemains(): void
    {
        $ssoOnly = $this->seedProfile('sso-multi', '');
        $id = $this->identities->link($ssoOnly, 'google', 'iss-g', 'sub-a', 's@sso.com');
        $this->identities->link($ssoOnly, 'microsoft', 'iss-m', 'sub-b', 's@corp.com');

        $res = $this->handlerFor($ssoOnly)->unlink(
            new Request('DELETE', '/api/me/identities/' . $id, [], ''),
            ['id' => (string) $id]
        );
        self::assertSame(204, $res->getStatusCode(), $res->getBody());
    }
    /**
     * The lockout guard reads the HELD fact, and unlinking keeps it true.
     *
     * An account with a local password may drop its last identity — it still has
     * a way in — and afterwards the platform must no longer describe it as
     * IdP-backed, or an administrator setting its password would be refused for
     * a provider that is no longer attached (#917).
     */
    public function testUnlinkingTheLastIdentityOfAPasswordAccountUpdatesTheHeldFact(): void
    {
        $id = $this->identities->link($this->profileId, 'google', 'iss-g', 'sub-held', 'a@b.com');
        self::assertSame(AuthMethod::BOTH, $this->authMethodOf($this->profileId));

        $res = $this->handlerFor($this->profileId)->unlink(
            new Request('DELETE', '/api/me/identities/' . $id, [], ''),
            ['id' => (string) $id]
        );

        self::assertSame(204, $res->getStatusCode(), $res->getBody());
        self::assertSame(
            AuthMethod::LOCAL,
            $this->authMethodOf($this->profileId),
            'with the last link gone, no external authority governs this account'
        );
    }

    /** The refusal message points at the administrator, not at a path the user has. */
    public function testTheLockoutRefusalDoesNotTellAPasswordlessUserToSetOneThemselves(): void
    {
        $ssoOnly = $this->seedProfile('sso-message', '');
        $id = $this->identities->link($ssoOnly, 'google', 'iss-g', 'sub-message', 's@sso.com');

        $res = $this->handlerFor($ssoOnly)->unlink(
            new Request('DELETE', '/api/me/identities/' . $id, [], ''),
            ['id' => (string) $id]
        );

        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('administrator', $res->getBody());
    }

    private function authMethodOf(int $profileId): string
    {
        $stmt = $this->pdo->prepare('SELECT auth_method FROM profiles WHERE id = :id');
        if ($stmt === false) {
            self::fail('prepare failed');
        }
        $stmt->execute([':id' => $profileId]);

        return (string) $stmt->fetchColumn();
    }
}
