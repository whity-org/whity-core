<?php

declare(strict_types=1);

namespace Tests\Integration;

use Database\Migrations\AddProfileNameFrom;
use PDO;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InvitationAcceptHandler;
use Whity\Api\MyNameApiHandler;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\TokenValidator;
use Whity\Auth\TwoFactorPolicyResolver;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\ChosenName;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Database\Database;

/**
 * An invited person says what they are called, and is in after choosing a
 * password (WHIT-1980).
 *
 * The session is the sharp part. It is only ever given for the account this very
 * link has just made, from a link that was emailed: anybody whose account was
 * there before signs in as always, with their own password and second step.
 */
final class InvitedNameAndEntryRealEngineTest extends TestCase
{
    private const WORKSPACE = 1;
    private const OTHER = 2;
    private const PASSWORD = 'a long and unusual passphrase 42';

    private PDO $pdo;
    private InvitationService $service;
    private InvitationAcceptHandler $accept;
    private int $memberRole;
    private string|false $hadPassword = false;

    protected function setUp(): void
    {
        // Setting up the database prints a made-up password without it, and a test in its own process may print nothing.
        $this->hadPassword = getenv('INITIAL_SYSTEM_ADMIN_PASSWORD');
        // Always the same one: the test database is cached per password, so a new one each time built it afresh for every
        // test here, and every other worker waited (WHIT-2263).
        putenv('INITIAL_SYSTEM_ADMIN_PASSWORD=not-a-secret-only-for-this-test');
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'workspace-one', 'workspace-one')");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'workspace-two', 'workspace-two')");
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->memberRole = (int) $this->value("SELECT id FROM roles WHERE name = 'user' ORDER BY id LIMIT 1");

        $db = Database::withFactory(fn (): PDO => $this->pdo, 86400, 86400);
        $db->forceConnect();
        $audit = new AuditLogger($this->pdo, new NullLogger());
        $auth = new AuthHandler(
            $this->pdo,
            new JwtParser('test-secret-key-padded-for-hs256-min-32-byte-key'),
            null,
            null,
            null,
            new NullLogger(),
            $audit,
            null,
            new TwoFactorPolicyResolver($db, new NullLogger())
        );
        $this->service = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo));
        $this->accept = new InvitationAcceptHandler($this->service, new DatabaseSharedStore($this->pdo), $audit);
        $this->accept->useEntry($auth->completeInvitationEntry(...));
    }

    protected function tearDown(): void
    {
        putenv('INITIAL_SYSTEM_ADMIN_PASSWORD' . ($this->hadPassword === false ? '' : '=' . $this->hadPassword));
    }

    // ── the name ─────────────────────────────────────────────────────────────

    public function testTheNameTypedOnThePageIsTheirNameAndNobodyAsksAgain(): void
    {
        $token = $this->invite('sara.h@example.test', 'Mrs Haddad');
        self::assertSame('Mrs Haddad', $this->data($this->preview($token))['suggested_name']);

        $this->data($this->accept($token, ['name' => "  سارة \n حداد "]));

        $id = $this->profileOf('sara.h@example.test');
        self::assertSame('سارة حداد', $this->nameOf($id));
        self::assertNull((new ChosenName($this->pdo))->question($id));
    }

    public function testWithoutAWordOfTheirOwnTheInvitersNameIsUsedAndConfirmed(): void
    {
        $this->data($this->accept($this->invite('sara.h@example.test', 'Sara Haddad')));

        $id = $this->profileOf('sara.h@example.test');
        self::assertSame('Sara Haddad', $this->nameOf($id));
        self::assertSame(['kind' => 'confirm', 'name' => 'Sara Haddad'], (new ChosenName($this->pdo))->question($id));
    }

    public function testNobodyNamedThemSoTheyAreAsked(): void
    {
        $token = $this->invite('sara.h@example.test');
        self::assertNull($this->data($this->preview($token))['suggested_name']);
        $this->data($this->accept($token));

        self::assertSame(['kind' => 'ask', 'name' => ''], (new ChosenName($this->pdo))->question($this->profileOf('sara.h@example.test')));
    }

    public function testAnUnusableNameIsRefusedAndTheLinkStillWorks(): void
    {
        $token = $this->invite('sara.h@example.test');
        foreach ([str_repeat('a', 300), "\u{202E}\u{200B}", ['x']] as $bad) {
            self::assertSame(422, $this->accept($token, ['name' => $bad])->getStatusCode());
        }
        self::assertSame(200, $this->accept($token, ['name' => 'Sara'])->getStatusCode());
    }

    public function testAnAccountThatWasThereKeepsItsName(): void
    {
        $id = $this->person('omar@example.test', 'Omar');
        $this->data($this->accept($this->invite('omar@example.test', 'Mr Omar'), ['name' => 'Somebody else', 'password' => null]));

        self::assertSame('Omar', $this->nameOf($id));
    }

    public function testSomebodyAlreadyInIsAskedOnceAndMaySkip(): void
    {
        $names = new ChosenName($this->pdo);
        $unnamed = $this->person('noor.k@example.test', 'noor.k');
        $named = $this->person('omar@example.test', 'Omar');
        self::assertNull($names->question($named));
        self::assertSame(['kind' => 'ask', 'name' => ''], $names->question($unnamed));

        $me = $this->names($unnamed);
        self::assertSame(200, $me->update(new Request('PUT', '/api/me/name', [], '{"skip":true}'))->getStatusCode());
        self::assertNull($names->question($unnamed));
        self::assertSame('noor.k', $this->nameOf($unnamed));

        $changed = $me->update(new Request('PUT', '/api/me/name', [], (string) json_encode(['name' => 'نور'])));
        self::assertSame(200, $changed->getStatusCode(), $changed->getBody());
        self::assertSame('نور', $this->nameOf($unnamed));
        self::assertSame('Omar', $this->nameOf($named), 'only ever their own');
    }

    public function testWhoeverHadARealNameBeforeTheColumnIsNeverAsked(): void
    {
        require_once __DIR__ . '/../../database/migrations/496_add_profile_name_from.php';
        $db = Database::withFactory(fn (): PDO => $this->pdo, 86400, 86400);
        $db->forceConnect();
        AddProfileNameFrom::down($db);
        $names = [
            'real@example.test' => 'Sara Haddad',
            'sara_b@example.test' => 'sara_b',
            'whole@example.test' => 'whole@example.test',
            // One sign apart is another name: an underscore is not a wildcard here.
            'saraxc@example.test' => 'sara_c',
            'blank@example.test' => ' ',
        ];
        foreach ($names as $email => $name) {
            (new ProfileProvisioner($this->pdo))->findOrCreate($email, 'hash', 'x');
            $this->pdo->prepare('UPDATE profiles SET display_name = ? WHERE id = ?')->execute([$name, $this->profileOf($email)]);
        }

        AddProfileNameFrom::up($db);
        AddProfileNameFrom::up($db);

        $asked = [];
        foreach (array_keys($names) as $email) {
            $id = $this->profileOf($email);
            $from = $this->value('SELECT name_from FROM profiles WHERE id = ' . $id) ?: null;
            self::assertSame($from === null, (new ChosenName($this->pdo))->question($id) !== null, $email);
            $asked[$email] = $from;
        }
        self::assertSame([
            'real@example.test' => 'person',
            'sara_b@example.test' => null,
            'whole@example.test' => null,
            'saraxc@example.test' => 'person',
            'blank@example.test' => null,
        ], $asked);

        $this->expectException(\PDOException::class);
        $this->pdo->exec("UPDATE profiles SET name_from = 'somebody'");
    }

    public function testOnlyThePersonThemselfChangesIt(): void
    {
        $id = $this->person('omar@example.test', 'Omar');
        $body = new Request('PUT', '/api/me/name', [], '{"name":"Changed"}');

        self::assertSame(401, $this->names(null)->update($body)->getStatusCode());
        // A session a workspace's own sign-in provider opened does not hold the account (#2249).
        self::assertSame(403, $this->names($id, self::WORKSPACE)->update($body)->getStatusCode());
        foreach (['{}', '{"name":"  "}', '{"name":5}', '{"skip":"yes"}'] as $bad) {
            self::assertSame(422, $this->names($id)->update(new Request('PUT', '/api/me/name', [], $bad))->getStatusCode(), $bad);
        }
        self::assertSame('Omar', $this->nameOf($id));
    }

    // ── straight in ──────────────────────────────────────────────────────────

    public function testANewPersonIsInAfterChoosingAPassword(): void
    {
        $token = $this->invite('sara.h@example.test');
        $answer = $this->data($this->accept($token, ['name' => 'Sara']));

        self::assertTrue($answer['signed_in']);
        $id = $this->profileOf('sara.h@example.test');
        self::assertSame(1, $this->sessionsOf($id));
        self::assertSame((string) self::WORKSPACE, $this->value('SELECT tenant_id FROM sessions WHERE profile_id = ' . $id));
        self::assertSame('link', $this->value("SELECT shown_by FROM profile_emails WHERE profile_id = {$id}"));

        // The link died at that moment.
        $again = $this->accept($token, ['name' => 'Sara']);
        self::assertSame(400, $again->getStatusCode());
        self::assertSame('invitation_used', json_decode($again->getBody(), true)['details']['code']);
        self::assertSame(1, $this->sessionsOf($id));
    }

    /**
     * Omar is signed in on the browser where Sara opens her link. Both cookies
     * that carry a session are replaced by hers, and nothing is renewed for him.
     */
    #[RunInSeparateProcess]
    public function testOnABrowserWhereSomebodyIsSignedInOnlyTheNewPersonIsAfterwards(): void
    {
        require __DIR__ . '/../Support/CapturedCookies.php';
        $omar = $this->person('omar@example.test', 'Omar', self::WORKSPACE);
        $jwt = new JwtParser('test-secret-key-padded-for-hs256-min-32-byte-key');
        $claims = ['profile_id' => $omar, 'active_tenant_id' => self::WORKSPACE, 'email' => 'omar@example.test', 'role' => 'user', 'token_epoch' => 0];
        $_COOKIE = ['access_token' => $jwt->create($claims, 900, 'access'), 'refresh_token' => $jwt->create($claims, 604800, 'refresh')];

        $answer = $this->data($this->accept($this->invite('sara.h@example.test'), ['name' => 'Sara']));

        self::assertTrue($answer['signed_in']);
        $sara = $this->profileOf('sara.h@example.test');
        $cookies = \Tests\Support\CapturedCookies::all();
        foreach (['access_token', 'refresh_token'] as $cookie) {
            self::assertCount(1, $cookies[$cookie] ?? [], $cookie);
            self::assertSame($sara, (int) ($jwt->parse($cookies[$cookie][0])['profile_id'] ?? 0), $cookie);
        }
        self::assertSame([1, 0], [$this->sessionsOf($sara), $this->sessionsOf($omar)]);
    }

    public function testAnAccountThatWasThereSignsInAsAlways(): void
    {
        $id = $this->person('omar@example.test', 'Omar');
        $answer = $this->data($this->accept($this->invite('omar@example.test'), ['password' => self::PASSWORD]));

        self::assertFalse($answer['signed_in']);
        self::assertSame(0, $this->sessionsOf($id));
    }

    /** WHIT-1910: another workspace's administrator typed this account; the person takes it over, and signs in. */
    public function testATypedAccountTheyTakeOverIsNotEnteredDirectly(): void
    {
        $id = (new ProfileProvisioner($this->pdo))->findOrCreate('lina@example.test', password_hash('typed by somebody', PASSWORD_BCRYPT, ['cost' => 4]), null, self::OTHER);
        $answer = $this->data($this->accept($this->invite('lina@example.test'), ['name' => 'Lina']));

        self::assertFalse($answer['signed_in']);
        self::assertSame(0, $this->sessionsOf($id));
        self::assertSame('Lina', $this->nameOf($id));
        self::assertSame('link', $this->value("SELECT shown_by FROM profile_emails WHERE profile_id = {$id}"));
    }

    public function testTheNameTheyGoByElsewhereComesBeforeThisInvitersWord(): void
    {
        $provisioner = new ProfileProvisioner($this->pdo);
        $provisioner->findOrCreate('lina@example.test', password_hash('typed by somebody', PASSWORD_BCRYPT, ['cost' => 4]), 'Lina Haddad', self::OTHER);
        $provisioner->findOrCreate('rami@example.test', password_hash('typed by somebody', PASSWORD_BCRYPT, ['cost' => 4]), null, self::OTHER);
        $this->person('omar@example.test', 'Omar');

        $offered = fn (string $email, string $word): ?string => $this->data($this->preview($this->invite($email, $word)))['suggested_name'];
        self::assertSame('Lina Haddad', $offered('lina@example.test', 'Mrs H'));
        self::assertSame('Mr R', $offered('rami@example.test', 'Mr R'));
        self::assertNull($offered('omar@example.test', 'Mr O'), 'nobody is asked for a name, so none is offered');
    }

    /** What the page may say about the account and about who is signed in here. */
    public function testThePageKnowsTheAccountAndWhetherTheReaderIsTheInvitee(): void
    {
        $omar = $this->person('omar@example.test', 'Omar');
        $other = $this->person('other@example.test', 'Other');
        (new ProfileProvisioner($this->pdo))->findOrCreate('lina@example.test', password_hash('typed by somebody', PASSWORD_BCRYPT, ['cost' => 4]), 'Lina', self::OTHER);
        $signedIn = null;
        $this->accept->useReader(static function () use (&$signedIn): ?int {
            return $signedIn;
        });

        $token = $this->invite('omar@example.test');
        $seen = [];
        foreach ([null, $other, $omar] as $signedIn) {
            $data = $this->data($this->preview($token));
            $seen[] = [$data['reader'], $data['tenant_id']];
        }
        self::assertSame([[null, null], ['other', null], ['invitee', self::WORKSPACE]], $seen, 'only the invitee learns which workspace to open');

        // Lina's administrator typed her address, so it isn't shown to be hers yet.
        $signedIn = $this->profileOf('lina@example.test');
        foreach ([self::WORKSPACE, self::OTHER] as $workspace) {
            $data = $this->data($this->preview($this->service->invite($workspace, 'lina@example.test', $this->memberRole)['token']));
            self::assertSame([null, null], [$data['reader'], $data['tenant_id']]);
        }

        $signedIn = null;
        $handed = $this->invite('omar@example.test');
        $this->service->markLinkShown(self::WORKSPACE, $handed);
        self::assertFalse($this->data($this->preview($handed))['existing_account'], 'whoever was handed the link is not told of the account');
        foreach ([$this->preview($handed), $this->preview('no such link')] as $answer) {
            self::assertSame('private, no-store', $answer->getHeaders()['cache-control'] ?? null);
        }

        $account = fn (string $email): array => array_intersect_key($this->data($this->preview($this->invite($email))), ['requires_password' => 1, 'existing_account' => 1]);
        self::assertSame(['requires_password' => true, 'existing_account' => false], $account('new@example.test'));
        self::assertSame(['requires_password' => true, 'existing_account' => true], $account('lina@example.test'));
        self::assertSame(['requires_password' => false, 'existing_account' => true], $account('omar@example.test'));
    }

    public function testATypedPasswordThatIsNotUsedIsNeverPassedOverInSilence(): void
    {
        $this->person('omar@example.test', 'Omar');
        $provider = $this->person('provider@example.test', 'Provider');
        $this->pdo->exec("UPDATE profiles SET password_hash = '' WHERE id = {$provider}");

        self::assertTrue($this->data($this->accept($this->invite('omar@example.test')))['password_kept']);
        self::assertArrayNotHasKey('password_kept', $this->data($this->accept($this->invite('provider@example.test'))), 'it has none to sign in with');
        self::assertArrayNotHasKey('password_kept', $this->data($this->accept($this->invite('new@example.test'))));
        $this->person('again@example.test', 'Again');
        self::assertArrayNotHasKey('password_kept', $this->data($this->accept($this->invite('again@example.test'), ['password' => null])));
    }

    /** The inviter has the link in their hands, so opening it says nothing about who holds the address. */
    public function testALinkHandedToTheInviterLeadsToTheSignInPage(): void
    {
        $token = $this->invite('sara.h@example.test');
        $this->service->markLinkShown(self::WORKSPACE, $token);
        $answer = $this->data($this->accept($token, ['name' => 'Sara']));

        self::assertFalse($answer['signed_in']);
        self::assertSame(0, $this->sessionsOf($this->profileOf('sara.h@example.test')));
        self::assertSame('', $this->value("SELECT COALESCE(shown_by, '') FROM profile_emails WHERE email = 'sara.h@example.test'"));
    }

    public function testTheWorkspacesSecondStepComesFirst(): void
    {
        $this->pdo->exec("INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days, created_at, updated_at) VALUES (1, 'tenant', NULL, 0, NOW(), NOW())");
        $answer = $this->data($this->accept($this->invite('sara.h@example.test'), ['name' => 'Sara']));

        self::assertFalse($answer['signed_in']);
        self::assertIsString($answer['enrollment_token']);
        self::assertSame(0, $this->sessionsOf($this->profileOf('sara.h@example.test')));
    }

    /** A refusal, or a failure, after the invitation is accepted never undoes it. */
    public function testWithoutASessionTheInvitationIsStillAccepted(): void
    {
        $this->accept->useEntry(static fn (): Response => throw new \RuntimeException('no session today'));
        $answer = $this->data($this->accept($this->invite('sara.h@example.test')));

        self::assertSame('joined', $answer['status']);
        self::assertFalse($answer['signed_in']);
    }

    public function testNoWrongKindOfAccountIsEverEntered(): void
    {
        $auth = new AuthHandler($this->pdo, new JwtParser('test-secret-key-padded-for-hs256-min-32-byte-key'), null, null, null, new NullLogger());
        $request = new Request('POST', '/api/invitations/accept', [], '{}');
        $locked = $this->person('locked@example.test', 'Locked', self::WORKSPACE);
        $this->pdo->exec("UPDATE profiles SET status = 'inactive' WHERE id = {$locked}");
        $second = $this->person('second@example.test', 'Second', self::WORKSPACE);
        $this->pdo->exec("UPDATE profiles SET two_factor_enabled = TRUE WHERE id = {$second}");
        $outside = $this->person('outside@example.test', 'Outside', self::OTHER);

        foreach ([$locked, $second, $outside] as $id) {
            self::assertNotSame(200, $auth->completeInvitationEntry($id, self::WORKSPACE, 'x@example.test', $request)->getStatusCode());
            self::assertSame(0, $this->sessionsOf($id));
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function invite(string $email, ?string $name = null): string
    {
        return $this->service->invite(self::WORKSPACE, $email, $this->memberRole, inviteeName: $name)['token'];
    }

    private function preview(string $token): Response
    {
        return $this->accept->preview(new Request('GET', '/api/invitations/accept?token=' . $token, [ClientIp::HEADER => '203.0.113.7']));
    }

    /** @param array<string, mixed> $more */
    private function accept(string $token, array $more = []): Response
    {
        return $this->accept->accept(new Request(
            'POST',
            '/api/invitations/accept',
            ['Content-Type' => 'application/json', ClientIp::HEADER => '203.0.113.7'],
            (string) json_encode(['token' => $token] + $more + ['password' => self::PASSWORD])
        ));
    }

    private function names(?int $profileId, ?int $confinedTo = null): MyNameApiHandler
    {
        $tokens = $this->createStub(TokenValidator::class);
        $claims = ['profile_id' => $profileId, 'active_tenant_id' => self::WORKSPACE];
        if ($confinedTo !== null) {
            $claims[\Whity\Auth\TenantConfinement::CLAIM] = $confinedTo;
        }
        $tokens->method('validateAccessToken')->willReturn($profileId === null ? null : $claims);

        return new MyNameApiHandler($tokens, new ChosenName($this->pdo));
    }

    private function person(string $email, string $name, ?int $tenantId = null): int
    {
        $id = (new ProfileProvisioner($this->pdo))->findOrCreate($email, password_hash('their own password', PASSWORD_BCRYPT, ['cost' => 4]), $name, null, ProfileProvisioner::SHOWN_BY_LINK);
        if ($tenantId !== null) {
            $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (?, ?, ?, 'active', NOW())")
                ->execute([$id, $tenantId, $this->memberRole]);
        }

        return $id;
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }

    private function profileOf(string $email): int
    {
        return (int) $this->value("SELECT profile_id FROM profile_emails WHERE email = '{$email}'");
    }

    private function nameOf(int $profileId): string
    {
        return $this->value('SELECT display_name FROM profiles WHERE id = ' . $profileId);
    }

    private function sessionsOf(int $profileId): int
    {
        return (int) $this->value('SELECT COUNT(*) FROM sessions WHERE profile_id = ' . $profileId);
    }

    private function value(string $sql): string
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (string) $stmt->fetchColumn();
    }
}
