<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\JwtParser;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Http\HttpClient;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\OAuth\OAuthAccessTokenVerifier;
use Whity\Mcp\Auth\OAuth\ProtectedResource;
use Whity\Mcp\JsonRpc\Dispatcher;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\Prompts\Prompt;
use Whity\Mcp\Prompts\PromptMessage;
use Whity\Mcp\Prompts\PromptRegistry;
use Whity\Mcp\Prompts\PromptsGetHandler;
use Whity\Mcp\Prompts\PromptsListHandler;
use Whity\Mcp\Resources\PluginResourceRegistry;
use Whity\Mcp\Resources\ResourceDeriver;
use Whity\Mcp\Resources\ResourcesListHandler;
use Whity\Mcp\Resources\ResourcesReadHandler;
use Whity\Mcp\Tools\McpSplits;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;
use Whity\Mcp\Transport\McpTransportHandler;
use Whity\Sdk\Http\Response;

/**
 * The areas a person chose for a connected app hold from the signed sign-in
 * token to the answer, for tools, resources and prompts alike, and so does the
 * address the app connected to (WHIT-1730). The person's role allows
 * everything here, so only the areas and the address can refuse.
 */
final class ChosenAreasRealEngineTest extends TestCase
{
    private const ISSUER       = 'https://id.whity.test';
    private const RESOURCE     = 'https://app.whity.test/mcp';
    private const KID          = 'key-1';
    private const CAPABILITIES = 'tools:call resources:read prompts:read';

    private \PDO $pdo;
    private string $privatePem = '';
    private McpTransportHandler $transport;

    /** @var list<string> the route handlers and plugin reads that ran */
    private array $ran = [];

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name) VALUES (1, 'admin') ON CONFLICT DO NOTHING");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES (10, 'Rana', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (10, 1, 1, 'active', CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($this->pdo);
        (new ExternalIdentityRepository($this->pdo))->link(10, 'whity-auth', self::ISSUER, 'sub-rana');

        $tokens = $this->tokens();
        $roles  = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $roles->method('hasRoleForProfile')->willReturn(true);

        $routes = [];
        $router = new Router('');
        foreach ([['GET', 'forms', 'forms:read'], ['POST', 'forms', 'forms:write'], ['GET', 'ous', 'ous:read']] as [$method, $name, $permission]) {
            $routes[] = ['method' => $method, 'path' => "/api/{$name}", 'requiredPermission' => $permission, 'schema' => ['summary' => "{$method} {$name}", 'tags' => [$name]]];
            $router->registerUnversioned($method, "/api/{$name}", function () use ($method, $name): Response {
                $this->ran[] = "{$method} {$name}";
                return Response::json(['ok' => true]);
            }, null, null, $permission);
        }
        $tools     = new ToolDeriver($routes, [], $router);
        $resources = new ResourceDeriver($routes, $router);

        $plugins = new PluginResourceRegistry();
        self::assertNull($plugins->register([
            'path' => 'guide', 'name' => 'Guide', 'requiredPermission' => 'acme:read',
            'read' => function (): string {
                $this->ran[] = 'acme guide';
                return 'the guide';
            },
        ], 'Acme', 'acme'));

        $prompts = new PromptRegistry();
        $prompts->register(new Prompt('forms-help', 'Forms', messages: [new PromptMessage('user', 'Forms')], requiredPermission: 'forms:read', toolset: 'core.forms'));
        $prompts->register(new Prompt('people-help', 'People', messages: [new PromptMessage('user', 'People')], requiredPermission: 'ous:read', toolset: 'core.people'));
        $prompts->register(new Prompt('people-open', 'People, open', messages: [new PromptMessage('user', 'Hello')], toolset: 'core.people'));
        $prompts->register(new Prompt('acme-help', 'Acme', messages: [new PromptMessage('user', 'Acme')], requiredPermission: 'acme:read', plugin: 'Acme', toolset: 'acme'));

        $this->transport = new McpTransportHandler(
            new Dispatcher([
                'tools/list'     => new ToolsListHandler($tools, $roles, $tokens),
                'tools/call'     => new ToolsCallHandler($tools, $router, $roles, $tokens),
                'resources/list' => new ResourcesListHandler($resources, $roles, $tokens, $plugins),
                'resources/read' => new ResourcesReadHandler($router, $roles, $tokens, resourceDeriver: $resources, pluginResources: $plugins),
                'prompts/list'   => new PromptsListHandler($prompts, $roles, $tokens),
                'prompts/get'    => new PromptsGetHandler($prompts, $roles, $tokens),
            ], $tokens),
            protectedResource: new ProtectedResource(self::ISSUER, self::RESOURCE),
            splits: new McpSplits(composite: 'desk=core.forms,core.people,acme.*'),
        );
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testAnAppReachesOnlyTheAreaAndLevelThePersonChose(): void
    {
        $token = $this->token('desk', 'toolset:core.forms:read');

        self::assertSame(['get_api_forms'], $this->names('desk', $token, 'tools'));
        self::assertSame(['whity-api:///api/forms'], $this->names('desk', $token, 'resources'));
        self::assertSame(['forms-help'], $this->names('desk', $token, 'prompts'));

        self::assertNull($this->tool('desk', $token, 'get_api_forms'));
        self::assertNull($this->resource('desk', $token, 'whity-api:///api/forms'));
        self::assertNull($this->prompt('desk', $token, 'forms-help'));
        self::assertSame(['GET forms', 'GET forms'], $this->ran);

        $this->ran = [];
        self::assertSame(ErrorCode::FORBIDDEN, $this->tool('desk', $token, 'post_api_forms'), 'Read does not write');
        self::assertSame(ErrorCode::FORBIDDEN, $this->tool('desk', $token, 'get_api_ous'));
        self::assertSame(ErrorCode::FORBIDDEN, $this->resource('desk', $token, 'whity-api:///api/ous'));
        self::assertSame(ErrorCode::FORBIDDEN, $this->resource('desk', $token, 'whity-plugin://acme/guide'));
        self::assertSame(ErrorCode::FORBIDDEN, $this->prompt('desk', $token, 'people-help'));
        self::assertSame(ErrorCode::FORBIDDEN, $this->prompt('desk', $token, 'people-open'));
        self::assertSame(ErrorCode::FORBIDDEN, $this->prompt('desk', $token, 'acme-help'));
        self::assertSame([], $this->ran);
    }

    public function testReadAndEditReachesTheAreasWrites(): void
    {
        self::assertNull($this->tool('desk', $this->token('desk', 'toolset:core.forms'), 'post_api_forms'));
        self::assertSame(['POST forms'], $this->ran);
    }

    /** A plugin's prompt is fixed text for the whole plugin; its resource is data and needs the plugin itself. */
    public function testAPluginsPromptComesWithAnyOfItsAreasButItsResourceDoesNot(): void
    {
        $area = $this->token('desk', 'toolset:acme.orders:read');
        self::assertSame(['acme-help'], $this->names('desk', $area, 'prompts'));
        self::assertSame([], $this->names('desk', $area, 'resources'));
        self::assertSame(ErrorCode::FORBIDDEN, $this->resource('desk', $area, 'whity-plugin://acme/guide'));
        self::assertSame([], $this->ran);

        self::assertNull($this->resource('desk', $this->token('desk', 'toolset:acme:read'), 'whity-plugin://acme/guide'));
        self::assertSame(['acme guide'], $this->ran);
    }

    /** @return array<string, array{string}> */
    public static function areasThatNameNothing(): array
    {
        return [
            'unknown'   => ['toolset:core.nowhere'],
            'malformed' => ['toolset:*'],
            'empty'     => ['toolset:'],
            'several'   => ['toolset:core.nowhere:read toolset:.* toolset::read'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('areasThatNameNothing')]
    public function testAreasThatNameNothingKnownReachNothing(string $areas): void
    {
        $token = $this->token('desk', $areas);

        self::assertSame([], $this->names('desk', $token, 'tools'));
        self::assertSame([], $this->names('desk', $token, 'resources'));
        self::assertSame([], $this->names('desk', $token, 'prompts'));
        self::assertSame(ErrorCode::FORBIDDEN, $this->tool('desk', $token, 'get_api_forms'));
        self::assertSame(ErrorCode::FORBIDDEN, $this->resource('desk', $token, 'whity-api:///api/forms'));
        self::assertSame(ErrorCode::FORBIDDEN, $this->prompt('desk', $token, 'forms-help'));
        self::assertSame([], $this->ran);
    }

    public function testATokenWithNoAreasKeepsEverythingAtItsAddress(): void
    {
        $token = $this->token('desk', '');

        self::assertCount(3, $this->names('desk', $token, 'tools'));
        self::assertCount(3, $this->names('desk', $token, 'resources'));
        self::assertCount(4, $this->names('desk', $token, 'prompts'));
        self::assertNull($this->tool('desk', $token, 'get_api_ous'));
        self::assertNull($this->resource('desk', $token, 'whity-plugin://acme/guide'));
    }

    /** What is outside a split doesn't exist there, for all three. */
    public function testASplitServesOnlyItsOwnToolsResourcesAndPrompts(): void
    {
        $token = $this->token(null, '');

        self::assertSame(['get_api_forms', 'post_api_forms'], $this->names('forms', $token, 'tools'));
        self::assertSame(['whity-api:///api/forms'], $this->names('forms', $token, 'resources'));
        self::assertSame(['forms-help'], $this->names('forms', $token, 'prompts'));

        self::assertSame(ErrorCode::METHOD_NOT_FOUND, $this->tool('forms', $token, 'get_api_ous'));
        self::assertSame(ErrorCode::RESOURCE_NOT_FOUND, $this->resource('forms', $token, 'whity-api:///api/ous'));
        self::assertSame(ErrorCode::RESOURCE_NOT_FOUND, $this->resource('forms', $token, 'whity-plugin://acme/guide'));
        self::assertSame(ErrorCode::METHOD_NOT_FOUND, $this->prompt('forms', $token, 'people-help'));
        self::assertSame(ErrorCode::METHOD_NOT_FOUND, $this->prompt('forms', $token, 'people-open'));
        self::assertSame([], $this->ran);

        self::assertNull($this->resource(null, $token, 'whity-api:///api/ous'), 'and the whole server still has it');
    }

    private function tool(?string $split, string $token, string $name): ?int
    {
        return $this->errorOf($split, $token, 'tools/call', ['name' => $name, 'arguments' => []]);
    }

    private function resource(?string $split, string $token, string $uri): ?int
    {
        return $this->errorOf($split, $token, 'resources/read', ['uri' => $uri]);
    }

    private function prompt(?string $split, string $token, string $name): ?int
    {
        return $this->errorOf($split, $token, 'prompts/get', ['name' => $name]);
    }

    /**
     * The JSON-RPC error code of the answer, or null when it was served.
     *
     * @param array<string, mixed> $params
     */
    private function errorOf(?string $split, string $token, string $method, array $params): ?int
    {
        $answer = $this->post($split, $token, $method, $params);
        if (isset($answer['error']['code'])) {
            return (int) $answer['error']['code'];
        }
        self::assertArrayHasKey('result', $answer);
        self::assertFalse($answer['result']['isError'] ?? false, (string) json_encode($answer));

        return null;
    }

    /** @return list<string> */
    private function names(?string $split, string $token, string $family): array
    {
        $answer = $this->post($split, $token, "{$family}/list", []);
        self::assertIsArray($answer['result'][$family] ?? null, (string) json_encode($answer));
        $names = array_column($answer['result'][$family], $family === 'resources' ? 'uri' : 'name');
        if ($family !== 'prompts') {
            sort($names);
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function post(?string $split, string $token, string $method, array $params): array
    {
        $body     = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
        $path     = '/mcp' . ($split !== null ? "/{$split}" : '') . '?tools=full';
        $response = $this->transport->handlePost(
            new Request('POST', $path, ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token], $body),
            $split !== null ? ['split' => $split] : [],
        );

        return (array) json_decode($response->getBody(), true);
    }

    private function token(?string $split, string $areas): string
    {
        return JWT::encode([
            'iss'   => self::ISSUER,
            'aud'   => self::RESOURCE . ($split !== null ? "/{$split}" : ''),
            'sub'   => 'sub-rana',
            'iat'   => time(),
            'exp'   => time() + 600,
            'jti'   => bin2hex(random_bytes(8)),
            'scope' => trim(self::CAPABILITIES . ' ' . $areas),
        ], $this->privatePem, 'RS256', self::KID);
    }

    private function tokens(): TokenValidator
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $this->privatePem = $pem;
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);
        $b64  = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
        $jwks = ['keys' => [['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => self::KID, 'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])]]];

        $http = $this->createStub(HttpClient::class);
        $validator = new TokenValidator(new JwtParser(str_repeat('i', 40)), $this->pdo);
        $validator->acceptOAuthAccessTokens(new OAuthAccessTokenVerifier(
            self::ISSUER,
            self::RESOURCE,
            $http,
            new JwksProvider(static fn (string $uri): array => $jwks),
            $this->pdo,
            self::ISSUER . '/jwks',
        ));

        return $validator;
    }
}
