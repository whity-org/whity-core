<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Whity\Http\Middleware\EnforceTenantIsolation;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Which paths are reachable WITHOUT a session, asked of the middleware that
 * decides it.
 *
 * THE BUG THIS EXISTS FOR. The payment webhook shipped registered as an
 * unauthenticated route, with a handler that verified signatures correctly and
 * a suite of tests that all passed. Every request to it returned 401, because
 * {@see EnforceTenantIsolation} refuses a path it does not recognise BEFORE the
 * router ever matches it — and a bank cannot hold a session, so no callback
 * could be delivered, no invoice could settle, and a tenant who had paid stayed
 * locked out.
 *
 * The handler's own tests could not have caught it. They call
 * `PaymentWebhookApiHandler::receive()` directly, which is the right way to
 * test a handler and says nothing whatever about whether a request reaches it.
 * The route was registered with `null` for auth, which reads like it settles
 * the question and does not: it tells the ROUTER not to require a session, and
 * the middleware above the router has its own list.
 *
 * So this asserts the property at the layer that owns it, for every route whose
 * whole purpose is to be reachable by somebody with no account: a bank, a
 * courier holding a printed decision, a stranger filling in a public form.
 */
final class PublicRouteReachabilityTest extends TestCase
{
    /**
     * Paths that MUST bypass tenant resolution, each with the reason it cannot
     * have a session.
     *
     * @return iterable<string, array{string}>
     */
    public static function pathsWithNoPossibleSession(): iterable
    {
        yield 'a bank posting a settlement callback' => ['/api/v1/payments/webhook/cliq'];
        yield 'any payment provider, by name' => ['/api/v1/payments/webhook/anything'];
        yield 'a provider telling a workspace about a customer\'s payment' => ['/api/v1/webhooks/payments/whity-pay'];
        yield 'a citizen verifying a printed document' => ['/api/v1/document-verifications/sometoken'];
        yield 'a browser fetching the UI language before login' => ['/api/v1/translations/ar/admin'];
        yield 'a student redeeming an activation code' => ['/api/v1/public/licensing/redeem'];
        yield 'a customer opening a quote link' => ['/api/v1/public/quotes/' . str_repeat('a', 64)];
        yield 'a customer accepting a quote' => ['/api/v1/public/quotes/' . str_repeat('a', 64) . '/accept'];
        yield 'a customer opening their area' => ['/api/v1/customer-area/example-bakery'];
        yield 'a customer opening their bills' => ['/api/v1/customer-area/example-bakery/bills'];
        yield 'a customer moving a booking' => ['/api/v1/customer-area/example-bakery/bookings/12/move'];
        yield 'a customer reading a conversation' => ['/api/v1/customer-area/example-bakery/messages/7'];
        yield 'a customer opening their private chats' => ['/api/v1/customer-area/example-bakery/private-chats'];
        yield 'a customer writing in a private chat' => ['/api/v1/customer-area/example-bakery/private-chats/direct/12/messages'];
        yield 'a customer getting a new code for their loyalty cards' => ['/api/v1/customer-area/example-bakery/loyalty/code'];
        yield 'a customer adding a loyalty card to their wallet' => ['/api/v1/customer-area/example-bakery/loyalty/wallet'];
        yield 'a customer reading the coupons given to them' => ['/api/v1/customer-area/example-bakery/coupons'];
        yield 'a customer reading their own referral code' => ['/api/v1/customer-area/example-bakery/referral'];
        yield 'a friend opening a customer\'s referral link' => ['/api/v1/customer-area/example-bakery/referral/open'];
        yield 'a phone asking for its loyalty card' => ['/api/v1/public/wallet-cards/7/phone-wallets/k/abc/v1/passes/pass.com.example.card/loyalty-3'];
        yield 'a customer opening a plugin screen' => ['/api/v1/customer-area/example-bakery/x/courses'];
        yield 'a plugin screen asking for its token' => ['/api/v1/customer-area/example-bakery/x/courses/token'];
        yield 'a customer declining a quote' => ['/api/v1/public/quotes/' . str_repeat('a', 64) . '/decline'];
        yield 'a customer opening a proposal link' => ['/api/v1/public/proposals/' . str_repeat('a', 64)];
        yield 'a customer opening a proposal as a PDF' => ['/api/v1/public/proposals/' . str_repeat('a', 64) . '/pdf'];
        yield 'a customer accepting a phase' => ['/api/v1/public/proposals/' . str_repeat('a', 64) . '/phases/12/accept'];
        yield 'a customer declining a phase' => ['/api/v1/public/proposals/' . str_repeat('a', 64) . '/phases/12/decline'];
        yield 'anyone scanning a printed proposal' => ['/api/v1/public/proposal-scopes/' . str_repeat('a', 64)];
        yield 'an error in somebody\'s browser' => ['/api/v1/public/browser-errors'];
        yield 'stopping reminders about a form' => ['/api/v1/public/form-reminders/' . str_repeat('a', 64) . '/stop'];
        yield 'a customer answering questions for a proposal' => ['/api/v1/public/proposal-questions/' . str_repeat('a', 64)];
        yield 'an operator who cannot sign in opening their one-time link' => ['/api/v1/auth/operator-link'];    }

    #[DataProvider('pathsWithNoPossibleSession')]
    public function testAPathWithNoPossibleSessionIsReachable(string $path): void
    {
        self::assertTrue(
            EnforceTenantIsolation::pathBypassesTenantResolution($path),
            "{$path} is refused before it is routed, so nobody without an account can reach it — "
            . 'which for this path means it can never be used at all.'
        );
    }

    /**
     * AND THE OPENING IS EXACTLY ONE SEGMENT WIDE.
     *
     * This is the lesson `/api/v1/translations/` records in the middleware: it
     * was an open prefix, and the first admin route added beneath it inherited
     * public reachability silently. The payment surface is where that mistake
     * would be most expensive, so anything deeper than the provider name must
     * still be refused.
     */
    #[DataProvider('pathsThatMustStayPrivate')]
    public function testTheOpeningDoesNotExtendBeyondTheCallbackItself(string $path): void
    {
        self::assertFalse(
            EnforceTenantIsolation::pathBypassesTenantResolution($path),
            "{$path} bypasses tenant resolution, which it must not — the webhook opening is "
            . 'anchored to one segment precisely so the next route under /payments/ is not '
            . 'public by accident.'
        );
    }

    /** @return iterable<string, array{string}> */
    public static function pathsThatMustStayPrivate(): iterable
    {
        yield 'anything deeper than the provider name' => ['/api/v1/payments/webhook/cliq/replay'];
        yield 'anything deeper than the gateway' => ['/api/v1/webhooks/payments/whity-pay/replay'];
        yield 'a workspace\'s payments' => ['/api/v1/payments/intents'];
        yield 'the payments root' => ['/api/v1/payments'];
        yield 'a sibling under payments' => ['/api/v1/payments/methods'];
        yield 'anything deeper under public licensing' => ['/api/v1/public/licensing/redeem/replay'];
        yield 'the licensing admin surface' => ['/api/v1/licensing/devices'];
        yield 'issuing a code, which is a privileged sale' => ['/api/v1/licensing/codes'];
        yield 'a tenant reading its own invoices' => ['/api/v1/billing/invoices'];
        yield 'a tenant starting a payment' => ['/api/v1/billing/invoices/7/pay'];
        yield 'the operator plan catalogue' => ['/api/v1/plans'];
        yield 'the operator promotion catalogue' => ['/api/v1/promotions'];
        yield 'anything else under a customer area' => ['/api/v1/customer-area/example-bakery/admin'];
        yield 'the settings of private chats' => ['/api/v1/private-chats/settings'];
        yield 'private chats outside a customer area' => ['/api/v1/me/private-chats'];
        yield 'a wallet card address that names no issuer' => ['/api/v1/public/wallet-cards/7'];
        yield 'deeper than a plugin screen token' => ['/api/v1/customer-area/example-bakery/x/courses/token/again'];
        yield 'deeper than a customer area booking' => ['/api/v1/customer-area/example-bakery/bookings/12/move/again'];
        yield 'the customer area settings' => ['/api/v1/settings/customer-area'];
        yield 'anything else under a quote link' => ['/api/v1/public/quotes/' . str_repeat('a', 64) . '/revise'];
        yield 'the staff quotes list' => ['/api/v1/sales/quotes'];
        yield 'anything else under a proposal link' => ['/api/v1/public/proposals/' . str_repeat('a', 64) . '/send'];
        yield 'anything else on a phase' => ['/api/v1/public/proposals/' . str_repeat('a', 64) . '/phases/12/scan'];
        yield 'deeper than a proposal scope' => ['/api/v1/public/proposal-scopes/' . str_repeat('a', 64) . '/pdf'];
        yield 'deeper than the questions for a proposal' => ['/api/v1/public/proposal-questions/' . str_repeat('a', 64) . '/link'];
        yield 'the questions staff sent' => ['/api/v1/proposals/setups'];
        yield 'the staff proposals list' => ['/api/v1/proposals'];
    }

    /**
     * The billing surface a CUSTOMER uses is not public, and that distinction is
     * the whole point of anchoring: the callback is reachable because a bank has
     * no account, while everything a person reaches has one and must resolve a
     * tenant before RBAC can say anything about it.
     */
    public function testTheTenantFacingBillingSurfaceStaysBehindAuth(): void
    {
        foreach (['/api/v1/billing/invoices', '/api/v1/billing/methods'] as $path) {
            self::assertFalse(EnforceTenantIsolation::pathBypassesTenantResolution($path), $path);
        }
    }
}
