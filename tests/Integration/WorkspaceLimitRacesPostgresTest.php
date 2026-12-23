<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\WorkspaceCreator;
use Whity\Core\Tenant\WorkspaceFounder;

/**
 * Two "Create workspace" requests of one person at once (WHIT-1817): the second
 * waits for the first, then counts what the first one made. SQLite lets one
 * writer in at a time, so there is nothing to prove there.
 */
final class WorkspaceLimitRacesPostgresTest extends TestCase
{
    private PDO $a;

    protected function tearDown(): void
    {
        if (isset($this->a) && $this->a->inTransaction()) {
            $this->a->rollBack();
        }
        RoleChecker::clearCache();
    }

    public function testTheLastFreePlaceIsTakenOnce(): void
    {
        $dsn = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? (getenv('PHPUNIT_PG_DSN') ?: ''));
        if ($dsn === '') {
            self::markTestSkipped('Needs PostgreSQL: two connections that write at the same time.');
        }
        $this->a = SchemaFromMigrations::make(true);
        $place = $this->a->query('SELECT current_database() AS db, current_schema() AS schema');
        self::assertNotFalse($place);
        $at = $place->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($at);
        $b = new PDO(
            (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $at['db'], $dsn),
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? (getenv('PHPUNIT_PG_USER') ?: 'whity')),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? (getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev')),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $b->exec('SET search_path TO "' . $at['schema'] . '", public');

        $settings = new SettingsService(new GlobalSettingsRepository($this->a), new TenantSettingsRepository($this->a));
        $settings->setGlobal(SettingsRegistry::WORKSPACES_SELF_CREATE_ENABLED, 'true');
        $settings->setGlobal(SettingsRegistry::WORKSPACES_MAX_OWNED_PER_PERSON, '1');
        $this->a->exec(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES ('Amro Saleh', '', false, NULL, 0, 0, 'active', NOW(), NOW())"
        );
        $pid = (int) $this->a->lastInsertId();
        $second = new WorkspaceCreator($b, new SettingsService(new GlobalSettingsRepository($b), new TenantSettingsRepository($b)));

        // The first request, stopped just before its commit.
        $founder = new WorkspaceFounder($this->a);
        $roleId = $founder->ownerRoleId();
        self::assertNotNull($roleId);
        $this->a->beginTransaction();
        $founder->lockProfile($pid);
        $founder->found($pid, 'Example Bakery', $roleId, false);

        $stopped = null;
        try {
            $second->createFor($pid, 'Example Cafe');
        } catch (\Throwable $e) {
            $stopped = $e->getCode();
        }
        self::assertSame('55P03', $stopped, 'it waits for the workspace being made (lock_not_available)');
        $this->a->commit();

        self::assertSame(WorkspaceCreator::LIMIT_REACHED, $second->createFor($pid, 'Example Cafe')['status']);
        self::assertSame(1, $second->stateFor($pid)['counted']);
    }
}
