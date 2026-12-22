<?php

declare(strict_types=1);

namespace {{plugin}};

use {{plugin}}\Api\{{Records}}Api;
use {{plugin}}\Migrations\Create{{Records}}Table;
use {{plugin}}\Migrations\Grant{{Records}}ToAdmin;
use Whity\Sdk\Context\Service;
use Whity\Sdk\Contribute\PluginCapabilitiesInterface;
{{#skins}}use Whity\Sdk\Contribute\PluginSkinsInterface;
{{/skins}}{{^skins}}use Whity\Sdk\Contribute\PluginThemesInterface;
{{/skins}}use Whity\Sdk\Database\WorkspaceTables;
use Whity\Sdk\PluginContext;
use Whity\Sdk\PluginFrontendInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginRequirementsInterface;

final class {{plugin}}Plugin implements
    PluginInterface,
    PluginRequirementsInterface,
    PluginCapabilitiesInterface,
    PluginFrontendInterface,
    {{#skins}}PluginSkinsInterface{{/skins}}{{^skins}}PluginThemesInterface{{/skins}}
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
        return ['{{table}}_{{recordsTable}}'];
    }

    public function getPermissions(): array
    {
        return ['{{table}}_{{recordsTable}}:view', '{{table}}_{{recordsTable}}:manage'];
    }

    /** Served under /api/v1: `/api/{{slug}}/{{recordsSlug}}` answers at `/api/v1/{{slug}}/{{recordsSlug}}`. */
    public function getRoutes(): array
    {
        $api = new {{Records}}Api(
            fn (): WorkspaceTables => \Whity\app(PluginContext::class)->for($this)->database(),
        );

        return [
            [
                'method' => 'GET',
                'path' => '/api/{{slug}}/{{recordsSlug}}',
                'handler' => $api->list(...),
                'requiredRole' => null,
                'requiredPermission' => '{{table}}_{{recordsTable}}:view',
            ],
            [
                'method' => 'POST',
                'path' => '/api/{{slug}}/{{recordsSlug}}',
                'handler' => $api->create(...),
                'requiredRole' => null,
                'requiredPermission' => '{{table}}_{{recordsTable}}:manage',
            ],
            [
                'method' => 'PATCH',
                'path' => '/api/{{slug}}/{{recordsSlug}}/{id:\d+}',
                'handler' => $api->update(...),
                'requiredRole' => null,
                'requiredPermission' => '{{table}}_{{recordsTable}}:manage',
            ],
        ];
    }

    /** A menu entry each. `screen: custom` is drawn by web/whity-web-extension.tsx. */
    public function getFrontendFeatures(): array
    {
        return [[
            'id' => '{{slug}}-{{recordsSlug}}',
            'label' => ['en' => '{{recordsLabel}}', 'ar' => 'العناصر'],
            'icon' => 'list-check',
            'group' => 'overview',
            'order' => 1,
            'screen' => 'custom',
            'requiredPermission' => '{{table}}_{{recordsTable}}:view',
        ]];
    }

{{#skins}}    /** The product's brand: a folder with skin.json and its files. product.json names it. */
    public function getSkins(): array
    {
        return [__DIR__ . '/skin'];
    }
{{/skins}}{{^skins}}    public function getThemes(): array
    {
        return [json_decode((string) file_get_contents(__DIR__ . '/themes/brand.json'), true)];
    }
{{/skins}}
    public function getHooks(): array
    {
        return [];
    }

    public function getMigrations(): array
    {
        return [Create{{Records}}Table::class, Grant{{Records}}ToAdmin::class];
    }
}
