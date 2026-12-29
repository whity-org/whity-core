<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Billing\External\AccessRecorder;
use Whity\Core\Billing\External\BillingPortal;
use Whity\Core\Billing\External\BillingActor;
use Whity\Core\Billing\External\BillingPortalException;
use Whity\Core\Billing\External\BillingSubject;
use Whity\Core\Billing\External\EventLedger;
use Whity\Core\Billing\External\Receipt;
use Whity\Core\Billing\External\ResolvingBillingPortal;
use Whity\Core\Billing\External\SdkBillingPortalBridge;
use Whity\Core\Plan\PlanService;
use Whity\Sdk\Billing\PlanPriceTerms;
use Whity\Core\Billing\External\WebhookVerifier;
use Whity\Core\Db\DbBool;
use Whity\Core\Plan\PlanVisibility;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/**
 * Buying a subscription, and finding out whether one was bought.
 *
 * Three routes, and they are not alike.
 *
 * `checkout` and `returnFrom` are ordinary authenticated tenant actions.
 * `webhook` has no user behind it at all: the sender is a server that holds no
 * session and never will, so the signature is the credential — which is why it
 * is verified over the raw bytes before the payload is so much as decoded.
 *
 * ── The rule that shapes all three ──────────────────────────────────────────
 *
 * NOTHING THE CALLER SAYS GRANTS ACCESS. Not the `status` on the return URL,
 * which arrives in a browser the payer controls and which anyone can type. Not
 * the body of a notification, even a correctly signed one. Both are treated as
 * the same thing: a hint about WHICH tenant to go and ask about. The answer
 * always comes from asking the billing service directly.
 *
 * That costs one HTTP call per event and buys two things. Out-of-order delivery
 * stops mattering, because there is no ordering to get wrong — every event
 * results in "what is true now". And the notification payload never becomes a
 * write path, so the blast radius of a leaked signing secret is someone being
 * able to make us re-read our own state.
 */
final class ExternalBillingApiHandler
{
    /** Answers a signed sender understands: 2xx is "delivered", anything else retries. */
    private const ACK = ['received' => true];

    public function __construct(
        private readonly BillingPortal $portal,
        private readonly AccessRecorder $recorder,
        private readonly EventLedger $ledger,
        private readonly WebhookVerifier $verifier,
        private readonly SettingsService $settings,
        private readonly RoleChecker $roleChecker,
        private readonly PDO $pdo,
        private readonly string $appUrl,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    private ?\Whity\Core\Billing\WorkspaceTrial $workspaceTrial = null;
    private ?\Whity\Core\Billing\WorkspacePause $workspacePause = null;

    /** The plan is not for private people (WHIT-1751). */
    private function isPrivatePerson(Request $request, int $tenantId): bool
    {
        $profileId = is_object($request->user) ? ($request->user->profile_id ?? null) : null;

        return is_int($profileId) && PrivatePeople::includes($this->pdo, $profileId, $tenantId);
    }

    // ── the tenant-facing surface ───────────────────────────────────────────

    /**
     * POST /api/v1/billing/checkout — somewhere to send this tenant to pay.
     *
     * The client names a PLAN, never a price on the billing service. Letting a
     * caller pass the other side's price identifier straight through would make
     * "which plan am I buying" a decision taken in the browser, and a tenant
     * could name the cheapest price for the most expensive plan.
     */
    public function checkout(Request $request): Response
    {
        $tenantId = $this->requireTenant($request, CorePermissions::BILLING_PAY);
        if ($tenantId instanceof Response) {
            return $tenantId;
        }

        if (!$this->portal->isConfigured()) {
            return Response::error('This deployment does not sell subscriptions.', 404);
        }

        $body = JsonBody::parsed($request);
        $planKey = $body['plan_key'] ?? null;
        if (!is_string($planKey) || trim($planKey) === '') {
            return Response::error('Name the plan to buy with plan_key.', 422);
        }
        $planKey = trim($planKey);

        // ── WHICH KIND IS THIS, AND MAY THEY BUY IT ────────────────────────
        //
        // A TIER and an ADD-ON have opposite preconditions, and getting either
        // backwards sells the wrong thing.
        //
        // Buying a SECOND TIER opens a second subscription beside the first —
        // the billing service has no notion this customer already has one — so
        // it charges again, renews both, and the customer pays twice a month
        // until somebody notices.
        //
        // Buying an ADD-ON with NO tier is the mirror image: devices are sold
        // beside a subscription, not instead of one, and a tenant who bought
        // them alone would be let into the product by an add-on nobody sold
        // them a tier for.
        //
        // Enforced HERE rather than by which buttons a screen draws. Anyone can
        // POST this, and the screen is the one thing certain to be stale the
        // moment a payment lands.
        //
        // A FAILURE TO ASK IS NOT A LICENCE TO CHARGE: if the billing service
        // cannot be reached this refuses, because the cost of a wrong "they have
        // not paid" is a double charge and the cost of a wrong "they have" is a
        // retry.
        $isAddon = $this->planIsAddon($tenantId, $planKey);
        // A PAID PLUGIN (`plugin.<slug>.<plan>`, WHIT-1127) is its own product:
        // a Free workspace may buy one, and it never touches the tier. What
        // must not happen is buying the same plugin twice.
        $isPluginAddon = $isAddon && str_starts_with(trim($planKey), 'plugin.');

        try {
            $hasAccess = $this->portal->accessFor(BillingSubject::forTenant($tenantId))->hasAccess;
        } catch (BillingPortalException $e) {
            return $this->portalFailure($e, 'check an existing subscription', ['tenant_id' => $tenantId]);
        }

        if ($isPluginAddon && $this->holdsPluginProduct($tenantId, trim($planKey))) {
            return Response::error('This workspace already has this plugin.', 409);
        }

        if (!$isAddon && $hasAccess) {
            return Response::error('This workspace already has an active subscription.', 409);
        }

        if ($isAddon && !$isPluginAddon && !$hasAccess) {
            return Response::error(
                'This workspace needs an active subscription before it can buy add-ons.',
                409
            );
        }

        $interval = $body['billing_period'] ?? 'month';
        $interval = is_string($interval) && $interval !== '' ? $interval : 'month';

        try {

            $priceRef = $this->externalPriceRef($tenantId, trim($planKey), $interval);

        } catch (BillingPortalException $e) {

            return $this->portalFailure($e, 'find the price', ['tenant_id' => $tenantId]);

        }
        if ($priceRef === null) {
            return Response::error('That plan cannot be bought on these terms.', 422);
        }

        // WHIT-1207: the payment step after creating a workspace comes back to
        // the setup flow, not to Billing. Only this one fixed word is taken,
        // never an address from the caller.
        $fromSetup = ($body['after'] ?? null) === 'setup';
        $returnUrl = $this->appUrl . ($fromSetup ? '/setup/pay/done' : '/billing/return');
        // `/billing`, not `/billing/plans`: the latter does not exist and 404'd
        // every payer who abandoned the hosted page.
        $cancelUrl = $this->appUrl . ($fromSetup ? '/setup/pay' : '/billing');

        // WHIT-1207 (owner 2026-11-18): a workspace still in the free trial of
        // its own plan adds a card WITHOUT losing the rest of the trial: the
        // first charge is when the trial ends. The days come from our own
        // record of the trial, never from the request. A portal that cannot
        // start a trial falls through to an ordinary checkout, which is what
        // Billing's Pay always did; the setup step is not offered there.
        $trialDays = !$isAddon ? $this->workspaceTrial?->trialDaysForCheckout($tenantId, trim($planKey)) : null;
        $trialBridge = $trialDays !== null ? $this->pluginBridge() : null;
        if ($trialDays !== null && $trialBridge !== null && $trialBridge->takesTrials()) {
            try {
                $handoff = $trialBridge->startCheckoutWithTrial(
                    $this->actorFor($request),
                    BillingSubject::forTenant($tenantId),
                    $priceRef,
                    $trialDays,
                    $returnUrl,
                    $cancelUrl,
                );
            } catch (BillingPortalException $e) {
                return $this->portalFailure($e, 'start a checkout', ['tenant_id' => $tenantId]);
            }

            return Response::json(['data' => ['url' => $handoff->url, 'trial_days' => $trialDays]]);
        }

        // SDK 1.110: a plugin sold per seat (Whity for Salons per chair) is
        // bought for the count the workspace set, never a number the caller
        // sends.
        $quantity = $isPluginAddon ? ($this->pluginSeats?->quantityForPlan(trim($planKey), $tenantId) ?? 1) : 1;
        if ($quantity > 1) {
            $bridge = $this->pluginBridge();
            if ($bridge === null) {
                return Response::error('This payment provider can\'t sell several at once.', 422, ['reason' => 'quantity_unsupported']);
            }
            try {
                $handoff = $bridge->startCheckoutForQuantity(
                    $this->actorFor($request),
                    BillingSubject::forTenant($tenantId),
                    $priceRef,
                    $quantity,
                    $returnUrl,
                    $cancelUrl,
                );
            } catch (BillingPortalException $e) {
                return $this->portalFailure($e, 'start a checkout', ['tenant_id' => $tenantId]);
            }

            return Response::json(['data' => ['url' => $handoff->url, 'quantity' => $quantity]]);
        }

        try {
            $handoff = $this->portal->startCheckout(
                $this->actorFor($request),
                BillingSubject::forTenant($tenantId),
                $priceRef,
                $returnUrl,
                $cancelUrl,
            );
        } catch (BillingPortalException $e) {
            return $this->portalFailure($e, 'start a checkout', ['tenant_id' => $tenantId]);
        }

        // The reference is a capability token and is deliberately NOT returned:
        // the browser needs the destination, and nothing else here has to reach
        // it. The return redirect carries the reference back when it is needed.
        return Response::json(['data' => ['url' => $handoff->url]]);
    }

    /**
     * GET /api/v1/billing/return — the payer is back. Go and ask what happened.
     *
     * THE QUERY STRING IS EVIDENCE OF NOTHING. `?status=completed` can be typed
     * into an address bar by anyone who has read the documentation. It is used
     * for one thing — deciding which message to render — and even that is taken
     * from the billing service rather than the URL whenever it can be.
     */
    public function returnFrom(Request $request): Response
    {
        $tenantId = $this->requireTenant($request, CorePermissions::BILLING_VIEW);
        if ($tenantId instanceof Response) {
            return $tenantId;
        }

        // A DEPLOYMENT THAT SELLS NOTHING MUST NOT REVOKE ANYBODY. With no
        // billing service configured the portal answers, truthfully, "no
        // relationship" — and for a tenant who already has one recorded that
        // would read as "and now it is gone", silently walling a paying customer
        // because somebody cleared an environment variable. There is nothing to
        // confirm here, so nothing is read and nothing is written.
        //
        // The Billing page asks this with no checkout reference on every visit,
        // just to learn the state (WHIT-1537): that is an ordinary question on
        // a deployment that sells nothing, so it gets an ordinary answer, not a
        // 404 in every browser console. A payer coming BACK from a checkout
        // (a reference given) still hears that nothing is sold here.
        $query = self::queryParams($request);
        $reference = $query['checkout'] ?? '';

        if (!$this->portal->isConfigured()) {
            if ($reference === '') {
                return Response::json(['data' => [
                    'has_access' => false,
                    'status' => null,
                    'plan' => null,
                    'plan_name' => null,
                    'access_until' => null,
                    'cancel_at_period_end' => false,
                    'checkout_status' => null,
                    'sells_subscriptions' => false,
                ]]);
            }

            return Response::error('This deployment does not sell subscriptions.', 404);
        }

        $checkoutStatus = null;
        // No second isConfigured() check — the guard above already returned.
        if ($reference !== '') {
            try {
                $checkoutStatus = $this->portal->checkoutStatus($reference);
            } catch (BillingPortalException $e) {
                // Not fatal. This only chooses wording; the access read below is
                // what decides anything, and it is asked independently.
                $this->logger->info('Could not read a checkout status on return', [
                    'tenant_id' => $tenantId,
                    'reason' => $e->reason,
                ]);
            }
        }

        try {
            $snapshot = $this->portal->accessFor(BillingSubject::forTenant($tenantId));
        } catch (BillingPortalException $e) {
            return $this->portalFailure($e, 'read access on return', ['tenant_id' => $tenantId]);
        }

        $this->recorder->record($tenantId, $snapshot);

        return Response::json(['data' => [
            'has_access' => $snapshot->hasAccess,
            'status' => $snapshot->status,
            'plan' => $snapshot->planCode,
            // The plan's name as the cards show it (WHIT-1397): the code is
            // the billing service's key, which people should never read.
            'plan_name' => $this->planName($snapshot->planCode),
            'access_until' => $snapshot->accessUntil,
            'cancel_at_period_end' => $snapshot->cancelAtPeriodEnd,
            // From the billing service when it could be reached, null otherwise
            // — never the query string's copy of it.
            'checkout_status' => $checkoutStatus,
            'sells_subscriptions' => true,
        ]]);
    }

    // ── the machine-facing surface ──────────────────────────────────────────

    /**
     * POST /api/v1/billing/webhook — a notification that something changed.
     *
     * Exempt from user authentication because there is no user: a billing
     * service cannot hold a session. What makes it safe is the signature, and
     * the fact that the payload is never a write path — see the class docblock.
     *
     * ANSWERS 200 FOR ANYTHING IT HAS DELIBERATELY IGNORED, including events it
     * does not care about and subjects that are not tenants. A non-2xx tells the
     * sender to retry, and retrying will not make an event we chose to skip
     * become interesting — it would just burn the delivery budget that a real
     * failure needs.
     */
    public function webhook(Request $request): Response
    {
        // RAW BYTES, FIRST, BEFORE ANY PARSING. Re-encoding a decoded payload
        // reorders keys and changes escaping, so the bytes signed stop being the
        // bytes verified and every honest delivery fails.
        $raw = $request->getBody();

        if (!$this->verifier->verify(
            $raw,
            (string) ($request->getHeader('X-Pay-Signature') ?? ''),
            (string) ($request->getHeader('X-Pay-Timestamp') ?? ''),
        )) {
            // No detail. A verifier that explained which part failed would be a
            // tool for forging the next attempt.
            $this->logger->warning('Rejected an unverified billing notification', [
                'bytes' => strlen($raw),
            ]);

            return Response::error('Unauthorized', 401);
        }

        $eventId = (string) ($request->getHeader('X-Pay-Event-Id') ?? '');
        $payload = json_decode($raw, true);
        $type = is_array($payload) && is_string($payload['type'] ?? null) ? $payload['type'] : '';

        if (!$this->ledger->claim($eventId)) {
            // Already seen, or unidentifiable. Either way this is a success from
            // the sender's point of view: the event has been dealt with.
            return Response::json(self::ACK);
        }

        // Only subscription changes matter. Payment events describe money, which
        // is not what whity-core is asking about — and acting on one would mean
        // deciding for ourselves what a payment implies about access, which is
        // exactly the reasoning the billing service owns.
        if ($type !== 'subscription.updated') {
            return Response::json(self::ACK);
        }

        $subjectRef = self::subjectFrom($payload);
        if ($subjectRef === null) {
            // A subscription event naming nobody. Nothing to act on, and
            // nothing a retry would improve.
            return Response::json(self::ACK);
        }

        return $this->reread($eventId, $subjectRef);
    }

    /**
     * Go and ask what is true for a subject a verified notification named, and
     * record it. Shared by the hosted service's notification and a provider
     * plugin's, so both stay one path: the payload names a subject, the answer
     * comes from the portal.
     */
    private function reread(string $eventId, string $subjectRef): Response
    {
        $tenantId = BillingSubject::tenantIdFrom($subjectRef);
        if ($tenantId === null) {
            // Not a tenant of this deployment: perhaps what a vendor pays its
            // platform (WHIT-1519), otherwise an event about something else.
            try {
                $this->vendorBilling?->reread($subjectRef);
            } catch (BillingPortalException $e) {
                if ($e->isTransient()) {
                    $this->ledger->release($eventId);

                    return Response::error('Try again shortly.', 503);
                }
                $this->logger->error('A vendor payment notification could not be acted on', ['reason' => $e->reason]);
            } catch (\Throwable $e) {
                $this->ledger->release($eventId);

                throw $e;
            }

            return Response::json(self::ACK);
        }

        try {
            $snapshot = $this->portal->accessFor($subjectRef);
        } catch (BillingPortalException $e) {
            if ($e->isTransient()) {
                // Put the id back, or the retry we are about to ask for would be
                // recognised as a duplicate and dropped — and this tenant's
                // access would never be corrected.
                $this->ledger->release($eventId);

                return Response::error('Try again shortly.', 503);
            }

            $this->logger->error('A billing notification could not be acted on', [
                'tenant_id' => $tenantId,
                'reason' => $e->reason,
            ]);

            return Response::json(self::ACK);
        }

        $this->recorder->record($tenantId, $snapshot);

        return Response::json(self::ACK);
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /**
     * GET /api/v1/billing/receipts — what this tenant has paid.
     *
     * A TENANT BILLED EXTERNALLY HAS NO LOCAL INVOICE, by design: the local
     * billing run stands down for them so nobody is charged twice. Which meant
     * the billing screen showed an empty invoice table to a customer who had
     * just paid — accurate about our records, and a lie about their money.
     *
     * These are receipts, not invoices we issued. They are never read to decide
     * anything; access is a separate question with a separate answer.
     */
    public function receipts(Request $request): Response
    {
        $tenantId = $this->requireTenant($request, CorePermissions::BILLING_VIEW);
        if ($tenantId instanceof Response) {
            return $tenantId;
        }

        // WHIT-1153: payments made in cash, recorded by the operator, sit in
        // the same history, marked "cash", whether or not a provider is set up.
        $cash = array_map(static fn (array $c): array => [
            'number' => $c['receipt_number'],
            'status' => $c['voided_at'] !== null ? 'voided' : 'paid',
            'total_minor' => $c['amount_minor'],
            'currency' => $c['currency'],
            'paid_at' => $c['paid_on'],
            'issued_at' => $c['recorded_at'],
            'source' => 'cash',
            'plan_key' => $c['plan_key'],
            'quantity' => $c['quantity'],
            'covers_until' => $c['period_end'],
        ], $this->cashPayments?->forWorkspace($tenantId) ?? []);

        if (!$this->portal->isConfigured()) {
            // Nothing was ever paid through a service this deployment does not
            // have; only what was paid in cash, if anything.
            return Response::json(['data' => $cash]);
        }

        try {
            $receipts = $this->portal->receiptsFor(BillingSubject::forTenant($tenantId));
        } catch (BillingPortalException $e) {
            return $this->portalFailure($e, 'read payment history', ['tenant_id' => $tenantId]);
        }

        $rows = [...array_map(static fn (Receipt $r): array => $r->toArray(), $receipts), ...$cash];
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['paid_at'] ?? ''), (string) ($a['paid_at'] ?? '')));

        return Response::json(['data' => $rows]);
    }

    /**
     * POST /api/v1/billing/quantity — buy more seats, or fewer.
     *
     * THE ONLY CHANGE THE BILLING SERVICE SUPPORTS. There is no way to move a
     * subscription to a different PLAN in place; that would mean cancelling and
     * buying again, which either double-charges or leaves a gap in cover, so it
     * is refused rather than faked.
     *
     * PRORATION IS NOT DESCRIBED HERE, because it is not ours. An increase is
     * charged immediately for the unused part of the period; a decrease is never
     * charged or refunded and applies at renewal. Quoting a figure of our own
     * would put a number on screen that the invoice then contradicts.
     */
    public function changeQuantity(Request $request): Response
    {
        $tenantId = $this->requireTenant($request, CorePermissions::BILLING_PAY);
        if ($tenantId instanceof Response) {
            return $tenantId;
        }

        $body = JsonBody::parsed($request);
        $quantity = $body['quantity'] ?? null;
        if (!is_int($quantity) || $quantity < 1) {
            return Response::error('quantity must be a whole number of at least 1.', 422);
        }

        // THE SUBSCRIPTION REFERENCE COMES FROM OUR OWN RECORD, never from the
        // request. A caller naming a subscription id would be naming somebody
        // else's the moment they guessed one, and the billing service has no way
        // to know the caller is not entitled to it.
        $subscriptionRef = $this->subscriptionRefFor($tenantId);
        if ($subscriptionRef === null) {
            return Response::error('This workspace has no subscription to change.', 409);
        }

        try {
            $this->portal->changeQuantity($this->actorFor($request), $subscriptionRef, $quantity);
            $snapshot = $this->portal->accessFor(BillingSubject::forTenant($tenantId));
        } catch (BillingPortalException $e) {
            return $this->portalFailure($e, 'change the subscription quantity', ['tenant_id' => $tenantId]);
        }

        $this->recorder->record($tenantId, $snapshot);

        return Response::json(['data' => ['has_access' => $snapshot->hasAccess]]);
    }

    /**
     * POST /api/v1/billing/change-plan — move this tenant's subscription to another tier.
     *
     * THE ONE THING CHECKOUT REFUSES. A second checkout opens a second subscription
     * beside the first, so a tier change goes through {@see BillingPortal::changePlan()},
     * which moves the subscription we already hold. Its reference comes from our
     * own record, and the price from the plan the caller named, exactly as checkout.
     *
     * WHEN IT TAKES EFFECT is decided here, because nobody expects to choose: more
     * expensive is charged now for the rest of the period, and cheaper starts at
     * renewal with nothing refunded. The amount is the billing service's, so this
     * never quotes one. A price this side can't compare takes effect at renewal,
     * because the wrong guess then costs a wait, not a charge.
     *
     * THE CALLER SENDS AN IDEMPOTENCY KEY, one per confirmed dialog. A key derived
     * only from the move would make "back to the old plan, then forward again"
     * look like a retry of the first move and do nothing.
     */
    public function changePlan(Request $request): Response
    {
        $tenantId = $this->requireTenant($request, CorePermissions::BILLING_PAY);
        if ($tenantId instanceof Response) {
            return $tenantId;
        }

        if (!$this->portal->isConfigured()) {
            return Response::error('This deployment does not sell subscriptions.', 404);
        }

        $body = JsonBody::parsed($request);
        $planKey = $body['plan_key'] ?? null;
        if (!is_string($planKey) || trim($planKey) === '') {
            return Response::error('Name the plan to move to with plan_key.', 422);
        }
        $planKey = trim($planKey);

        $clientKey = $body['idempotency_key'] ?? null;
        if (!is_string($clientKey) || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clientKey) !== 1) {
            return Response::error('Send an idempotency_key of 8 to 64 letters, digits, dashes or underscores.', 422);
        }

        if ($this->planIsAddon($tenantId, $planKey)) {
            return Response::error('An add-on is bought beside a plan, not moved to.', 422);
        }

        $current = $this->currentPlanKey($tenantId);
        if ($current === $planKey) {
            return Response::error('This workspace is already on that plan.', 409);
        }

        $interval = $body['billing_period'] ?? 'month';
        $interval = is_string($interval) && $interval !== '' ? $interval : 'month';

        try {

            $priceRef = $this->externalPriceRef($tenantId, $planKey, $interval);

        } catch (BillingPortalException $e) {

            return $this->portalFailure($e, 'find the price', ['tenant_id' => $tenantId]);

        }
        if ($priceRef === null) {
            return Response::error('That plan cannot be bought on these terms.', 422);
        }

        $subscriptionRef = $this->subscriptionRefFor($tenantId);
        if ($subscriptionRef === null) {
            return Response::error('This workspace has no subscription to change.', 409);
        }

        try {
            if (!$this->portal->accessFor(BillingSubject::forTenant($tenantId))->hasAccess) {
                return Response::error('This workspace needs an active subscription before it can change plan.', 409);
            }
        } catch (BillingPortalException $e) {
            return $this->portalFailure($e, 'check an existing subscription', ['tenant_id' => $tenantId]);
        }

        $isUpgrade = $this->isUpgrade($tenantId, $current, $planKey, $interval);
        $key = hash('sha256', implode(':', ['plan-change', $tenantId, $subscriptionRef, $priceRef, $clientKey]));

        try {
            $this->portal->changePlan(
                $this->actorFor($request),
                $subscriptionRef,
                $priceRef,
                $isUpgrade ? BillingPortal::PRORATION_IMMEDIATE : BillingPortal::PRORATION_AT_PERIOD_END,
                true,
                $key,
            );
        } catch (BillingPortalException $e) {
            return $this->portalFailure($e, 'change the plan', ['tenant_id' => $tenantId]);
        }

        $this->audit?->record('billing.plan_changed', [
            'tenant_id' => $tenantId,
            'target_type' => 'tenant',
            'target_id' => $tenantId,
            'metadata' => ['from' => $current, 'to' => $planKey, 'billing_period' => $interval, 'takes_effect' => $isUpgrade ? 'now' : 'renewal'],
        ]);

        // The move has happened. If this read fails the sweep catches up, and
        // saying "failed" would invite a retry of something that worked.
        try {
            $this->recorder->record($tenantId, $this->portal->accessFor(BillingSubject::forTenant($tenantId)));
        } catch (BillingPortalException $e) {
            $this->logger->warning('Plan changed, but the new access could not be read back', [
                'tenant_id' => $tenantId,
                'error' => $e->getMessage(),
            ]);
        }

        return Response::json(['data' => ['plan_key' => $planKey, 'takes_effect' => $isUpgrade ? 'now' : 'renewal']]);
    }

    /**
     * POST /api/v1/billing/provider-webhook — a payment provider's notification,
     * through the billing plugin (SDK 1.77, WHIT-1010).
     *
     * Same rules as {@see self::webhook()}: unauthenticated because the sender
     * holds no session, verified over the RAW bytes before anything is decoded
     * (inside the plugin's verifyNotification, which cannot hand back a subject
     * without verifying), and never a write path. The plugin returns only the
     * delivery id and the subject; what is true comes from accessFor().
     *
     * 404 when no plugin portal is in use: there is nobody here to verify the
     * signature, so the payload cannot even be judged.
     */
    public function providerWebhook(Request $request): Response
    {
        $bridge = $this->pluginBridge();
        if ($bridge === null) {
            return Response::error('Not found', 404);
        }

        $raw = $request->getBody();

        try {
            $notice = $bridge->call(fn () => $bridge->sdk()->verifyNotification($raw, $request->getHeaders()));
        } catch (BillingPortalException $e) {
            if ($e->reason === BillingPortalException::REASON_UNVERIFIED) {
                $this->logger->warning('Rejected an unverified payment provider notification', ['bytes' => strlen($raw)]);

                return Response::error('Unauthorized', 401);
            }

            if ($e->isTransient()) {
                return Response::error('Try again shortly.', 503);
            }

            $this->logger->error('A payment provider notification could not be read', ['reason' => $e->reason]);

            // Authentic but unreadable is our problem, and a retry will not fix it.
            return Response::json(self::ACK);
        }

        if ($notice === null) {
            return Response::json(self::ACK);
        }

        // Namespaced by the portal, so a provider event id can never collide
        // with one the hosted service sent.
        $eventId = $bridge->sdk()->name() . ':' . $notice->eventId;
        if (!$this->ledger->claim($eventId)) {
            return Response::json(self::ACK);
        }

        return $this->reread($eventId, $notice->subjectRef);
    }

    /**
     * POST /api/v1/billing/portal — a short-lived link to the provider's own
     * self-service page: card, invoices, cancelling (WHIT-1010).
     *
     * Only a plugin portal has one. The link is made for THIS tenant's subject,
     * never one the caller names.
     */
    public function customerPortal(Request $request): Response
    {
        $tenantId = $this->requireTenant($request, CorePermissions::BILLING_PAY);
        if ($tenantId instanceof Response) {
            return $tenantId;
        }

        $bridge = $this->pluginBridge();
        if ($bridge === null || !$bridge->sdk()->capabilities()->customerPortal) {
            return Response::error('This deployment has no self-service billing page.', 404);
        }

        try {
            $url = $bridge->call(fn () => $bridge->sdk()->customerPortalUrl(
                BillingSubject::forTenant($tenantId),
                $this->appUrl . '/billing',
            ));
        } catch (BillingPortalException $e) {
            if ($e->reason === BillingPortalException::REASON_REFUSED) {
                return Response::error('This workspace has not bought anything yet.', 409);
            }

            return $this->portalFailure($e, 'open the customer portal', ['tenant_id' => $tenantId]);
        }

        return Response::json(['data' => ['url' => $url]]);
    }

    /**
     * POST /api/v1/billing/refunds — refund one of a workspace's payments
     * (WHIT-1010). OPERATOR ONLY: `plans:manage` in the system workspace. A
     * workspace refunding itself would be taking its money back and keeping
     * what it bought.
     *
     * Body: `tenant_id`, `receipt` (the receipt's `reference`), optional
     * `amount_minor` for a partial refund. Some providers review a refund
     * first; the receipt shows the outcome when it lands.
     */
    public function refund(Request $request): Response
    {
        $operatorTenant = $this->requireTenant($request, CorePermissions::PLANS_MANAGE);
        if ($operatorTenant instanceof Response) {
            return $operatorTenant;
        }
        if ($operatorTenant !== PlanService::systemTenantId()) {
            return Response::error('Refunds are made by the system workspace only', 403);
        }

        $bridge = $this->pluginBridge();
        if ($bridge === null || !$bridge->sdk()->capabilities()->refunds) {
            return Response::error('This deployment cannot refund through its payment provider.', 404);
        }

        $body = JsonBody::parsed($request);
        $tenantId = $body['tenant_id'] ?? null;
        $receipt = $body['receipt'] ?? null;
        $amount = $body['amount_minor'] ?? null;

        $errors = [];
        if (!is_int($tenantId) || $tenantId < 1) {
            $errors['tenant_id'] = 'name the workspace';
        }
        if (!is_string($receipt) || trim($receipt) === '') {
            $errors['receipt'] = 'name the payment to refund';
        }
        if ($amount !== null && (!is_int($amount) || $amount < 1)) {
            $errors['amount_minor'] = 'a positive whole number of minor units, or leave it out to refund the rest';
        }
        if (!is_int($tenantId) || !is_string($receipt) || ($amount !== null && !is_int($amount)) || $errors !== []) {
            return Response::error('Validation failed', 422, $errors);
        }

        $receipt = trim($receipt);
        $actor = $this->actorFor($request)->value;

        try {
            $bridge->call(function () use ($bridge, $actor, $tenantId, $receipt, $amount): null {
                $bridge->sdk()->refund($actor, BillingSubject::forTenant($tenantId), $receipt, $amount);

                return null;
            });
        } catch (BillingPortalException $e) {
            if ($e->reason === BillingPortalException::REASON_REFUSED) {
                return Response::error('The payment provider refused this refund.', 422);
            }

            return $this->portalFailure($e, 'refund a payment', ['tenant_id' => $tenantId]);
        }

        $this->audit?->record('billing.refunded', [
            'tenant_id' => $tenantId,
            'target_type' => 'tenant',
            'target_id' => $tenantId,
            'metadata' => ['receipt' => $receipt, 'amount_minor' => $amount],
        ]);

        return Response::json(['data' => ['requested' => true]], 202);
    }

    /**
     * GET /api/v1/billing/checkout-page — the page a provider's payment link
     * opens, for a provider whose checkout runs on the seller's own page
     * (Paddle). Public, because the payer arrives from the provider holding
     * nothing but the query string (WHIT-1010).
     *
     * The plugin writes the page and its Content-Security-Policy and checks
     * whatever reference the query carries with its provider; this only serves
     * it, uncached. 404 for a portal with no such page.
     */
    public function checkoutPage(Request $request): Response
    {
        $bridge = $this->pluginBridge();
        $sdk = $bridge?->sdk();
        if ($bridge === null || !$sdk instanceof \Whity\Sdk\Billing\HostedCheckoutPage) {
            return Response::error('Not found', 404);
        }

        try {
            $page = $bridge->call(fn () => $sdk->checkoutPage(self::queryParams($request)));
        } catch (BillingPortalException $e) {
            $this->logger->warning('A checkout page could not be built', ['reason' => $e->reason]);

            return Response::error('This payment link is not valid.', $e->isTransient() ? 503 : 404);
        }

        if ($page === null) {
            return Response::error('This payment link is not valid.', 404);
        }

        return new Response(200, $page->html, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => $page->contentSecurityPolicy,
            'Cache-Control' => 'no-store',
        ]);
    }

    /** The plugin portal's bridge, only when a plugin portal is the one in use. */
    private ?\Whity\Core\Plugin\Workspace\PluginSeats $pluginSeats = null;

    private ?\Whity\Core\Billing\Cash\CashPayments $cashPayments = null;

    /** Cash payments in the billing history (WHIT-1153). */
    public function useCashPayments(\Whity\Core\Billing\Cash\CashPayments $cash): void
    {
        $this->cashPayments = $cash;
    }

    private ?\Whity\Core\Platform\VendorBilling $vendorBilling = null;

    /** WHIT-1519: what vendors pay their platforms, told through the same notifications. */
    public function useVendorBilling(\Whity\Core\Platform\VendorBilling $billing): void
    {
        $this->vendorBilling = $billing;
    }

    /** Plugins sold per seat (SDK 1.110): the count a checkout buys. */
    public function usePluginSeats(\Whity\Core\Plugin\Workspace\PluginSeats $seats): void
    {
        $this->pluginSeats = $seats;
    }

    /** WHIT-1207: the workspace's trial, for the payment step, the banner and trial checkouts. */
    public function useWorkspaceTrial(\Whity\Core\Billing\WorkspaceTrial $trial): void
    {
        $this->workspaceTrial = $trial;
    }

    /**
     * GET /api/v1/billing/trial — where this workspace stands with its plan's
     * trial and payment (WHIT-1207).
     *
     * For EVERY member, not only payers: everyone sees the read-only banner,
     * and those who can't pay are told to ask an owner. It says nothing a
     * member can't already see (the plan's name and price, and whether the
     * workspace is read-only). `data` is null for a workspace with no billed
     * plan. Exempt from the payment wall with the rest of /billing, so a
     * read-only workspace can still find out how to pay.
     *
     * `card_step` says whether "add a card now, charged when the trial ends"
     * can be offered: a portal is configured, it can start a trial, and the
     * trial is still running with no card on file.
     */
    public function trial(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        $trial = $this->workspaceTrial;
        $state = $this->isPrivatePerson($request, $tenantId) ? null : $trial?->stateFor($tenantId);
        if ($trial === null || $state === null) {
            return Response::json(['data' => null]);
        }

        $payOnline = $this->portal->isConfigured();
        $bridge = $payOnline ? $this->pluginBridge() : null;
        $state['pay_online'] = $payOnline;
        $state['card_step'] = $bridge !== null
            && $bridge->takesTrials()
            && $trial->trialDaysForCheckout($tenantId, $state['plan_key']) !== null;

        return Response::json(['data' => $state]);
    }

    /** 2026-11-22: whether the workspace is paused because its plan lapsed, and who can pay. */
    public function useWorkspacePause(\Whity\Core\Billing\WorkspacePause $pause): void
    {
        $this->workspacePause = $pause;
    }

    /**
     * GET /api/v1/billing/pause — whether this workspace is paused because its
     * subscription expired or was canceled, and the names of its owners.
     *
     * For EVERY member: people who can't pay are shown a plain page that says
     * the workspace is paused until an owner pays and names the owners. Exempt
     * from the payment wall with the rest of /billing, so a paused workspace
     * can always find out why. `data` is null when it is not paused.
     */
    public function pause(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }

        $state = $this->workspacePause?->stateFor($tenantId);
        if ($state !== null && $this->isPrivatePerson($request, $tenantId)) {
            // Every page they open is refused now, so they are told it is paused, but not who owns it.
            $state['owners'] = [];
        }

        return Response::json(['data' => $state]);
    }

    private function pluginBridge(): ?SdkBillingPortalBridge
    {
        return $this->portal instanceof ResolvingBillingPortal ? $this->portal->pluginBridge() : null;
    }

    /**
     * The plugin's provider price for a plan, created at the provider on first
     * use (WHIT-1010). Core sends its own price row, never a price the caller
     * named, so the amount charged is always the one in plan_prices.
     */
    private function pluginPriceRef(int $tenantId, SdkBillingPortalBridge $bridge, string $planKey, string $currency, string $interval): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT pp.id, pp.unit_amount, pp.currency, pp.billing_period, pp.is_per_seat, pp.is_per_device,
                    p.plan_key, p.name
               FROM plan_prices pp
               JOIN plans p ON p.id = pp.plan_id
              WHERE p.plan_key = :plan_key
                AND ' . PlanVisibility::sql('p', $tenantId) . '
                AND p.is_active = :plan_on
                AND pp.currency = :currency
                AND pp.billing_period = :billing_period
                AND pp.is_active = :on
              ORDER BY pp.id ASC
              LIMIT 1'
        );
        $statement->bindValue(':plan_key', $planKey);
        $statement->bindValue(':plan_on', true, PDO::PARAM_BOOL);
        $statement->bindValue(':currency', $currency);
        $statement->bindValue(':billing_period', $interval);
        $statement->bindValue(':on', true, PDO::PARAM_BOOL);
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $terms = new PlanPriceTerms(
            (int) $row['id'],
            (string) $row['plan_key'],
            (string) $row['name'],
            (string) $row['currency'],
            (int) $row['unit_amount'],
            (string) $row['billing_period'],
            DbBool::of($row['is_per_seat']),
            DbBool::of($row['is_per_device'] ?? false),
        );

        try {
            return $bridge->call(fn () => $bridge->sdk()->priceRefFor($terms));
        } catch (BillingPortalException $e) {
            if ($e->reason === BillingPortalException::REASON_REFUSED) {
                return null;
            }
            throw $e;
        }
    }

    /** The name of the plan with this key, or null when there is none. */
    private function planName(?string $planKey): ?string
    {
        if ($planKey === null || $planKey === '') {
            return null;
        }
        $statement = $this->pdo->prepare('SELECT name FROM plans WHERE plan_key = :plan_key');
        $statement->bindValue(':plan_key', $planKey);
        $statement->execute();
        $name = $statement->fetchColumn();

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function currentPlanKey(int $tenantId): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT p.plan_key FROM tenant_plan tp JOIN plans p ON p.id = tp.plan_id WHERE tp.tenant_id = :tenant_id'
        );
        $statement->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $statement->execute();
        $key = $statement->fetchColumn();

        return is_string($key) ? $key : null;
    }

    /**
     * Whether moving to this plan costs more, comparing the same period when the
     * current plan has one, and per month otherwise. False when there's no price
     * to compare, which makes the change wait for renewal.
     */
    private function isUpgrade(int $tenantId, ?string $current, string $target, string $interval): bool
    {
        if ($current === null) {
            return false;
        }
        $from = $this->monthlyPrice($tenantId, $current, $interval);
        $to = $this->monthlyPrice($tenantId, $target, $interval);

        return $from !== null && $to !== null && $to > $from;
    }

    /**
     * What a plan costs per month, in minor units: its price for this period if it
     * has one, or otherwise its first active price.
     */
    private function monthlyPrice(int $tenantId, string $planKey, string $preferredPeriod): ?float
    {
        $currency = $this->subscriptionCurrency();
        $statement = $this->pdo->prepare(
            'SELECT pp.unit_amount, pp.billing_period
               FROM plan_prices pp
               JOIN plans p ON p.id = pp.plan_id
              WHERE p.plan_key = :plan_key AND pp.currency = :currency AND pp.is_active = :on
              ORDER BY pp.id ASC'
        );
        $statement->bindValue(':plan_key', $planKey);
        $statement->bindValue(':currency', $currency);
        $statement->bindValue(':on', true, PDO::PARAM_BOOL);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $chosen = null;
        foreach ($rows as $row) {
            if ($row['billing_period'] === $preferredPeriod) {
                $chosen = $row;
                break;
            }
            $chosen ??= $row;
        }
        if ($chosen === null) {
            return null;
        }

        $months = ['month' => 1, 'quarter' => 3, 'half_year' => 6, 'year' => 12][(string) $chosen['billing_period']] ?? null;

        return $months === null ? null : ((int) $chosen['unit_amount']) / $months;
    }

    /**
     * GET /api/v1/billing/plans — what this tenant can actually buy.
     *
     * WITHOUT THIS, CHECKOUT IS UNREACHABLE FROM THE PRODUCT. Buying names a
     * `plan_key`, and every other plan endpoint requires `plans:manage` — an
     * OPERATOR permission a paying customer will never hold. So a tenant sitting
     * behind the payment wall could be told to pay and had no way to find out
     * what for.
     *
     * ONLY WHAT IS GENUINELY PURCHASABLE. A plan with no price in this tenant's
     * currency, or a price the billing service does not know a handle for,
     * cannot be checked out — offering it would produce a button that 422s.
     *
     * A PRIVATE PLAN is listed only for the workspaces it is for, and refused by
     * checkout and Change plan as a key that doesn't exist ({@see PlanVisibility}).
     *
     * AMOUNTS STAY IN MINOR UNITS. The dinar has three decimal places, so
     * anything that divides by 100 on the way out is wrong by a factor of ten;
     * the caller formats from the integer and the currency code.
     */
    public function plans(Request $request): Response
    {
        $tenantId = $this->requireTenant($request, CorePermissions::BILLING_VIEW);
        if ($tenantId instanceof Response) {
            return $tenantId;
        }

        $currency = $this->subscriptionCurrency();

        $statement = $this->pdo->prepare(
            'SELECT p.plan_key, p.name, p.description, p.is_addon,
                    pp.unit_amount, pp.currency, pp.billing_period,
                    pp.is_per_seat, pp.is_per_device
               FROM plan_prices pp
               JOIN plans p ON p.id = pp.plan_id
              WHERE p.is_active = :plan_on
                AND ' . PlanVisibility::sql('p', $tenantId) . '
                AND pp.is_active = :price_on
                AND pp.currency = :currency
                AND (pp.external_ref IS NOT NULL OR :plugin_resolves = 1)
              ORDER BY p.is_addon ASC, pp.unit_amount ASC, p.plan_key ASC'
        );
        $statement->bindValue(':plan_on', true, PDO::PARAM_BOOL);
        $statement->bindValue(':price_on', true, PDO::PARAM_BOOL);
        $statement->bindValue(':currency', $currency);
        // A provider plugin creates its price on first checkout, so a plan
        // price needs no external_ref to be sold, only a currency it takes.
        $bridge = $this->pluginBridge();
        $pluginResolves = $bridge !== null && $bridge->sdk()->capabilities()->takesCurrency($currency);
        $statement->bindValue(':plugin_resolves', $pluginResolves ? 1 : 0, PDO::PARAM_INT);
        $statement->execute();

        $current = $this->currentPlanKey($tenantId);
        $prices = $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $entitlements = $this->entitlementsByPlan(array_values(array_map(static fn (array $row): string => (string) $row['plan_key'], $prices)));

        $rows = [];
        foreach ($prices as $row) {
            $rows[] = [
                'plan_key' => (string) $row['plan_key'],
                // So Change plan can mark this workspace's own without another call.
                'is_current' => $current === (string) $row['plan_key'],
                'name' => (string) $row['name'],
                'description' => $row['description'] !== null ? (string) $row['description'] : null,
                'unit_amount' => (int) $row['unit_amount'],
                'currency' => (string) $row['currency'],
                'billing_period' => (string) $row['billing_period'],
                // What the amount multiplies by, so a price can be shown as
                // "per seat" rather than as a total nobody will be charged.
                'is_per_seat' => DbBool::of($row['is_per_seat']),
                'is_per_device' => DbBool::of($row['is_per_device'] ?? false),
                // A TIER OR AN ADD-ON, and the caller needs to know which: they
                // have opposite preconditions. A tier is refused to a tenant
                // that already has one; an add-on is refused to a tenant that
                // does not. Offering them in one undifferentiated list would
                // show every tenant at least one button that answers 409.
                'is_addon' => DbBool::of($row['is_addon'] ?? false),
                // What the plan comes with, so each card can list it (owner
                // 23 Nov 2026). -1 is unlimited, true is a feature included.
                'entitlements' => (object) ($entitlements[(string) $row['plan_key']] ?? []),
            ];
        }

        return Response::json(['data' => $rows]);
    }

    /**
     * Each listed plan's entitlements, typed: "true"/"false" as booleans,
     * whole numbers as integers, anything else as the stored text.
     *
     * @param list<string> $planKeys
     * @return array<string, array<string, bool|int|string>>
     */
    private function entitlementsByPlan(array $planKeys): array
    {
        $planKeys = array_values(array_unique($planKeys));
        if ($planKeys === []) {
            return [];
        }

        $marks = implode(', ', array_fill(0, count($planKeys), '?'));
        $statement = $this->pdo->prepare(
            "SELECT p.plan_key, e.entitlement_key, e.value
               FROM plan_entitlements e
               JOIN plans p ON p.id = e.plan_id
              WHERE p.plan_key IN ({$marks})
              ORDER BY e.entitlement_key ASC"
        );
        $statement->execute($planKeys);

        $out = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $value = (string) $row['value'];
            $out[(string) $row['plan_key']][(string) $row['entitlement_key']] = match (true) {
                $value === 'true' => true,
                $value === 'false' => false,
                preg_match('/^-?\d+$/', $value) === 1 => (int) $value,
                default => $value,
            };
        }

        return $out;
    }

    /**
     * The billing service's handle for a plan on these terms, in the tenant's
     * currency, or null when this deployment does not sell it that way.
     */
    private function externalPriceRef(int $tenantId, string $planKey, string $interval): ?string
    {
        $currency = $this->subscriptionCurrency();

        $bridge = $this->pluginBridge();
        if ($bridge !== null) {
            return $this->pluginPriceRef($tenantId, $bridge, $planKey, $currency, $interval);
        }

        $statement = $this->pdo->prepare(
            'SELECT pp.external_ref
               FROM plan_prices pp
               JOIN plans p ON p.id = pp.plan_id
              WHERE p.plan_key = :plan_key
                AND ' . PlanVisibility::sql('p', $tenantId) . '
                AND p.is_active = :plan_on
                AND pp.currency = :currency
                AND pp.billing_period = :billing_period
                AND pp.is_active = :on
                AND pp.external_ref IS NOT NULL
              ORDER BY pp.id ASC
              LIMIT 1'
        );
        $statement->bindValue(':plan_key', $planKey);
        $statement->bindValue(':plan_on', true, PDO::PARAM_BOOL);
        $statement->bindValue(':currency', $currency);
        $statement->bindValue(':billing_period', $interval);
        $statement->bindValue(':on', true, PDO::PARAM_BOOL);
        $statement->execute();

        $ref = $statement->fetchColumn();

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    /**
     * Whether this plan is bought BESIDE a subscription rather than as one.
     *
     * Unknown plans answer false — a plan that does not exist is refused a
     * moment later by the price lookup, and guessing "add-on" here would give
     * the caller a different error about a plan that is not there.
     */
    /**
     * Does the workspace already hold an add-on of the same plugin product
     * (any plan of `plugin.<slug>`)?
     */
    private function holdsPluginProduct(int $tenantId, string $planKey): bool
    {
        $cut = strrpos($planKey, '.');
        $product = $cut === false ? $planKey : substr($planKey, 0, $cut);
        $statement = $this->pdo->prepare(
            'SELECT p.plan_key FROM tenant_plan_addons ta JOIN plans p ON p.id = ta.plan_id WHERE ta.tenant_id = :tenant_id'
        );
        $statement->bindValue(':tenant_id', $tenantId, \PDO::PARAM_INT);
        $statement->execute();
        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $held) {
            if (is_string($held) && str_starts_with($held, $product . '.')) {
                return true;
            }
        }

        return false;
    }

    private function planIsAddon(int $tenantId, string $planKey): bool
    {
        $statement = $this->pdo->prepare('SELECT p.is_addon FROM plans p WHERE p.plan_key = :plan_key AND ' . PlanVisibility::sql('p', $tenantId));
        $statement->bindValue(':plan_key', $planKey);
        $statement->execute();
        $value = $statement->fetchColumn();

        return $value !== false && DbBool::of($value);
    }

    /**
     * The billing service's handle for this tenant's subscription, from our own
     * record of it. Null when this tenant has never had one.
     */
    private function subscriptionRefFor(int $tenantId): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT external_ref FROM tenant_plan WHERE tenant_id = :tenant_id'
        );
        $statement->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $statement->execute();
        $ref = $statement->fetchColumn();

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    /**
     * The currency workspaces are billed in for their Whity subscription: the
     * INSTANCE's setting, never the workspace's own. A workspace's
     * `billing.default_currency` is what it charges its own customers in (a salon
     * in Amman invoices in JOD); the operator sets what Whity itself is sold in.
     * Reading the workspace's value hid every plan from a JOD workspace when the
     * payment provider takes no JOD.
     */
    private function subscriptionCurrency(): string
    {
        $value = $this->settings->getGlobal()[SettingsRegistry::BILLING_DEFAULT_CURRENCY] ?? null;
        if (is_string($value) && trim($value) !== '') {
            return strtoupper(trim($value));
        }

        return strtoupper((string) (SettingsRegistry::defaultFor(SettingsRegistry::BILLING_DEFAULT_CURRENCY) ?: 'USD'));
    }

    /**
     * The subject a `subscription.updated` event is about.
     *
     * @param mixed $payload
     */
    private static function subjectFrom(mixed $payload): ?string
    {
        if (!is_array($payload)) {
            return null;
        }

        $ref = $payload['data']['subscription']['customer']['external_id'] ?? null;

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    /**
     * Map a portal failure onto an answer, without leaking its text.
     *
     * @param array<string, mixed> $context
     */
    private function portalFailure(BillingPortalException $e, string $doing, array $context): Response
    {
        $this->logger->error('Could not ' . $doing, $context + ['reason' => $e->reason]);

        return match ($e->reason) {
            BillingPortalException::REASON_NOT_CONFIGURED
                => Response::error('This deployment does not sell subscriptions.', 404),
            BillingPortalException::REASON_UNREACHABLE
                => Response::error('Billing is temporarily unavailable. Please try again shortly.', 503),
            default
                => Response::error('Billing could not complete that request.', 502),
        };
    }

    /**
     * Permission + tenant, or the refusal to return.
     *
     * Re-checked here even though the router is given the same permission: a
     * route registered without one, or with the wrong one, would otherwise be a
     * silent hole, and this is the surface where that would be most expensive.
     * Mirrors {@see BillingApiHandler::authorize()}.
     *
     * @return int|Response
     */
    /**
     * Who is making this request, for the billing service's audit trail.
     *
     * An OPAQUE ID, never an address: what we send is rendered on their operator
     * dashboard, which is shared across every client they serve, so an email
     * here would be personal data leaving this deployment for a screen we do not
     * control. Their side refuses an `@` outright; {@see BillingActor} refuses
     * it before the request is built.
     *
     * The unattributed branch is unreachable through these routes —
     * {@see self::requireTenant()} has already refused a request carrying no
     * profile — and it says so rather than borrowing a name, because a fallback
     * that invents an actor is worse than one admitting it does not know.
     */
    private function actorFor(Request $request): BillingActor
    {
        $user = $request->user;
        $profileId = is_object($user) && isset($user->profile_id) && is_int($user->profile_id)
            ? $user->profile_id
            : null;

        return $profileId === null
            ? BillingActor::of('job:api-unattributed')
            : BillingActor::person($profileId);
    }

    private function requireTenant(Request $request, string $permission): int|Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }

        $actor = $request->user;
        $userId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;

        if ($userId === null || !$this->roleChecker->hasPermissionForProfile($userId, $permission, $tenantId)) {
            return Response::error('Insufficient permissions', 403, ['required' => $permission]);
        }

        return $tenantId;
    }

    /**
     * Query params from $_GET (production) merged with the path query string
     * (tests), path last — the precedence the other handlers here use.
     *
     * @return array<string, string>
     */
    private static function queryParams(Request $request): array
    {
        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $query[$k] = $v;
            }
        }
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $query[$k] = $v;
                }
            }
        }

        return $query;
    }
}
