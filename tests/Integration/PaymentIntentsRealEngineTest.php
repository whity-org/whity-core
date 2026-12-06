<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingPaymentSubject;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PaymentIntentsApiHandler;
use Whity\Api\PaymentNotificationsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Events\DomainEventStore;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Payments\Gateways;
use Whity\Core\Payments\PaymentIntents;
use Whity\Core\Payments\PaymentRejectedException;
use Whity\Core\Payments\PaymentsInboxSource;
use Whity\Core\Payments\PaymentStore;
use Whity\Core\Payments\PaymentSubject;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Payments\CaptureMode;
use Whity\Sdk\Payments\GatewayCapabilities;
use Whity\Sdk\Payments\IntentRef;
use Whity\Sdk\Payments\IntentRequest;
use Whity\Sdk\Payments\IntentResult;
use Whity\Sdk\Payments\IntentState;
use Whity\Sdk\Payments\IntentStatus;
use Whity\Sdk\Payments\PaymentGateway;
use Whity\Sdk\Payments\PaymentGatewayException;
use Whity\Sdk\Payments\RefundResult;
use Whity\Sdk\Payments\RefundState;
use Whity\Sdk\Testing\FakePaymentGateway;

/**
 * Taking customers' money (WHIT-1518, design section 45 §7.1, §7.2) against the
 * real schema: what is taken, held, let go and given back happens once, whoever
 * asks and however often a provider says so; what a provider took is checked
 * against what was asked for; and a workspace reaches its own payments only.
 */
final class PaymentIntentsRealEngineTest extends TestCase
{
    private PDO $pdo;
    private FakePaymentGateway $card;
    private Gateways $gateways;
    private PaymentStore $store;
    private PaymentIntents $payments;
    private HookManager $hooks;
    private DateTimeImmutable $now;
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $heard = [];
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $audited = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        // The permission cache is the worker's: another test's roles must not answer for these.
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, email) VALUES (51, 1, 'Lina Haddad', 'lina@example.com'), (52, 2, 'Someone Else', '')");
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->card = new FakePaymentGateway();
        $this->hooks = new HookManager(new DomainEventStore($this->pdo));
        foreach ([Events::PAYMENT_AUTHORISED, Events::PAYMENT_CAPTURED, Events::PAYMENT_FAILED, Events::PAYMENT_REFUNDED] as $event) {
            $this->hooks->listen($event, function (array $data) use ($event): array {
                $this->heard[] = [$event, $data];

                return $data;
            });
        }
        [$this->store, $this->gateways, $this->payments] = $this->app($this->pdo, $this->card);
        $this->gateways->turn(1, 'fake', true);
        $this->gateways->turn(1, 'cash', true);
        $this->gateways->turn(2, 'fake', true);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    // ---- taking money ----

    public function testACardPaymentIsTakenWhenTheProviderSaysSoAndOnlyOnce(): void
    {
        $intent = $this->ask(12500);
        self::assertSame(IntentState::RequiresAction, $intent['state']);
        self::assertStringStartsWith('https://pay.example.com/', (string) $intent['pay_url']);
        self::assertSame([], $this->heard);

        $note = $this->card->customerPays((string) $intent['gateway_ref']);
        self::assertTrue($this->tell(1, $note));
        self::assertTrue($this->tell(1, $note), 'sent again: taken, and nothing happens');
        $paid = $this->payments->get(1, $intent['id']);
        self::assertSame([IntentState::Captured, 12500, 0, null, null], [$paid['state'], $paid['captured_minor'], $paid['refunded_minor'], $paid['problem'], $paid['pay_url']]);
        self::assertSame([[Events::PAYMENT_CAPTURED, 12500]], array_map(static fn (array $h): array => [$h[0], $h[1]['amount_minor']], $this->heard));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM domain_events WHERE event_name = 'payment.captured.async' AND tenant_id = 1"), 'queued under its own workspace');
        self::assertSame(['created', 'provider_captured', 'captured'], array_column($this->store->events(1, $intent['id']), 'type'));

        // The same news under another id changes nothing either.
        $this->tell(1, $this->card->notification(1, ['ref' => $intent['gateway_ref'], 'state' => 'captured', 'amount' => 12500, 'currency' => 'JOD']));
        self::assertSame(12500, $this->payments->get(1, $intent['id'])['captured_minor']);
        self::assertCount(1, $this->heard);
        self::assertNull(TenantContext::getTenantId(), 'and the workspace is left again');
    }

    public function testMoneyIsReservedAndTakenLaterWholeOrInPart(): void
    {
        $held = $this->hold(20000);
        self::assertNotNull($held['capture_by']);
        self::assertSame([Events::PAYMENT_AUTHORISED], array_column($this->heard, 0));

        $taken = $this->payments->capture(1, $held['id'], 15000, 11);
        self::assertSame([IntentState::Captured, 15000, null], [$taken['state'], $taken['captured_minor'], $taken['problem']]);
        self::assertSame(15000, $this->card->capturedMinor((string) $held['gateway_ref']));
        self::assertSame(['payment.captured', 11], [$this->audited[0][0], $this->audited[0][1]['actor_user_id']]);
        $this->refuses(409, fn () => $this->payments->capture(1, $held['id'], null, 11));
        // The provider's own notification about it comes after.
        $this->tell(1, $this->card->notification(1, ['ref' => $held['gateway_ref'], 'state' => 'captured', 'amount' => 15000, 'currency' => 'JOD']));
        self::assertCount(2, $this->heard);

        $other = $this->hold(5000);
        $this->refuses(422, fn () => $this->payments->capture(1, $other['id'], 5001, 11));
        self::assertSame(IntentState::Voided, $this->payments->void(1, $other['id'], 11)['state']);
        // News of the reservation that arrives after it was let go doesn't bring it back.
        $this->tell(1, $this->card->notification(1, ['ref' => $other['gateway_ref'], 'state' => 'authorised', 'amount' => 5000, 'currency' => 'JOD']));
        self::assertSame(IntentState::Voided, $this->payments->get(1, $other['id'])['state']);
    }

    public function testCashIsPromisedThenMarkedPaidAndRefundedByHand(): void
    {
        $cash = $this->ask(3000, gateway: 'cash');
        self::assertSame(IntentState::Authorised, $cash['state']);
        self::assertNull($cash['expires_at']);
        $paid = $this->payments->capture(1, $cash['id'], null, 11);
        self::assertSame(3000, $paid['captured_minor']);
        $this->payments->refund(1, $cash['id'], 1000, 'One cake was burnt', 'a-press-1', 11);
        self::assertSame([IntentState::PartlyRefunded, 1000], [$this->payments->get(1, $cash['id'])['state'], $this->payments->get(1, $cash['id'])['refunded_minor']]);
        // Nothing is reserved anywhere, so it can't be chosen where the money has to be held (MK.14).
        $this->refuses(422, fn () => $this->ask(3000, CaptureMode::Later, 'cash'));
    }

    public function testOnlyAGatewayThatIsOnAndSetUpAndTakesThisAmountIsAsked(): void
    {
        $this->gateways->turn(1, 'fake', false);
        $this->refuses(422, fn () => $this->ask(1000));
        $this->gateways->offer('Picky', $this->limited('picky', new GatewayCapabilities(redirect: true, currencies: ['USD'], minimums: ['USD' => 50])));
        $this->gateways->turn(1, 'picky', true);
        $this->refuses(422, fn () => $this->ask(1000, gateway: 'picky'), 'JOD');
        $this->gateways->offer('Absent', new FakePaymentGateway('absent', workspaces: [2]));
        $this->gateways->turn(1, 'absent', true);
        $this->refuses(422, fn () => $this->ask(1000, gateway: 'absent'));
        self::assertSame([], $this->card->calls);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM pay_intents'));
        self::assertNotNull($this->gateways->offer('Copycat', new FakePaymentGateway('cash')), 'nobody else may be cash');
        self::assertNotNull($this->gateways->offer('Copycat', new FakePaymentGateway('picky')));
    }

    public function testAPaymentThatCannotBeStartedIsOver(): void
    {
        $this->card->failNext(PaymentGatewayException::unreachable('timeout'));
        $this->refuses(502, fn () => $this->ask(1000));
        self::assertSame(['failed'], $this->column('SELECT state FROM pay_intents'));
    }

    public function testADifferentAmountIsKeptAsItIsAndWaitsForAPerson(): void
    {
        $subject = $this->subject();
        foreach ([[9999, null, 'amount', 9999], [null, 'USD', 'currency', 0]] as [$amount, $currency, $problem, $captured]) {
            $intent = $this->ask(10000, subject: ['order', 7]);
            $this->tell(1, $this->card->customerPays((string) $intent['gateway_ref'], $amount, $currency));
            $odd = $this->payments->get(1, $intent['id']);
            self::assertSame([IntentState::Captured, $problem, $captured, null], [$odd['state'], $odd['problem'], $odd['captured_minor'], $odd['outcome']]);
            $this->payments->sweep();
        }
        self::assertSame([], $subject->told, 'what it is for is not told it was paid');
        self::assertSame([], $this->heard, 'and neither is anybody else');
        self::assertSame(['currency', 'amount'], array_column(array_map(static fn (array $one): array => ['why' => $one['why']], $this->waiting()), 'why'));

        // Given back, it needs nobody any more, and the order was never paid.
        $first = $this->payments->get(1, $this->number('SELECT MIN(id) FROM pay_intents'));
        $this->payments->refund(1, $first['id'], null, '', 'give-it-back', 11);
        $over = $this->payments->get(1, $first['id']);
        self::assertSame([IntentState::Refunded, null, PaymentIntents::RELEASED], [$over['state'], $over['problem'], $over['outcome']]);
        self::assertSame([['not_paid', 7]], $subject->told);
        // A person can also say it is fine as it is.
        $second = $this->payments->dealtWith(1, $this->number('SELECT MAX(id) FROM pay_intents'), 11);
        self::assertNull($second['problem']);
        self::assertSame([], $this->waiting());
    }

    // ---- what a payment is for ----

    public function testWhatItIsForHearsOnceAndIsAskedAgainUntilItAnswers(): void
    {
        $subject = $this->subject();
        $subject->broken = true;
        $intent = $this->ask(5000, subject: ['order', 8]);
        $this->tell(1, $this->card->customerPays((string) $intent['gateway_ref']));
        $paid = $this->payments->get(1, $intent['id']);
        self::assertSame([IntentState::Captured, null], [$paid['state'], $paid['outcome']], 'the money is recorded whatever the order does');
        $subject->broken = false;
        $this->later('+2 minutes');
        $this->payments->sweep();
        $this->payments->sweep();
        self::assertSame(PaymentIntents::KEPT, $this->payments->get(1, $intent['id'])['outcome']);
        self::assertSame([['paid', 8]], $subject->told);

        $this->payments->refund(1, $intent['id'], null, '', 'all-of-it-1', 11);
        self::assertSame([['paid', 8], ['returned', 8]], $subject->told);
    }

    public function testMoneyThatComesTooLateIsLetGoWhenReservedAndShownWhenTaken(): void
    {
        $subject = $this->subject();
        $subject->full = true;
        $held = $this->hold(5000, ['order', 9]);
        self::assertSame([IntentState::Voided, PaymentIntents::LATE, null], [$held['state'], $held['outcome'], $held['problem']]);

        $intent = $this->ask(5000, subject: ['order', 9]);
        $this->tell(1, $this->card->customerPays((string) $intent['gateway_ref']));
        self::assertSame(['late'], array_column($this->waiting(), 'why'));
        self::assertSame(0, $this->card->refundedMinor((string) $intent['gateway_ref']), 'nothing is given back without a person');
    }

    public function testTheSweepEndsWhatRanOutAndFinishesReservations(): void
    {
        $subject = $this->subject();
        $open = $this->ask(5000, subject: ['order', 1], expires: '+30 minutes');
        // Paid, but the notification never came.
        $silent = $this->ask(6000, subject: ['order', 2], expires: '+30 minutes');
        $this->card->customerPays((string) $silent['gateway_ref']);
        $take = $this->hold(7000, ['order', 3]);
        $drop = $this->hold(8000, ['order', 4]);
        $wait = $this->hold(9000, ['order', 5]);
        $subject->holds = [3 => PaymentSubject::TAKE, 4 => PaymentSubject::LET_GO];
        $this->later('+31 minutes');
        $this->payments->sweep(2);
        $state = fn (array $intent): IntentState => $this->payments->get(1, $intent['id'])['state'];
        self::assertSame(
            [IntentState::Voided, IntentState::Captured, IntentState::Captured, IntentState::Voided, IntentState::Authorised],
            [$state($open), $state($silent), $state($take), $state($drop), $state($wait)]
        );
        self::assertContains(['not_paid', 1], $subject->told);
        self::assertContains(['paid', 2], $subject->told);
        self::assertContains(['returned', 4], $subject->told);
        self::assertNull(TenantContext::getTenantId());

        // A day before a reservation runs out, whoever takes payments is told.
        self::assertSame([], $this->waiting());
        $this->pdo->exec('UPDATE pay_intents SET capture_by = ' . $this->pdo->quote(gmdate('Y-m-d H:i:s', time() + 3600)) . ' WHERE id = ' . $wait['id']);
        self::assertSame(['hold_ending'], array_column($this->waiting(), 'why'));
        // And when it did, that is a problem: someone counted on it.
        $this->tell(1, $this->card->customerGivesUp((string) $wait['gateway_ref'], IntentState::Expired));
        self::assertSame(['hold'], array_column($this->waiting(), 'why'));
    }

    // ---- giving it back ----

    public function testOnePressIsOneRefundHoweverOftenItIsSent(): void
    {
        $paid = $this->paid(10000);
        $first = $this->payments->refund(1, $paid['id'], 4000, 'Changed their mind', 'press-number-1', 11);
        $again = $this->payments->refund(1, $paid['id'], 4000, 'Changed their mind', 'press-number-1', 11);
        self::assertSame($first['id'], $again['id']);
        self::assertSame(4000, $this->card->refundedMinor((string) $paid['gateway_ref']));
        // Another press is another refund, never of more than is left.
        $this->refuses(422, fn () => $this->payments->refund(1, $paid['id'], 6001, '', 'press-number-2', 11));
        $this->payments->refund(1, $paid['id'], null, '', 'press-number-3', 12);
        $this->refuses(409, fn () => $this->payments->refund(1, $paid['id'], 1, '', 'press-number-4', 11));
        $done = $this->payments->get(1, $paid['id']);
        self::assertSame([IntentState::Refunded, 10000], [$done['state'], $done['refunded_minor']]);
        self::assertSame([4000, 6000], array_map(static fn (array $h): int => $h[1]['amount_minor'], array_values(array_filter($this->heard, static fn (array $h): bool => $h[0] === Events::PAYMENT_REFUNDED))));
        self::assertSame([11, 12], array_map(static fn (array $a): int => $a[1]['actor_user_id'], $this->audited));

        // The provider's notifications about those two are known already.
        foreach ($this->store->refunds(1, $paid['id']) as $refund) {
            $this->tell(1, $this->card->refundNotification((string) $paid['gateway_ref'], (string) $refund['gateway_ref'], $refund['amount_minor']));
        }
        self::assertCount(2, $this->store->refunds(1, $paid['id']));
        self::assertSame(10000, $this->payments->get(1, $paid['id'])['refunded_minor']);
    }

    public function testARefundNobodyAnsweredIsFinishedWithTheSameKeyAndNeverTwice(): void
    {
        $paid = $this->paid(10000);
        $this->card->failNext(PaymentGatewayException::unreachable('timeout'), true);
        $refund = $this->payments->refund(1, $paid['id'], 5000, '', 'press-number-1', 11);
        self::assertSame(RefundState::Pending, $refund['state']);
        self::assertSame(5000, $this->payments->refundable(1, $paid['id']), 'the money stays spoken for');
        $this->refuses(422, fn () => $this->payments->refund(1, $paid['id'], 5001, '', 'press-number-2', 11));
        $this->later('+2 minutes');
        $this->payments->sweep();
        self::assertSame(RefundState::Done, $this->store->refunds(1, $paid['id'])[0]['state']);
        self::assertSame(5000, $this->card->refundedMinor((string) $paid['gateway_ref']), 'it had happened, and happened once');

        // One nobody can ask about any more: a person looks, and says.
        $this->card->failNext(PaymentGatewayException::unreachable('timeout'));
        $lost = $this->payments->refund(1, $paid['id'], 5000, '', 'press-number-3', 11);
        $this->later('+25 hours');
        $calls = count($this->card->calls);
        $this->payments->sweep();
        self::assertCount($calls, $this->card->calls, 'the provider may have forgotten the key by now');
        $this->refuses(409, fn () => $this->payments->refund(1, $paid['id'], 5000, '', 'press-number-3', 11));
        $this->pdo->exec('UPDATE pay_refunds SET created_at = ' . $this->pdo->quote(gmdate('Y-m-d H:i:s', time() - 7200)) . ' WHERE id = ' . $lost['id']);
        self::assertSame(['refund_pending'], array_column($this->waiting(), 'why'));
        self::assertSame(RefundState::Failed, $this->payments->settleRefund(1, $paid['id'], $lost['id'], false, 11)['state']);
        self::assertSame(5000, $this->payments->refundable(1, $paid['id']));
    }

    public function testARefusedRefundGivesNothingBackAndCanBeAskedForAgain(): void
    {
        $paid = $this->paid(10000);
        $this->card->failNext(PaymentGatewayException::refused('insufficient balance'));
        $this->refuses(502, fn () => $this->payments->refund(1, $paid['id'], null, '', 'press-number-1', 11));
        self::assertSame(10000, $this->payments->refundable(1, $paid['id']));
        $this->payments->refund(1, $paid['id'], null, '', 'press-number-2', 11);
        self::assertSame(IntentState::Refunded, $this->payments->get(1, $paid['id'])['state']);
    }

    public function testARefundMadeAtTheProviderIsRecordedAndOneItTakesBackIsShown(): void
    {
        $paid = $this->paid(10000);
        $note = $this->card->refundedAtTheProvider((string) $paid['gateway_ref'], 2500);
        $this->tell(1, $note);
        $this->tell(1, $note);
        [$refund] = $this->store->refunds(1, $paid['id']);
        self::assertSame([2500, true, null, RefundState::Done], [$refund['amount_minor'], $refund['outside'], $refund['by_profile_id'], $refund['state']]);
        self::assertSame(2500, $this->payments->get(1, $paid['id'])['refunded_minor']);

        $this->tell(1, $this->card->refundNotification((string) $paid['gateway_ref'], (string) $refund['gateway_ref'], 2500, RefundState::Failed));
        $now = $this->payments->get(1, $paid['id']);
        self::assertSame([IntentState::Captured, 0, 'refund'], [$now['state'], $now['refunded_minor'], $now['problem']]);

        // A provider that can't refund from here: done there, and recorded here.
        $this->gateways->offer('Push', $this->limited('push', new GatewayCapabilities(pushPayment: true)));
        $this->gateways->turn(1, 'push', true);
        $pushed = $this->ask(4000, gateway: 'push');
        $this->pdo->exec("UPDATE pay_intents SET state = 'captured', captured_minor = 4000 WHERE id = " . $pushed['id']);
        $this->refuses(409, fn () => $this->payments->refund(1, $pushed['id'], null, '', 'press-number-1', 11));
        self::assertTrue($this->payments->refund(1, $pushed['id'], null, '', 'press-number-2', 11, true)['outside']);
        self::assertSame(IntentState::Refunded, $this->payments->get(1, $pushed['id'])['state']);
    }

    // ---- two at once ----

    public function testTwoPeopleCannotRefundTheSameMoney(): void
    {
        $other = $this->secondConnection();
        $seen = null;
        // While the first refund is at the provider, someone else asks for one from another connection.
        $slow = $this->hooked(function (string $what) use (&$seen, $other): void {
            if ($what !== 'refund' || $seen !== null) {
                return;
            }
            $seen = 'asked';
            [, , $theirs] = $this->app($other, $this->card);
            try {
                $theirs->refund(1, 1, 6000, '', 'their-press-1', 12);
                $seen = 'refunded twice';
            } catch (PaymentRejectedException $e) {
                $seen = $e->status;
            }
        });
        [, , $mine] = $this->app($this->pdo, $slow);
        $paid = $this->paid(10000);
        self::assertSame(1, $paid['id']);
        $mine->refund(1, 1, 6000, '', 'my-press-1', 11);
        self::assertSame(422, $seen);
        self::assertSame(6000, $this->card->refundedMinor((string) $paid['gateway_ref']));
        self::assertSame(6000, $this->payments->get(1, 1)['refunded_minor']);
    }

    public function testAPaymentIsChangedByOneAtATime(): void
    {
        $other = $this->secondConnection();
        $other->exec("SET lock_timeout = '300ms'");
        $held = $this->hold(5000);
        $waited = null;
        $slow = $this->hooked(function (string $what) use (&$waited, $other, $held): void {
            if ($what !== 'capture') {
                return;
            }
            [, , $theirs] = $this->app($other, $this->card);
            try {
                $theirs->void(1, $held['id'], 12);
            } catch (\PDOException $e) {
                $waited = $e->getCode();
            }
        });
        [, , $mine] = $this->app($this->pdo, $slow);
        self::assertSame(IntentState::Captured, $mine->capture(1, $held['id'], null, 11)['state']);
        self::assertSame('55P03', (string) $waited, 'the other one waits for the row');
        self::assertNotContains('void ' . $held['gateway_ref'], $this->card->calls);
    }

    public function testTheSameNotificationTwiceAtOnceIsAppliedOnce(): void
    {
        $other = $this->secondConnection();
        $other->exec("SET lock_timeout = '300ms'");
        $intent = $this->ask(5000);
        $note = $this->card->customerPays((string) $intent['gateway_ref']);
        // The second one arrives while the first is being applied, and has to wait for it.
        $this->hooks = new HookManager(new DomainEventStore($this->pdo));
        $this->pdo->beginTransaction();
        $this->tell(1, $note);
        [, , $theirs] = $this->app($other, $this->card);
        $waited = null;
        try {
            $theirs->receive(1, 'fake', $note['body'], $note['headers']);
        } catch (\Throwable $e) {
            $waited = (string) $e->getCode();
        }
        self::assertSame('55P03', $waited, 'it has to wait');
        $this->pdo->commit();
        TenantContext::reset();
        self::assertTrue($theirs->receive(1, 'fake', $note['body'], $note['headers']));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM pay_events WHERE type = 'captured'"));
        self::assertSame(5000, $this->payments->get(1, $intent['id'])['captured_minor']);
    }

    // ---- other workspaces, and people who aren't who they say ----

    public function testAnotherWorkspacesPaymentIsNotThere(): void
    {
        $paid = $this->paid(5000);
        foreach ([
            fn () => $this->payments->get(2, $paid['id']),
            fn () => $this->payments->capture(2, $paid['id'], null, 11),
            fn () => $this->payments->void(2, $paid['id'], 11),
            fn () => $this->payments->check(2, $paid['id']),
            fn () => $this->payments->dealtWith(2, $paid['id'], 11),
            fn () => $this->payments->refund(2, $paid['id'], null, '', 'press-number-1', 11),
        ] as $reach) {
            $this->refuses(404, $reach);
        }
        self::assertSame([], $this->store->refunds(2, $paid['id']));
        self::assertSame([], $this->store->events(2, $paid['id']));
        self::assertSame(0, $this->store->list(2, [], 25, 0)['total']);
        self::assertSame(0, $this->card->refundedMinor((string) $paid['gateway_ref']));

        // A notification for one workspace, signed with another's secret, is nobody's.
        $note = $this->card->refundNotification((string) $paid['gateway_ref'], 'refund_x', 5000);
        try {
            $this->payments->receive(2, 'fake', $note['body'], $note['headers']);
            self::fail('Not signed for this workspace');
        } catch (PaymentGatewayException $e) {
            self::assertSame(PaymentGatewayException::UNVERIFIED, $e->reason);
        }
        // And one signed for the other workspace about this payment changes nothing here.
        self::assertFalse($this->tell(2, $this->card->notification(2, ['ref' => $paid['gateway_ref'], 'refund' => 'r_1', 'amount' => 5000, 'currency' => 'JOD', 'state' => 'done'])));
        self::assertSame(0, $this->payments->get(1, $paid['id'])['refunded_minor']);
    }

    public function testNotificationsComeInThroughTheirOwnAddressOnly(): void
    {
        $handler = new PaymentNotificationsApiHandler($this->payments, $this->gateways);
        $key = $this->gateways->webhookKey(1, 'fake');
        self::assertSame($key, $this->gateways->webhookKey(1, 'fake'), 'the address stays the same');
        $intent = $this->ask(5000);
        $note = $this->card->customerPays((string) $intent['gateway_ref']);
        $post = static fn (string $key, array $note, string $gateway = 'fake'): Response => $handler->receive(
            new Request('POST', '/api/webhooks/payments/' . $gateway . '?key=' . $key, $note['headers'], $note['body']),
            ['gateway' => $gateway]
        );
        self::assertSame(404, $post('', $note)->getStatusCode());
        self::assertSame(404, $post(str_repeat('0', 48), $note)->getStatusCode());
        self::assertSame(404, $post($key, $note, 'cash')->getStatusCode());
        self::assertSame(401, $post($this->gateways->webhookKey(2, 'fake'), $note)->getStatusCode());
        self::assertSame(401, $post($key, ['headers' => $note['headers'], 'body' => $note['body'] . ' '])->getStatusCode());
        self::assertSame(IntentState::RequiresAction, $this->payments->get(1, $intent['id'])['state']);
        self::assertSame([200, 200], [$post($key, $note)->getStatusCode(), $post($key, $note)->getStatusCode()]);
        self::assertSame(IntentState::Captured, $this->payments->get(1, $intent['id'])['state']);

        // About a payment being saved this very moment: the provider is asked to send it again.
        $this->pdo->exec("INSERT INTO pay_intents (tenant_id, reference, gateway, amount_minor, currency, created_at, updated_at) VALUES (1, 'pi_saving', 'fake', 100, 'JOD', '" . gmdate('Y-m-d H:i:s') . "', '" . gmdate('Y-m-d H:i:s') . "')");
        $early = $this->card->notification(1, ['ref' => 'fake_99', 'state' => 'captured', 'amount' => 100, 'currency' => 'JOD']);
        self::assertSame(409, $post($key, $early)->getStatusCode());
        // A gateway turned off still hears about what was paid before.
        $this->gateways->turn(1, 'fake', false);
        self::assertSame(200, $post($key, $this->card->refundedAtTheProvider((string) $intent['gateway_ref'], 100))->getStatusCode());
        self::assertSame(100, $this->payments->get(1, $intent['id'])['refunded_minor']);
    }

    public function testTheApiTakesPeopleAndRefusesAgents(): void
    {
        $api = $this->api();
        TenantContext::setTenantId(1);
        $call = static function (string $method, array $body = [], array $params = [], array $claims = []) use ($api): Response {
            $request = new Request('POST', '/api/payments/intents', ['Content-Type' => 'application/json'], (string) json_encode($body));
            $request->user = (object) ($claims + ['profile_id' => 11, 'tenant_id' => 1]);

            return $api->{$method}($request, $params);
        };
        $data = static fn (Response $response): array => (array) (json_decode($response->getBody(), true)['data'] ?? []);

        $made = $call('create', ['gateway' => 'fake', 'amount_minor' => 12500, 'currency' => 'JOD', 'description' => 'Wedding cake', 'contact_id' => 51]);
        self::assertSame(201, $made->getStatusCode(), $made->getBody());
        $intent = $data($made);
        self::assertSame(['Lina Haddad', 'requires_action', ['en' => 'Test card', 'ar' => 'بطاقة تجريبية']], [$intent['customer'], $intent['state'], $intent['gateway_label']]);
        self::assertSame([false, true, 0], [$intent['can']['capture'], $intent['can']['void'], $intent['can']['refund_minor']]);
        foreach ([
            ['gateway' => 'fake', 'amount_minor' => 12.5, 'currency' => 'JOD'],
            ['gateway' => 'fake', 'amount_minor' => 1250, 'currency' => 'dinars'],
            ['gateway' => 'fake', 'amount_minor' => 1250, 'currency' => 'JOD', 'contact_id' => 52],
            ['gateway' => 'fake', 'amount_minor' => 1250, 'currency' => 'JOD', 'return_url' => 'javascript:alert(1)'],
        ] as $wrong) {
            self::assertSame(422, $call('create', $wrong)->getStatusCode(), (string) json_encode($wrong));
        }
        $this->subject();
        self::assertSame(422, $call('create', ['gateway' => 'fake', 'amount_minor' => 1250, 'currency' => 'JOD', 'subject_type' => 'order', 'subject_id' => 3])->getStatusCode(), 'core alone says a payment is for what it handles');

        $id = ['id' => (string) $intent['id']];
        $this->tell(1, $this->card->customerPays((string) $intent['gateway_ref']));
        self::assertSame(422, $call('refund', ['amount_minor' => 500], $id)->getStatusCode(), 'a refund needs a key of its own');
        foreach ([['type' => 'mcp'], ['principal_kind' => \Whity\Mcp\Auth\McpPrincipal::KIND_AGENT]] as $agent) {
            self::assertSame(403, $call('refund', ['amount_minor' => 500, 'request_key' => 'agent-press-1'], $id, $agent)->getStatusCode());
            self::assertSame(403, $call('create', ['gateway' => 'cash', 'amount_minor' => 500, 'currency' => 'JOD'], [], $agent)->getStatusCode());
        }
        self::assertSame(0, $this->card->refundedMinor((string) $intent['gateway_ref']));
        $back = $data($call('refund', ['amount_minor' => 500, 'request_key' => 'person-press-1', 'reason' => 'Late'], $id));
        self::assertSame([500, 'partly_refunded', 'Late', 'Amro Saleh'], [$back['refunded_minor'], $back['state'], $back['refunds'][0]['reason'], $back['refunds'][0]['by']]);

        // The settings, for whoever may change them.
        $list = $call('gateways');
        self::assertSame(['cash', 'fake'], array_column($data($list), 'key'));
        self::assertNull($data($list)[1]['webhook_url'], 'without payments:settings');
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'owner', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT 901, id, CURRENT_TIMESTAMP FROM permissions WHERE name = 'payments:settings'");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (12, 1, 901, 'active', 'member', CURRENT_TIMESTAMP)");
        RoleChecker::clearCache();
        $mine = $data($call('gateways', [], [], ['profile_id' => 12]));
        self::assertStringContainsString('/api/v1/webhooks/payments/fake?key=' . $this->gateways->webhookKey(1, 'fake'), $mine[1]['webhook_url']);
        self::assertNull($mine[0]['webhook_url'], 'cash sends none');
        $this->gateways->offer('Own', $this->limited('own', new GatewayCapabilities(redirect: true, ownNotifications: true)));
        self::assertNull(array_column($data($call('gateways', [], [], ['profile_id' => 12])), 'webhook_url', 'key')['own'], 'it has an address of its own');
        self::assertSame('hold', $data($call('updateGateway', ['deposits' => 'hold'], ['gateway' => 'fake']))['deposits']);
        self::assertSame(422, $call('updateGateway', ['deposits' => 'now'], ['gateway' => 'cash'])->getStatusCode(), 'a customer can\'t pay cash on the booking page');
        self::assertNull($data($call('updateGateway', ['enabled' => false], ['gateway' => 'fake']))['deposits'], 'turned off, it takes no deposits either');
        self::assertSame(404, $call('updateGateway', ['enabled' => true], ['gateway' => 'nope'])->getStatusCode());
        TenantContext::reset();
    }

    public function testTheListFindsAPaymentByWhoPaidAndWhatItIs(): void
    {
        $this->ask(1000, contact: 51, description: 'Wedding cake');
        $this->paid(2000);
        $this->ask(3000, gateway: 'cash', description: '100% rye');
        $found = fn (array $filter): array => array_map(static fn (array $row): int => (int) $row['amount_minor'], $this->store->list(1, $filter, 25, 0)['rows']);
        self::assertSame([3000, 2000, 1000], $found([]));
        self::assertSame([1000], $found(['q' => 'lina']));
        self::assertSame([3000], $found(['q' => '100% r']));
        self::assertSame([], $found(['q' => '10_%']));
        self::assertSame([2000], $found(['state' => 'captured']));
        self::assertSame([3000], $found(['gateway' => 'cash']));
        self::assertSame(['rows' => 1, 'total' => 3], ['rows' => count($this->store->list(1, [], 1, 1)['rows']), 'total' => $this->store->list(1, [], 1, 1)['total']]);
    }

    public function testOnlyWhoeverTakesPaymentsFindsThemWaiting(): void
    {
        $subject = $this->subject();
        $subject->full = true;
        $intent = $this->ask(5000, subject: ['order', 9], contact: 51);
        $this->tell(1, $this->card->customerPays((string) $intent['gateway_ref']));
        $source = new PaymentsInboxSource($this->store, static fn (int $profile, string $permission, int $tenant): bool => $profile === 11 && $permission === CorePermissions::PAYMENTS_WRITE && $tenant === 1);
        self::assertSame(0, $source->count(1, 12, true));
        self::assertSame(0, $source->count(2, 11, true));
        $items = $source->list(1, 11, true, 10, 0);
        self::assertSame(['Payment of 5.000 JOD from Lina Haddad'], array_map(static fn ($item): string => $item->title, $items));
        self::assertSame('/money/takings/' . $intent['id'], $items[0]->meta['url']);
    }

    // ---- helpers ----

    /** @return array{0: PaymentStore, 1: Gateways, 2: PaymentIntents} as another request has them */
    private function app(PDO $pdo, PaymentGateway $card): array
    {
        $store = new PaymentStore(new AccountingDb($pdo));
        $gateways = new Gateways($store->db);
        self::assertNull($gateways->offer('Fake', $card));
        $audit = new class (function (string $action, array $options): void {
            $this->audited[] = [$action, $options];
        }) implements AuditLoggerInterface {
            public function __construct(private readonly Closure $record)
            {
            }

            public function record(string $action, array $options = []): void
            {
                ($this->record)($action, $options);
            }
        };

        return [$store, $gateways, new PaymentIntents($store, $gateways, $pdo === $this->pdo ? $this->hooks : null, $audit, fn (): DateTimeImmutable => $this->now)];
    }

    private function api(): PaymentIntentsApiHandler
    {
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;

        return new PaymentIntentsApiHandler(
            $this->payments,
            $this->store,
            $this->gateways,
            new ContactRepository($pdo),
            new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry),
            'https://bakery.test',
        );
    }

    /**
     * @param array{0: string, 1: int}|null $subject
     * @return array<string, mixed>
     */
    private function ask(int $amount, CaptureMode $capture = CaptureMode::Now, string $gateway = 'fake', ?array $subject = null, ?int $contact = null, string $description = '', ?string $expires = null): array
    {
        return $this->payments->create(1, [
            'gateway' => $gateway, 'amount_minor' => $amount, 'currency' => 'JOD', 'capture' => $capture, 'description' => $description,
            'contact_id' => $contact, 'subject_type' => $subject[0] ?? null, 'subject_id' => $subject[1] ?? null,
            'return_url' => 'https://bakery.test/paid', 'expires_at' => $expires !== null ? $this->now->modify($expires) : null,
        ], 11);
    }

    /** @return array<string, mixed> */
    private function paid(int $amount): array
    {
        $intent = $this->ask($amount);
        $this->tell(1, $this->card->customerPays((string) $intent['gateway_ref']));

        return $this->payments->get(1, $intent['id']);
    }

    /**
     * @param array{0: string, 1: int}|null $subject
     * @return array<string, mixed>
     */
    private function hold(int $amount, ?array $subject = null): array
    {
        $intent = $this->ask($amount, CaptureMode::Later, subject: $subject);
        $this->tell(1, $this->card->customerPays((string) $intent['gateway_ref']));

        return $this->payments->get(1, $intent['id']);
    }

    /** @param array{body: string, headers: array<string, string>} $note */
    private function tell(int $tenantId, array $note): bool
    {
        return $this->payments->receive($tenantId, 'fake', $note['body'], $note['headers']);
    }

    /** @return list<array<string, mixed>> */
    private function waiting(): array
    {
        return $this->store->waiting(1, gmdate('Y-m-d H:i:s', time() + 86400), gmdate('Y-m-d H:i:s', time() - 3600));
    }

    private function later(string $by): void
    {
        $this->now = $this->now->modify($by);
    }

    private function number(string $sql): int
    {
        return (int) ($this->column($sql)[0] ?? 0);
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        $rows = $this->pdo->query($sql);
        self::assertNotFalse($rows);

        return array_values($rows->fetchAll(PDO::FETCH_COLUMN));
    }

    private function refuses(int $status, Closure $what, string $saying = ''): void
    {
        try {
            $what();
        } catch (PaymentRejectedException $e) {
            self::assertSame($status, $e->status, $e->clientMessage);
            self::assertStringContainsString($saying, $e->clientMessage);

            return;
        }
        self::fail('Refused with ' . $status);
    }

    /** An order, which is told what became of its payment. */
    private function subject(): RecordingPaymentSubject
    {
        $subject = new RecordingPaymentSubject();
        $this->payments->setSubject('order', $subject);

        return $subject;
    }

    private function limited(string $key, GatewayCapabilities $can): PaymentGateway
    {
        return new FakePaymentGateway($key, $can);
    }

    /** The card gateway, with something happening while it is being asked. */
    private function hooked(Closure $meanwhile): PaymentGateway
    {
        return new class ($this->card, $meanwhile) implements PaymentGateway {
            public function __construct(private readonly PaymentGateway $inner, private readonly Closure $meanwhile)
            {
            }

            public function key(): string
            {
                return $this->inner->key();
            }

            public function label(): array
            {
                return $this->inner->label();
            }

            public function isReady(int $tenantId): bool
            {
                return $this->inner->isReady($tenantId);
            }

            public function capabilities(int $tenantId): GatewayCapabilities
            {
                return $this->inner->capabilities($tenantId);
            }

            public function createIntent(IntentRequest $request): IntentResult
            {
                return $this->inner->createIntent($request);
            }

            public function capture(IntentRef $intent, int $amountMinor, string $idempotencyKey): IntentStatus
            {
                ($this->meanwhile)('capture');

                return $this->inner->capture($intent, $amountMinor, $idempotencyKey);
            }

            public function void(IntentRef $intent, string $idempotencyKey): IntentStatus
            {
                ($this->meanwhile)('void');

                return $this->inner->void($intent, $idempotencyKey);
            }

            public function refund(IntentRef $intent, int $amountMinor, string $reason, string $idempotencyKey): RefundResult
            {
                ($this->meanwhile)('refund');

                return $this->inner->refund($intent, $amountMinor, $reason, $idempotencyKey);
            }

            public function status(IntentRef $intent): IntentStatus
            {
                return $this->inner->status($intent);
            }

            public function receive(int $tenantId, string $rawBody, array $headers): array
            {
                return $this->inner->receive($tenantId, $rawBody, $headers);
            }
        };
    }

    private function secondConnection(): PDO
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs separate Postgres connections; SQLite serialises writers by itself.');
        }
        $dsn = (string) preg_replace('/dbname=[^;]+/', 'dbname=' . $this->column('SELECT current_database()')[0], (string) ($_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN')));
        $user = (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity');
        $password = (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev');
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('SET search_path TO ' . $this->column('SELECT current_schema()')[0] . ', public');

        return $pdo;
    }
}
