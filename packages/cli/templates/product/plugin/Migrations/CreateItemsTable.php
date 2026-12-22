<?php

declare(strict_types=1);

namespace {{plugin}}\Migrations;

use Whity\Sdk\MigrationInterface;

final class CreateItemsTable implements MigrationInterface
{
    public function up(\PDO $pdo): void
    {
        $pdo->exec('
            CREATE TABLE IF NOT EXISTS {{table}}_items (
                id SERIAL PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                name VARCHAR(200) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT \'open\',
                created_at TIMESTAMP NOT NULL DEFAULT (NOW())
            )
        ');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_{{table}}_items_tenant ON {{table}}_items(tenant_id)');
    }

    public function down(\PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS {{table}}_items');
    }
}
