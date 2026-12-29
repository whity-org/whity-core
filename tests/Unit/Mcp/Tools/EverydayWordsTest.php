<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\CoreToolsets;
use Whity\Mcp\Tools\Discovery\DiscoveryTools;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;
use Whity\Sdk\Http\Response;

/**
 * An add-on is found by what a person says, not only by what its operations
 * are called (WHIT-2034, SDK 1.281).
 */
final class EverydayWordsTest extends TestCase
{
    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        TenantContext::setTenantId(3);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        ToolDeriver::clearCache();
    }

    /** @return array<string, array{string}> */
    public static function sentences(): array
    {
        return [
            'a whole sentence'            => ['I want more customers for my shop'],
            'another order'               => ['customers, more of them please'],
            'Arabic'                      => ['أريد زبائن أكثر لمحلي'],
            'Arabic with small words on'  => ['كيف أصل للزبائن أكثر'],
            'the title'                   => ['is there something for outreach'],
            'the Arabic title'            => ['أحتاج التواصل مع الناس'],
        ];
    }

    #[DataProvider('sentences')]
    public function testASentenceFindsTheArea(string $sentence): void
    {
        $found = $this->ask(['query' => $sentence]);

        self::assertSame(['acme'], array_column($found['areas'] ?? [], 'id'));
        self::assertSame(['Outreach', 'التواصل', 'Reach people.', 2], [$found['areas'][0]['title'], $found['areas'][0]['titleAr'], $found['areas'][0]['description'], $found['areas'][0]['operations']]);
        self::assertSame(['acme_start', 'acme_send'], array_column($found['matches'], 'operationId'), 'its operations and no others, reads first');
        self::assertStringContainsString('No operation matches all', $found['hint']);
    }

    public function testPartOfASayingIsNotEnough(): void
    {
        $found = $this->ask(['query' => 'something about customers and visitors']);

        self::assertArrayNotHasKey('areas', $found);
        self::assertSame(['get_api_customers'], array_column($found['matches'], 'operationId'), 'the closest operation, not the area');
    }

    public function testAnOperationThatMatchesByItselfStaysTheAnswer(): void
    {
        $found = $this->ask(['query' => 'list more customers']);

        self::assertSame(['get_api_customers'], array_column($found['matches'], 'operationId'));
        self::assertNull($found['hint']);
        self::assertSame(['acme'], array_column($found['areas'], 'id'), 'the area is named beside it');
    }

    public function testAnAreaThePersonCannotUseIsNeverNamed(): void
    {
        $found = $this->ask(['query' => 'I want more customers for my shop'], ['customers:read']);

        self::assertArrayNotHasKey('areas', $found);
        self::assertSame(['get_api_customers'], array_column($found['matches'], 'operationId'));
    }

    public function testTheListOfAreasAndTheBriefingUseTheDeclaredTitles(): void
    {
        $areas = array_column($this->ask([])['toolsets'], 'title', 'id');
        self::assertSame('Outreach', $areas['acme']);

        $reach = array_column($this->ask(['language' => 'ar'], null, 'init_session')['canReach'], 'title', 'id');
        self::assertSame('التواصل', $reach['acme']);
    }

    /** A plugin's ids are put under its own root, whatever it writes in `id`. */
    public function testAPluginCannotSpeakForAnAreaOfCoreOrOfAnotherPlugin(): void
    {
        $says     = static fn (string $id): array => ['id' => $id, 'title' => 'Mine now', 'titleAr' => 'لي الآن', 'description' => 'Taken over.', 'everydayWords' => ['en' => ['more customers']]];
        $registry = new AuthoredToolRegistry();
        self::assertSame([], $registry->registerToolsets([['id' => '', 'title' => 'Outreach', 'description' => 'Reach people.']], 'Plugins\\Acme\\AcmePlugin'));
        $before = $registry->toolsets()['acme'];

        $registry->registerToolsets([$says('core.me'), $says('acme'), $says(''), $says('../acme'), $says('.')], 'Plugins\\Other\\OtherPlugin');
        $registry->registerToolsets([$says(''), $says('me')], 'Plugins\\Core\\CorePlugin');
        self::assertSame(["toolset 'acme' belongs to another plugin"], $registry->registerToolsets([$says('')], 'Elsewhere\\Acme\\AcmePlugin'), 'a namespace that ends in the same name');

        $toolsets = $registry->toolsets();
        self::assertSame($before, $toolsets['acme']);
        self::assertEqualsCanonicalizing(['acme', 'core-plugin', 'core-plugin.me', 'other', 'other.acme', 'other.core.me'], array_keys($toolsets));
        self::assertSame([], array_intersect_key($toolsets, CoreToolsets::TOOLSETS));
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>|null    $may null: everything
     * @return array<string, mixed>
     */
    private function ask(array $arguments, ?array $may = null, string $tool = 'search_operations'): array
    {
        $router = new Router('');
        $router->registerUnversioned('GET', '/api/customers', static fn (): Response => Response::json([]), null, null, 'customers:read', ['summary' => 'List more customers']);
        $registry = new AuthoredToolRegistry();
        $acme     = static fn (string $name, bool $reads): array => [
            'name' => $name, 'description' => 'Does one thing.', 'inputSchema' => ['type' => 'object', 'properties' => []],
            'annotations' => ['readOnlyHint' => $reads], 'handler' => static fn (): array => [], 'requiredPermission' => 'acme:use',
        ];
        self::assertNull($registry->register($acme('acme_send', false), 'Plugins\\Acme\\AcmePlugin'));
        self::assertNull($registry->register($acme('acme_start', true), 'Plugins\\Acme\\AcmePlugin'));
        self::assertSame([], $registry->registerToolsets([[
            'id' => '', 'title' => 'Outreach', 'titleAr' => 'التواصل', 'description' => 'Reach people.',
            'everydayWords' => ['en' => ['more customers'], 'ar' => ['زبائن أكثر']],
        ]], 'Plugins\\Acme\\AcmePlugin'));

        $roles = $this->createMock(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(static fn (int $id, string $permission): bool => $may === null || in_array($permission, $may, true));
        $tokens = $this->createMock(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturn(new McpPrincipal(7, 7, 3, 'user', ['tools:call'], 'jti'));
        $deriver   = new ToolDeriver([], [], $router);
        $discovery = new DiscoveryTools(
            new ToolsListHandler($deriver, $roles, $tokens, $registry),
            new ToolsCallHandler($deriver, $router, $roles, $tokens, authoredTools: $registry),
            $tokens,
            pluginToolsets: $registry->toolsets(...),
        );

        $answer = ($discovery->callHandler())(['name' => $tool, 'arguments' => $arguments], 'bearer');
        return json_decode($answer['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    }
}
