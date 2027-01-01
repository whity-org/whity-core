<?php

declare(strict_types=1);

namespace Tests\Integration\Loyalty;

use Database\Migrations\CreateLoyalty;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\LoyaltyApiHandler;
use Whity\Api\ReportsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Loyalty\LoyaltyAccounts;
use Whity\Core\Loyalty\LoyaltyExpiryJob;
use Whity\Core\Loyalty\LoyaltyPrograms;
use Whity\Core\Loyalty\LoyaltyReportSource;
use Whity\Core\Loyalty\RedeemCheck;
use Whity\Core\Ou\OuReachResolver;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\ResourceRoleAssignmentRepository;
use Whity\Core\RBAC\ResourceTypeRegistry;
use Whity\Core\Report\InvalidReportQueryException;
use Whity\Core\Report\ReportAssembler;
use Whity\Core\Report\ReportColumn;
use Whity\Core\Report\ReportSourceRegistry;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Render\DocumentRenderer;

/**
 * Loyalty against the real schema, through its API (WHIT-1522, design section 45
 * §11, MK.29): setting up, collecting, handing over a reward with no order,
 * undoing, expiry, tiers, what the ledger refuses, and who may do what.
 *
 * Example Bakery (tenant 1) is in Amman, two or three hours ahead of UTC.
 */
final class LoyaltyRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AHMAD = 13;
    private const EMAD = 41;
    private const AWSS = 42;
    private const ELSEWHERE = 51;

    private PDO $pdo;
    private LoyaltyAccounts $accounts;
    private LoyaltyApiHandler $api;
    private DateTimeImmutable $now;
    private int $actor = self::AMRO;
    private int $tenant = 1;
    /** @var list<string> */
    private array $audited = [];
    /** @var array<string, array{0: ?int, 1: ?int, 2: array<string, mixed>}> by action, the last time it was kept: who, on what, and what else */
    private array $kept = [];
    /** @var array<string, string> what the caller's token says beyond the person */
    private array $as = ['type' => 'access'];

    protected function setUp(): void
    {
        // The permission cache is the worker's: another test's roles must not answer for these.
        RoleChecker::clearCache();
        $this->now = new DateTimeImmutable('2026-12-04 09:00:00', new DateTimeZone('UTC'));
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (101, 'runs', '', 1, CURRENT_TIMESTAMP), (102, 'counter', '', 1, CURRENT_TIMESTAMP)");
        $grant = "INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT %d, id, CURRENT_TIMESTAMP FROM permissions WHERE name = '%s'";
        foreach ([[101, CorePermissions::LOYALTY_READ], [102, CorePermissions::LOYALTY_READ], [101, CorePermissions::LOYALTY_WRITE], [101, CorePermissions::LOYALTY_MANAGE], [102, CorePermissions::LOYALTY_WRITE]] as [$role, $permission]) {
            $this->pdo->exec(sprintf($grant, $role, $permission));
        }
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 1, 101, 'active', 'member', CURRENT_TIMESTAMP), (13, 1, 102, 'active', 'member', CURRENT_TIMESTAMP)");
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, kind, email, mobile, is_customer, is_supplier) VALUES
             (41, 1, 'Emad Nasser', 'person', '', '+962791112223', true, false),
             (42, 1, 'Awss Haddad', 'person', 'awss@example.com', '', true, false),
             (51, 2, 'Someone Else', 'person', '', '+962791112223', true, false)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new InventoryDb($this->pdo);
        $programs = new LoyaltyPrograms($db);
        $check = new RedeemCheck(new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)));
        $this->accounts = new LoyaltyAccounts($db, $programs, static fn (int $t): string => $t === 1 ? 'Asia/Amman' : 'UTC', fn (): DateTimeImmutable => $this->now, null, null, $check->asksName(...));
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;
        $audit = $this->createStub(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(function (string $action, array $context = []): void {
            $this->audited[] = $action . ' ' . ($context['metadata']['name'] ?? '');
            $this->kept[$action] = [$context['actor_user_id'] ?? null, $context['target_id'] ?? null, $context['metadata'] ?? []];
        });
        $this->api = new LoyaltyApiHandler($programs, $this->accounts, new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry), $audit, $check);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        $_GET = [];
    }

    // ── the coffee card ──────────────────────────────────────────────────

    public function testTheTenthCoffeeIsFreeAndNoOrderIsNeeded(): void
    {
        [$card, $coffee] = $this->coffeeCard();
        self::assertSame(['Coffee card', ['ar' => 'بطاقة القهوة', 'en' => 'Coffee card'], 'live', 10, 1], [$card['name'], $card['names'], $card['status'], $card['most_at_once'], count($this->ok('program', [], ['id' => $card['id']])['rewards'])]);

        // A walk-in with no sign-in: the first stamp joins them.
        $seen = $this->ok('contact', [], ['id' => self::EMAD]);
        self::assertSame([null, false], [$seen['programs'][0]['account'], $seen['programs'][0]['rewards'][0]['ready']]);
        $first = $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 8, 'note' => 'From the paper card']);
        self::assertSame([8, 8, 'earn', 'Amro Saleh'], [$first['account']['balance'], $first['account']['lifetime'], $first['entry']['kind'], $first['entry']['by']['name']]);
        self::assertMatchesRegularExpression('/^[A-Z2-9]{8}$/', $first['account']['code']);

        $short = $this->refused(409, 'not_enough', 'redeem', ['reward_id' => $coffee['id'], 'contact_id' => self::EMAD]);
        self::assertSame([8, 9], [$short['balance'], $short['cost']]);
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 1]);
        self::assertTrue($this->ok('contact', [], ['id' => self::EMAD])['programs'][0]['rewards'][0]['ready']);

        $given = $this->did('redeem', ['reward_id' => $coffee['id'], 'contact_id' => self::EMAD, 'checked' => 'name']);
        self::assertSame([0, 9, -9, ['en' => 'A free coffee']], [$given['account']['balance'], $given['account']['lifetime'], $given['entry']['points'], $given['entry']['reward_names']]);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM loy_entries WHERE subject_id IS NOT NULL'));

        // What was handed over keeps the name it had.
        $this->ok('updateReward', ['name' => 'A large coffee', 'cost' => 8], ['id' => $coffee['id']]);
        $member = $this->ok('account', [], ['id' => $given['account']['id']]);
        self::assertSame([['en' => 'A free coffee'], null, null], array_column($member['entries'], 'reward_names'));
        self::assertFalse($member['more']);
        self::assertSame(['loyalty.program.created Coffee card', 'loyalty.reward.created A free coffee', 'loyalty.name_check.done ', 'loyalty.reward.changed A large coffee'], $this->audited);
    }

    public function testASecondTapOrARetryCountsOnce(): void
    {
        [$card, $coffee] = $this->coffeeCard();
        $earn = ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 9, 'external_ref' => 'till-1'];
        $first = $this->did('earn', $earn);
        $again = $this->call('earn', $earn);
        self::assertSame([200, $first['entry']['id'], 9], [$again['status'], $again['body']['data']['entry']['id'], $again['body']['data']['account']['balance']]);

        $this->refused(409, 'external_ref', 'earn', ['contact_id' => self::AWSS] + $earn);
        $this->refused(409, 'external_ref', 'redeem', ['reward_id' => $coffee['id'], 'contact_id' => self::EMAD, 'external_ref' => 'till-1']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM loy_entries'));
    }

    // ── the name check before a reward (WHIT-1988) ───────────────────────

    public function testARewardWaitsUntilTheNameIsChecked(): void
    {
        [$card, $coffee] = $this->coffeeCard();
        $redeem = ['reward_id' => $coffee['id'], 'contact_id' => self::EMAD, 'external_ref' => 'till-2'];
        // Earning never needs it, and nobody is asked their name for a reward they can't have.
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 8]);
        $this->refused(409, 'not_enough', 'redeem', $redeem);
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 1]);
        self::assertSame('name', $this->ok('contact', [], ['id' => self::EMAD])['redeem_check']);

        $asked = $this->refused(409, 'needs_check', 'redeem', $redeem);
        self::assertSame(['Emad Nasser', '223'], [$asked['name'], $asked['mobile_end']]);
        foreach (['photo', true, ''] as $other) {
            self::assertSame(422, $this->call('redeem', $redeem + ['checked' => $other])['status']);
        }
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM loy_entries WHERE kind = 'redeem'"));

        $given = $this->did('redeem', $redeem + ['checked' => 'name']);
        self::assertSame(0, $given['account']['balance']);
        self::assertSame([200, $given['entry']['id']], [($again = $this->call('redeem', $redeem))['status'], $again['body']['data']['entry']['id']], 'a retry answers what was handed over');
    }

    public function testTheNameCheckIsTurnedOffForOneWorkspaceAndThatIsRecorded(): void
    {
        [$card, $coffee] = $this->coffeeCard();
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 9]);
        $this->audited = [];
        self::assertSame(['redeem_check' => 'name'], $this->ok('settings'), 'on until someone turns it off');
        foreach ([['redeem_check' => 'never'], []] as $wrong) {
            self::assertSame(422, $this->call('updateSettings', $wrong)['status']);
        }
        $this->ok('updateSettings', ['redeem_check' => 'name']);
        self::assertSame([], $this->audited, 'nothing changed');

        self::assertSame(['redeem_check' => 'off'], $this->ok('updateSettings', ['redeem_check' => 'off']));
        self::assertSame('off', $this->ok('contact', [], ['id' => self::EMAD])['redeem_check']);
        $this->did('redeem', ['reward_id' => $coffee['id'], 'contact_id' => self::EMAD]);
        $this->ok('updateSettings', ['redeem_check' => 'name']);
        self::assertSame(['loyalty.name_check.off', 'loyalty.name_check.on'], array_map(trim(...), $this->audited));

        $this->ok('updateSettings', ['redeem_check' => 'off']);
        $this->tenant = 2;
        self::assertSame(['redeem_check' => 'name'], $this->ok('settings'));
    }

    /** An AI app or an API key may hand nothing over on its own word, and never turns the check off or on. */
    public function testAnAppOrAKeyNeitherChecksTheNameNorTurnsTheCheckOff(): void
    {
        [$card, $coffee] = $this->coffeeCard();
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 9]);
        $redeem = ['reward_id' => $coffee['id'], 'contact_id' => self::EMAD];
        $this->audited = [];
        foreach ([['type' => 'mcp'], ['type' => 'mcp', 'principal_kind' => 'agent'], ['type' => 'api_key'], ['type' => 'access', 'principal_kind' => 'app'], []] as $machine) {
            $this->as = $machine;
            foreach ([$redeem, $redeem + ['checked' => 'name']] as $data) {
                self::assertArrayNotHasKey('name', $this->refused(403, 'person_only', 'redeem', $data));
            }
            foreach (['off', 'name'] as $check) {
                $answer = $this->call('updateSettings', ['redeem_check' => $check]);
                self::assertSame([403, 'person_only', LoyaltyApiHandler::PERSON_CHANGES_CHECK], [$answer['status'], $answer['body']['details']['code'], $answer['body']['error']]);
            }
        }
        $this->as = ['type' => 'access'];
        self::assertSame(['redeem_check' => 'name'], $this->ok('settings'));
        self::assertSame([], $this->audited);

        $this->did('redeem', $redeem + ['checked' => 'name', 'external_ref' => 'till-9']);
        self::assertSame(200, $this->call('redeem', $redeem + ['checked' => 'name', 'external_ref' => 'till-9'])['status']);
        self::assertSame(['loyalty.name_check.done '], $this->audited, 'who checked is kept, once, without the customer\'s name');

        // Where a person turned the check off, an app hands over a reward without claiming that anyone asked.
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 9]);
        $this->ok('updateSettings', ['redeem_check' => 'off']);
        $this->as = ['type' => 'api_key'];
        $this->refused(403, 'person_only', 'redeem', $redeem + ['checked' => 'name']);
        $this->did('redeem', $redeem);
    }

    public function testAnInstallationWideValueTurnsTheCheckOffForNobody(): void
    {
        (new GlobalSettingsRepository($this->pdo))->set(SettingsRegistry::LOYALTY_REDEEM_CHECK, 'off');
        self::assertSame(['redeem_check' => 'name'], $this->ok('settings'));
        $this->ok('updateSettings', ['redeem_check' => 'off']);
        self::assertSame(['redeem_check' => 'off'], $this->ok('settings'), 'this workspace chose it');
        $this->tenant = 2;
        self::assertSame(['redeem_check' => 'name'], $this->ok('settings'));
    }

    /** The routes' own permissions: whoever only hands rewards over can't turn the check off. */
    public function testTurningTheCheckOffNeedsLoyaltyManage(): void
    {
        $needs = [];
        foreach (\Whity\OpenAPI\LoyaltyApiSchemas::routes() as $route) {
            $needs[$route['method'] . ' ' . $route['path']] = $route['requiredPermission'];
        }
        self::assertSame([CorePermissions::LOYALTY_READ, CorePermissions::LOYALTY_MANAGE], [$needs['GET /api/loyalty/settings'], $needs['PATCH /api/loyalty/settings']]);
        $index = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');
        self::assertMatchesRegularExpression('~/api/loyalty/settings\',\s+\[\$loyaltyHandler, \'updateSettings\'\], null, null, CorePermissions::LOYALTY_MANAGE\)~', $index);
        self::assertTrue(SettingsRegistry::isOwnScreen(SettingsRegistry::LOYALTY_REDEEM_CHECK), 'the general settings page refuses it');
    }

    // ── points, tiers and expiry ─────────────────────────────────────────

    public function testAPurchaseEarnsPointsAndMoreInAHigherTier(): void
    {
        $points = $this->ok('createProgram', ['kind' => 'points', 'name' => 'Example points', 'status' => 'live', 'most_at_once' => 500,
            'earn' => ['points' => 2, 'per_amount_minor' => 100, 'currency' => 'usd'],
            'tiers' => [['name' => ['en' => 'Gold', 'ar' => 'ذهبي'], 'from' => 100, 'earn_percent' => 150], ['name' => 'Silver', 'from' => 0]],
        ]);
        self::assertSame(['USD', [0, 100]], [$points['earn']['currency'], array_column($points['tiers'], 'from')]);

        $earn = fn (int $amount): array => ['program_id' => $points['id'], 'contact_id' => self::EMAD, 'amount_minor' => $amount];
        $first = $this->did('earn', $earn(5099)); // $50.99: 2 for each whole dollar
        self::assertSame([100, 'Gold', null], [$first['account']['balance'], $first['account']['tier']['names']['en'], $first['account']['next_tier']]);
        self::assertSame(30, $this->did('earn', $earn(1000))['entry']['points'], 'half as much again in Gold');
        self::assertSame('amount_minor', $this->refused(422, 'too_little', 'earn', $earn(99))['field']);
        self::assertSame('amount_minor', $this->refused(422, 'too_much', 'earn', $earn(100_000))['field'], 'more than anyone may add at once');
        self::assertSame('points', $this->refused(422, 'how_many', 'earn', $earn(100) + ['points' => 3])['field']);
        self::assertSame('points', $this->refused(422, 'number_range', 'earn', ['points' => 501, 'amount_minor' => null] + $earn(0))['field']);

        // Undoing what was earned takes the tier back too.
        $this->did('reverse', [], ['id' => $first['entry']['id']]);
        self::assertSame([30, 30, 'Silver', 'Gold'], self::pick($this->ok('account', [], ['id' => $first['account']['id']])));
    }

    public function testPointsLastToTheEndOfTheirLastDayWhereTheWorkspaceIs(): void
    {
        [$card, $coffee] = $this->coffeeCard(['expire_days' => 30]);
        $first = $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 9]);
        self::assertSame(['points' => 9, 'on' => '2027-01-03'], $first['account']['expires_next']);
        self::assertSame('2027-01-03 21:00:00', substr((string) $this->scalar('SELECT expires_at FROM loy_entries'), 0, 19), 'midnight in Amman');

        $this->now = new DateTimeImmutable('2027-01-02 09:00:00', new DateTimeZone('UTC'));
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 2]);
        $this->ok('updateProgram', ['expire_days' => null], ['id' => $card['id']]);
        self::assertSame(0, $this->expire(), 'their last day is not over, and the change counts from now on');

        // Past midnight there, before the job: already not theirs to use.
        $this->now = new DateTimeImmutable('2027-01-03 21:00:00', new DateTimeZone('UTC'));
        self::assertSame(2, $this->ok('account', [], ['id' => $first['account']['id']])['balance']);
        $this->refused(409, 'not_enough', 'redeem', ['reward_id' => $coffee['id'], 'contact_id' => self::EMAD]);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM loy_entries WHERE kind = \'redeem\' OR kind = \'earn\' AND points = 9'), 'a refusal writes nothing');

        self::assertSame(9, $this->expire());
        self::assertSame(0, $this->expire(), 'once');
        $now = $this->ok('account', [], ['id' => $first['account']['id']]);
        self::assertSame([2, 11, 'expire', -9, null], [$now['balance'], $now['lifetime'], $now['entries'][0]['kind'], $now['entries'][0]['points'], $now['entries'][0]['by']]);
        $this->refused(409, 'expired', 'reverse', [], ['id' => $first['entry']['id']]);
        $this->refused(409, 'not_undone', 'reverse', [], ['id' => $now['entries'][0]['id']]);
    }

    // ── undoing and correcting ───────────────────────────────────────────

    public function testUndoingIsANewEntryAndHappensOnce(): void
    {
        [$card, $coffee] = $this->coffeeCard();
        $earned = $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 9]);
        $given = $this->did('redeem', ['reward_id' => $coffee['id'], 'contact_id' => self::EMAD, 'checked' => 'name']);
        $this->refused(409, 'used', 'reverse', [], ['id' => $earned['entry']['id']]);

        $undone = $this->did('reverse', ['note' => 'Wrong customer'], ['id' => $given['entry']['id']]);
        self::assertSame([9, 9, $given['entry']['id']], [$undone['account']['balance'], $undone['entry']['points'], $undone['entry']['reverses_entry_id']]);
        $this->refused(409, 'undone', 'reverse', [], ['id' => $given['entry']['id']]);
        self::assertSame([false, true, false], array_column($this->ok('entries', [], ['id' => $given['account']['id']])['entries'], 'reversed'));
        self::assertSame([self::AMRO, $undone['account']['id'], ['entry_id' => $undone['entry']['id'], 'points' => 9]], $this->kept['loyalty.entry.undone'], 'ids only: no name, no note');
        $this->did('reverse', [], ['id' => $earned['entry']['id']]);
        self::assertSame([0, 0], array_slice(self::pick($this->ok('account', [], ['id' => $given['account']['id']])), 0, 2));
    }

    public function testStaffUndoTheirOwnForADayAndAManagerAnyones(): void
    {
        [$card] = $this->coffeeCard();
        $earn = ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 1];
        $byAmro = $this->did('earn', $earn)['entry']['id'];
        $this->actor = self::AHMAD;
        $this->refused(403, 'not_yours', 'reverse', [], ['id' => $byAmro]);
        $byAhmad = $this->did('earn', $earn)['entry']['id'];
        $another = $this->did('earn', $earn)['entry']['id'];
        $this->did('reverse', [], ['id' => $byAhmad]);

        $this->now = $this->now->modify('+25 hours');
        $this->refused(403, 'not_yours', 'reverse', [], ['id' => $another]);
        $this->actor = self::AMRO;
        $this->did('reverse', [], ['id' => $another]);
    }

    public function testABalanceIsCorrectedWithAReasonAndNeverBelowNothing(): void
    {
        [$card] = $this->coffeeCard();
        $id = $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 3])['account']['id'];
        self::assertSame('note', $this->refused(422, 'no_reason', 'adjust', ['points' => 2], ['id' => $id])['field']);
        self::assertSame('points', $this->refused(422, 'only_have', 'adjust', ['points' => -4, 'note' => 'x'], ['id' => $id])['field']);
        $up = $this->did('adjust', ['points' => 20, 'note' => 'Lost paper card'], ['id' => $id]);
        self::assertSame([23, 3, 'Lost paper card'], [$up['account']['balance'], $up['account']['lifetime'], $up['entry']['note']]);
        self::assertSame([self::AMRO, $id, ['entry_id' => $up['entry']['id'], 'points' => 20]], $this->kept['loyalty.balance.corrected'], 'ids only: no name, no note');
        self::assertSame(0, $this->did('adjust', ['points' => -23, 'note' => 'Closed'], ['id' => $id])['account']['balance']);
    }

    // ── a programme's life ───────────────────────────────────────────────

    public function testAProgrammeIsDraftedLivePausedAndEnded(): void
    {
        [$card, $coffee] = $this->coffeeCard(['status' => 'draft']);
        $earn = ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 9];
        $redeem = ['reward_id' => $coffee['id'], 'contact_id' => self::EMAD, 'checked' => 'name'];
        $this->refused(409, 'not_live', 'earn', $earn);
        self::assertSame([], $this->ok('contact', [], ['id' => self::EMAD])['programs']);

        $this->ok('updateProgram', ['status' => 'live'], ['id' => $card['id']]);
        $this->did('earn', $earn);
        $this->did('earn', $earn);
        self::assertSame('status', $this->refused(422, 'already_seen', 'updateProgram', ['status' => 'draft'], ['id' => $card['id']])['field']);
        self::assertSame('kind', $this->refused(422, 'kind_fixed', 'updateProgram', ['kind' => 'points'], ['id' => $card['id']])['field']);

        $this->ok('updateProgram', ['status' => 'paused'], ['id' => $card['id']]);
        $this->refused(409, 'not_live', 'earn', $earn);
        $this->did('redeem', $redeem);

        $this->ok('updateProgram', ['status' => 'ended'], ['id' => $card['id']]);
        $this->refused(409, 'not_given', 'redeem', $redeem);
        self::assertFalse($this->ok('contact', [], ['id' => self::EMAD])['programs'][0]['rewards'][0]['ready']);

        $this->ok('updateProgram', ['status' => 'live'], ['id' => $card['id']]);
        $this->actor = self::AMRO;
        $this->ok('updateReward', ['archived' => true], ['id' => $coffee['id']]);
        $this->refused(409, 'not_given', 'redeem', $redeem);
        self::assertSame([], $this->ok('program', [], ['id' => $card['id']])['rewards']);
    }

    public function testWhatDoesntLookRightIsRefusedAndNamed(): void
    {
        $card = ['kind' => 'stamps', 'name' => 'Card'];
        foreach ([
            'kind' => ['program_kind', ['kind' => 'cash'] + $card],
            'name' => ['text_empty', ['name' => ' '] + $card],
            'earn' => [null, $card + ['earn' => ['points' => 1, 'per_amount_minor' => 100, 'currency' => 'USD']]],
            'earn.currency' => ['currency_wrong', ['kind' => 'points', 'name' => 'P', 'earn' => ['points' => 1, 'per_amount_minor' => 100, 'currency' => 'dollars']]],
            'tiers.1.from' => ['tiers_same', $card + ['tiers' => [['name' => 'A', 'from' => 0], ['name' => 'B', 'from' => 0]]]],
            'most_at_once' => ['number_range', $card + ['most_at_once' => '5']],
            'expire_days' => ['number_range', $card + ['expire_days' => 0]],
            'status' => [null, $card + ['status' => 'open']],
        ] as $field => [$code, $data]) {
            self::assertSame($field, $this->refused(422, $code, 'createProgram', $data)['field'] ?? null);
        }
        [$made] = $this->coffeeCard();
        self::assertSame('cost', $this->refused(422, 'number_range', 'addReward', ['name' => 'Free', 'cost' => 0], ['id' => $made['id']])['field']);
    }

    // ── who collects ─────────────────────────────────────────────────────

    public function testACustomerIsFoundByNameMobileOrCode(): void
    {
        [$card] = $this->coffeeCard();
        $emad = $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 1])['account'];
        $this->now = $this->now->modify('+1 minute');
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::AWSS, 'points' => 1]);

        $find = function (string $q, string ...$more): array {
            $_GET = ['q' => $q] + $more;

            return array_column(array_column($this->call('accounts')['body']['data'], 'contact'), 'name');
        };
        self::assertSame(['Awss Haddad', 'Emad Nasser'], $find(''), 'the latest first');
        self::assertSame(['Emad Nasser'], $find('emad'));
        self::assertSame(['Emad Nasser'], $find('0791 112 223'), 'a mobile as it is said');
        self::assertSame(['Emad Nasser'], $find(strtolower(substr($emad['code'], 0, 4)) . '-' . substr($emad['code'], 4)));
        self::assertSame([], $find('%'));
        $_GET = ['limit' => '1', 'offset' => '1'];
        $page = $this->call('accounts')['body'];
        self::assertSame(['Emad Nasser', 2], [$page['data'][0]['contact']['name'], $page['meta']['total']]);
        $_GET = ['program_id' => 'x'];
        self::assertSame(422, $this->call('accounts')['status']);
    }

    public function testAnArchivedContactDoesntJoinAndOneWhoCollectsKeepsTheirs(): void
    {
        [$card] = $this->coffeeCard();
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 9]);
        $this->pdo->exec('UPDATE contacts SET archived_at = CURRENT_TIMESTAMP WHERE tenant_id = 1');
        $this->refused(409, 'archived', 'earn', ['program_id' => $card['id'], 'contact_id' => self::AWSS, 'points' => 1]);
        $_GET = [];
        self::assertTrue($this->call('accounts')['body']['data'][0]['contact']['archived']);
    }

    // ── another workspace ────────────────────────────────────────────────

    public function testAnotherWorkspacesRecordsAreNotThere(): void
    {
        [$card, $coffee] = $this->coffeeCard();
        $mine = $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 9]);
        $earn = ['program_id' => $card['id'], 'contact_id' => self::ELSEWHERE, 'points' => 1];
        $this->refused(404, null, 'earn', $earn);
        $this->refused(404, null, 'contact', [], ['id' => self::ELSEWHERE]);

        $this->tenant = 2;
        $before = $this->scalar('SELECT COUNT(*) FROM loy_entries');
        foreach ([
            ['program', [], $card['id']], ['updateProgram', ['name' => 'Mine'], $card['id']], ['addReward', ['name' => 'R', 'cost' => 1], $card['id']],
            ['updateReward', ['cost' => 1], $coffee['id']], ['account', [], $mine['account']['id']], ['entries', [], $mine['account']['id']],
            ['adjust', ['points' => 5, 'note' => 'x'], $mine['account']['id']], ['contact', [], self::EMAD], ['reverse', [], $mine['entry']['id']],
            ['earn', $earn, 0], ['redeem', ['reward_id' => $coffee['id'], 'contact_id' => self::ELSEWHERE], 0],
        ] as [$method, $data, $id]) {
            self::assertSame(404, $this->call($method, $data, ['id' => $id])['status'], $method);
        }
        self::assertSame([], $this->ok('programs'));
        self::assertSame(0, $this->call('accounts')['body']['meta']['total']);
        self::assertSame($before, $this->scalar('SELECT COUNT(*) FROM loy_entries'));
        self::assertSame('Coffee card', $this->scalar('SELECT name FROM loy_programs'));

        // The same reference in another workspace is another reference.
        $other = $this->ok('createProgram', ['kind' => 'stamps', 'name' => 'Theirs', 'status' => 'live']);
        $this->did('earn', ['program_id' => $other['id'], 'contact_id' => self::ELSEWHERE, 'points' => 1, 'external_ref' => 'a']);
        $this->tenant = 1;
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 1, 'external_ref' => 'a']);
    }

    // ── the ledger itself ────────────────────────────────────────────────

    public function testAnEntryCantBeChangedOrDeleted(): void
    {
        [$card] = $this->coffeeCard();
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 1]);
        foreach ([
            'UPDATE loy_entries SET points = 100',
            "UPDATE loy_entries SET note = 'changed'",
            'UPDATE loy_entries SET created_by_profile_id = 13',
            'DELETE FROM loy_entries',
        ] as $sql) {
            try {
                $this->pdo->exec($sql);
                self::fail('it was allowed: ' . $sql);
            } catch (\PDOException $e) {
                self::assertStringContainsString('append-only', $e->getMessage());
            }
        }
        try {
            $this->pdo->exec('UPDATE loy_accounts SET balance = -1');
            self::fail('a balance went below nothing');
        } catch (\PDOException) {
        }
        // Deleting a person blanks who did it and keeps the entry.
        $this->pdo->exec('UPDATE loy_entries SET created_by_profile_id = NULL');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM loy_entries WHERE points = 1'));
    }

    public function testAnEntryKeepsTheBranchOfWhoWroteIt(): void
    {
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug, created_at) VALUES (71, 1, 'Downtown', 'downtown', CURRENT_TIMESTAMP), (72, 1, 'Airport', 'airport', CURRENT_TIMESTAMP)");
        $this->pdo->exec('UPDATE memberships SET ou_id = 71 WHERE profile_id = 11');
        [$card] = $this->coffeeCard();
        $earn = ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 1];
        $this->did('earn', $earn);
        // Someone who moves changes what comes next, not what was.
        $this->pdo->exec('UPDATE memberships SET ou_id = 72 WHERE profile_id = 11');
        $this->did('earn', $earn);
        $this->actor = self::AHMAD;
        $this->did('earn', $earn);
        $branches = function (): array {
            $stmt = $this->pdo->query('SELECT ou_id FROM loy_entries ORDER BY id');
            self::assertNotFalse($stmt);

            return array_map(static fn (mixed $v): ?int => $v === null ? null : (int) $v, $stmt->fetchAll(PDO::FETCH_COLUMN));
        };
        self::assertSame([71, 72, null], $branches());
        try {
            $this->pdo->exec('UPDATE loy_entries SET ou_id = 72 WHERE ou_id = 71');
            self::fail('an entry moved to another branch');
        } catch (\PDOException $e) {
            self::assertStringContainsString('append-only', $e->getMessage());
        }
        // Deleting a branch blanks it and keeps the entry.
        $this->pdo->exec('UPDATE loy_entries SET ou_id = NULL WHERE ou_id = 71');
        self::assertSame([null, 72, null], $branches());
    }

    // ── how it is doing (WHIT-1524) ──────────────────────────────────────

    public function testTheReportsCountWhatWasGivenAndHandedOverByDayBranchAndPerson(): void
    {
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug, created_at) VALUES (71, 1, 'Downtown', 'downtown', CURRENT_TIMESTAMP)");
        $this->pdo->exec('UPDATE memberships SET ou_id = 71 WHERE profile_id = 11');
        $at = fn (string $utc): DateTimeImmutable => $this->now = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        $at('2026-12-01 20:59:59'); // still 1 December in Amman
        [$card, $coffee] = $this->coffeeCard(['expire_days' => 30]);
        $cake = $this->ok('addReward', ['name' => 'A cake', 'cost' => 50], ['id' => $card['id']]);
        $earn = ['program_id' => $card['id'], 'contact_id' => self::EMAD];
        $this->did('earn', $earn + ['points' => 9]);
        $at('2026-12-01 21:00:00'); // midnight: 2 December
        $this->did('redeem', ['reward_id' => $coffee['id'], 'contact_id' => self::EMAD, 'checked' => 'name']);
        $this->actor = self::AHMAD;
        $this->did('earn', ['contact_id' => self::AWSS, 'points' => 3] + $earn);
        $mistake = $this->did('earn', ['contact_id' => self::AWSS, 'points' => 7] + $earn);
        $this->did('reverse', [], ['id' => $mistake['entry']['id']]);
        $at('2026-12-04 09:00:00');

        // joined, customers, came back, given, rewards, used, expired
        self::assertSame([['2026-12-02', 'Coffee card', 1, 2, 1, 3, 1, 9, 0], ['2026-12-01', 'Coffee card', 1, 1, 0, 9, 0, 0, 0]], array_map(array_values(...), $this->report(LoyaltyReportSource::DAYS)));
        self::assertSame([[2, 2, 0, 12, 1, 9, 0]], array_map(static fn (array $r): array => array_slice(array_values($r), 1), $this->report(LoyaltyReportSource::PROGRAMS)));
        self::assertSame([['Downtown', 1, 9, 1, 9], ['No branch', 1, 3, 0, 0]], self::counts($this->report(LoyaltyReportSource::BRANCHES)));
        self::assertSame([['Ahmad Khalil', 1, 3, 0, 0], ['Amro Saleh', 1, 9, 1, 9]], self::counts($this->report(LoyaltyReportSource::STAFF)), 'by name, whoever gave more');
        self::assertSame([], $this->report(LoyaltyReportSource::STAFF, ['from' => '2026-12-03']));

        self::assertSame([['A free coffee', 'Coffee card', 9, 1, 9, '2026-12-02'], ['A cake', 'Coffee card', 50, 0, 0, null]], array_map(array_values(...), $this->report(LoyaltyReportSource::REWARDS)));
        $this->actor = self::AMRO;
        $this->ok('updateReward', ['archived' => true], ['id' => $cake['id']]);
        self::assertCount(1, $this->report(LoyaltyReportSource::REWARDS), 'a reward no longer given and never taken');

        self::assertSame([
            ['Awss Haddad', '', 'Coffee card', '2026-12-02', 1, 0, 3, '2026-12-02'],
            ['Emad Nasser', '+962791112223', 'Coffee card', '2026-12-01', 1, 1, 0, '2026-12-02'],
        ], array_map(array_values(...), $this->report(LoyaltyReportSource::CUSTOMERS)));
        self::assertSame([['Awss Haddad', '', 'Coffee card', '2027-01-01', 3, 3]], array_map(array_values(...), $this->report(LoyaltyReportSource::EXPIRING)));
        self::assertSame([], $this->report(LoyaltyReportSource::EXPIRING, ['to' => '2026-12-31']), 'their last day is the day after');
        self::assertCount(1, $this->report(LoyaltyReportSource::EXPIRING, ['from' => '2027-01-01', 'to' => '2027-01-01']));

        $at('2027-01-01 21:00:00');
        self::assertSame([], $this->report(LoyaltyReportSource::EXPIRING));
        self::assertSame(3, $this->expire());
        self::assertSame([['2027-01-02', 'Coffee card', 0, 0, 0, 0, 0, 0, 3]], array_map(array_values(...), $this->report(LoyaltyReportSource::DAYS)));

        $this->tenant = 2;
        foreach (LoyaltyReportSource::ALL as $report) {
            self::assertSame([], $this->report($report, ['from' => '2026-12-01', 'to' => '2027-01-31']), $report);
        }
    }

    public function testAReportRefusesDatesItCantUse(): void
    {
        foreach ([['from' => '4 December'], ['to' => '2026-02-30'], ['from' => '2026-12-05', 'to' => '2026-12-04'], ['from' => '2025-12-04', 'to' => '2026-12-05']] as $query) {
            try {
                $this->report(LoyaltyReportSource::DAYS, $query);
                self::fail((string) json_encode($query));
            } catch (InvalidReportQueryException $e) {
                self::assertContains($e->field, ['from', 'to']);
            }
        }
        self::assertSame([], $this->report(LoyaltyReportSource::DAYS, ['from' => '2025-12-05', 'to' => '2026-12-05']), 'a year, and a day for a leap year');
    }

    public function testAReportIsReadOnScreenWithTheSourcesOwnPermission(): void
    {
        [$card] = $this->coffeeCard();
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 2]);
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::AWSS, 'points' => 2]);
        $languages = new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter());
        $sources = new ReportSourceRegistry();
        foreach (LoyaltyReportSource::ALL as $report) {
            $sources->registerCoreSource($report, $this->source($report));
        }
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;
        $settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
        $db = Database::withFactory(static fn (): PDO => $pdo);
        $handler = new ReportsApiHandler(
            $sources,
            new ReportAssembler($this->createStub(DocumentRenderer::class), new ServerLabels($languages)),
            new RoleChecker($db, $registry),
            $settings,
            new OuReachResolver($pdo, new ResourceRoleAssignmentRepository($pdo, new ResourceTypeRegistry())),
            $languages,
        );
        $get = function (string $source, string $query = '', int $who = self::AMRO) use ($handler): array {
            TenantContext::reset();
            TenantContext::setTenantId(1);
            $request = new Request('GET', '/api/v1/reports/' . $source . '/rows' . $query, [], '');
            $request->user = (object) ['profile_id' => $who];
            $response = $handler->table($request, ['source' => $source]);

            return [$response->getStatusCode(), json_decode($response->getBody(), true)];
        };
        [$status, $body] = $get('loyalty_days', '?from=2026-12-01&to=2026-12-04');
        self::assertSame([200, 'Loyalty by day, 2026-12-01 – 2026-12-04', ['key' => 'day', 'label' => 'Day', 'type' => 'date'], 1, false], [$status, $body['data']['title'], $body['data']['columns'][0], $body['data']['total_rows'], $body['data']['truncated']]);
        self::assertSame(['2026-12-04', 4], [$body['data']['rows'][0]['day'], $body['data']['rows'][0]['given']]);
        [$status, $body] = $get('loyalty_days', '?from=today');
        self::assertSame([422, ['field' => 'from', 'code' => 'date_wrong']], [$status, $body['details']]);
        self::assertSame(404, $get('nothing')[0]);

        self::assertSame([200, 200, 404], [$get('loyalty_staff')[0], $get('loyalty_branches', '', self::AHMAD)[0], $get('loyalty_staff', '', self::AHMAD)[0]], 'who gave what is for the people who run it');

        $settings->setTenant(1, SettingsRegistry::DOCUMENTS_FLOW_MAX_TABLE_ROWS, '1');
        $cut = $get('loyalty_customers')[1]['data'];
        self::assertSame([1, 2, true], [count($cut['rows']), $cut['total_rows'], $cut['truncated']]);
    }

    public function testTheMigrationGoesDownAndUpAgain(): void
    {
        $pdo = $this->pdo;
        $db = Database::withFactory(static fn (): PDO => $pdo);
        [$card] = $this->coffeeCard();
        CreateLoyalty::up($db);
        self::assertSame('Coffee card', $this->scalar('SELECT name FROM loy_programs WHERE id = ' . $card['id']), 'run twice, it changes nothing');

        CreateLoyalty::down($db);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM permissions WHERE name LIKE 'loyalty:%' AND name NOT LIKE 'loyalty:referrals:%'"));
        CreateLoyalty::down($db);
        CreateLoyalty::up($db);
        self::assertSame(3, (int) $this->scalar("SELECT COUNT(*) FROM permissions WHERE name LIKE 'loyalty:%' AND name NOT LIKE 'loyalty:referrals:%'"));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM loy_programs'));
        $holds = "SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE p.name = '%s'";
        self::assertSame($this->scalar(sprintf($holds, 'contacts:read')), $this->scalar(sprintf($holds, 'loyalty:write')));
        self::assertSame($this->scalar(sprintf($holds, 'settings:write')), $this->scalar(sprintf($holds, 'loyalty:manage')));
        [$card] = $this->coffeeCard();
        $this->did('earn', ['program_id' => $card['id'], 'contact_id' => self::EMAD, 'points' => 1]);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @param value-of<LoyaltyReportSource::ALL> $report */
    private function source(string $report): LoyaltyReportSource
    {
        $labels = new ServerLabels(new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter()));

        return new LoyaltyReportSource($report, new InventoryDb($this->pdo), $labels, static fn (int $t): string => $t === 1 ? 'Asia/Amman' : 'UTC', fn (): DateTimeImmutable => $this->now);
    }

    /**
     * @param value-of<LoyaltyReportSource::ALL> $report
     * @param array<string, string> $query
     * @return list<array<string, mixed>>
     */
    private function report(string $report, array $query = []): array
    {
        $bound = $this->source($report)->withQuery($query, 'en');
        $may = static fn (string $permission, ?int $ou = null): bool => true;
        $rows = $bound->rows($this->tenant, $this->actor, $may, static fn (int $ou): bool => true, 100);
        self::assertSame(count($rows), $bound->total($this->tenant, $this->actor, $may, static fn (int $ou): bool => true));
        foreach ($rows as $row) {
            self::assertSame(array_map(static fn (ReportColumn $c): string => $c->key, $bound->columns('en')), array_keys($row));
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<list<mixed>> without the programme
     */
    private static function counts(array $rows): array
    {
        return array_map(static fn (array $r): array => array_values(array_diff_key($r, ['programme' => 1])), $rows);
    }

    /**
     * @param array<string, mixed> $more
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} nine stamps, and the tenth coffee is free
     */
    private function coffeeCard(array $more = []): array
    {
        $card = $this->ok('createProgram', $more + ['kind' => 'stamps', 'name' => ['en' => 'Coffee card', 'ar' => 'بطاقة القهوة'], 'status' => 'live']);

        return [$card, $this->ok('addReward', ['name' => 'A free coffee', 'cost' => 9], ['id' => $card['id']])];
    }

    private function expire(): int
    {
        $done = (new LoyaltyExpiryJob($this->accounts))->handle([]);
        self::assertSame(0, $done['failed']);

        return $done['points'];
    }

    /**
     * @param array<string, mixed> $member
     * @return array{0: int, 1: int, 2: ?string, 3: ?string}
     */
    private static function pick(array $member): array
    {
        return [$member['balance'], $member['lifetime'], $member['tier']['names']['en'] ?? null, $member['next_tier']['names']['en'] ?? null];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, int> $params
     * @return array<array-key, mixed>
     */
    private function ok(string $method, array $data = [], array $params = []): array
    {
        $answer = $this->call($method, $data, $params);
        self::assertContains($answer['status'], [200, 201], (string) json_encode($answer['body']));

        return $answer['body']['data'];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, int> $params
     * @return array{account: array<string, mixed>, entry: array<string, mixed>}
     */
    private function did(string $method, array $data, array $params = []): array
    {
        $answer = $this->call($method, $data, $params);
        self::assertSame(201, $answer['status'], (string) json_encode($answer['body']));

        return $answer['body']['data'];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, int> $params
     * @return array<string, mixed>
     */
    private function refused(int $status, ?string $code, string $method, array $data, array $params = []): array
    {
        $answer = $this->call($method, $data, $params);
        self::assertSame([$status, $code], [$answer['status'], $answer['body']['details']['code'] ?? null], (string) json_encode($answer['body']));

        return $answer['body']['details'] ?? [];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, int> $params
     * @return array{status: int, body: array<string, mixed>}
     */
    private function call(string $method, array $data = [], array $params = []): array
    {
        TenantContext::reset();
        TenantContext::setTenantId($this->tenant);
        $request = new Request($data === [] ? 'GET' : 'POST', '/api/v1/loyalty', ['Content-Type' => 'application/json'], $data === [] ? '' : (string) json_encode($data));
        $request->user = (object) (['profile_id' => $this->actor] + $this->as);
        $response = $params === [] ? $this->api->{$method}($request) : $this->api->{$method}($request, array_map(strval(...), $params));
        $body = json_decode($response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
