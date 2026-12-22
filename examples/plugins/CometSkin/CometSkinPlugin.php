<?php

declare(strict_types=1);

namespace CometSkin;

use Whity\Sdk\Contribute\PluginSkinsInterface;
use Whity\Sdk\PluginInterface;

/** A sample product plugin that only ships its brand (docs/design/50-skins.md 11). */
final class CometSkinPlugin implements PluginInterface, PluginSkinsInterface
{
    public function getName(): string
    {
        return 'CometSkin';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getSkins(): array
    {
        return [__DIR__ . '/skin'];
    }

    public function getRoutes(): array
    {
        return [];
    }

    public function getPermissions(): array
    {
        return [];
    }

    public function getHooks(): array
    {
        return [];
    }

    public function getMigrations(): array
    {
        return [];
    }
}
