<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\TokenValidator;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Connect\SignInConnections;
use Whity\Mcp\JsonRpc\Dispatcher;
use Whity\Mcp\Lifecycle\InitializeHandler;
use Whity\Mcp\Lifecycle\PingHandler;

/**
 * An app that signs in is noticed by its handshake (WHIT-1528), so the connect
 * wizard can say "Gemini is connected to Example Bakery" without a token row.
 */
final class SignInConnectionsRealEngineTest extends TestCase
{
    private PDO $pdo;
    private SignInConnections $signIns;

    protected function setUp(): void
    {
        $this->pdo     = SchemaFromMigrations::make(true);
        $this->signIns = new SignInConnections(new DatabaseSharedStore($this->pdo), $this->pdo);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAHandshakeCountsForThatPersonInThatWorkspace(): void
    {
        $person = $this->person();
        $other  = $this->person();
        foreach ([$person, $other] as $profileId) {
            $this->member($profileId, 3, 'Example Bakery');
            $this->member($profileId, 7, 'Olive Grove');
        }

        $this->initialize($this->principal($person, 7), 'Gemini');

        self::assertSame([3 => 0, 7 => 1], $this->counts($person));
        self::assertSame([3 => 0, 7 => 0], $this->counts($other), 'one person never sees another\'s apps');
        self::assertSame('Olive Grove', $this->signIns->of($person, 'gemini')[1]['name']);

        $this->initialize($this->principal($person, 7), 'Gemini');
        self::assertSame(2, $this->counts($person)[7], 'connecting again moves the count');
    }

    public function testAnAppConnectedToAllWorkspacesCountsOnceForAll(): void
    {
        $person = $this->person();
        $this->member($person, 3, 'Example Bakery');
        $this->member($person, 7, 'Olive Grove');

        // WHIT-1532: held in workspace 3 until a choice, but connected to all of them.
        $this->initialize(new McpPrincipal($person, $person, 3, 'oauth', ['tools:call'], 'oauth:1', allWorkspaces: true, workspaceChosen: false), 'Gemini');

        self::assertSame(1, $this->signIns->allOf($person, 'gemini'));
        self::assertSame([3 => 0, 7 => 0], $this->counts($person), 'not counted for the workspace it happens to be in');
    }

    public function testAnAppConnectedToSomeWorkspacesCountsInEachOfThem(): void
    {
        $person = $this->person();
        $this->member($person, 3, 'Example Bakery');
        $this->member($person, 7, 'Olive Grove');
        $this->member($person, 9, 'Corner Cafe');

        $this->initialize(new McpPrincipal($person, $person, 3, 'oauth', ['tools:call'], 'oauth:1', allWorkspaces: true, workspaceChosen: false, onlyWorkspaces: [3, 7]), 'Gemini');

        self::assertSame(0, $this->signIns->allOf($person, 'gemini'));
        self::assertSame([3 => 1, 7 => 1, 9 => 0], $this->counts($person));
    }

    public function testOnlyAHandshakeOfASignedInAppCounts(): void
    {
        $person = $this->person();
        $this->member($person, 3, 'Example Bakery');

        $this->initialize($this->principal($person, 3, 'user'), 'Gemini');
        $this->initialize($this->principal($person, 3, 'session'), 'Gemini');
        $this->dispatcher($this->principal($person, 3))->handle('{"jsonrpc":"2.0","method":"ping","id":1}', 'bearer');

        self::assertSame([3 => 0], $this->counts($person));
    }

    public function testAnAppThatDoesNotSayItsNameIsAccepted(): void
    {
        $person = $this->person();
        $this->member($person, 3, 'Example Bakery');

        $this->initialize($this->principal($person, 3), null);

        self::assertSame([3 => 1], $this->counts($person));
    }

    #[DataProvider('clientNames')]
    public function testTheAppBehindAClientName(?string $name, ?string $app): void
    {
        self::assertSame($app, SignInConnections::appOf($name));
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function clientNames(): iterable
    {
        yield 'Gemini' => ['Gemini', 'gemini'];
        yield 'a Google client' => ['google-connected-apps', 'gemini'];
        yield 'the command-line Gemini' => ['gemini-cli-mcp-client', null];
        yield 'Claude Code' => ['claude-code', null];
        yield 'VS Code' => ['Visual Studio Code', null];
        yield 'no name' => [null, SignInConnections::UNNAMED];
        yield 'an unknown name' => ['mcp', SignInConnections::UNNAMED];
    }

    public function testAFailedCountDoesNotFailTheCall(): void
    {
        $validator = $this->createMock(TokenValidator::class);
        $validator->method('validateBearerForMcp')->willReturn($this->principal(5, 3));
        $dispatcher = new Dispatcher(
            ['initialize' => new InitializeHandler(listChanged: false)],
            $validator,
            recordSignIn: static function (): void {
                throw new \RuntimeException('database is down');
            },
        );

        $response = json_decode($dispatcher->handle(self::initializeBody('Gemini'), 'bearer'), true);

        self::assertIsArray($response);
        self::assertArrayHasKey('result', $response);
    }

    /** @return array<int, int> */
    private function counts(int $profileId): array
    {
        return array_column($this->signIns->of($profileId, 'gemini'), 'count', 'id');
    }

    private function initialize(McpPrincipal $principal, ?string $clientName): void
    {
        $this->dispatcher($principal)->handle(self::initializeBody($clientName), 'bearer');
    }

    private static function initializeBody(?string $clientName): string
    {
        return (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities'    => new \stdClass(),
        ] + ($clientName === null ? [] : ['clientInfo' => ['name' => $clientName, 'version' => '1']])]);
    }

    private function dispatcher(McpPrincipal $principal): Dispatcher
    {
        $validator = $this->createMock(TokenValidator::class);
        $validator->method('validateBearerForMcp')->willReturn($principal);

        return new Dispatcher(
            ['initialize' => new InitializeHandler(listChanged: false), 'ping' => new PingHandler()],
            $validator,
            recordSignIn: $this->signIns->record(...),
        );
    }

    private function principal(int $profileId, int $tenantId, string $kind = 'oauth'): McpPrincipal
    {
        return new McpPrincipal($profileId, $profileId, $tenantId, $kind, ['tools:call'], 'oauth:1');
    }

    private function person(): int
    {
        $this->pdo->prepare(
            'INSERT INTO profiles
                (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (:dn, :ph, false, NULL, 0, 0, NOW(), NOW())'
        )->execute([':dn' => 'Alice', ':ph' => '']);
        return (int) $this->pdo->lastInsertId();
    }

    private function member(int $profileId, int $tenantId, string $name): void
    {
        $this->pdo->prepare('INSERT INTO tenants (id, name, created_at) VALUES (?, ?, NOW()) ON CONFLICT DO NOTHING')
            ->execute([$tenantId, $name]);
        $role = $this->pdo->prepare("SELECT id FROM roles WHERE name = 'user' LIMIT 1");
        $role->execute();
        $roleId = (int) $role->fetchColumn();
        $this->pdo->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at) VALUES (?, ?, ?, NULL, 'active', NOW())"
        )->execute([$profileId, $tenantId, $roleId]);
    }
}
