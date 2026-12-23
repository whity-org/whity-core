<?php

declare(strict_types=1);

namespace Tests\Integration;

use Database\Migrations\AddSplashKinds;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Database\Database;

require_once __DIR__ . '/../../database/migrations/486_add_splash_kinds.php';

/**
 * Migration 486 on real tables (WHIT-1804): the two old kinds become the new
 * ones, nothing people answered is lost, and only the free plan is limited.
 */
final class SplashKindsRealEngineTest extends TestCase
{
    public function testItGoesDownAndUpAgainWithoutLosingARow(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $db = Database::withFactory(static fn (): PDO => $pdo);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                    VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO plans (plan_key, name) VALUES ('free', 'Free'), ('team', 'Team')");

        AddSplashKinds::down($db);
        $pdo->exec("INSERT INTO splashes (id, tenant_id, kind, link) VALUES (1, 0, 'service', '/a'), (2, 0, 'news', '/b'), (3, 1, 'news', '/c')");
        $pdo->exec('INSERT INTO splash_answers (splash_id, profile_id, tenant_id) VALUES (2, 11, 0)');
        AddSplashKinds::up($db);
        AddSplashKinds::up($db);

        self::assertSame(
            [[1, 'required', '', '/a'], [2, 'offers', '', '/b'], [3, null, '', '/c']],
            array_map(static fn (array $row): array => [(int) $row['id'], $row['kind'], $row['reason'], $row['link']], $this->rows($pdo, 'SELECT id, kind, reason, link FROM splashes ORDER BY id'))
        );
        self::assertCount(1, $this->rows($pdo, 'SELECT splash_id FROM splash_answers'));
        self::assertSame(
            [['plan_key' => 'free', 'value' => 'false']],
            $this->rows($pdo, "SELECT p.plan_key, e.value FROM plan_entitlements e JOIN plans p ON p.id = e.plan_id WHERE e.entitlement_key = 'splash.hide_news'")
        );

        $this->expectException(\PDOException::class);
        $pdo->exec("INSERT INTO splashes (id, tenant_id, kind) VALUES (4, 0, 'news')");
    }

    /** @return list<array<string, mixed>> */
    private function rows(PDO $pdo, string $sql): array
    {
        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
