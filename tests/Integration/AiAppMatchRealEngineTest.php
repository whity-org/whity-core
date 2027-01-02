<?php

declare(strict_types=1);

namespace Tests\Integration;

use Database\Migrations\AddExternalIdentityLinkedVia;
use Firebase\JWT\JWT;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AiAppMatchApiHandler;
use Whity\Api\MeIdentitiesApiHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Auth\TwoFactorPolicyResolver;
use Whity\Cli\Commands\IdentityAiAppMatchCommand;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Http\HttpClient;
use Whity\Core\Identity\AiAppMatch;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Http\HttpKernel;
use Whity\Http\Middleware\CsrfGuard;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Http\Middleware\RequestBodyValidator;
use Whity\Http\RbacMiddleware;
use Whity\Mcp\Auth\OAuth\IssuerJwtVerifier;
use Whity\Mcp\Auth\OAuth\OAuthAccessTokenVerifier;
use Whity\Mcp\Auth\OAuth\OAuthIssuer;
use Whity\Mcp\Auth\OAuth\OAuthPeopleHandler;
use Whity\Mcp\Auth\OAuth\OAuthTokenRefusedException;
use Whity\Mcp\Auth\OAuth\OAuthWorkspacesHandler;

/**
 * Matching people by email for their AI apps (WHIT-2340): the provider's
 * question, the link it asks for, the people it may know, and the operator's
 * counts. On the migration-built schema with a real RSA key.
 */
final class AiAppMatchRealEngineTest extends TestCase
{
    private const ISSUER = 'https://auth.whity.test';
    private const APP_URL = 'https://app.whity.test';
    private const KID = 'key-1';
    private const SUB = 'sub-rania';
    private const EMAIL = 'rania@example.com';
    private const SYSTEM = 0;
    private const BAKERY = 3;
    private const LEARNCO = 7;
    private const NOT_LINKED = ['linked' => false, 'workspaces' => [], 'several' => true];

    private PDO $pdo;
    private string $pem;
    /** @var array<string, mixed> */
    private array $jwks;
    /** An everyday role: it lets somebody work, and run nothing. */
    private int $staff;
    /** A role with administrative power that is not called admin. */
    private int $office;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $this->pem = $pem;
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);
        $this->jwks = ['keys' => [[
            'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => self::KID,
            'n' => self::b64url($details['rsa']['n']), 'e' => self::b64url($details['rsa']['e']),
        ]]];
        foreach ([self::BAKERY => 'Example Bakery', self::LEARNCO => 'Learnco'] as $id => $name) {
            $this->pdo->prepare('INSERT INTO tenants (id, name, slug, created_at) VALUES (?, ?, ?, NOW())')
                ->execute([$id, $name, strtolower(str_replace(' ', '-', $name))]);
        }
        $this->staff = $this->role('Front desk', ['calendar:read', 'tasks:write']);
        $this->office = $this->role('Office lead', ['calendar:read', 'users:write']);
        $this->switchOn();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    // ── the question ─────────────────────────────────────────────────────────

    public function testSomebodyWithTheSameConfirmedAddressCanBeLinkedAndNothingIsSaved(): void
    {
        $rania = $this->person();
        $this->member($rania, self::LEARNCO);

        $answer = $this->ask();

        self::assertSame([
            'linked'     => false,
            'linkable'   => true,
            'workspaces' => [
                ['id' => self::BAKERY, 'name' => 'Example Bakery', 'slug' => 'example-bakery'],
                ['id' => self::LEARNCO, 'name' => 'Learnco', 'slug' => 'learnco'],
            ],
            'several'    => true,
        ], $answer);
        self::assertSame(0, $this->howMany('external_identities'));
        self::assertSame(0, $this->howMany('identity_account_events'));
    }

    public function testTheAddressIsComparedWithoutCaseOrSpaces(): void
    {
        $this->person();

        self::assertTrue($this->ask(['email' => ' Rania@Example.COM '])['linkable'] ?? false);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unprovenThere(): array
    {
        return [
            'no address'              => [['email' => null]],
            'not confirmed there'     => [['email_verified' => false]],
            'confirmed left out'      => [['email_verified' => null]],
            'confirmed as text'       => [['email_verified' => 'true']],
            'an address nobody has'   => [['email' => 'somebody@example.com']],
            'an address in a list'    => [['email' => [self::EMAIL]]],
        ];
    }

    /** @param array<string, mixed> $claims */
    #[DataProvider('unprovenThere')]
    public function testAnAddressNotProvenAtTheProviderMatchesNobody(array $claims): void
    {
        $this->person();

        self::assertSame(self::NOT_LINKED, $this->ask($claims));
        self::assertFalse($this->linkedNow($claims));
    }

    /** @return array<string, array{\Closure(self, int): void, string|null}> what is different about the person, and the reason counted */
    public static function peopleWhoLinkByHand(): array
    {
        $email = static fn (string $set): \Closure => static function (self $t, int $id) use ($set): void {
            $t->pdo->exec("UPDATE profile_emails SET {$set} WHERE profile_id = {$id}");
        };
        $profile = static fn (string $set): \Closure => static function (self $t, int $id) use ($set): void {
            $t->pdo->exec("UPDATE profiles SET {$set} WHERE id = {$id}");
        };

        return [
            'address saved before proof was kept' => [$email("shown_by = 'before'"), AiAppMatch::ADDRESS],
            'address nobody has shown'            => [$email('shown_by = NULL'), AiAppMatch::ADDRESS],
            'address typed by an administrator'   => [$email('shown_by = NULL, vouched_by_tenant_id = ' . self::BAKERY), AiAppMatch::ADDRESS],
            'password typed by an administrator since' => [$email("vouched_at = '2026-12-01 10:00:00'"), AiAppMatch::ADDRESS],
            'address not verified'                => [$email('verified = FALSE'), AiAppMatch::ADDRESS],
            'address two accounts share'          => [$email('email_conflict = TRUE'), AiAppMatch::ADDRESS],
            'another account has the address too' => [static function (self $t, int $id): void {
                $other = $t->person('omar@example.com');
                $t->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, email_conflict, created_at)
                               VALUES ({$other}, 'RANIA@example.com', TRUE, FALSE, 'link', TRUE, NOW())");
            }, AiAppMatch::ADDRESS],
            'two-step on'                         => [$profile('two_factor_enabled = TRUE'), AiAppMatch::TWO_STEP],
            'two-step required of the workspace'  => [static fn (self $t, int $id) => $t->require2fa('tenant', null), AiAppMatch::TWO_STEP],
            'two-step required of them, with days left' => [static fn (self $t, int $id) => $t->require2fa('user', $id, 30), AiAppMatch::TWO_STEP],
            'two-step required of the unit above' => [static function (self $t, int $id): void {
                $t->pdo->exec('INSERT INTO organizational_units (id, tenant_id, name, slug, parent_id) VALUES (901, ' . self::BAKERY . ", 'Office', 'office', NULL), (902, " . self::BAKERY . ", 'Desk', 'desk', 901)");
                $t->pdo->exec("UPDATE memberships SET ou_id = 902 WHERE profile_id = {$id}");
                $t->require2fa('ou', 901);
            }, AiAppMatch::TWO_STEP],
            'a System workspace operator'         => [static fn (self $t, int $id) => $t->member($id, self::SYSTEM), AiAppMatch::OPERATOR],
            'a suspended System operator'         => [static fn (self $t, int $id) => $t->member($id, self::SYSTEM, null, 'suspended'), AiAppMatch::OPERATOR],
            'linked at a workspace\'s own provider' => [static function (self $t, int $id): void {
                (new ExternalIdentityRepository($t->pdo))->link($id, 'google', 'https://idp.example.com', 'x', null, 42);
            }, AiAppMatch::OTHER_ACCOUNT],
            'linked at another provider'          => [static function (self $t, int $id): void {
                (new ExternalIdentityRepository($t->pdo))->link($id, 'google', 'https://accounts.google.com', 'x');
            }, AiAppMatch::OTHER_ACCOUNT],
            'a different account there is linked' => [static function (self $t, int $id): void {
                (new ExternalIdentityRepository($t->pdo))->link($id, 'whity_id', self::ISSUER, 'sub-other');
            }, AiAppMatch::LINKED],
            'an owner'                            => [static function (self $t, int $id): void {
                $t->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id, created_at) VALUES (' . self::BAKERY . ", {$id}, NOW())");
            }, AiAppMatch::ADMINISTRATOR],
            'the admin role in another workspace' => [static fn (self $t, int $id) => $t->member($id, self::LEARNCO, $t->admin()), AiAppMatch::ADMINISTRATOR],
            'an admin elsewhere, suspended'       => [static fn (self $t, int $id) => $t->member($id, self::LEARNCO, $t->admin(), 'suspended'), AiAppMatch::ADMINISTRATOR],
            'another role with administrative power' => [static fn (self $t, int $id) => $t->member($id, self::LEARNCO, $t->office), AiAppMatch::ADMINISTRATOR],
            'a role that builds on such a role'   => [static function (self $t, int $id): void {
                $role = $t->role('Deputy', []);
                $t->pdo->exec("UPDATE roles SET parent_id = {$t->office} WHERE id = {$role}");
                $t->member($id, self::LEARNCO, $role);
            }, AiAppMatch::ADMINISTRATOR],
            'administrative power through the unit above' => [static function (self $t, int $id): void {
                $t->pdo->exec('INSERT INTO organizational_units (id, tenant_id, name, slug, parent_id) VALUES (901, ' . self::BAKERY . ", 'Office', 'office', NULL), (902, " . self::BAKERY . ", 'Desk', 'desk', 901)");
                $t->pdo->exec('INSERT INTO ou_role_assignments (tenant_id, ou_id, role_id) VALUES (' . self::BAKERY . ", 901, {$t->office})");
                $t->pdo->exec("UPDATE memberships SET ou_id = 902 WHERE profile_id = {$id}");
            }, AiAppMatch::ADMINISTRATOR],
            'such a role at one record'           => [static function (self $t, int $id): void {
                $t->pdo->exec('INSERT INTO resource_role_assignments (tenant_id, resource_type, resource_id, role_id, profile_id) VALUES (' . self::BAKERY . ", 'ou', 5, {$t->office}, {$id})");
            }, AiAppMatch::ADMINISTRATOR],
            'such a role at one record, for everybody' => [static function (self $t, int $id): void {
                $t->pdo->exec('INSERT INTO resource_role_assignments (tenant_id, resource_type, resource_id, role_id, profile_id) VALUES (' . self::BAKERY . ", 'ou', 5, {$t->office}, NULL)");
            }, AiAppMatch::ADMINISTRATOR],
            'a permission lent to them'           => [static fn (self $t, int $id) => $t->lend('profile', $id, 'users:write'), AiAppMatch::ADMINISTRATOR],
            'a permission lent to their role'     => [static fn (self $t, int $id) => $t->lend('role', $t->staff, 'users:write'), AiAppMatch::ADMINISTRATOR],
            'a permission approved for a plugin\'s role here' => [static function (self $t, int $id): void {
                $t->pdo->exec("UPDATE roles SET tenant_id = NULL WHERE id = {$t->staff}");
                $t->pdo->exec('INSERT INTO plugin_core_grants (plugin_key, role_id, permission, tenant_id) VALUES (\'demo\', ' . $t->staff . ", 'users:write', " . self::BAKERY . ')');
            }, AiAppMatch::ADMINISTRATOR],
            'a service account'                   => [$profile("auth_method = 'service'"), null],
            'switched off'                        => [$profile("status = 'inactive'"), null],
            'suspended everywhere'                => [static function (self $t, int $id): void {
                $t->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = {$id}");
            }, null],
            'only invited'                        => [static function (self $t, int $id): void {
                $t->pdo->exec("UPDATE memberships SET status = 'invited' WHERE profile_id = {$id}");
            }, null],
        ];
    }

    /** @param \Closure(self, int): mixed $change */
    #[DataProvider('peopleWhoLinkByHand')]
    public function testThesePeopleAreNeverMatchedAndTheAnswerDoesNotSayWhy(\Closure $change, ?string $reason): void
    {
        $nobody = $this->answer($this->askFor(['email' => 'nobody@example.com']));
        $rania = $this->person();
        $before = $this->match()->counts(self::ISSUER)[AiAppMatch::MEMBERS];
        self::assertSame(1, $before['match'], 'she would be matched as she is');
        $change($this, $rania);
        RoleChecker::clearCache();
        $links = $this->howMany('external_identities');

        self::assertSame($nobody, $this->answer($this->askFor()), 'the same bytes as for a stranger');
        self::assertFalse($this->linkedNow());
        self::assertSame($links, $this->howMany('external_identities'));
        self::assertSame(0, $this->howMany("audit_log WHERE action = 'auth.identity.linked'"));

        // The operator's counts follow the same rule.
        $counts = $this->match()->counts(self::ISSUER)[AiAppMatch::MEMBERS];
        $ofRania = $reason === AiAppMatch::LINKED ? $counts['linked'] : ($reason === null ? 0 : $counts['by_hand'][$reason]);
        self::assertSame($reason === null ? 0 : 1, $ofRania);
    }

    public function testAnExpiredLoanAndAnEverydayOneDoNotCount(): void
    {
        $rania = $this->person();
        $this->lend('profile', $rania, 'users:write', '2020-01-01 00:00:00');
        $this->lend('profile', $rania, 'tasks:write');

        self::assertTrue($this->ask()['linkable'] ?? false);
    }

    public function testTwoStepRequiredOfSomebodyElseChangesNothing(): void
    {
        $this->person();
        $other = $this->person('omar@example.com');
        $this->require2fa('user', $other);
        $this->pdo->exec("INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days, created_at) VALUES (" . self::LEARNCO . ", 'tenant', NULL, 0, NOW())");

        self::assertTrue($this->ask()['linkable'] ?? false);
        $counts = $this->match()->counts(self::ISSUER)[AiAppMatch::MEMBERS];
        self::assertSame([1, 1], [$counts['match'], $counts['by_hand']['two_step']]);
    }

    public function testAnotherAddressOfTheSamePersonMustBeConfirmedItself(): void
    {
        $rania = $this->person();
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at)
                          VALUES ({$rania}, 'typed@example.com', TRUE, FALSE, NULL, NOW()), ({$rania}, 'work@example.com', TRUE, FALSE, 'code', NOW())");

        self::assertSame(self::NOT_LINKED, $this->ask(['email' => 'typed@example.com']));
        self::assertTrue($this->ask(['email' => 'work@example.com'])['linkable'] ?? false);
    }

    public function testALinkedPersonGetsTodaysAnswer(): void
    {
        $rania = $this->person();
        (new ExternalIdentityRepository($this->pdo))->link($rania, 'whity_id', self::ISSUER, self::SUB);

        $answer = $this->ask();

        self::assertTrue($answer['linked']);
        self::assertArrayNotHasKey('linkable', $answer);
    }

    // ── the operator's choice ────────────────────────────────────────────────

    public function testOffTheAddressIsNotReadAndTheOtherRoutesAreNotThere(): void
    {
        $this->person();
        $this->set(SettingsRegistry::AI_APP_EMAIL_MATCH, null);

        self::assertSame('false', SettingsRegistry::defaults()[SettingsRegistry::AI_APP_EMAIL_MATCH] ?? null);
        self::assertSame(self::NOT_LINKED, $this->ask());
        self::assertSame(404, $this->link()->getStatusCode());
        self::assertSame(404, $this->people()->getStatusCode());
        self::assertSame(0, $this->howMany('identity_account_events'));
    }

    public function testItWorksWithSingleSignOnOnOrKeptForAiAppsAndNotWithBothOff(): void
    {
        $this->person();

        self::assertTrue($this->ask()['linkable'] ?? false, 'single sign-on on');

        $this->set(SettingsRegistry::SSO_ENABLED, 'false');
        self::assertSame(self::NOT_LINKED, $this->ask(), 'nobody could link by hand, and nobody is matched');
        self::assertSame(404, $this->link()->getStatusCode());
        self::assertSame(404, $this->people()->getStatusCode());

        $this->set(SettingsRegistry::SSO_LINK_ONLY, 'true');
        self::assertTrue($this->ask()['linkable'] ?? false, 'for AI apps only');
        self::assertTrue($this->linkedNow());
    }

    public function testWithoutAProviderNothingIsThere(): void
    {
        $match = $this->match();
        $handler = new OAuthPeopleHandler(null, self::APP_URL, $this->pdo, $match);

        self::assertSame(404, $handler->link(new Request('POST', OAuthPeopleHandler::LINK_VERSIONED_PATH))->getStatusCode());
        self::assertSame(404, $handler->people(new Request('GET', OAuthPeopleHandler::PEOPLE_VERSIONED_PATH))->getStatusCode());
    }

    // ── the link ─────────────────────────────────────────────────────────────

    public function testAllowingLinksThemAuditsItAndSignsNobodyIn(): void
    {
        $rania = $this->person();
        $people = $this->howMany('profiles');
        $epoch = $this->value("SELECT token_epoch FROM profiles WHERE id = {$rania}");

        $response = $this->link();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['linked' => true], $this->json($response));
        self::assertSame('no-store', array_change_key_case($response->getHeaders())['cache-control'] ?? null);
        self::assertArrayNotHasKey('set-cookie', array_change_key_case($response->getHeaders()));

        $links = (new ExternalIdentityRepository($this->pdo))->findByProfileId($rania);
        self::assertCount(1, $links);
        self::assertSame([null, 'whity_id', self::ISSUER, self::SUB, self::EMAIL], [
            $links[0]['provider_id'], $links[0]['provider_key'], $links[0]['issuer'], $links[0]['subject'], $links[0]['email'],
        ]);
        self::assertSame($people, $this->howMany('profiles'));
        self::assertSame(0, $this->howMany('sessions'));
        self::assertSame($epoch, $this->value("SELECT token_epoch FROM profiles WHERE id = {$rania}"));

        $audit = $this->pdo->query("SELECT tenant_id, actor_user_id, metadata FROM audit_log WHERE action = 'auth.identity.linked'");
        self::assertNotFalse($audit);
        $rows = $audit->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $rows);
        self::assertSame([0, $rania], [(int) $rows[0]['tenant_id'], (int) $rows[0]['actor_user_id']]);
        // PostgreSQL keeps the keys in its own order.
        self::assertEquals(['provider_key' => 'whity_id', 'via' => 'ai_app'], json_decode((string) $rows[0]['metadata'], true));
        self::assertStringNotContainsString(self::EMAIL, (string) $rows[0]['metadata']);

        // The question now answers as for anybody linked, and asking again changes nothing.
        self::assertTrue($this->ask()['linked']);
        self::assertTrue($this->linkedNow());
        self::assertSame(1, $this->howMany('external_identities'));
        self::assertSame(1, $this->howMany("audit_log WHERE action = 'auth.identity.linked'"));
    }

    public function testTheLinkCarriesTheOperatorsNameForTheProvider(): void
    {
        $rania = $this->person();
        $this->pdo->prepare(
            "INSERT INTO identity_providers (tenant_id, provider_key, display_name, client_id, client_secret_encrypted, issuer, scopes, enabled)
             VALUES (0, 'oidc', 'Sign-in', 'core', 'x', ?, 'openid', TRUE)"
        )->execute([self::ISSUER . '/']);

        $this->link();

        self::assertSame('oidc', (new ExternalIdentityRepository($this->pdo))->findByProfileId($rania)[0]['provider_key']);
    }

    public function testThePersonSeesTheLinkAndCanRemoveItWithSingleSignOnOff(): void
    {
        $rania = $this->person();
        $this->set(SettingsRegistry::SSO_ENABLED, 'false');
        $this->set(SettingsRegistry::SSO_LINK_ONLY, 'true');
        $this->link();
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateAccessToken')->willReturn(['profile_id' => $rania]);
        $mine = new MeIdentitiesApiHandler($tokens, new ExternalIdentityRepository($this->pdo), $this->pdo);

        $rows = $this->json($mine->list(new Request('GET', '/api/v1/me/identities')))['data'];
        self::assertSame(['whity_id', self::EMAIL, false], [$rows[0]['provider_key'], $rows[0]['email'], $rows[0]['from_workspace']]);

        self::assertSame(204, $mine->unlink(new Request('DELETE', '/api/v1/me/identities/' . $rows[0]['id']), ['id' => (string) $rows[0]['id']])->getStatusCode());
        self::assertSame(0, $this->howMany('external_identities'));
        self::assertSame('local', $this->value("SELECT auth_method FROM profiles WHERE id = {$rania}"));
    }

    public function testALinkTokenWorksOnceWhateverItSaid(): void
    {
        $this->person();
        $used = $this->token('link', ['jti' => str_repeat('j', 64)]);
        self::assertSame(200, $this->link($used)->getStatusCode());
        $this->pdo->exec('DELETE FROM external_identities');

        self::assertSame(401, $this->link($used)->getStatusCode());
        self::assertSame(0, $this->howMany('external_identities'));

        // One that was refused is used up as well.
        $refused = $this->token('link', ['email' => 'nobody@example.com']);
        self::assertSame(['linked' => false], $this->json($this->link($refused)));
        self::assertSame(401, $this->link($refused)->getStatusCode());
    }

    public function testWhenItCantBeSavedNothingIsKeptAndTheProviderTriesAgain(): void
    {
        $this->person();
        $this->pdo->exec('ALTER TABLE external_identities RENAME TO external_identities_away');

        $failed = $this->link();
        self::assertSame(503, $failed->getStatusCode());
        self::assertSame(0, $this->howMany('identity_account_events'));

        $this->pdo->exec('ALTER TABLE external_identities_away RENAME TO external_identities');
        self::assertTrue($this->linkedNow());
    }

    /**
     * As the provider sends them: no cookie, no header of a browser, `[]` as
     * the body, and only the signed token. Through the router with the routes
     * `public/index.php` registers and the checks every request passes.
     */
    public function testTheProvidersRequestsPassEveryGeneralCheck(): void
    {
        $rania = $this->person();
        $kernel = $this->kernel();
        $send = fn (string $method, string $path, string $token, string $body = '', array $headers = []): \Whity\Sdk\Http\Response
            => $kernel->handle(new Request($method, $path, ['Host' => 'app.whity.test', 'X-Forwarded-Proto' => 'https', 'Accept' => 'application/json', 'Authorization' => 'Bearer ' . $token] + $headers, $body));

        // The server hands over the path alone, and the query beside it.
        $_GET = ['limit' => '200'];
        try {
            $people = $send('GET', '/api/v1/identity/people', $this->token('people'));
        } finally {
            $_GET = [];
        }
        self::assertSame([200, (string) $rania], [$people->getStatusCode(), $this->json($people)['people'][0]['id'] ?? null]);

        $question = $send('GET', '/api/v1/oauth/workspaces', $this->token('workspaces'));
        self::assertTrue($this->json($question)['linkable'] ?? false);

        $link = $send('POST', '/api/v1/oauth/link', $this->token('link', ['jti' => '01KE0A9Q7Z3M5N8P2R4T6V8X0Y']), '[]', ['Content-Type' => 'application/json']);
        self::assertSame([200, ['linked' => true]], [$link->getStatusCode(), $this->json($link)]);

        // The body says nothing, so it may also be empty, labelled or not.
        foreach ([[], ['Content-Type' => 'application/json', 'Content-Length' => '0']] as $headers) {
            $this->pdo->exec('DELETE FROM external_identities');
            self::assertSame(['linked' => true], $this->json($send('POST', '/api/v1/oauth/link', $this->token('link'), '', $headers)));
        }

        // Without the token the handler refuses, not something before it.
        self::assertSame(401, $send('POST', '/api/v1/oauth/link', 'nothing')->getStatusCode());
        self::assertContains($send('GET', '/api/v1/oauth/link', $this->token('link'))->getStatusCode(), [404, 405], 'the link is only posted');
    }

    private function kernel(): HttpKernel
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        preg_match_all("#router->register\\('(GET|POST)', '(/api/(?:oauth|identity)/[a-z-]+)', \\[\\\$mcpOAuth(People|Workspaces)Handler, '(\\w+)'\\]\\);#", $index, $routes, PREG_SET_ORDER);
        self::assertCount(3, $routes, 'the three routes, with no role or permission to hold');
        $workspaces = new OAuthWorkspacesHandler($this->verifier(), self::APP_URL . OAuthWorkspacesHandler::VERSIONED_PATH, $this->pdo, $this->match());
        $router = new Router();
        foreach ($routes as [, $method, $path, $who, $action]) {
            $handler = $who === 'People' ? $this->handler() : $workspaces;
            $router->register($method, $path, static fn (Request $r): Response => $handler->{$action}($r));
        }
        $kernel = new HttpKernel($router, new RbacMiddleware($this->createStub(JwtParser::class), $this->createStub(RoleChecker::class)));
        $kernel->use(new RequestBodyValidator());
        $kernel->use(new CsrfGuard());
        $kernel->use(new EnforceTenantIsolation($this->createStub(JwtParser::class), router: $router));

        return $kernel;
    }

    /** @return array<string, array{string, array<string, mixed>, string|null}> */
    public static function badTokens(): array
    {
        $now = time();
        $bad = [];
        foreach (['link' => 60, 'people' => 120] as $route => $longest) {
            $bad += [
                "{$route}: an access token"     => [$route, [], 'at+jwt'],
                "{$route}: a workspace question" => [$route, [], 'whity-workspaces+jwt'],
                "{$route}: the other route's"   => [$route, [], $route === 'link' ? 'whity-people+jwt' : 'whity-link+jwt'],
                "{$route}: for /mcp"            => [$route, ['aud' => self::APP_URL . '/mcp'], null],
                "{$route}: for the question"    => [$route, ['aud' => self::APP_URL . '/api/v1/oauth/workspaces'], null],
                "{$route}: from another issuer" => [$route, ['iss' => 'https://evil.test'], null],
                "{$route}: expired"             => [$route, ['iat' => $now - 600, 'exp' => $now - 590], null],
                "{$route}: no expiry"           => [$route, ['exp' => null], null],
                "{$route}: no issued-at"        => [$route, ['iat' => null], null],
                "{$route}: lives too long"      => [$route, ['iat' => $now, 'exp' => $now + $longest + 1], null],
            ];
        }

        return $bad + [
            'link: no id'         => ['link', ['jti' => null], null],
            'link: an empty id'   => ['link', ['jti' => ''], null],
            'link: a long id'     => ['link', ['jti' => str_repeat('j', 65)], null],
            'link: nobody'        => ['link', ['sub' => null], null],
            'link: an empty name' => ['link', ['sub' => ''], null],
        ];
    }

    /** @param array<string, mixed> $claims */
    #[DataProvider('badTokens')]
    public function testATokenThatDoesNotVerifyIs401AndChangesNothing(string $route, array $claims, ?string $typ): void
    {
        $this->person();
        $token = $this->token($route, $claims, $typ);

        $response = $route === 'link' ? $this->link($token) : $this->people('', $token);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['error' => 'Unauthorized'], $this->json($response));
        self::assertSame(0, $this->howMany('external_identities'));
        self::assertSame(0, $this->howMany('identity_account_events'));
    }

    public function testNoTokenAndASignatureFromAnotherKeyAre401(): void
    {
        $this->person();
        self::assertSame(401, $this->handler()->link(new Request('POST', OAuthPeopleHandler::LINK_VERSIONED_PATH))->getStatusCode());
        self::assertSame(401, $this->handler()->people(new Request('GET', OAuthPeopleHandler::PEOPLE_VERSIONED_PATH))->getStatusCode());

        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($other);
        openssl_pkey_export($other, $otherPem);
        $this->pem = $otherPem;
        self::assertSame(401, $this->link()->getStatusCode());
        self::assertSame(401, $this->people()->getStatusCode());
    }

    // ── a matched link, later ────────────────────────────────────────────────

    /** @return array<string, array{\Closure(self, int): mixed, \Closure(self, int): mixed}> what changes, and how it is undone */
    public static function whatStopsAMatchedLink(): array
    {
        $sql = static fn (string $sql): \Closure => static function (self $t, int $id) use ($sql): void {
            $t->pdo->exec(str_replace('{id}', (string) $id, $sql));
        };

        return [
            'they become a System operator' => [static fn (self $t, int $id) => $t->member($id, self::SYSTEM), $sql('DELETE FROM memberships WHERE tenant_id = 0 AND profile_id = {id}')],
            'they become an administrator'  => [static fn (self $t, int $id) => $t->member($id, self::LEARNCO, $t->admin()), $sql('DELETE FROM memberships WHERE tenant_id = 7 AND profile_id = {id}')],
            'their role becomes powerful'   => [static fn (self $t, int $id) => $t->pdo->exec("UPDATE memberships SET role_id = {$t->office} WHERE profile_id = {$id}"), static fn (self $t, int $id) => $t->pdo->exec("UPDATE memberships SET role_id = {$t->staff} WHERE profile_id = {$id}")],
            'they own a workspace'          => [$sql('INSERT INTO workspace_owners (tenant_id, profile_id, created_at) VALUES (3, {id}, NOW())'), $sql('DELETE FROM workspace_owners WHERE profile_id = {id}')],
            'they are lent a permission'    => [static fn (self $t, int $id) => $t->lend('profile', $id, 'users:write'), $sql('UPDATE permission_delegations SET revoked_at = NOW() WHERE grantee_id = {id}')],
            'their role is lent one'        => [static fn (self $t, int $id) => $t->lend('role', $t->staff, 'users:write'), $sql('UPDATE permission_delegations SET revoked_at = NOW()')],
            'a role at one record'          => [static fn (self $t, int $id) => $t->pdo->exec("INSERT INTO resource_role_assignments (tenant_id, resource_type, resource_id, role_id, profile_id) VALUES (3, 'ou', 5, {$t->office}, NULL)"), $sql('DELETE FROM resource_role_assignments')],
            'they turn on two-step'         => [$sql('UPDATE profiles SET two_factor_enabled = TRUE WHERE id = {id}'), $sql('UPDATE profiles SET two_factor_enabled = FALSE WHERE id = {id}')],
            'they must turn on two-step'    => [static fn (self $t, int $id) => $t->require2fa('tenant', null, 30), $sql('DELETE FROM two_factor_policies')],
        ];
    }

    /**
     * @param \Closure(self, int): mixed $change
     * @param \Closure(self, int): mixed $undo
     */
    #[DataProvider('whatStopsAMatchedLink')]
    public function testAMatchedLinkStopsWhileItsPersonMustLinkByHand(\Closure $change, \Closure $undo): void
    {
        $rania = $this->person();
        $this->link();
        self::assertSame($rania, $this->mcp(), 'it works');
        $stranger = $this->answer($this->askFor(['sub' => 'sub-nobody', 'email' => 'nobody@example.com']));

        $change($this, $rania);
        RoleChecker::clearCache();

        self::assertStringContainsString('link it in Settings', (string) $this->mcp());
        self::assertSame($stranger, $this->answer($this->askFor()), 'as for a stranger, and no `linkable`');
        self::assertFalse($this->linkedNow());
        self::assertSame([true], array_column($this->card($rania), 'stopped'));
        $counts = $this->match()->counts(self::ISSUER)[AiAppMatch::MEMBERS];
        self::assertSame([0, 1], [$counts['linked'], array_sum($counts['by_hand'])]);
        self::assertSame(1, $this->howMany('external_identities'), 'nothing is cleaned up');

        $undo($this, $rania);
        RoleChecker::clearCache();
        self::assertSame($rania, $this->mcp(), 'and comes back by itself');
        self::assertTrue($this->linkedNow());
        self::assertSame([false], array_column($this->card($rania), 'stopped'));
    }

    /**
     * @param \Closure(self, int): mixed $change
     * @param \Closure(self, int): mixed $undo
     */
    #[DataProvider('whatStopsAMatchedLink')]
    public function testALinkThePersonMadeNeverStops(\Closure $change, \Closure $undo): void
    {
        $rania = $this->person();
        (new ExternalIdentityRepository($this->pdo))->link($rania, 'whity_id', self::ISSUER, self::SUB);
        $change($this, $rania);
        RoleChecker::clearCache();

        // A second workspace may need naming in the token; the link itself is accepted.
        self::assertStringNotContainsString('link it in Settings', (string) $this->mcp());
        self::assertTrue($this->ask()['linked']);
        self::assertTrue($this->linkedNow());
        self::assertSame([false], array_column($this->card($rania), 'stopped'));
        self::assertSame(1, $this->match()->counts(self::ISSUER)[AiAppMatch::MEMBERS]['linked']);

        $undo($this, $rania);
        RoleChecker::clearCache();
        self::assertSame($rania, $this->mcp());
    }

    public function testNothingElseStopsAMatchedLink(): void
    {
        $rania = $this->person();
        $this->link();

        $this->pdo->exec("UPDATE profile_emails SET email = 'new@example.com', shown_by = NULL WHERE profile_id = {$rania}");
        $this->pdo->exec("UPDATE memberships SET kind = 'customer' WHERE profile_id = {$rania}");
        self::assertTrue($this->linkedNow());
        $this->set(SettingsRegistry::AI_APP_EMAIL_MATCH, 'false');
        $this->set(SettingsRegistry::SSO_ENABLED, 'false');

        self::assertSame($rania, $this->mcp());
        self::assertTrue($this->ask()['linked']);
    }

    public function testAVerifierThatCannotAskRefusesAMatchedLink(): void
    {
        $this->person();
        $this->link();

        self::assertIsString($this->mcp(false));
    }

    public function testTheMarkIsAddedAndTakenAway(): void
    {
        $rania = $this->person();
        (new ExternalIdentityRepository($this->pdo))->link($rania, 'google', 'https://accounts.google.com', 'x');
        self::assertNull($this->value('SELECT linked_via FROM external_identities'));

        require_once dirname(__DIR__, 2) . '/database/migrations/538_add_external_identity_linked_via.php';
        $db = Database::withFactory(fn (): PDO => $this->pdo);
        AddExternalIdentityLinkedVia::down($db);
        $row = $this->pdo->query('SELECT * FROM external_identities');
        self::assertNotFalse($row);
        self::assertArrayNotHasKey('linked_via', (array) $row->fetch(PDO::FETCH_ASSOC));
        AddExternalIdentityLinkedVia::up($db);
        AddExternalIdentityLinkedVia::up($db);
        self::assertNull($this->value('SELECT linked_via FROM external_identities'));
    }

    // ── members, or customers too ────────────────────────────────────────────

    public function testACustomerIsAStrangerUntilTheOperatorSharesCustomersToo(): void
    {
        $guest = $this->customer(self::EMAIL);
        $stranger = $this->answer($this->askFor(['sub' => 'sub-nobody', 'email' => 'nobody@example.com']));

        foreach ([null, 'members', 'everybody'] as $stored) {
            $this->pdo->exec("DELETE FROM app_settings WHERE setting_key = 'auth.ai_app_email_match_who'");
            if ($stored !== null) {
                $this->pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('auth.ai_app_email_match_who', '{$stored}')");
            }
            self::assertSame($stranger, $this->answer($this->askFor()));
            self::assertFalse($this->linkedNow());
            self::assertSame([], $this->json($this->people())['people']);
        }

        $this->set(SettingsRegistry::AI_APP_EMAIL_MATCH_WHO, 'members_customers');
        self::assertTrue($this->ask()['linkable'] ?? false);
        self::assertSame([(string) $guest], array_column($this->json($this->people())['people'], 'id'));
        self::assertTrue($this->linkedNow());

        // And a link that is made stays when the operator goes back.
        $this->set(SettingsRegistry::AI_APP_EMAIL_MATCH_WHO, 'members');
        self::assertSame($guest, $this->mcp());
    }

    public function testSomebodyWhoIsBothIsAMember(): void
    {
        $both = $this->customer(self::EMAIL);
        $this->member($both, self::LEARNCO);

        self::assertTrue($this->ask()['linkable'] ?? false);
        self::assertSame([(string) $both], array_column($this->json($this->people())['people'], 'id'));

        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE kind = 'member'");
        self::assertSame(self::NOT_LINKED, $this->ask(), 'not by a membership that is suspended');
    }

    public function testTheCountsAreTheLengthOfTheListForBothChoicesAlsoWhileOff(): void
    {
        $this->person();
        $this->person('two@example.com');
        $this->pdo->exec("UPDATE profile_emails SET shown_by = NULL WHERE email = 'two@example.com'");
        $this->member($this->person('admin@example.com'), self::LEARNCO, $this->admin());
        $this->member($this->person('operator@example.com'), self::SYSTEM);
        $this->customer('guest@example.com');
        $this->pdo->exec('UPDATE profiles SET two_factor_enabled = TRUE WHERE id = ' . $this->customer('careful@example.com'));
        $listed = [];
        foreach (['members', 'members_customers'] as $who) {
            $this->set(SettingsRegistry::AI_APP_EMAIL_MATCH_WHO, $who);
            $listed[$who] = count($this->json($this->people())['people']);
        }
        $on = $this->match()->counts(self::ISSUER);
        $this->set(SettingsRegistry::AI_APP_EMAIL_MATCH, null);

        self::assertSame($on, $this->match()->counts(self::ISSUER));
        self::assertSame(['members' => 2, 'members_customers' => 4], $listed);
        self::assertSame($listed, array_map(static fn (array $of): int => $of['shared'], $on));
        self::assertSame([1, 2], [$on['members']['match'], $on['members_customers']['match']]);
        self::assertSame([0, 1], [$on['members']['by_hand']['two_step'], $on['members_customers']['by_hand']['two_step']]);

        // The command an operator runs before turning it on prints the same, and nobody.
        ob_start();
        $code = (new IdentityAiAppMatchCommand($this->match(), OAuthIssuer::fixed(self::ISSUER)))->execute([], 'identity:ai-app-match');
        $printed = (string) ob_get_clean();
        self::assertSame(0, $code);
        self::assertStringContainsString('Matching is off', $printed);
        self::assertMatchesRegularExpression('/Members only\n  shared with the sign-in provider +2\n  matched by email +1\n/', $printed);
        self::assertMatchesRegularExpression('/Members and customers\n  shared with the sign-in provider +4\n  matched by email +2\n/', $printed);
        self::assertStringNotContainsString('@', $printed);
        self::assertStringNotContainsString('Rania', $printed);
    }

    public function testOnPostgresTheAddressComparisonCanUseItsIndex(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('PostgreSQL only.');
        }
        $shown = (new \ReflectionClassConstant(AiAppMatch::class, 'SHOWN'))->getValue();
        self::assertIsString($shown);
        $this->pdo->exec('SET enable_seqscan = off');
        $plan = $this->pdo->query('EXPLAIN SELECT e.id FROM profile_emails e WHERE e.profile_id = 1 AND ' . $shown);
        self::assertNotFalse($plan);
        $text = implode("\n", $plan->fetchAll(PDO::FETCH_COLUMN));
        $this->pdo->exec('SET enable_seqscan = on');

        self::assertStringContainsString('profile_emails_email_lower', $text);
    }

    // ── the people the provider may know ─────────────────────────────────────

    public function testTheListHoldsWhoBelongsHereWithAnAddressTheyHaveShown(): void
    {
        $rania = $this->person();
        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = {$rania}");
        $owner = $this->person('owner@example.com');
        $this->member($owner, self::LEARNCO, $this->admin());
        $second = $this->person('typed@example.com');
        $this->pdo->exec("UPDATE profile_emails SET shown_by = NULL, vouched_by_tenant_id = 3 WHERE profile_id = {$second}");
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at) VALUES ({$second}, 'own@example.com', TRUE, FALSE, 'link', NOW())");

        foreach ([
            'typed' => "UPDATE profile_emails SET shown_by = NULL, vouched_by_tenant_id = 3 WHERE profile_id = %d",
            'before' => "UPDATE profile_emails SET shown_by = 'before' WHERE profile_id = %d",
            'off' => "UPDATE profiles SET status = 'inactive' WHERE id = %d",
            'service' => "UPDATE profiles SET auth_method = 'service' WHERE id = %d",
            'gone' => "UPDATE memberships SET status = 'suspended' WHERE profile_id = %d",
        ] as $name => $sql) {
            $this->pdo->exec(sprintf($sql, $this->person("left-{$name}@example.com")));
        }
        $this->member($this->person('left-operator@example.com'), self::SYSTEM);

        $body = $this->json($this->people());

        self::assertSame([
            'people' => [
                ['id' => (string) $rania, 'name' => 'Rania', 'email' => self::EMAIL, 'language' => 'ar'],
                ['id' => (string) $owner, 'name' => 'Rania', 'email' => 'owner@example.com', 'language' => null],
                ['id' => (string) $second, 'name' => 'Rania', 'email' => 'own@example.com', 'language' => null],
            ],
            'next'   => null,
        ], $body);
    }

    public function testTheListIsReadAPageAtATime(): void
    {
        $ids = array_map(fn (int $n): string => (string) $this->person("p{$n}@example.com"), range(1, 5));

        $first = $this->json($this->people('?limit=2'));
        $second = $this->json($this->people('?limit=2&after=' . $first['next']));
        $third = $this->json($this->people('?limit=2&after=' . $second['next']));

        self::assertSame($ids, array_column([...$first['people'], ...$second['people'], ...$third['people']], 'id'));
        self::assertSame([$ids[1], $ids[3], null], [$first['next'], $second['next'], $third['next']]);
        self::assertCount(5, $this->json($this->people('?limit=100000'))['people'], 'more than a page is a page');
        self::assertSame(400, $this->people('?after=abc')->getStatusCode());
        self::assertSame(400, $this->people('?limit=-1')->getStatusCode());
    }

    // ── the operator's counts ────────────────────────────────────────────────

    public function testTheCountsNameNobodyAndAreForWhoeverMayChangeTheChoice(): void
    {
        $this->person();
        $admin = $this->person('admin@example.com');
        $this->member($admin, self::SYSTEM, $this->admin());
        $this->pdo->exec('UPDATE profiles SET two_factor_enabled = TRUE WHERE id = ' . $this->person('omar@example.com'));
        $this->customer('guest@example.com');
        $this->set(SettingsRegistry::AI_APP_EMAIL_MATCH, null);
        $ask = function (int $profileId, int $tenantId): Response {
            TenantContext::reset();
            TenantContext::setTenantId($tenantId);
            $request = new Request('GET', '/api/v1/settings/ai-app-match');
            $request->user = (object) ['profile_id' => $profileId, 'active_tenant_id' => $tenantId];

            return (new AiAppMatchApiHandler($this->match(), $this->checker(), OAuthIssuer::fixed(self::ISSUER)))->counts($request);
        };

        $response = $ask($admin, self::SYSTEM);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['data' => [
            'provider'          => true,
            'members'           => ['shared' => 2, 'match' => 1, 'linked' => 0, 'by_hand' => ['operator' => 1, 'administrator' => 0, 'two_step' => 1, 'other_account' => 0, 'address' => 0]],
            'members_customers' => ['shared' => 3, 'match' => 2, 'linked' => 0, 'by_hand' => ['operator' => 1, 'administrator' => 0, 'two_step' => 1, 'other_account' => 0, 'address' => 0]],
        ]], $this->json($response));
        self::assertStringNotContainsString('example.com', $response->getBody());

        // A workspace's own administrator, and somebody of the System workspace without the permission.
        $elsewhere = $this->person('elsewhere@example.com');
        $this->member($elsewhere, self::LEARNCO, $this->admin());
        self::assertSame('operator_only', $this->json($ask($elsewhere, self::LEARNCO))['code'] ?? $this->json($ask($elsewhere, self::LEARNCO))['details']['code'] ?? null);
        $plain = $this->person('plain@example.com');
        $this->member($plain, self::SYSTEM);
        self::assertSame(403, $ask($plain, self::SYSTEM)->getStatusCode());
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function switchOn(): void
    {
        $this->set(SettingsRegistry::AI_APP_EMAIL_MATCH, 'true');
    }

    private function set(string $key, ?string $value): void
    {
        $this->pdo->prepare('DELETE FROM app_settings WHERE setting_key = ?')->execute([$key]);
        if ($value !== null) {
            (new GlobalSettingsRepository($this->pdo))->set($key, $value);
        }
    }

    /** Somebody of Example Bakery with an everyday role, a password and an address they have confirmed. */
    private function person(string $email = self::EMAIL): int
    {
        $this->pdo->exec(
            "INSERT INTO profiles (display_name, password_hash, auth_method, status, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES ('Rania', 'not-a-real-hash', 'local', 'active', FALSE, 0, 0, NOW(), NOW())"
        );
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at) VALUES (?, ?, TRUE, TRUE, 'link', NOW())")
            ->execute([$id, $email]);
        $this->member($id, self::BAKERY);

        return $id;
    }

    private function member(int $profileId, int $tenantId, ?int $roleId = null, string $status = 'active'): void
    {
        $this->pdo->prepare('INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at) VALUES (?, ?, ?, NULL, ?, NOW())')
            ->execute([$profileId, $tenantId, $roleId ?? $this->staff, $status]);
    }

    /** @param list<string> $permissions */
    private function role(string $name, array $permissions): int
    {
        $this->pdo->prepare('INSERT INTO roles (name, tenant_id, created_at) VALUES (?, ?, NOW())')->execute([$name, self::BAKERY]);
        $id = (int) $this->pdo->lastInsertId();
        foreach ($permissions as $permission) {
            $this->pdo->prepare('INSERT INTO permissions (name) SELECT CAST(? AS VARCHAR(255)) WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = ?)')->execute([$permission, $permission]);
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id) SELECT CAST(? AS INTEGER), id FROM permissions WHERE name = ?')->execute([$id, $permission]);
        }

        return $id;
    }

    private function require2fa(string $scope, ?int $id, int $days = 0): void
    {
        $this->pdo->prepare('INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days, created_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute([self::BAKERY, $scope, $id, $days]);
    }

    private function admin(): int
    {
        return (int) $this->value("SELECT id FROM roles WHERE name = 'admin' AND tenant_id IS NULL");
    }

    private function lend(string $to, int $id, string $permission, ?string $until = null): void
    {
        $grantor = $this->person('grantor' . $id . $permission . '@example.com');
        $this->pdo->exec("DELETE FROM memberships WHERE profile_id = {$grantor}");
        $this->pdo->prepare(
            'INSERT INTO permission_delegations (tenant_id, grantor_profile_id, grantee_type, grantee_id, permission, granted_at, expires_at)
             VALUES (?, ?, ?, ?, ?, NOW(), ?)'
        )->execute([self::BAKERY, $grantor, $to, $id, $permission, $until]);
    }

    private function customer(string $email): int
    {
        $id = $this->person($email);
        $this->pdo->exec("UPDATE memberships SET kind = 'customer' WHERE profile_id = {$id}");

        return $id;
    }

    /** Who an app's own token works for at /mcp, or the refusal. */
    private function mcp(bool $withMatch = true): int|string|null
    {
        $jwks = new JwksProvider(fn (string $uri): array => $this->jwks);
        $verifier = new OAuthAccessTokenVerifier(self::ISSUER, self::APP_URL . '/mcp', $this->http(), $jwks, $this->pdo, match: $withMatch ? $this->match() : null);
        try {
            return $verifier->verify($this->token('mcp', ['aud' => self::APP_URL . '/mcp', 'scope' => 'tools:call'], 'at+jwt'))?->profileId;
        } catch (OAuthTokenRefusedException $e) {
            return $e->getMessage();
        }
    }

    /** @return list<array<string, mixed>> the person's own card */
    private function card(int $profileId): array
    {
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateAccessToken')->willReturn(['profile_id' => $profileId]);

        return $this->json((new MeIdentitiesApiHandler($tokens, new ExternalIdentityRepository($this->pdo), $this->pdo, match: $this->match()))->list(new Request('GET', '/api/v1/me/identities')))['data'];
    }

    private function match(): AiAppMatch
    {
        return new AiAppMatch($this->pdo, $this->checker(), new TwoFactorPolicyResolver(Database::withFactory(fn (): PDO => $this->pdo)));
    }

    private function checker(): RoleChecker
    {
        return new RoleChecker(Database::withFactory(fn (): PDO => $this->pdo), new PermissionRegistry());
    }

    /**
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     */
    private function ask(array $claims = []): array
    {
        return $this->json($this->askFor($claims));
    }

    /** @param array<string, mixed> $claims */
    private function askFor(array $claims = []): Response
    {
        $handler = new OAuthWorkspacesHandler(
            $this->verifier(),
            self::APP_URL . OAuthWorkspacesHandler::VERSIONED_PATH,
            $this->pdo,
            $this->match(),
        );

        return $handler->list(new Request('GET', OAuthWorkspacesHandler::VERSIONED_PATH, ['Authorization' => 'Bearer ' . $this->token('workspaces', $claims)]));
    }

    private function link(?string $token = null): Response
    {
        return $this->handler()->link(new Request('POST', OAuthPeopleHandler::LINK_VERSIONED_PATH, ['Authorization' => 'Bearer ' . ($token ?? $this->token('link'))]));
    }

    /** @param array<string, mixed> $claims */
    private function linkedNow(array $claims = []): bool
    {
        $response = $this->link($this->token('link', $claims));
        self::assertSame(200, $response->getStatusCode());
        $body = $this->json($response);
        self::assertSame(['linked'], array_keys($body), 'no reason is given');

        return $body['linked'] === true;
    }

    private function people(string $query = '', ?string $token = null): Response
    {
        return $this->handler()->people(new Request('GET', OAuthPeopleHandler::PEOPLE_VERSIONED_PATH . $query, [
            'Authorization' => 'Bearer ' . ($token ?? $this->token('people')),
        ]));
    }

    private function handler(): OAuthPeopleHandler
    {
        return new OAuthPeopleHandler(
            $this->verifier(),
            self::APP_URL . '/',
            $this->pdo,
            $this->match(),
            new AuditLogger($this->pdo),
        );
    }

    private function verifier(): IssuerJwtVerifier
    {
        return new IssuerJwtVerifier(self::ISSUER, $this->http(), new JwksProvider(fn (string $uri): array => $this->jwks));
    }

    private function http(): HttpClient
    {
        return new class () implements HttpClient {
            public function getJson(string $url): ?array
            {
                return $url === 'https://auth.whity.test/.well-known/oauth-authorization-server'
                    ? ['issuer' => 'https://auth.whity.test', 'jwks_uri' => 'https://auth.whity.test/jwks']
                    : null;
            }

            public function postForm(string $url, array $params): ?array
            {
                return null;
            }
        };
    }

    /** @param array<string, mixed> $claims */
    private function token(string $for, array $claims = [], ?string $typ = null): string
    {
        [$path, $type] = match ($for) {
            'link'   => [OAuthPeopleHandler::LINK_VERSIONED_PATH, 'whity-link+jwt'],
            'people' => [OAuthPeopleHandler::PEOPLE_VERSIONED_PATH, 'whity-people+jwt'],
            default  => [OAuthWorkspacesHandler::VERSIONED_PATH, 'whity-workspaces+jwt'],
        };
        $about = $for === 'people' ? [] : ['sub' => self::SUB, 'email' => self::EMAIL, 'email_verified' => true];
        $all = array_merge([
            'iss' => self::ISSUER, 'aud' => self::APP_URL . $path, 'iat' => time(), 'exp' => time() + 60, 'jti' => bin2hex(random_bytes(16)),
        ], $about, $claims);

        return JWT::encode(array_filter($all, static fn (mixed $v): bool => $v !== null), $this->pem, 'RS256', self::KID, ['typ' => $typ ?? $type]);
    }

    /** @return array{int, string} */
    private function answer(Response $response): array
    {
        return [$response->getStatusCode(), $response->getBody()];
    }

    /** @return array<string, mixed> */
    private function json(\Whity\Sdk\Http\Response $response): array
    {
        $body = json_decode($response->getBody(), true);

        return is_array($body) ? $body : [];
    }

    private function howMany(string $from): int
    {
        return (int) $this->value("SELECT COUNT(*) FROM {$from}");
    }

    private function value(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }
}
