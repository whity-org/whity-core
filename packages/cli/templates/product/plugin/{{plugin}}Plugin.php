<?php

declare(strict_types=1);

namespace {{plugin}};

use {{plugin}}\Api\ItemsApi;
use {{plugin}}\Migrations\CreateItemsTable;
use {{plugin}}\Migrations\GrantItemsToAdmin;
use Whity\Sdk\Context\Service;
use Whity\Sdk\Contribute\PluginCapabilitiesInterface;
use Whity\Sdk\Contribute\PluginThemesInterface;
use Whity\Sdk\Database\WorkspaceTables;
use Whity\Sdk\PluginContext;
use Whity\Sdk\PluginFrontendInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginRequirementsInterface;

final class {{plugin}}Plugin implements
    PluginInterface,
    PluginRequirementsInterface,
    PluginCapabilitiesInterface,
    PluginFrontendInterface,
    PluginThemesInterface
{
    public function getName(): string
    {
        return '{{plugin}}';
    }

    public function getVersion(): string
    {
        return '0.1.0';
    }

    /** The plugin SDK this needs. Whity refuses to load it on an older one. */
    public function getSdkConstraint(): string
    {
        return '^{{sdkMinor}}';
    }

    public function getCoreConstraint(): string
    {
        return '';
    }

    public function getPluginDependencies(): array
    {
        return [];
    }

    public function getServices(): array
    {
        return [Service::DATABASE];
    }

    /** The tables this plugin reads and writes, each with a `tenant_id` column. */
    public function getTables(): array
    {
        return ['{{table}}_items'];
    }

    public function getPermissions(): array
    {
        return ['{{table}}_items:view', '{{table}}_items:manage'];
    }

    /** Served under /api/v1: `/api/{{slug}}/items` answers at `/api/v1/{{slug}}/items`. */
    public function getRoutes(): array
    {
        $api = new ItemsApi(
            fn (): WorkspaceTables => \Whity\app(PluginContext::class)->for($this)->database(),
        );

        return [
            [
                'method' => 'GET',
                'path' => '/api/{{slug}}/items',
                'handler' => $api->list(...),
                'requiredRole' => null,
                'requiredPermission' => '{{table}}_items:view',
            ],
            [
                'method' => 'POST',
                'path' => '/api/{{slug}}/items',
                'handler' => $api->create(...),
                'requiredRole' => null,
                'requiredPermission' => '{{table}}_items:manage',
            ],
            [
                'method' => 'PATCH',
                'path' => '/api/{{slug}}/items/{id:\d+}',
                'handler' => $api->update(...),
                'requiredRole' => null,
                'requiredPermission' => '{{table}}_items:manage',
            ],
        ];
    }

    /** A menu entry each. `screen: custom` is drawn by web/whity-web-extension.tsx. */
    public function getFrontendFeatures(): array
    {
        return [[
            'id' => '{{slug}}-items',
            'label' => ['en' => 'Items', 'ar' => 'العناصر'],
            'icon' => 'list-check',
            'group' => 'overview',
            'order' => 1,
            'screen' => 'custom',
            'requiredPermission' => '{{table}}_items:view',
        ]];
    }

    public function getThemes(): array
    {
        return [json_decode((string) file_get_contents(__DIR__ . '/themes/brand.json'), true)];
    }

    public function getHooks(): array
    {
        return [];
    }

    public function getMigrations(): array
    {
        return [CreateItemsTable::class, GrantItemsToAdmin::class];
    }
}
