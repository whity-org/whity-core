<?php

declare(strict_types=1);

namespace NeedsWorkspaceFixture;

use NeedsWorkspaceFixture\Migrations\GrantToAdmin;
use Whity\Sdk\Context\Service;
use Whity\Sdk\Contribute\PluginCapabilitiesInterface;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\PluginContext;
use Whity\Sdk\PluginFrontendInterface;
use Whity\Sdk\PluginInterface;

/**
 * Browser-test fixture (workspace-needed.spec.ts): a screen that lists a
 * workspace's records, as a new product's does. It is only opened in System,
 * where there are none to read, so its table is never made.
 */
final class Plugin implements PluginInterface, PluginCapabilitiesInterface, PluginFrontendInterface
{
    public function getName(): string
    {
        return 'NeedsWorkspaceFixture';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getServices(): array
    {
        return [Service::DATABASE];
    }

    public function getTables(): array
    {
        return ['needsworkspacefixture_records'];
    }

    public function getRoutes(): array
    {
        return [[
            'method' => 'GET',
            'path' => '/api/needsworkspacefixture/records',
            'handler' => fn (Request $request): Response => Response::json([
                'data' => \Whity\app(PluginContext::class)->for($this)->database()->select('needsworkspacefixture_records'),
            ]),
            'requiredRole' => null,
            'requiredPermission' => 'needsworkspacefixture:view',
        ]];
    }

    public function getFrontendFeatures(): array
    {
        return [[
            'id' => 'needs-workspace-fixture',
            'label' => 'Workspace records',
            'group' => 'plugins',
            'screen' => 'blocks',
            'blocks' => [['type' => 'dataList', 'source' => '/api/needsworkspacefixture/records', 'itemField' => 'name']],
            'requiredPermission' => 'needsworkspacefixture:view',
        ]];
    }

    public function getPermissions(): array
    {
        return ['needsworkspacefixture:view'];
    }

    public function getHooks(): array
    {
        return [];
    }

    public function getMigrations(): array
    {
        return [GrantToAdmin::class];
    }
}
