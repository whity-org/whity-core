<?php

declare(strict_types=1);

namespace Tests\Integration\Loyalty;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Loyalty\LoyaltyAccounts;
use Whity\Core\Loyalty\LoyaltyPrograms;
use Whity\Core\Loyalty\LoyaltyRejectedException;

/**
 * Two people at two tills with the same customer (WHIT-1522): two connections to
 * one database, with the first one's entry not committed yet. The second waits,
 * then decides by what is left. SQLite lets one writer in at a time, so there is
 * nothing to prove there.
 */
final class LoyaltyRacesPostgresTest extends TestCase
{
    private const EMAD = 41;

    private PDO $a;
    private LoyaltyAccounts $first;
    private LoyaltyAccounts $second;
    private int $program;
    private int $reward;

    protected function setUp(): void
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
        $b->exec("SET lock_timeout = '300ms'");
        $this->a->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->a->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', FALSE, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->a->exec("INSERT INTO contacts (id, tenant_id, name, kind, email, mobile, is_customer, is_supplier) VALUES (41, 1, 'Emad Nasser', 'person', '', '', true, false), (42, 1, 'Awss Haddad', 'person', '', '', true, false)");
        SchemaFromMigrations::syncSequences($this->a);

        $programs = new LoyaltyPrograms(new InventoryDb($this->a));
        $this->program = $programs->create(1, ['kind' => 'stamps', 'name' => 'Coffee card', 'status' => 'live'], null)['id'];
        $this->reward = $programs->addReward(1, $this->program, ['name' => 'A free coffee', 'cost' => 9])['id'];
        $this->first = new LoyaltyAccounts(new InventoryDb($this->a), $programs);
        $this->second = new LoyaltyAccounts(new InventoryDb($b), new LoyaltyPrograms(new InventoryDb($b)));
    }

    protected function tearDown(): void
    {
        if (isset($this->a) && $this->a->inTransaction()) {
            $this->a->rollBack();
        }
    }

    public function testOneRewardsWorthIsHandedOverOnce(): void
    {
        $this->earn($this->first, 9);
        $redeem = fn (LoyaltyAccounts $at): array => $at->redeem(1, ['reward_id' => $this->reward, 'contact_id' => self::EMAD, 'checked' => 'name'], 11, true);

        $this->a->beginTransaction();
        $redeem($this->first);
        $this->assertWaits(fn () => $redeem($this->second));
        $this->a->commit();
        $this->assertRefused('not_enough', fn () => $redeem($this->second));
        self::assertSame([0, 2], $this->balanceAndEntries());
    }

    public function testStampsAddedAtOnceAllCount(): void
    {
        $this->earn($this->first, 1);
        $this->a->beginTransaction();
        $this->earn($this->first, 2);
        $this->assertWaits(fn () => $this->earn($this->second, 3));
        $this->a->commit();
        $this->earn($this->second, 3);
        self::assertSame([6, 3], $this->balanceAndEntries());
    }

    public function testAnEntryIsUndoneOnceAndNotAfterItWasUsed(): void
    {
        $entry = $this->earn($this->first, 9)['entry']['id'];
        $undo = fn (): array => $this->second->reverse(1, $entry, [], null, true);

        $this->a->beginTransaction();
        $this->first->redeem(1, ['reward_id' => $this->reward, 'contact_id' => self::EMAD, 'checked' => 'name'], 11, true);
        $this->assertWaits($undo);
        $this->a->commit();
        $this->assertRefused('used', $undo);
        self::assertSame([0, 2], $this->balanceAndEntries());
    }

    public function testTheirFirstStampAtTwoTillsMakesOneAccount(): void
    {
        $this->a->beginTransaction();
        $this->earn($this->first, 1);
        $this->assertWaits(fn () => $this->earn($this->second, 1));
        $this->a->commit();
        $this->earn($this->second, 1);
        self::assertSame([2, 2], $this->balanceAndEntries());
    }

    public function testTheSameReferenceForTwoCustomersAtOnceIsRefusedForTheSecond(): void
    {
        $earn = fn (LoyaltyAccounts $at, int $contact): array => $at->earn(1, ['program_id' => $this->program, 'contact_id' => $contact, 'points' => 1, 'external_ref' => 'till-1'], null);
        $this->a->beginTransaction();
        $earn($this->first, self::EMAD);
        $this->assertWaits(fn () => $earn($this->second, 42));
        $this->a->commit();
        $this->assertRefused('external_ref', fn () => $earn($this->second, 42));
    }

    // ---- helpers ----

    /** @return array<string, mixed> */
    private function earn(LoyaltyAccounts $at, int $points): array
    {
        return $at->earn(1, ['program_id' => $this->program, 'contact_id' => self::EMAD, 'points' => $points], null);
    }

    /** @return array{0: int, 1: int} */
    private function balanceAndEntries(): array
    {
        $stmt = $this->a->query('SELECT balance, (SELECT COUNT(*) FROM loy_entries) AS n FROM loy_accounts');
        self::assertNotFalse($stmt);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $rows);

        return [(int) $rows[0]['balance'], (int) $rows[0]['n']];
    }

    private function assertWaits(\Closure $do): void
    {
        try {
            $do();
            self::fail('it did not wait for the entry being written');
        } catch (\PDOException $e) {
            self::assertSame('55P03', $e->getCode(), $e->getMessage()); // lock_not_available
        }
    }

    private function assertRefused(string $code, \Closure $do): void
    {
        try {
            $do();
            self::fail('it was allowed');
        } catch (LoyaltyRejectedException $e) {
            self::assertSame($code, $e->extra['code'] ?? null);
        }
    }
}
