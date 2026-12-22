<?php

declare(strict_types=1);

namespace {{plugin}}\Tests;

use {{plugin}}\{{plugin}}Plugin;
use PHPUnit\Framework\TestCase;

/** product.json and the plugin name the same things. */
final class ProductTest extends TestCase
{
    public function testTheProductFileMatchesThePlugin(): void
    {
        $product = json_decode((string) file_get_contents(__DIR__ . '/../product.json'), true, flags: JSON_THROW_ON_ERROR);
        $plugin = new {{plugin}}Plugin();

        self::assertSame($plugin->getName(), $product['plugin']);
        self::assertContains($product['theme'], array_column($plugin->getThemes(), 'id'));
        if (str_starts_with($product['home'], '/admin/x/{{slug}}-')) {
            self::assertContains(substr($product['home'], strlen('/admin/x/')), array_column($plugin->getFrontendFeatures(), 'id'));
        }
    }

    public function testEveryRouteAsksForAPermissionThePluginDeclares(): void
    {
        $plugin = new {{plugin}}Plugin();
        foreach ($plugin->getRoutes() as $route) {
            self::assertContains($route['requiredPermission'], $plugin->getPermissions(), $route['method'] . ' ' . $route['path']);
        }
    }
}
