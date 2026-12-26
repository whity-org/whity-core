<?php

declare(strict_types=1);

namespace Tests\Integration\Loyalty;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ReferralsApiHandler;
use Whity\Core\Catalogue\IssuedCoupons;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Loyalty\LoyaltyAccounts;
use Whity\Core\Loyalty\LoyaltyPrograms;
use Whity\Core\Loyalty\LoyaltyRejectedException;
use Whity\Core\Loyalty\Referrals\HostReferrals;
use Whity\Core\Loyalty\Referrals\Referrals;
use Whity\Core\Loyalty\Referrals\ReferralSettings;
use Whity\Core\Loyalty\Referrals\ReferralsInboxSource;
use Whity\Core\Loyalty\Referrals\ReferralsReportSource;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Loyalty\Referral;
use Whity\Sdk\Testing\FakeReferrals;

/**
 * Customer referrals against the real schema (WHIT-1551): a friend joins with
 * a customer's code, buys, and both get their perks; and every way the
 * programme refuses to be gamed.
 *
 * Example Bakery (tenant 1) is in Amman and counts in USD.
 */
final class ReferralsRealEngineTest extends TestCase
{
    private const AMRO = 11;      // staff, runs loyalty
    private const AHMAD = 13;     // staff at the counter
    private const EMAD = 41;      // a regular, no sign-in
    private const AWSS = 42;      // a customer with a sign-in
    private const IBRAHIM = 43;   // a customer with a sign-in
    private const SAME_EMAIL = 44;
    private const SAME_MOBILE = 45;
    private const SAME_PROFILE = 46;
    private const STAFF_CONTACT = 47;
    private const SHARED_PHONE = 48;
    private const FRIEND = 50;
    private const FRIEND_TWO = 52;
    private const FRIEND_THREE = 53;

    private PDO $pdo;
    private DateTimeImmutable $now;
    private LoyaltyPrograms $programs;
    private LoyaltyAccounts $accounts;
    private IssuedCoupons $coupons;
    private Referrals $referrals;
    /** @var list<array<string, mixed>> */
    private array $fired = [];
    private int $invoiceId = 900;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-04 09:00:00', new DateTimeZone('UTC'));
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (21, 'Ibrahim Mansour', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (22, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (23, 'Example Friend', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (101, 'runs', '', 1, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 1, 101, 'active', 'member', CURRENT_TIMESTAMP), (13, 1, 101, 'active', 'member', CURRENT_TIMESTAMP)");
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, kind, email, mobile, profile_id, is_customer, is_supplier) VALUES
             (41, 1, 'Emad Nasser', 'person', '', '+962791112223', NULL, true, false),
             (42, 1, 'Awss Haddad', 'person', 'awss@example.com', '', 22, true, false),
             (43, 1, 'Ibrahim Mansour', 'person', '', '+962790000001', 21, true, false),
             (44, 1, 'Awss H.', 'person', 'awss@example.com', '', NULL, true, false),
             (45, 1, 'Emad N.', 'person', '', '+962791112223', NULL, true, false),
             (46, 1, 'Ibrahim at the till', 'person', '', '', 21, true, false),
             (47, 1, 'Ahmad Khalil', 'person', '', '', 13, true, false),
             (48, 1, 'Example Neighbour', 'person', '', '+962795556667', NULL, true, false),
             (49, 1, 'Example Neighbour again', 'person', '', '+962795556667', NULL, true, false),
             (50, 1, 'Example Friend', 'person', 'friend@example.com', '', 23, true, false),
             (52, 1, 'Second Friend', 'person', '', '', NULL, true, false),
             (53, 1, 'Third Friend', 'person', '', '', NULL, true, false),
             (51, 2, 'Someone Else', 'person', '', '', NULL, true, false)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new InventoryDb($this->pdo);
        $clock = fn (): DateTimeImmutable => $this->now;
        $zone = static fn (int $t): string => $t === 1 ? 'Asia/Amman' : 'UTC';
        $this->programs = new LoyaltyPrograms($db);
        $this->accounts = new LoyaltyAccounts($db, $this->programs, $zone, $clock);
        $this->coupons = new IssuedCoupons($db, static fn (int $t): string => 'USD', $clock);
        $this->referrals = new Referrals(
            $db,
            new ReferralSettings($db, $this->programs, static fn (int $t): string => 'USD'),
            $this->accounts,
            $this->coupons,
            $zone,
            function (int $tenantId, array $payload): void {
                $this->fired[] = $payload;
            },
            $clock,
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        $_GET = [];
    }

    // ── the happy path ───────────────────────────────────────────────────

    public function testAFriendJoinsBuysAndBothGetTheirStampsWhenAllowed(): void
    {
        $card = $this->switchOn(['approval' => 'allowed', 'point_value_minor' => 100]);
        $code = $this->referrals->codeFor(1, self::EMAD)['code'];
        self::assertMatchesRegularExpression('/^[A-Z2-9]{8}$/', $code);
        self::assertSame($code, $this->referrals->codeFor(1, self::EMAD)['code'], 'The same code comes back while it lasts');

        $joined = $this->referrals->attribute(1, strtolower($code), self::FRIEND, null, 'link');
        self::assertSame('joined', $joined['result']);

        $id = $this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 2500));
        self::assertSame($joined['attribution_id'], $id);
        $got = $this->referrals->get(1, (int) $id);
        self::assertSame(['rewarded', false, 500, 'Emad Nasser', 'Example Friend'], [$got['status'], $got['awaiting_approval'], $got['cost_minor'], $got['referrer']['name'], $got['friend']['name']]);
        self::assertSame([3, 2], [$this->balance($card, self::EMAD), $this->balance($card, self::FRIEND)]);
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM loy_entries WHERE subject_type = 'referral' AND funded_by_tenant_id = 1"));

        // referral.qualified went out once, before the perks.
        self::assertCount(1, $this->fired);
        self::assertSame([self::EMAD, self::FRIEND, 'qualified', 'invoice', 2500, 'USD'], [
            $this->fired[0]['referrer_contact_id'], $this->fired[0]['friend_contact_id'], $this->fired[0]['status'],
            $this->fired[0]['subject_type'], $this->fired[0]['amount_minor'], $this->fired[0]['currency'],
        ]);

        // A second payment gives nothing more.
        self::assertNull($this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 2500)));
        self::assertSame([3, 2], [$this->balance($card, self::EMAD), $this->balance($card, self::FRIEND)]);

        $mine = $this->referrals->forCustomer(1, self::EMAD, null);
        self::assertSame([$code, 1, 1], [$mine['code'], $mine['joined'], $mine['rewarded']]);
    }

    public function testAskFirstWaitsForAPersonAndShowsInTheirInbox(): void
    {
        $card = $this->switchOn(['approval' => 'ask_first']);
        $id = $this->join(self::EMAD, self::FRIEND);
        $this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 1500));
        self::assertSame(['qualified', true], [$this->referrals->get(1, $id)['status'], $this->referrals->get(1, $id)['awaiting_approval']]);
        self::assertSame(0, $this->balance($card, self::EMAD));

        $inbox = new ReferralsInboxSource($this->referrals, static fn (int $profile, string $permission, int $tenant): bool => $profile === self::AMRO && $permission === CorePermissions::LOYALTY_REFERRALS_MANAGE);
        self::assertSame([1, 0], [$inbox->count(1, self::AMRO, true), $inbox->count(1, self::AHMAD, true)]);
        $item = $inbox->list(1, self::AMRO, true, 10, 0)[0];
        self::assertSame(['referral_waiting', 'Emad Nasser', 'Example Friend'], [$item->meta['text'], $item->meta['referrer'], $item->meta['friend']]);
        self::assertSame([], $inbox->list(1, self::AHMAD, true, 10, 0));
        self::assertSame(1, $this->referrals->list(1, 'waiting', null, 50, 0)['total']);

        $given = $this->referrals->approve(1, $id, self::AMRO);
        self::assertSame(['rewarded', false], [$given['status'], $given['awaiting_approval']]);
        self::assertSame([3, 2], [$this->balance($card, self::EMAD), $this->balance($card, self::FRIEND)]);
        self::assertSame(0, $inbox->count(1, self::AMRO, true));
        $this->notWaiting(fn () => $this->referrals->approve(1, $id, self::AMRO));

        // Declining another one gives nothing and says why.
        $other = $this->join(self::IBRAHIM, self::FRIEND_TWO);
        $this->referrals->invoicePaid(1, $this->paid(self::FRIEND_TWO, 1500));
        $declined = $this->referrals->decline(1, $other, self::AMRO);
        self::assertSame(['rejected', 'declined'], [$declined['status'], $declined['reject_reason']]);
        self::assertSame(0, $this->balance($card, self::IBRAHIM));
        $this->notWaiting(fn () => $this->referrals->decline(1, $other, self::AMRO));
    }

    public function testWithApprovalOffAQualifiedFriendGetsNothingByThemselves(): void
    {
        $card = $this->switchOn(['approval' => 'off']);
        $id = $this->join(self::EMAD, self::FRIEND);
        $this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 1500));
        self::assertSame(['qualified', false], [$this->referrals->get(1, $id)['status'], $this->referrals->get(1, $id)['awaiting_approval']]);
        self::assertSame([0, 0], [$this->balance($card, self::EMAD), $this->balance($card, self::FRIEND)]);
        $this->notWaiting(fn () => $this->referrals->approve(1, $id, self::AMRO));
    }

    // ── the fraud guards ─────────────────────────────────────────────────

    public function testNothingJoinsWhileReferralsAreOff(): void
    {
        $this->switchOn();
        $code = $this->referrals->codeFor(1, self::EMAD)['code'];
        $this->referrals->settings()->update(1, ['enabled' => false], self::AMRO);
        self::assertSame(['result' => 'rejected', 'reason' => 'off', 'attribution_id' => null], $this->referrals->attribute(1, $code, self::FRIEND, null, 'link'));
        $this->referrals->opened(1, $code);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM referral_events WHERE kind = 'opened'"));
    }

    public function testAnUnknownAnExpiredAndARevokedCodeAllLookTheSame(): void
    {
        $this->switchOn(['code_valid_days' => 7]);
        $old = $this->referrals->codeFor(1, self::EMAD)['code'];
        $unknown = $this->referrals->attribute(1, 'ZZZZ2222', self::FRIEND, null, 'link');

        $this->now = $this->now->modify('+8 days');
        $expired = $this->referrals->attribute(1, $old, self::FRIEND, null, 'link');
        self::assertNull($this->referrals->find(1, $old));

        // Asking again makes a new code and revokes the old one for good.
        $new = $this->referrals->codeFor(1, self::EMAD)['code'];
        self::assertNotSame($old, $new);
        $revoked = $this->referrals->attribute(1, $old, self::FRIEND, null, 'link');

        $answer = ['result' => 'rejected', 'reason' => 'bad_code', 'attribution_id' => null];
        self::assertSame([$answer, $answer, $answer], [$unknown, $expired, $revoked]);
        // Another workspace's code is unknown here.
        self::assertNull($this->referrals->find(2, $new));
        self::assertSame('joined', $this->referrals->attribute(1, $new, self::FRIEND, null, 'link')['result']);
    }

    public function testNobodyCanReferThemselves(): void
    {
        $this->switchOn();
        self::assertSame('self', $this->refusal(self::EMAD, self::EMAD), 'the same contact');
        self::assertSame('self', $this->refusal(self::AWSS, self::SAME_EMAIL), 'the same email');
        self::assertSame('self', $this->refusal(self::EMAD, self::SAME_MOBILE), 'the same mobile');
        self::assertSame('self', $this->refusal(self::IBRAHIM, self::SAME_PROFILE), 'the same sign-in');
        self::assertSame('self', $this->refusal(self::FRIEND, self::FRIEND_TWO, 23), 'the sign-in the friend joined with');
    }

    public function testStaffNeverEarnAsReferrers(): void
    {
        $this->switchOn();
        self::assertSame('staff', $this->refusal(self::STAFF_CONTACT, self::FRIEND));
    }

    public function testAMobileAnotherCustomerHasCannotJoinAgain(): void
    {
        $this->switchOn();
        self::assertSame('phone_taken', $this->refusal(self::EMAD, self::SHARED_PHONE));
    }

    public function testSomeoneWhoAlreadyBoughtIsNotANewFriend(): void
    {
        $this->switchOn();
        $this->paid(self::FRIEND, 1000);
        self::assertSame('already_customer', $this->refusal(self::EMAD, self::FRIEND, null, 'counter'));
        // A draft or void invoice is not a purchase.
        $this->invoice(self::FRIEND_TWO, 1000, 'USD', 'draft');
        self::assertSame('joined', $this->referrals->attribute(1, $this->referrals->codeFor(1, self::EMAD)['code'], self::FRIEND_TWO, null, 'counter')['result']);
    }

    public function testAFriendHasOneReferrerAndTheFirstKeepsThem(): void
    {
        $this->switchOn();
        $this->join(self::EMAD, self::FRIEND);
        self::assertSame('already_referred', $this->refusal(self::IBRAHIM, self::FRIEND));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM referral_attributions'));
    }

    public function testEveryRefusalIsLoggedWithItsReasonAndTheCounterCountsAnInvite(): void
    {
        $this->switchOn();
        $this->refusal(self::EMAD, self::EMAD);
        $this->referrals->attribute(1, 'NOPE2222', self::FRIEND, null, 'counter', self::AHMAD);
        self::assertSame(['bad_code', 'self'], array_column($this->referrals->refusals(1), 'reason'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM referral_events WHERE kind = 'entered' AND created_by_profile_id = 13"));
        $this->referrals->opened(1, 'NOPE2222');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM referral_events WHERE kind = 'opened'"), 'A bad code opened is not counted');
        $this->referrals->opened(1, $this->referrals->codeFor(1, self::EMAD)['code']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM referral_events WHERE kind = 'opened'"));
    }

    public function testTheMonthlyCapStopsTheNextFriendUntilNextMonth(): void
    {
        $card = $this->switchOn(['approval' => 'allowed', 'monthly_cap' => 1]);
        $first = $this->join(self::EMAD, self::FRIEND);
        $second = $this->join(self::EMAD, self::FRIEND_TWO);
        $this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 1500));
        $this->referrals->invoicePaid(1, $this->paid(self::FRIEND_TWO, 1500));
        self::assertSame(['rewarded', null], [$this->referrals->get(1, $first)['status'], $this->referrals->get(1, $first)['reject_reason']]);
        self::assertSame(['rejected', 'monthly_cap'], [$this->referrals->get(1, $second)['status'], $this->referrals->get(1, $second)['reject_reason']]);
        self::assertSame(3, $this->balance($card, self::EMAD));

        // The next month in Amman is a fresh month.
        $this->now = new DateTimeImmutable('2026-12-31 22:30:00', new DateTimeZone('UTC'));
        $third = $this->join(self::EMAD, self::FRIEND_THREE);
        $this->referrals->invoicePaid(1, $this->paid(self::FRIEND_THREE, 1500));
        self::assertSame('rewarded', $this->referrals->get(1, $third)['status']);
        self::assertSame(6, $this->balance($card, self::EMAD));
    }

    public function testAFriendWhoBuysTooLateNeverQualifies(): void
    {
        $card = $this->switchOn(['approval' => 'allowed', 'qualify_days' => 30]);
        $id = $this->join(self::EMAD, self::FRIEND);
        $this->now = $this->now->modify('+31 days');
        self::assertNull($this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 1500)));
        self::assertSame(['rejected', 'too_late'], [$this->referrals->get(1, $id)['status'], $this->referrals->get(1, $id)['reject_reason']]);
        self::assertSame(0, $this->balance($card, self::EMAD));
    }

    public function testASmallPurchaseOrAnotherCurrencyOrAPurchaseDoesNotCount(): void
    {
        $this->switchOn(['approval' => 'allowed', 'min_amount_minor' => 1000]);
        $id = $this->join(self::EMAD, self::FRIEND);
        self::assertNull($this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 999)));
        self::assertNull($this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 5000, 'EUR')));
        self::assertNull($this->referrals->invoicePaid(1, ['kind' => 'purchase', 'invoice_id' => 1, 'contact_id' => self::FRIEND, 'total_minor' => 5000, 'currency' => 'USD']));
        self::assertSame('joined', $this->referrals->get(1, $id)['status']);
        self::assertSame($id, $this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 1000)));
    }

    // ── taking perks back ────────────────────────────────────────────────

    public function testARefundTakesBackWhatIsLeftEvenWhenSomeWasSpent(): void
    {
        $card = $this->switchOn(['approval' => 'allowed']);
        $treat = $this->programs->addReward(1, $card, ['name' => 'A biscuit', 'cost' => 2]);
        $id = $this->join(self::EMAD, self::FRIEND);
        $invoice = $this->paid(self::FRIEND, 1500);
        $this->referrals->invoicePaid(1, $invoice);
        $this->accounts->redeem(1, ['reward_id' => $treat['id'], 'contact_id' => self::EMAD, 'checked' => 'name'], self::AHMAD, true);
        self::assertSame([1, 2], [$this->balance($card, self::EMAD), $this->balance($card, self::FRIEND)]);

        // A part refund that leaves enough changes nothing.
        $this->pdo->exec("UPDATE acc_invoices SET credited_minor = 400 WHERE id = {$invoice['invoice_id']}");
        $this->referrals->invoiceCredited(1, $invoice['invoice_id']);
        self::assertSame('rewarded', $this->referrals->get(1, $id)['status']);

        $this->pdo->exec("UPDATE acc_invoices SET credited_minor = 1500, status = 'credited' WHERE id = {$invoice['invoice_id']}");
        $this->referrals->invoiceCredited(1, $invoice['invoice_id']);
        self::assertSame('reversed', $this->referrals->get(1, $id)['status']);
        self::assertSame([0, 0], [$this->balance($card, self::EMAD), $this->balance($card, self::FRIEND)]);

        // Twice is once.
        $this->referrals->invoiceCredited(1, $invoice['invoice_id']);
        self::assertSame(0, (int) $this->scalar("SELECT SUM(balance) FROM loy_accounts WHERE program_id = {$card}"));
    }

    public function testABouncedChequeTakesBackAndAWaitingOneSimplyEnds(): void
    {
        $card = $this->switchOn(['approval' => 'allowed']);
        $id = $this->join(self::EMAD, self::FRIEND);
        $invoice = $this->paid(self::FRIEND, 1500);
        $this->referrals->invoicePaid(1, $invoice);
        $this->referrals->invoiceUnpaid(1, $invoice['invoice_id']);
        self::assertSame(['reversed', 0, 0], [$this->referrals->get(1, $id)['status'], $this->balance($card, self::EMAD), $this->balance($card, self::FRIEND)]);

        $this->referrals->settings()->update(1, ['approval' => 'ask_first'], self::AMRO);
        $waiting = $this->join(self::IBRAHIM, self::FRIEND_TWO);
        $second = $this->paid(self::FRIEND_TWO, 1500);
        $this->referrals->invoicePaid(1, $second);
        $this->referrals->invoiceUnpaid(1, $second['invoice_id']);
        self::assertSame(['reversed', false], [$this->referrals->get(1, $waiting)['status'], $this->referrals->get(1, $waiting)['awaiting_approval']]);
        $this->notWaiting(fn () => $this->referrals->approve(1, $waiting, self::AMRO));
    }

    // ── coupons ──────────────────────────────────────────────────────────

    public function testADiscountIsACouponForASignInAndTheRefundRevokesIt(): void
    {
        $this->switchOn([
            'approval' => 'allowed',
            'referrer_perk' => ['kind' => 'discount', 'amount_minor' => 500, 'valid_days' => 30],
            'friend_perk' => ['kind' => 'discount', 'percent_bp' => 1000, 'valid_days' => 30],
        ]);
        // Emad has no sign-in, so his side can't hold a coupon; the friend's can.
        $id = $this->join(self::EMAD, self::FRIEND);
        $invoice = $this->paid(self::FRIEND, 3000);
        $this->referrals->invoicePaid(1, $invoice);
        $friendCoupon = $this->coupons->find(1, 'referral.friend', $id);
        self::assertNotNull($friendCoupon);
        self::assertSame([23, 1000, 'FRIEND'], [$friendCoupon->profileId, $friendCoupon->percentBp, substr($friendCoupon->code, 0, 6)]);
        self::assertNull($this->coupons->find(1, 'referral.referrer', $id));
        self::assertSame(['no_sign_in'], array_column($this->referrals->refusals(1), 'reason'));
        self::assertSame(300, $this->referrals->get(1, $id)['cost_minor'], '10% of what the friend paid');

        // Ibrahim has a sign-in: his coupon is the amount.
        $other = $this->join(self::IBRAHIM, self::FRIEND_TWO);
        $this->referrals->invoicePaid(1, $this->paid(self::FRIEND_TWO, 3000));
        $referrerCoupon = $this->coupons->find(1, 'referral.referrer', $other);
        self::assertSame([21, 500], [$referrerCoupon?->profileId, $referrerCoupon?->amountMinor]);

        $this->referrals->invoiceUnpaid(1, $invoice['invoice_id']);
        self::assertNotNull($this->coupons->find(1, 'referral.friend', $id)?->revokedAt);
    }

    // ── the counter, the report and plugins ──────────────────────────────

    public function testTypingCodesAtTheCounterIsLimitedForEachPerson(): void
    {
        $this->switchOn();
        $api = new ReferralsApiHandler($this->referrals, new ArraySharedStore(), static fn (int $t): string => 'Asia/Amman', static fn (int $t): string => 'example-bakery', null, fn (): DateTimeImmutable => $this->now);
        $attach = function (array $body, int $actor) use ($api): array {
            TenantContext::reset();
            TenantContext::setTenantId(1);
            $request = new Request('POST', '/api/v1/loyalty/referrals/attach', ['Content-Type' => 'application/json'], (string) json_encode($body));
            $request->user = (object) ['profile_id' => $actor];
            $response = $api->attach($request);

            return [$response->getStatusCode(), json_decode($response->getBody(), true)];
        };

        [$status, $body] = $attach(['contact_id' => self::FRIEND, 'code' => 'GUESS222'], self::AHMAD);
        self::assertSame([200, 'bad_code'], [$status, $body['data']['reason']]);
        self::assertSame(404, $attach(['contact_id' => 51, 'code' => 'GUESS222'], self::AHMAD)[0], 'Another workspace\'s customer');
        self::assertSame(422, $attach(['contact_id' => self::FRIEND, 'code' => ''], self::AHMAD)[0]);
        for ($i = 3; $i < 60; $i++) {
            $attach(['contact_id' => self::FRIEND, 'code' => 'GUESS' . $i], self::AHMAD);
        }
        self::assertSame(429, $attach(['contact_id' => self::FRIEND, 'code' => $this->referrals->codeFor(1, self::EMAD)['code']], self::AHMAD)[0]);
        // Someone else at the counter still can.
        [$status, $body] = $attach(['contact_id' => self::FRIEND, 'code' => $this->referrals->codeFor(1, self::EMAD)['code']], self::AMRO);
        self::assertSame([200, 'joined'], [$status, $body['data']['result']]);
    }

    public function testTheReportCountsEachMonth(): void
    {
        $this->switchOn(['approval' => 'allowed', 'point_value_minor' => 100]);
        $code = $this->referrals->codeFor(1, self::EMAD)['code'];
        $this->referrals->opened(1, $code);
        $this->referrals->opened(1, $code);
        $this->join(self::EMAD, self::FRIEND);
        $this->refusal(self::EMAD, self::EMAD);
        $this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 1500));

        $totals = $this->referrals->totals(1, '2026-12-01 00:00:00', '2027-01-01 00:00:00');
        self::assertSame(
            ['invites' => 2, 'opened' => 2, 'entered' => 0, 'joins' => 1, 'qualified' => 1, 'rewarded' => 1, 'perks' => 2, 'rejected' => 1, 'reversed' => 0, 'cost_minor' => 500, 'currency' => 'USD'],
            $totals
        );

        $labels = new ServerLabels(new LanguageRegistry(new LanguageRepository(new PDO('sqlite::memory:')), new TranslationRepository(new PDO('sqlite::memory:')), new StaticTenantContextAdapter()));
        $report = (new ReferralsReportSource($this->referrals, $labels, static fn (int $t): string => 'Asia/Amman', fn (): DateTimeImmutable => $this->now))
            ->withQuery(['from' => '2026-11-01', 'to' => '2026-12-31'], 'en');
        $rows = $report->rows(1, self::AMRO, static fn (): bool => true, static fn (): bool => true, 50);
        self::assertSame(['2026-12', '2026-11'], array_column($rows, 'month'));
        self::assertSame([2, 1, 1, 2, 1, 0, 'USD'], [$rows[0]['invites'], $rows[0]['joins'], $rows[0]['qualified'], $rows[0]['perks'], $rows[0]['rejected'], $rows[0]['reversed'], $rows[0]['currency']]);
        self::assertSame(0, $rows[1]['joins']);
        self::assertSame(CorePermissions::LOYALTY_REFERRALS_VIEW, $report->requiredPermission());
        self::assertStringContainsString('2026-11-01', $report instanceof ReferralsReportSource ? $report->title('en') : '');
    }

    public function testPluginsReadReferralsOfTheirOwnWorkspace(): void
    {
        $this->switchOn(['approval' => 'allowed']);
        $id = $this->join(self::EMAD, self::FRIEND);
        $this->referrals->invoicePaid(1, $this->paid(self::FRIEND, 1500));

        $here = new HostReferrals($this->referrals, static fn (): int => 1);
        self::assertTrue($here->enabled());
        self::assertSame($this->referrals->codeFor(1, self::EMAD)['code'], $here->codeFor(self::EMAD));
        self::assertNull($here->codeFor(51), 'Another workspace\'s contact');
        $found = $here->find($id);
        self::assertSame([self::EMAD, self::FRIEND, Referral::REWARDED, 'invoice', 1500], [$found?->referrerContactId, $found?->friendContactId, $found?->status, $found?->subjectType, $found?->amountMinor]);
        self::assertCount(1, $here->forContact(self::FRIEND));

        $there = new HostReferrals($this->referrals, static fn (): int => 2);
        self::assertSame([false, null, null, []], [$there->enabled(), $there->codeFor(self::EMAD), $there->find($id), $there->forContact(self::FRIEND)]);

        $fake = new FakeReferrals([self::EMAD => 'ABCD2345']);
        self::assertNotNull($found);
        $fake->add($found);
        self::assertSame(['ABCD2345', $fake->codeFor(self::FRIEND), $found], [$fake->codeFor(self::EMAD), $fake->codeFor(self::FRIEND), $fake->find($id)]);
        self::assertNull((new FakeReferrals([], false))->codeFor(self::EMAD), 'Off: no code');
        self::assertSame([$found], $fake->forContact(self::FRIEND));
    }

    public function testSettingsRefuseWhatDoesNotHoldTogether(): void
    {
        $card = $this->programs->create(1, ['kind' => 'stamps', 'name' => ['en' => 'Coffee card'], 'status' => 'live'], self::AMRO)['id'];
        $settings = $this->referrals->settings();
        self::assertFalse($settings->get(1)['enabled']);
        $field = static function (callable $do): ?string {
            try {
                $do();
            } catch (LoyaltyRejectedException $e) {
                return (string) ($e->extra['field'] ?? $e->extra['code'] ?? 'refused');
            }

            return null;
        };
        self::assertNotNull($field(fn () => $settings->update(1, ['program_id' => $card, 'referrer_perk' => ['kind' => 'points', 'value' => 3]], self::AMRO)), 'Points on a stamp card');
        self::assertNotNull($field(fn () => $settings->update(1, ['enabled' => true], self::AMRO)), 'On with no perk at all');
        self::assertSame('approval', $field(fn () => $settings->update(1, ['approval' => 'sometimes'], self::AMRO)));
        self::assertSame('currency', $field(fn () => $settings->update(1, ['currency' => 'usd'], self::AMRO)));
        self::assertNull($field(fn () => $settings->update(1, ['program_id' => $card, 'enabled' => true, 'friend_perk' => ['kind' => 'stamps', 'value' => 1]], self::AMRO)));
        self::assertTrue($settings->get(1)['enabled']);
        self::assertSame(['kind' => 'none'], $settings->get(2)['referrer_perk'], 'Another workspace is untouched');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * A live stamp card and referrals on: three stamps for the referrer, two for
     * the friend.
     *
     * @param array<string, mixed> $more
     */
    private function switchOn(array $more = []): int
    {
        $card = $this->programs->create(1, ['kind' => 'stamps', 'name' => ['en' => 'Coffee card'], 'status' => 'live'], self::AMRO)['id'];
        $this->referrals->settings()->update(1, $more + [
            'enabled' => true,
            'program_id' => $card,
            'referrer_perk' => ['kind' => 'stamps', 'value' => 3],
            'friend_perk' => ['kind' => 'stamps', 'value' => 2],
            'min_amount_minor' => 1000,
        ], self::AMRO);

        return $card;
    }

    private function join(int $referrer, int $friend): int
    {
        $outcome = $this->referrals->attribute(1, $this->referrals->codeFor(1, $referrer)['code'], $friend, null, 'link');
        self::assertSame('joined', $outcome['result'], (string) $outcome['reason']);

        return (int) $outcome['attribution_id'];
    }

    /** @param 'link'|'counter'|'signup' $source */
    private function refusal(int $referrer, int $friend, ?int $friendProfile = null, string $source = 'link'): ?string
    {
        $outcome = $this->referrals->attribute(1, $this->referrals->codeFor(1, $referrer)['code'], $friend, $friendProfile, $source);
        self::assertNull($outcome['attribution_id']);

        return $outcome['reason'];
    }

    /** @return array{kind: string, invoice_id: int, contact_id: int, total_minor: int, currency: string} */
    private function paid(int $contactId, int $total, string $currency = 'USD'): array
    {
        return ['kind' => 'sale', 'invoice_id' => $this->invoice($contactId, $total, $currency, 'paid'), 'contact_id' => $contactId, 'total_minor' => $total, 'currency' => $currency];
    }

    private function invoice(int $contactId, int $total, string $currency, string $status): int
    {
        $id = ++$this->invoiceId;
        $this->pdo->prepare('INSERT INTO acc_invoices (id, tenant_id, kind, contact_id, issue_date, status, currency, total_minor, credited_minor) VALUES (?, 1, ?, ?, ?, ?, ?, ?, 0)')
            ->execute([$id, 'sale', $contactId, $this->now->format('Y-m-d'), $status, $currency, $total]);

        return $id;
    }

    private function balance(int $programId, int $contactId): int
    {
        return (int) ($this->scalar("SELECT balance FROM loy_accounts WHERE tenant_id = 1 AND program_id = {$programId} AND contact_id = {$contactId}") ?: 0);
    }

    private function notWaiting(callable $do): void
    {
        try {
            $do();
            self::fail('It was waiting');
        } catch (LoyaltyRejectedException $e) {
            self::assertSame([409, 'not_waiting'], [$e->status, $e->extra['code'] ?? null]);
        }
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
