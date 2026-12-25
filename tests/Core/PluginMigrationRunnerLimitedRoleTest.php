<?php

declare(strict_types=1);

namespace Tests\Core;

use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Core\PluginMigrationRunner;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Testing\RealEnginePdo;

/**
 * An app whose database role may read and write rows but not make tables can
 * still switch on a plugin whose tables are there. PostgreSQL only: SQLite has
 * no roles.
 */
final class PluginMigrationRunnerLimitedRoleTest extends TestCase
{
    public function testAPluginWithNothingNewToMakeNeedsNoRightToCreateTables(): void
    {
        if (!RealEnginePdo::isPostgres()) {
            self::markTestSkipped('Needs PostgreSQL (PHPUNIT_PG_DSN).');
        }

        $pdo = RealEnginePdo::make();
        $plugin = $this->createStub(PluginInterface::class);
        $plugin->method('getName')->willReturn('NothingToMake');
        $plugin->method('getMigrations')->willReturn([]);
        // Makes the tracking table, as the owner of the schema.
        self::assertSame([], (new PluginMigrationRunner($pdo))->applyForPlugin($plugin));

        $statement = $pdo->query('SELECT current_schema()');
        self::assertNotFalse($statement);
        $schema = (string) $statement->fetchColumn();
        $role = 'limited_' . bin2hex(random_bytes(6));
        $pdo->exec("CREATE ROLE {$role} NOLOGIN");
        try {
            $pdo->exec("GRANT USAGE ON SCHEMA {$schema} TO {$role}");
            $pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON core_schema_migrations TO {$role}");
            $pdo->exec("SET ROLE {$role}");

            self::assertSame([], (new PluginMigrationRunner($pdo))->applyForPlugin($plugin));
        } finally {
            $pdo->exec('RESET ROLE');
            $pdo->exec("DROP OWNED BY {$role}");
            $pdo->exec("DROP ROLE {$role}");
        }
    }
}
