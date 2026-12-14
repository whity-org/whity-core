<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MockRequestFactory;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\OusApiHandler;
use Whity\Api\RolesApiHandler;
use Whity\Api\TwoFactorPoliciesApiHandler;
use Whity\Api\UsersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Calendar\CalendarInvites;
use Whity\Core\Document\Collab\DocumentCollab;
use Whity\Core\Document\DocumentPeople;
use Whity\Core\Document\Signing\SigningService;
use Whity\Core\Form\PrefillResolver;
use Whity\Core\Form\PrefillSource;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Request;
use Whity\Core\Search\PeopleSearchSource;
use Whity\Core\Search\SearchContext;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Core\Tenant\WorkspaceOwnership;

/**
 * A workspace sees only the address it knows a member by (WHIT-1549).
 *
 * Ibrahim signs in with ibrahim@private.test and joined Example Bakery with
 * ibrahim@uni.test. Example Cafe knows him by his main address.
 */
final class MemberAddressRealEngineTest extends TestCase
{
    private const IBRAHIM = 13;
    private const MAIN = 'ibrahim@private.test';
    private const JOINED_WITH = 'ibrahim@uni.test';

    private PDO $pdo;
    private int $bakery;
    private int $cafe;
    private int $role;
    private int $unit;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->bakery = $this->workspace('Example Bakery', 'bakery');
        $this->cafe = $this->workspace('Example Cafe', 'cafe');
        // No display name: every screen then falls back to the address itself.
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES (" . self::IBRAHIM . ", '', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $add = $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, TRUE, ?, CURRENT_TIMESTAMP)');
        $add->execute([self::IBRAHIM, self::MAIN, 1]);
        $add->execute([self::IBRAHIM, self::JOINED_WITH, 0]);
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->pdo->prepare("INSERT INTO roles (name, description, tenant_id, created_at) VALUES ('baker', '', ?, CURRENT_TIMESTAMP)")->execute([$this->bakery]);
        $this->role = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO organizational_units (tenant_id, name, slug, created_at) VALUES (?, 'Ovens', 'ovens', CURRENT_TIMESTAMP)")->execute([$this->bakery]);
        $this->unit = (int) $this->pdo->lastInsertId();
        $member = $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, is_primary, status, contact_email, created_at) VALUES (?, ?, ?, ?, TRUE, 'active', ?, CURRENT_TIMESTAMP)");
        $member->execute([self::IBRAHIM, $this->bakery, $this->role, $this->unit, self::JOINED_WITH]);
        $member->execute([self::IBRAHIM, $this->cafe, $this->role, null, null]);
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
    }

    /** @return iterable<string, array{0: \Closure(self, int): string}> */
    public static function readers(): iterable
    {
        yield 'search results' => [static fn (self $t, int $w): string => (string) json_encode(
            array_map(static fn (object $hit): array => get_object_vars($hit), (new PeopleSearchSource($t->pdo))->search(new SearchContext($w, self::IBRAHIM, static fn (): bool => true), '%ibrahim%', 10))
        )];
        yield 'names on a document' => [static fn (self $t, int $w): string => (string) json_encode((new DocumentPeople($t->pdo))->names($w, [self::IBRAHIM]))];
        yield 'people to mention' => [static fn (self $t, int $w): string => (string) json_encode($t->bare(DocumentCollab::class)->searchMembers($w, 'ibrahim', 10))];
        yield 'a filled-in form' => [static fn (self $t, int $w): string => (string) (new PrefillResolver($t->pdo))->resolveOne($w, self::IBRAHIM, PrefillSource::EMAIL)];
        yield 'the signer' => [static fn (self $t, int $w): string => (string) json_encode($t->call(SigningService::class, 'signer', $w, self::IBRAHIM))];
        yield 'a calendar invitation' => [static fn (self $t, int $w): string => (string) json_encode($t->call(CalendarInvites::class, 'memberEmail', $w, self::IBRAHIM))];
        yield 'the two-step list' => [static fn (self $t, int $w): string => (string) json_encode($t->call(TwoFactorPoliciesApiHandler::class, 'identityRows', $w, [self::IBRAHIM]))];
        yield 'a message by email' => [static fn (self $t, int $w): string => (string) json_encode($t->call(MessagingService::class, 'addressOf', $w, self::IBRAHIM, 'email'))];
        yield 'who may become an owner' => [static fn (self $t, int $w): string => (string) json_encode((new WorkspaceOwnership($t->pdo))->candidates($w))];
        yield 'the owners' => [static function (self $t, int $w): string {
            $t->pdo->prepare('INSERT INTO workspace_owners (tenant_id, profile_id, created_at) VALUES (?, ?, CURRENT_TIMESTAMP)')->execute([$w, self::IBRAHIM]);

            return (string) json_encode((new WorkspaceOwners($t->pdo))->list($w));
        }];
    }

    /** @param \Closure(self, int): string $read */
    #[DataProvider('readers')]
    public function testAWorkspaceSeesOnlyTheAddressItKnows(\Closure $read): void
    {
        $bakery = $read($this, $this->bakery);
        $cafe = $read($this, $this->cafe);

        self::assertNotSame('', $bakery);
        self::assertStringNotContainsString('private', $bakery, 'the main address never reaches the workspace');
        self::assertStringNotContainsString('uni.test', $cafe, 'and the other workspace sees nothing of this one');
    }

    public function testMailAndFormsUseTheAddressEachWorkspaceKnows(): void
    {
        self::assertSame(self::JOINED_WITH, $this->call(CalendarInvites::class, 'memberEmail', $this->bakery, self::IBRAHIM));
        self::assertSame(self::MAIN, $this->call(CalendarInvites::class, 'memberEmail', $this->cafe, self::IBRAHIM));
        self::assertSame(self::JOINED_WITH, (new PrefillResolver($this->pdo))->resolveOne($this->bakery, self::IBRAHIM, PrefillSource::EMAIL));
        self::assertSame(self::MAIN, (new PrefillResolver($this->pdo))->resolveOne($this->cafe, self::IBRAHIM, PrefillSource::EMAIL));
    }

    public function testSearchingForTheMainAddressFindsNobody(): void
    {
        $hits = (new PeopleSearchSource($this->pdo))->search(new SearchContext($this->bakery, 1, static fn (): bool => true), '%private%', 10);

        self::assertSame([], $hits);
    }

    public function testRoleAndUnitMembersShowTheAddressTheWorkspaceKnows(): void
    {
        MockRequestFactory::setTestTenant($this->bakery);
        $hooks = new HookManager();
        $role = (new RolesApiHandler($this->pdo, $hooks))->assignments(new Request('GET', "/api/roles/{$this->role}/assignments?search=uni.test"), ['id' => (string) $this->role]);
        $unit = (new OusApiHandler($this->pdo, $hooks))->members(new Request('GET', "/api/ous/{$this->unit}/members"), ['id' => (string) $this->unit]);

        foreach ([$role, $unit] as $response) {
            self::assertSame(200, $response->getStatusCode(), $response->getBody());
            self::assertStringContainsString(self::JOINED_WITH, $response->getBody());
            self::assertStringNotContainsString(self::MAIN, $response->getBody());
        }
    }

    public function testAnAdminCannotOverwriteTheSignInAddressTheyDoNotSee(): void
    {
        MockRequestFactory::setTestTenant($this->bakery);
        $request = new Request('PATCH', '/api/users/' . self::IBRAHIM, ['Content-Type' => 'application/json'], (string) json_encode(['email' => 'new@uni.test']));
        $request->user = (object) ['profile_id' => 1, 'id' => 1, 'tenant_id' => $this->bakery];

        $response = (new UsersApiHandler($this->pdo, new HookManager()))->update($request, ['id' => (string) self::IBRAHIM]);

        self::assertSame(409, $response->getStatusCode(), $response->getBody());
        self::assertNotNull((new ProfileEmailRepository($this->pdo))->findByEmail(self::MAIN));
    }

    public function testAnAddressTakenOffTheAccountIsNoLongerWrittenTo(): void
    {
        $emails = new ProfileEmailRepository($this->pdo);
        $row = $emails->findByEmail(self::JOINED_WITH);
        self::assertNotNull($row);

        self::assertSame(1, $emails->delete((int) $row['id']));

        self::assertSame(self::MAIN, $this->call(CalendarInvites::class, 'memberEmail', $this->bakery, self::IBRAHIM));
    }

    /**
     * A service with only its database: these lookups use nothing else.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function bare(string $class): object
    {
        $reflection = new \ReflectionClass($class);
        $object = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($object, $this->pdo);

        return $object;
    }

    /** @param class-string $class */
    private function call(string $class, string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($class, $method))->invoke($this->bare($class), ...$arguments);
    }

    private function workspace(string $name, string $slug): int
    {
        $this->pdo->prepare('INSERT INTO tenants (name, slug, created_at) VALUES (?, ?, CURRENT_TIMESTAMP)')->execute([$name, $slug]);

        return (int) $this->pdo->lastInsertId();
    }
}
