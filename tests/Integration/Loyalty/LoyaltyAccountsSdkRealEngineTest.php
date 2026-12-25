<?php

declare(strict_types=1);

namespace Tests\Integration\Loyalty;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\LoyaltyAccountsContract;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\SignedInPerson;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Loyalty\HostLoyaltyAccounts;
use Whity\Core\Loyalty\LoyaltyAccounts;
use Whity\Core\Loyalty\LoyaltyPrograms;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Sdk\Hooks\EventCatalogue;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Loyalty\Accounts;
use Whity\Sdk\Loyalty\LoyaltyRefused;

/**
 * Loyalty for plugins on a real database (WHIT-1576, WHIT-1577, SDK 1.212):
 * the SDK's promises, the events every write tells, and workspaces apart.
 *
 * Example Bakery (1) has the programmes; Other Bakery (2) has a contact of its own (51).
 */
final class LoyaltyAccountsSdkRealEngineTest extends TestCase
{
    use LoyaltyAccountsContract;

    private PDO $pdo;
    private LoyaltyPrograms $programs;
    private LoyaltyAccounts $accounts;
    private HookManager $hooks;
    private int $tenant = 1;
    private int $card;
    private int $coffee;
    private int $points;
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $told = [];
    /** @var list<array{0: string, 1: ?int, 2: array<string, mixed>}> */
    private array $audited = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        // The people who act: an entry keeps who wrote it, and Postgres checks they exist.
        foreach ([11 => 'Amro Saleh', 13 => 'Ahmad Khalil', 99 => 'Emad Nasser'] as $id => $name) {
            $this->pdo->exec(
                "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES ({$id}, '{$name}', 'x', FALSE, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            );
        }
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, kind, email, mobile, is_customer, is_supplier, archived_at) VALUES
             (41, 1, 'Emad Nasser', 'person', '', '+962791112223', true, false, NULL),
             (42, 1, 'Awss Haddad', 'person', '', '', true, false, NULL),
             (43, 1, 'Ibrahim Mansour', 'person', '', '', true, false, CURRENT_TIMESTAMP),
             (51, 2, 'Someone Else', 'person', '', '', true, false, NULL)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new InventoryDb($this->pdo);
        $this->hooks = new HookManager();
        foreach (EventCatalogue::names() as $name) {
            if (str_starts_with($name, 'loyalty.') && !str_ends_with($name, '.async')) {
                $this->hooks->listen($name, function (array $payload) use ($name): void {
                    $this->told[] = [$name, $payload];
                });
            }
        }
        $this->programs = new LoyaltyPrograms($db);
        $now = new DateTimeImmutable('2026-12-08 09:00:00', new DateTimeZone('UTC'));
        $this->accounts = new LoyaltyAccounts($db, $this->programs, static fn (int $t): string => 'UTC', static fn (): DateTimeImmutable => $now, null, $this->hooks);

        TenantContext::setTenantId(1);
        SignedInPerson::set(11);
        $card = $this->programs->create(1, ['kind' => 'stamps', 'name' => ['en' => 'Coffee card', 'ar' => 'بطاقة القهوة'], 'status' => 'live'], null);
        $this->card = $card['id'];
        $this->coffee = $this->programs->addReward(1, $this->card, ['name' => 'A free coffee', 'cost' => 9])['id'];
        $this->points = $this->programs->create(1, [
            'kind' => 'points', 'name' => 'Example points', 'status' => 'live', 'most_at_once' => 500,
            'earn' => ['points' => 2, 'per_amount_minor' => 100, 'currency' => 'usd'],
            'tiers' => [['name' => ['en' => 'Gold'], 'from' => 100, 'earn_percent' => 150], ['name' => ['en' => 'Silver'], 'from' => 0]],
        ], null)['id'];
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        SignedInPerson::reset();
        ActiveApiKey::reset();
    }

    private function loyalty(): Accounts
    {
        $people = [11 => [CorePermissions::LOYALTY_WRITE, CorePermissions::LOYALTY_MANAGE], 13 => [CorePermissions::LOYALTY_WRITE]];

        return new HostLoyaltyAccounts(
            $this->accounts,
            $this->programs,
            static fn (int $profileId, string $permission, int $tenantId): bool => $tenantId === 1 && in_array($permission, $people[$profileId] ?? [], true),
            fn (): int => $this->tenant,
            $this->audit(),
        );
    }

    private function audit(): AuditLoggerInterface
    {
        $audit = $this->createStub(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(function (string $action, array $context = []): void {
            $this->audited[] = [$action, $context['actor_user_id'] ?? null, $context['metadata'] ?? []];
        });

        return $audit;
    }

    private function coffeeCard(): array
    {
        return ['program' => $this->card, 'reward' => $this->coffee];
    }

    private function pointsProgram(): int
    {
        return $this->points;
    }

    /** A plugin's word that the name was checked counts only while that person makes the request (WHIT-1988). */
    public function testOnlyThePersonMakingTheRequestChecksTheName(): void
    {
        $account = $this->loyalty()->join($this->card, 41);
        $this->loyalty()->earn($account->id, 9, 'nine');
        $redeem = fn (): int => $this->loyalty()->redeem($account->id, $this->coffee, 'coffee', 11, checked: Accounts::CHECKED_NAME)->balance;

        SignedInPerson::reset();
        self::assertSame(LoyaltyRefused::PERSON_ONLY, $this->refused($redeem), 'a job acting for a person');
        SignedInPerson::set(13);
        self::assertSame(LoyaltyRefused::PERSON_ONLY, $this->refused($redeem), 'someone else\'s request');
        SignedInPerson::set(11);
        self::assertSame(LoyaltyRefused::PERSON_ONLY, $this->refused(fn () => McpCallerScope::runAs((object) ['type' => 'mcp', 'profile_id' => 11], $redeem)), 'an AI app for a person');
        ActiveApiKey::set(new ActiveApiKey(1, 1, 11, 'personal', 'Till', ['loyalty' => 'write'], null));
        self::assertSame(LoyaltyRefused::PERSON_ONLY, $this->refused($redeem), 'a person\'s API key');
        ActiveApiKey::reset();
        self::assertSame([], $this->audited);
        self::assertSame(9, $this->loyalty()->get($account->id)?->balance);

        self::assertSame([0, 0], [$redeem(), $redeem()], 'once per reference');
        self::assertSame([['loyalty.name_check.done', 11, ['entry_id', 'points']]], array_map(static fn (array $a): array => [$a[0], $a[1], array_keys($a[2])], $this->audited));
    }

    public function testEveryWriteIsToldOnceWithWhatItDid(): void
    {
        $account = $this->loyalty()->join($this->points, 42);
        $this->loyalty()->earnForSpend($account->id, 5099, 'order-1', 13);
        $this->loyalty()->earnForSpend($account->id, 5099, 'order-1', 13);
        $reward = $this->programs->addReward(1, $this->points, ['name' => 'A cake', 'cost' => 50])['id'];
        $this->loyalty()->redeem($account->id, $reward, 'cake-1', 11, checked: Accounts::CHECKED_NAME);
        $this->loyalty()->reverse('cake-1', 11);
        $this->loyalty()->reverse('order-1');

        self::assertSame(
            [Events::LOYALTY_EARNED, Events::LOYALTY_TIER_CHANGED, Events::LOYALTY_REDEEMED, Events::LOYALTY_REVERSED, Events::LOYALTY_REVERSED, Events::LOYALTY_TIER_CHANGED],
            array_column($this->told, 0),
            'a repeated reference tells nothing'
        );
        [[, $earned], [, $up], [, $redeemed], [, $back]] = $this->told;
        self::assertSame(
            ['tenant_id' => 1, 'account_id' => $account->id, 'program_id' => $this->points, 'contact_id' => 42, 'points' => 100, 'balance' => 100, 'lifetime' => 100, 'external_ref' => 'order-1', 'acting_profile_id' => 13],
            array_diff_key($earned, ['entry_id' => true])
        );
        self::assertSame([100, ['from' => 100, 'names' => ['en' => 'Gold']], 0], [$up['lifetime'], $up['tier'], $up['previous_tier']['from'] ?? null]);
        self::assertSame([-50, 50, $reward, 11], [$redeemed['points'], $redeemed['balance'], $redeemed['reward_id'], $redeemed['acting_profile_id']]);
        self::assertSame([50, 100, $redeemed['entry_id'], 'redeem', 'cake-1', 11], [$back['points'], $back['balance'], $back['reverses_entry_id'], $back['reversed_kind'], $back['reversed_external_ref'], $back['acting_profile_id']]);
        self::assertSame([0, 100], [$this->told[5][1]['tier']['from'] ?? null, $this->told[5][1]['previous_tier']['from'] ?? null], 'and back down');
        foreach ($this->told as [$name, $payload]) {
            self::assertSame(EventCatalogue::get($name)?->payload, array_keys($payload), $name . ' carries what the catalogue says');
        }
    }

    public function testTheCounterTellsTooAndAFailingListenerKeepsTheEntry(): void
    {
        $this->hooks->listen(Events::LOYALTY_EARNED, static function (): void {
            throw new \RuntimeException('a plugin broke');
        });
        $written = $this->accounts->earn(1, ['program_id' => $this->card, 'contact_id' => 41, 'points' => 1], 11);

        self::assertSame([1, [Events::LOYALTY_EARNED]], [$written['account']['balance'], array_column($this->told, 0)]);
    }

    public function testAnAccountSaysWhoseItIsForTheCounter(): void
    {
        $account = $this->loyalty()->find($this->loyalty()->join($this->card, 41)->code);

        self::assertSame(['Emad Nasser', '223'], [$account?->contactName, $account?->mobileEnd]);
        self::assertSame('', $this->loyalty()->join($this->card, 42)->mobileEnd, 'no mobile');
    }

    public function testAnotherWorkspaceIsNotThere(): void
    {
        $account = $this->loyalty()->join($this->card, 41);
        $this->loyalty()->earn($account->id, 1, 'mine');
        $this->tenant = 2;

        self::assertNull($this->loyalty()->find($account->code));
        self::assertNull($this->loyalty()->get($account->id));
        self::assertNull($this->loyalty()->reverse('mine'));
        self::assertSame(LoyaltyRefused::NOT_FOUND, $this->refused(fn () => $this->loyalty()->earn($account->id, 1, 'theirs')));
        self::assertSame(LoyaltyRefused::NOT_FOUND, $this->refused(fn () => $this->loyalty()->join($this->card, 51)));
        $this->tenant = 0;
        self::assertSame(LoyaltyRefused::NO_WORKSPACE, $this->refused(fn () => $this->loyalty()->find($account->code)));
    }
}
