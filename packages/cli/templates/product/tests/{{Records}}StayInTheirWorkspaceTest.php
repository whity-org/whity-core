<?php

declare(strict_types=1);

namespace {{plugin}}\Tests;

use {{plugin}}\Migrations\Create{{Records}}Table;
use Whity\Sdk\Tenant\TenantTableRegistry;
use Whity\Sdk\Testing\TenantIsolationConformanceTestCase;

/** Whity's own check that no table or query can reach another workspace's rows. */
final class {{Records}}StayInTheirWorkspaceTest extends TenantIsolationConformanceTestCase
{
    protected function tenantTableRegistry(): TenantTableRegistry
    {
        return TenantTableRegistry::for(['{{table}}_{{recordsTable}}' => 'The product\'s records.']);
    }

    protected function migrationsDirectory(): string
    {
        return __DIR__ . '/../plugin/Migrations';
    }

    protected function handlerSourceDirectories(): array
    {
        return [__DIR__ . '/../plugin/Api'];
    }

    protected function schemaMigrations(): array
    {
        return [new Create{{Records}}Table()];
    }
}
