<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Payments\CaptureMode;
use Whity\Sdk\Payments\IntentRef;
use Whity\Sdk\Payments\IntentRequest;
use Whity\Sdk\Payments\IntentState;
use Whity\Sdk\Payments\PaymentGateway;
use Whity\Sdk\Payments\PaymentGatewayException;

/**
 * What every {@see PaymentGateway} promises (SDK 1.193). Extend it in your
 * plugin's tests with your gateway over a recorded or scripted provider.
 */
abstract class PaymentGatewayContractTestCase extends TestCase
{
    /** A gateway that {@see workspace()} has set up and {@see otherWorkspace()} has not. */
    abstract protected function gateway(): PaymentGateway;

    /**
     * Make the payment at the provider: paid, or reserved with capture later.
     *
     * @return array{body: string, headers: array<string, string>} the signed notification about it
     */
    abstract protected function pay(PaymentGateway $gateway, IntentRef $intent): array;

    protected function workspace(): int
    {
        return 7;
    }

    protected function otherWorkspace(): int
    {
        return 8;
    }

    protected function currency(): string
    {
        return 'USD';
    }

    protected function amountMinor(): int
    {
        return 2000;
    }

    public function testItHasAKeyAndAName(): void
    {
        $gateway = $this->gateway();
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9-]{1,39}$/', $gateway->key());
        self::assertNotSame('', trim($gateway->label()['en'] ?? ''), 'a name in English');
        self::assertNotSame('', trim($gateway->label()['ar'] ?? ''), 'a name in Arabic');
    }

    public function testOnlyAWorkspaceThatSetItUpCanTakeMoney(): void
    {
        $gateway = $this->gateway();
        self::assertTrue($gateway->isReady($this->workspace()));
        self::assertFalse($gateway->isReady($this->otherWorkspace()));
        try {
            $gateway->createIntent($this->request(tenantId: $this->otherWorkspace()));
            self::fail('a workspace that has not set it up took money');
        } catch (PaymentGatewayException $e) {
            self::assertSame(PaymentGatewayException::NOT_READY, $e->reason);
        }
    }

    public function testItAcceptsWhatItSaysItAccepts(): void
    {
        $can = $this->gateway()->capabilities($this->workspace());
        self::assertTrue($can->accepts($this->currency(), $this->amountMinor()));
        self::assertFalse($can->accepts($this->currency(), 0));
    }

    public function testAPaymentIsTakenAndTheNotificationNamesIt(): void
    {
        $gateway = $this->gateway();
        $intent = $this->made($gateway, CaptureMode::Now);
        $sent = $this->pay($gateway, $intent);
        $events = $gateway->receive($this->workspace(), $sent['body'], $sent['headers']);
        self::assertCount(1, $events);
        self::assertSame(
            [$intent->gatewayRef, IntentState::Captured, $this->amountMinor(), $this->currency()],
            [$events[0]->gatewayRef, $events[0]->state, $events[0]->amountMinor, $events[0]->currency]
        );
        self::assertSame($events[0]->id, $gateway->receive($this->workspace(), $sent['body'], $sent['headers'])[0]->id, 'the same id when it is sent again');
    }

    public function testANotificationThatIsNotTheProvidersIsRefused(): void
    {
        $gateway = $this->gateway();
        $sent = $this->pay($gateway, $this->made($gateway, CaptureMode::Now));
        $wrong = [
            'changed body' => [$this->workspace(), $sent['body'] . ' ', $sent['headers']],
            'no signature' => [$this->workspace(), $sent['body'], []],
            'another workspace' => [$this->otherWorkspace(), $sent['body'], $sent['headers']],
        ];
        foreach ($wrong as $why => [$tenantId, $body, $headers]) {
            try {
                $gateway->receive($tenantId, $body, $headers);
                self::fail('accepted: ' . $why);
            } catch (PaymentGatewayException $e) {
                self::assertSame(PaymentGatewayException::UNVERIFIED, $e->reason, $why);
            }
        }
    }

    public function testTheSameRefundIsMadeOnce(): void
    {
        $gateway = $this->gateway();
        if (!$gateway->capabilities($this->workspace())->refunds) {
            self::markTestSkipped('This gateway does not refund.');
        }
        $intent = $this->made($gateway, CaptureMode::Now);
        $this->pay($gateway, $intent);
        $first = $gateway->refund($intent, $this->amountMinor(), 'Cancelled', 'refund-key-1');
        self::assertSame($first->gatewayRef, $gateway->refund($intent, $this->amountMinor(), 'Cancelled', 'refund-key-1')->gatewayRef);
    }

    public function testMoneyHeldIsTakenLaterOrLetGo(): void
    {
        $gateway = $this->gateway();
        if (!$gateway->capabilities($this->workspace())->holds) {
            self::markTestSkipped('This gateway does not hold money.');
        }
        $taken = $this->made($gateway, CaptureMode::Later);
        $sent = $this->pay($gateway, $taken);
        self::assertSame(IntentState::Authorised, $gateway->receive($this->workspace(), $sent['body'], $sent['headers'])[0]->state);
        $status = $gateway->capture($taken, $this->amountMinor(), 'capture-key-1');
        self::assertSame([IntentState::Captured, $this->amountMinor()], [$status->state, $status->amountMinor]);

        $released = $this->made($gateway, CaptureMode::Later);
        $this->pay($gateway, $released);
        self::assertSame(IntentState::Voided, $gateway->void($released, 'void-key-1')->state);
    }

    private function request(CaptureMode $capture = CaptureMode::Now, ?int $tenantId = null): IntentRequest
    {
        return new IntentRequest(
            $tenantId ?? $this->workspace(),
            'pi_' . bin2hex(random_bytes(12)),
            $this->amountMinor(),
            $this->currency(),
            $capture,
            'Booking deposit',
            'https://app.example.com/booking/abc',
        );
    }

    private function made(PaymentGateway $gateway, CaptureMode $capture): IntentRef
    {
        $request = $this->request($capture);
        $result = $gateway->createIntent($request);
        self::assertSame(IntentState::RequiresAction, $result->state);

        return new IntentRef($request->tenantId, $result->gatewayRef, $request->reference, $request->amountMinor, $request->currency);
    }
}
