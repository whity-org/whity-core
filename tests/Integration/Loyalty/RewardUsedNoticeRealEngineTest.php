<?php

declare(strict_types=1);

namespace Tests\Integration\Loyalty;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Loyalty\LoyaltyAccounts;
use Whity\Core\Loyalty\LoyaltyPrograms;
use Whity\Core\Loyalty\RewardUsedNotice;
use Whity\Sdk\Hooks\Events;

/** A customer with a sign-in is told in the app, once, when a reward was used on their card (WHIT-1988). */
final class RewardUsedNoticeRealEngineTest extends TestCase
{
    private PDO $pdo;
    private LoyaltyAccounts $accounts;
    private int $card;
    private int $coffee;
    /** @var list<array{0: int, 1: int, 2: string, 3: array<string, mixed>}> */
    private array $told = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (31, 'Emad Nasser', 'x', FALSE, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP), (11, 'Amro Saleh', 'x', FALSE, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, kind, email, mobile, is_customer, is_supplier, profile_id) VALUES
             (41, 1, 'Emad Nasser', 'person', '', '', true, false, 31), (42, 1, 'Awss Haddad', 'person', '', '', true, false, NULL)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);
        $db = new InventoryDb($this->pdo);
        $notice = new RewardUsedNotice($db, static fn (int $t): string => 'Example Bakery', static fn (int $t): string => 'example-bakery', function (int $tenantId, int $profileId, string $type, array $options): void {
            $this->told[] = [$tenantId, $profileId, $type, $options];
        });
        $hooks = new HookManager();
        $hooks->listen(Events::LOYALTY_REDEEMED, static function (array $data) use ($notice): void {
            $notice->tell($data);
        });
        $programs = new LoyaltyPrograms($db);
        $this->card = $programs->create(1, ['kind' => 'stamps', 'name' => 'Coffee card', 'status' => 'live'], null)['id'];
        $this->coffee = $programs->addReward(1, $this->card, ['name' => ['en' => 'A free coffee', 'ar' => 'قهوة مجانية'], 'cost' => 2])['id'];
        $this->accounts = new LoyaltyAccounts($db, $programs, hooks: $hooks);
    }

    private function use(int $contactId): void
    {
        $this->accounts->earn(1, ['program_id' => $this->card, 'contact_id' => $contactId, 'points' => 2], null);
        $redeem = ['reward_id' => $this->coffee, 'contact_id' => $contactId, 'checked' => 'name', 'external_ref' => 'till-' . $contactId];
        $this->accounts->redeem(1, $redeem, 11, true);
        self::assertTrue($this->accounts->redeem(1, $redeem, 11, true)['repeated']);
    }

    public function testTheCustomerIsToldOnceInTheAppOnly(): void
    {
        $this->use(41);

        self::assertCount(1, $this->told, 'not for the stamps, and not again for a retry');
        [$tenantId, $profileId, $type, $options] = $this->told[0];
        self::assertSame([1, 31, 'loyalty.reward_used'], [$tenantId, $profileId, $type]);
        self::assertSame([['in_app'], false], [$options['channels'], $options['push']], 'no email, text message or push');
        self::assertSame('You used a reward: A free coffee', $options['subject']);
        self::assertStringContainsString('Example Bakery', $options['body']);
        self::assertStringContainsString('قهوة مجانية', $options['data']['subjectAr']);
        self::assertSame('/@example-bakery/loyalty', $options['data']['url']);
        $entry = $this->pdo->query("SELECT id FROM loy_entries WHERE kind = 'redeem'");
        self::assertNotFalse($entry);
        self::assertSame((int) $entry->fetchColumn(), $options['data']['entry_id']);
        self::assertSame(['en' => 'A free coffee', 'ar' => 'قهوة مجانية'], $options['data']['reward_names']);
        self::assertSame(['name' => 'Example Bakery', 'handle' => 'example-bakery'], $options['data']['workspace']);
    }

    public function testSomeoneWithNoSignInIsNotTold(): void
    {
        $this->use(42);

        self::assertSame([], $this->told);
    }
}
