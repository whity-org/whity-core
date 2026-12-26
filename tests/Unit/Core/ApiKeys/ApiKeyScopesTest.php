<?php

declare(strict_types=1);

namespace Tests\Unit\Core\ApiKeys;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\ApiKeys\ApiKeyScopes;
use Whity\Core\RBAC\CorePermissions;

/** What an API key's scopes open, and everything no key can reach (WHIT-1497). */
final class ApiKeyScopesTest extends TestCase
{
    protected function tearDown(): void
    {
        ActiveApiKey::reset();
    }

    public function testAScopeOpensItsOwnAreaOnly(): void
    {
        $read = ['contacts' => ApiKeyScopes::READ];
        $write = ['contacts' => ApiKeyScopes::WRITE];

        self::assertTrue(ApiKeyScopes::allows($read, 'GET', '/api/v1/contacts'));
        self::assertTrue(ApiKeyScopes::allows($read, 'GET', '/api/contacts/7?fields=name'));
        self::assertFalse(ApiKeyScopes::allows($read, 'POST', '/api/v1/contacts'), 'read never writes');
        self::assertTrue(ApiKeyScopes::allows($write, 'POST', '/api/v1/contacts'));
        self::assertTrue(ApiKeyScopes::allows($write, 'DELETE', '/api/v1/contacts/7'));
        self::assertFalse(ApiKeyScopes::allows($write, 'GET', '/api/v1/accounting/invoices'), 'another area');
        self::assertFalse(ApiKeyScopes::allows($write, 'GET', '/api/v1/contactsomething'), 'a longer name is not the area');
        self::assertTrue(ApiKeyScopes::allows([], 'GET', '/api/v1/connections/this-key'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreachable(): iterable
    {
        foreach ([
            'people' => '/api/v1/users',
            'roles' => '/api/v1/roles',
            'keys' => '/api/v1/connections/keys',
            'feed keys' => '/api/v1/feed/keys',
            'settings' => '/api/v1/settings',
            'own account' => '/api/v1/me',
            'sign-in' => '/api/v1/auth/sessions',
            'billing' => '/api/v1/billing/subscription',
            'operator' => '/api/v1/platform/tenants',
            'plugins' => '/api/v1/plugins',
            'inviting a contact' => '/api/v1/contacts/7/invite',
            'a calendar feed address' => '/api/v1/calendar/staff/3/feed',
            'deciding on a route' => '/api/v1/documents/4/routes/2/actions',
            'signing' => '/api/v1/documents/4/routes/2/sign',
            'company stamps' => '/api/v1/document-stamps',
            'undoing what an AI app did' => '/api/v1/me/agent-actions/5/undo',
            'not the API' => '/contacts',
        ] as $what => $path) {
            yield $what => ['POST', $path];
            yield $what . ' (read)' => ['GET', $path];
        }
    }

    #[DataProvider('unreachable')]
    public function testNoKeyReachesIt(string $method, string $path): void
    {
        $everything = array_fill_keys(ApiKeyScopes::areas(), ApiKeyScopes::WRITE);

        self::assertFalse(ApiKeyScopes::allows($everything, $method, $path));
    }

    public function testParseKeepsOnlyAWholeValidMap(): void
    {
        self::assertSame(['contacts' => 'read', 'stock' => 'write'], ApiKeyScopes::parse(['stock' => 'write', 'contacts' => 'read']));
        foreach ([null, [], 'contacts', ['contacts'], ['contacts' => 'admin'], ['users' => 'read'], ['contacts' => 'read', 'users' => 'read']] as $bad) {
            self::assertNull(ApiKeyScopes::parse($bad));
        }
    }

    public function testNoScopeLetsThroughAPermissionOverPeopleKeysOrSettings(): void
    {
        $everything = array_fill_keys(ApiKeyScopes::areas(), ApiKeyScopes::WRITE);
        foreach ([
            CorePermissions::API_KEYS_USE, CorePermissions::API_KEYS_MANAGE, CorePermissions::FEED_USE,
            CorePermissions::SETTINGS_READ, CorePermissions::SETTINGS_WRITE, CorePermissions::SETTINGS_MANAGE,
            CorePermissions::SECURITY_MANAGE, CorePermissions::DOCUMENTS_STAMPS,
        ] as $permission) {
            self::assertFalse(ApiKeyScopes::covers($everything, $permission), $permission);
        }
    }

    public function testNarrowingIsTheActiveKeysPersonAndWorkspaceOnly(): void
    {
        $held = [CorePermissions::CONTACTS_READ, CorePermissions::CONTACTS_WRITE, CorePermissions::SETTINGS_WRITE];
        self::assertSame($held, ActiveApiKey::narrow(11, 1, $held), 'no key, nothing narrowed');

        ActiveApiKey::set(new ActiveApiKey(5, 1, 11, 'personal', 'Website', ['contacts' => ApiKeyScopes::READ], null));
        self::assertSame([CorePermissions::CONTACTS_READ], ActiveApiKey::narrow(11, 1, $held));
        self::assertSame($held, ActiveApiKey::narrow(12, 1, $held), 'someone else’s permissions, such as who is told about a change');
        self::assertSame($held, ActiveApiKey::narrow(11, 2, $held));
    }

    public function testAKeyAnywhereInAnAddressIsSeen(): void
    {
        $key = 'wak_' . str_repeat('a', 40);

        self::assertTrue(ApiKeyGate::inAddress('/api/v1/contacts/' . $key, []));
        self::assertTrue(ApiKeyGate::inAddress('/api/v1/contacts', ['api_key' => $key]));
        self::assertFalse(ApiKeyGate::inAddress('/api/v1/contacts', ['q' => 'wak_short', 'list' => ['x']]));
    }
}
