<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Core\Billing\External\AccessSnapshot;
use Whity\Core\Billing\External\BillingActor;
use Whity\Core\Billing\External\BillingPortalException;
use Whity\Core\Billing\External\SdkBillingPortalBridge;
use Whity\Core\Billing\External\BillingPortalFactory;
use Whity\Core\Billing\External\PluginBillingPortals;
use Whity\Core\Billing\External\ResolvingBillingPortal;
use Whity\Core\Db\DbBool;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;
use Whity\Sdk\Billing\PlanPriceTerms;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\PluginBillingPortalInterface;
use Whity\Sdk\PluginInterface;

/**
 * What a vendor pays its platform for a plan (WHIT-1519, design section 45
 * §4.3): through the payment plugin workspaces already pay with, and with the
 * platform's OWNER as the seller. A plugin that can't sell for a workspace
 * (`Whity\Sdk\Billing\SellerCheckout`) means no payment step at all.
 *
 * The owner puts a vendor on a plan, and a person of the vendor pays for it on
 * the provider's page. Nothing is charged because the owner changed something:
 * on another plan the old one stops renewing and the new one waits to be paid.
 * Not paying takes nothing away by itself; the owner sees it and decides.
 *
 * What is true always comes from the provider's answer, as in
 * {@see \Whity\Core\Billing\External\AccessRecorder}. A subject here is never
 * `tenant-…`, so it can't touch the vendor's own plan on this installation.
 *
 * @phpstan-type Payment array{status: string, paid_until: ?string, renews: bool, can_pay: bool}
 */
final class VendorBilling
{
    private const KNOWN = ['trialing', 'active', 'past_due', 'canceled', 'expired'];
    /** A subscription with one of these charges nothing more. */
    private const OVER = ['canceled', 'expired'];

    /**
     * @param \Closure(): ?SdkBillingPortalBridge       $portal the payment plugin in use now
     * @param string                                    $page   where the vendor comes back to
     * @param (\Closure(): \DateTimeImmutable)|null     $clock
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $portal,
        private readonly string $page,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * For the queue worker and the command line, which load plugins and nothing
     * else of the app.
     *
     * @param \Closure(): iterable<object> $plugins those loaded
     */
    public static function outsideTheApp(\PDO $pdo, \Closure $plugins, ?LoggerInterface $logger = null): self
    {
        $portal = static function () use ($plugins): ?SdkBillingPortalBridge {
            $slot = new PluginBillingPortals();
            foreach ($plugins() as $plugin) {
                if ($plugin instanceof PluginInterface && $plugin instanceof PluginBillingPortalInterface) {
                    try {
                        $slot->offer($plugin->getName(), $plugin->getBillingPortal());
                    } catch (\Throwable) {
                        continue;
                    }
                }
            }

            return (new ResolvingBillingPortal(BillingPortalFactory::fromEnvironment(), $slot))->pluginBridge();
        };

        return new self(new InventoryDb($pdo), $portal, FrontendUrls::fromEnv()->base() . VendorNotifier::PAGE, $logger ?? new NullLogger());
    }

    // ---- reading ----

    /**
     * The payment of each vendor that has one to make, by vendor id.
     *
     * @param list<int> $vendorIds
     * @return array<int, Payment>
     */
    public function ofVendors(OwnedPlatform $platform, array $vendorIds): array
    {
        if ($vendorIds === []) {
            return [];
        }
        $rows = $this->db->all(
            "SELECT v.id, v.tenant_id, v.status AS vendor_status, pl.price_minor, s.status, s.paid, s.renews, s.paid_until
               FROM platform_vendors v
               JOIN platform_plans pl ON pl.platform_id = v.platform_id AND pl.id = v.plan_id
          LEFT JOIN platform_subscriptions s ON s.platform_id = v.platform_id AND s.platform_vendor_id = v.id AND s.plan_id = v.plan_id
              WHERE v.platform_id = :platform_id AND v.id BETWEEN :id_from AND :id_to AND v.status IN ('approved', 'suspended')",
            [':platform_id' => $platform->id, ':id_from' => min($vendorIds), ':id_to' => max($vendorIds)]
        );
        $sells = $this->sells($platform->ownerTenantId);
        $out = [];
        foreach ($rows as $row) {
            $payment = in_array((int) $row['id'], $vendorIds, true) ? $this->present($row, $platform->ownerTenantId, $sells) : null;
            if ($payment !== null) {
                $out[(int) $row['id']] = $payment;
            }
        }

        return $out;
    }

    /**
     * What this workspace pays its platform now, or null when there is nothing to
     * pay; and the plans it is no longer on that would still charge it.
     *
     * @return array{payment: Payment|null, still_charged: list<array{platform: array<string, string>, plan: array<string, string>}>}
     */
    public function ofWorkspace(int $tenantId): array
    {
        $place = $this->place($tenantId);

        return [
            'payment' => $place === null ? null : $this->present($place, (int) $place['owner_tenant_id'], $this->sells((int) $place['owner_tenant_id'])),
            'still_charged' => array_map(static fn (array $row): array => [
                'platform' => LocalizedText::decode($row['platform_name']), 'plan' => LocalizedText::decode($row['plan_name']),
            ], $this->leftOver($tenantId)),
        ];
    }

    // ---- the vendor ----

    /** The provider's page where this workspace pays for its plan. */
    public function checkout(int $tenantId, int $profileId): string
    {
        $portal = ($this->portal)();
        $place = $this->db->transaction(function () use ($tenantId, $profileId, $portal): array {
            if ($this->db->isPostgres()) {
                // The owner can't change the price or the vendor's plan until the row that fixes both is there.
                $this->db->one('SELECT p.id FROM platform_vendors v JOIN platforms p ON p.id = v.platform_id WHERE v.tenant_id = :tenant_id FOR SHARE OF p', [':tenant_id' => $tenantId]);
            }
            $place = $this->place($tenantId);
            $owner = (int) ($place['owner_tenant_id'] ?? 0);
            if ($place === null || $place['vendor_status'] !== 'approved' || (int) $place['price_minor'] === 0 || $owner === $tenantId) {
                throw PlatformRejectedException::conflict('nothing_to_pay', 'There is nothing to pay for now.');
            }
            if ($portal === null || !$portal->sellsFor($owner)) {
                throw PlatformRejectedException::conflict('not_sold', 'This platform can\'t take payments yet. Ask the platform how to pay.');
            }
            $this->start($tenantId, self::at($place), $profileId);

            return $place + ['portal' => $portal];
        });
        $owner = (int) $place['owner_tenant_id'];
        $portal = $place['portal'];
        $at = self::at($place);
        $subject = self::subject($at);

        try {
            // Paid already, or somebody else just paid: a second subscription would charge twice.
            $snapshot = $portal->accessFor($subject);
            $this->record($at, $snapshot);
            if ($snapshot->hasAccess || self::renews($snapshot)) {
                throw PlatformRejectedException::conflict('already_paid', 'This plan is paid for already.');
            }
            $name = LocalizedText::decode($place['plan_name']);
            $price = $portal->priceRefForSeller($owner, new PlanPriceTerms(
                $at['plan_id'],
                'platform-' . $at['platform_id'] . '.' . $place['plan_key'],
                $name['en'] ?? $name['ar'] ?? (string) $place['plan_key'],
                (string) $place['currency'],
                (int) $place['price_minor'],
                (string) $place['interval'],
            ));

            return $portal->startCheckoutForSeller($owner, BillingActor::person($profileId), $subject, $price, $this->page, $this->page)->url;
        } catch (BillingPortalException $e) {
            $this->failed('start a vendor\'s payment', $at, $e);
            throw match (true) {
                $e->isTransient() => self::unreachable(),
                $e->reason === BillingPortalException::REASON_REFUSED => PlatformRejectedException::conflict('not_sold', 'This platform can\'t take this payment yet. Ask the platform how to pay.'),
                default => new PlatformRejectedException('The payment could not be started. Try again.', 502),
            };
        }
    }

    /**
     * Ask the provider again about everything this workspace pays platforms, and
     * end what it is no longer on. For coming back from paying, and for a person
     * who sees something that isn't so any more.
     */
    public function refresh(int $tenantId): void
    {
        try {
            $this->readAgain($tenantId);
        } catch (BillingPortalException $e) {
            $this->failed('read what a vendor paid', ['tenant_id' => $tenantId], $e);
            throw self::unreachable();
        }
    }

    // ---- what the provider says ----

    /**
     * Read this subject at the provider and keep the answer, when it is a vendor's
     * plan. False when it names something else.
     *
     * @throws BillingPortalException when the provider can't say
     */
    public function reread(string $subject): bool
    {
        $at = self::parse($subject);
        $portal = ($this->portal)();
        if ($at === null || $portal === null || !$this->started($at)) {
            return false;
        }
        $this->record($at, $portal->accessFor($subject));
        // A payment finished after the vendor had moved on ends here too, and
        // whoever told us about it has to tell us again when it can't be ended.
        if (!$this->settle($at['platform_id'], $at['vendor_id'])) {
            throw BillingPortalException::unreachable('a plan a vendor is no longer on could not be ended');
        }

        return true;
    }

    /**
     * Once a day: ask about everything that is paid, charged or was started this
     * week. A notification that never came then costs a day, and a plan that
     * could not be ended is ended before it is charged again.
     *
     * @return array{read: int, failed: int}
     */
    public function sweep(): array
    {
        $done = ['read' => 0, 'failed' => 0];
        if (($this->portal)() === null) {
            return $done;
        }
        $week = PlatformInput::stamp(fn (): \DateTimeImmutable => ($this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now'))->modify('-7 days'));
        // @tenant-guard-ignore: the daily sweep looks for the workspaces that pay a platform; each is then read and changed with its own tenant_id bound
        $tenants = $this->db->all("SELECT DISTINCT s.tenant_id FROM platform_subscriptions s WHERE s.renews = TRUE OR s.paid = TRUE OR (s.status = 'started' AND s.updated_at > :week) ORDER BY s.tenant_id", [':week' => $week]);
        foreach ($tenants as $row) {
            try {
                $this->readAgain((int) $row['tenant_id']);
                $done['read']++;
            } catch (BillingPortalException $e) {
                $this->failed('read what a vendor paid', ['tenant_id' => (int) $row['tenant_id']], $e);
                $done['failed']++;
                if ($e->reason === BillingPortalException::REASON_RATE_LIMITED) {
                    break;
                }
            }
        }

        return $done;
    }

    /**
     * End what this vendor would still be charged for a plan it is no longer on.
     * One that was started and not paid is ended too, so a payment page left open
     * can't be paid afterwards. Never throws: leaving a platform doesn't wait for
     * a payment provider. What could not be ended stays in {@see ofWorkspace()},
     * and the next reading of it tries again.
     *
     * @return bool false when something could not be ended
     */
    public function settle(int $platformId, int $vendorId, ?int $actor = null): bool
    {
        $all = true;
        try {
            $rows = $this->db->all(
                "SELECT s.plan_id, p.owner_tenant_id
                   FROM platform_subscriptions s
                   JOIN platform_vendors v ON v.platform_id = s.platform_id AND v.id = s.platform_vendor_id
                   JOIN platforms p ON p.id = s.platform_id
                  WHERE s.platform_id = :platform_id AND s.platform_vendor_id = :vendor AND (s.renews = TRUE OR s.status = 'started')
                    AND (v.status NOT IN ('approved', 'suspended') OR COALESCE(v.plan_id, 0) <> s.plan_id)",
                [':platform_id' => $platformId, ':vendor' => $vendorId]
            );
            foreach ($rows as $row) {
                $all = $this->end((int) $row['owner_tenant_id'], ['platform_id' => $platformId, 'vendor_id' => $vendorId, 'plan_id' => (int) $row['plan_id']], $actor) && $all;
            }
        } catch (\Throwable $e) {
            $this->logger->error('[platform] what a vendor still pays could not be ended', ['vendor_id' => $vendorId, 'reason' => $e::class]);
            $all = false;
        }

        return $all;
    }

    /** Before a workspace is deleted, after anything else that may refuse it. */
    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen('tenant.deleting', function (array $payload): array {
            if (!$this->endAllOf((int) ($payload['id'] ?? 0))) {
                throw new HookVetoException('tenant.deleting', 'This workspace still has a paid plan on a platform that could not be ended. Try again in a few minutes.');
            }

            return $payload;
        }, 1000);
    }

    /**
     * End everything this workspace pays platforms, or vendors pay the one it
     * owns, before it is deleted and nothing here knows about it any more. With
     * no payment plugin there is nobody to ask, so that is logged and no reason
     * to keep the workspace.
     *
     * @return bool false when something could not be ended and would go on charging
     */
    public function endAllOf(int $tenantId): bool
    {
        $rows = [
            ...$this->db->all("SELECT s.platform_id, s.platform_vendor_id, s.plan_id, p.owner_tenant_id FROM platform_subscriptions s JOIN platforms p ON p.id = s.platform_id WHERE s.tenant_id = :tenant_id AND (s.renews = TRUE OR s.status = 'started')", [':tenant_id' => $tenantId]),
            ...$this->db->all("SELECT s.platform_id, s.platform_vendor_id, s.plan_id, p.owner_tenant_id FROM platforms p JOIN platform_subscriptions s ON s.platform_id = p.id WHERE p.owner_tenant_id = :owner AND (s.renews = TRUE OR s.status = 'started')", [':owner' => $tenantId]),
        ];
        if ($rows !== [] && ($this->portal)() === null) {
            $this->logger->error('[platform] a workspace is deleted with paid plans and no payment plugin to end them', ['tenant_id' => $tenantId, 'plans' => count($rows)]);

            return true;
        }
        $all = true;
        foreach ($rows as $row) {
            $all = $this->end((int) $row['owner_tenant_id'], ['platform_id' => (int) $row['platform_id'], 'vendor_id' => (int) $row['platform_vendor_id'], 'plan_id' => (int) $row['plan_id']], null) && $all;
        }

        return $all;
    }

    /** @param array{platform_id: int, vendor_id: int, plan_id: int} $at */
    public static function subject(array $at): string
    {
        return "platform-{$at['platform_id']}-vendor-{$at['vendor_id']}-plan-{$at['plan_id']}";
    }

    /** @return array{platform_id: int, vendor_id: int, plan_id: int}|null */
    public static function parse(string $subject): ?array
    {
        if (preg_match('/\Aplatform-([1-9]\d{0,9})-vendor-([1-9]\d{0,9})-plan-([1-9]\d{0,9})\z/', $subject, $m) !== 1 || max((int) $m[1], (int) $m[2], (int) $m[3]) > 2147483647) {
            return null;
        }

        return ['platform_id' => (int) $m[1], 'vendor_id' => (int) $m[2], 'plan_id' => (int) $m[3]];
    }

    // ---- helpers ----

    /** @param array{platform_id: int, vendor_id: int, plan_id: int} $at */
    private function end(int $ownerTenantId, array $at, ?int $actor): bool
    {
        try {
            $portal = ($this->portal)() ?? throw BillingPortalException::notConfigured();
            $portal->endForSeller($ownerTenantId, $actor === null ? BillingActor::job('platform-plan-ended') : BillingActor::person($actor), self::subject($at));
        } catch (BillingPortalException $e) {
            $this->failed('end a plan a vendor is no longer on', $at, $e);

            return false;
        }
        $this->db->run(
            "UPDATE platform_subscriptions SET renews = FALSE, status = CASE WHEN status = 'started' THEN 'canceled' ELSE status END, updated_at = :now WHERE platform_id = :platform_id AND platform_vendor_id = :vendor AND plan_id = :plan",
            [':now' => $this->now(), ':platform_id' => $at['platform_id'], ':vendor' => $at['vendor_id'], ':plan' => $at['plan_id']]
        );

        return true;
    }

    private function readAgain(int $tenantId): void
    {
        $rows = $this->db->all('SELECT s.platform_id, s.platform_vendor_id AS id, s.plan_id FROM platform_subscriptions s WHERE s.tenant_id = :tenant_id ORDER BY s.id', [':tenant_id' => $tenantId]);
        foreach ($rows as $row) {
            $this->reread(self::subject(self::at($row)));
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{platform_id: int, vendor_id: int, plan_id: int}
     */
    private static function at(array $row): array
    {
        return ['platform_id' => (int) $row['platform_id'], 'vendor_id' => (int) $row['id'], 'plan_id' => (int) $row['plan_id']];
    }

    private function sells(int $ownerTenantId): bool
    {
        return ($this->portal)()?->sellsFor($ownerTenantId) ?? false;
    }

    /**
     * Where this workspace is, on which plan, and what it last paid for it.
     *
     * @return array<string, mixed>|null
     */
    private function place(int $tenantId): ?array
    {
        return $this->db->one(
            "SELECT v.id, v.tenant_id, v.platform_id, v.plan_id, v.status AS vendor_status, p.owner_tenant_id,
                    pl.key AS plan_key, pl.name AS plan_name, pl.price_minor, pl.currency, pl.interval, s.status, s.paid, s.renews, s.paid_until
               FROM platform_vendors v
               JOIN platforms p ON p.id = v.platform_id
               JOIN platform_plans pl ON pl.platform_id = v.platform_id AND pl.id = v.plan_id
          LEFT JOIN platform_subscriptions s ON s.tenant_id = v.tenant_id AND s.platform_vendor_id = v.id AND s.plan_id = v.plan_id
              WHERE v.tenant_id = :tenant_id AND v.status IN ('approved', 'suspended')",
            [':tenant_id' => $tenantId]
        );
    }

    /** @return list<array<string, mixed>> */
    private function leftOver(int $tenantId): array
    {
        return $this->db->all(
            "SELECT p.name AS platform_name, pl.name AS plan_name
               FROM platform_subscriptions s
               JOIN platform_vendors v ON v.tenant_id = s.tenant_id AND v.id = s.platform_vendor_id
               JOIN platforms p ON p.id = s.platform_id
               JOIN platform_plans pl ON pl.platform_id = s.platform_id AND pl.id = s.plan_id
              WHERE s.tenant_id = :tenant_id AND (s.renews = TRUE OR s.status = 'started')
                AND (v.status NOT IN ('approved', 'suspended') OR COALESCE(v.plan_id, 0) <> s.plan_id)
              ORDER BY s.id",
            [':tenant_id' => $tenantId]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return Payment|null
     */
    private function present(array $row, int $ownerTenantId, bool $sells): ?array
    {
        // One that doesn't renew is over when its time is, told or not.
        $paid = DbBool::of($row['paid']) && (DbBool::of($row['renews']) || $row['paid_until'] === null || (string) $row['paid_until'] > $this->now());
        // The owner may sell on its own platform, and pays itself nothing.
        if ((int) $row['price_minor'] === 0 || (int) $row['tenant_id'] === $ownerTenantId || (!$sells && !$paid && !DbBool::of($row['renews']))) {
            return null;
        }
        $status = $row['status'] === 'past_due' ? 'past_due' : ($paid ? 'paid' : 'due');

        return [
            'status' => $status,
            'paid_until' => $paid ? PlatformInput::iso($row['paid_until']) : null,
            'renews' => DbBool::of($row['renews']),
            'can_pay' => $status === 'due' && !DbBool::of($row['renews']) && $sells && $row['vendor_status'] === 'approved',
        ];
    }

    /**
     * Before the checkout, so a notification about it finds its row.
     *
     * @param array{platform_id: int, vendor_id: int, plan_id: int} $at
     */
    private function start(int $tenantId, array $at, int $profileId): void
    {
        $this->db->run(
            "UPDATE platform_subscriptions SET status = 'started', started_by_profile_id = :profile, updated_at = :now
              WHERE tenant_id = :tenant_id AND platform_vendor_id = :vendor AND plan_id = :plan AND renews = FALSE AND paid = FALSE",
            [':profile' => $profileId, ':now' => $this->now(), ':tenant_id' => $tenantId, ':vendor' => $at['vendor_id'], ':plan' => $at['plan_id']]
        );
        if ($this->started($at)) {
            return;
        }
        try {
            $this->db->insert(
                'INSERT INTO platform_subscriptions (platform_id, tenant_id, platform_vendor_id, plan_id, started_by_profile_id, created_at, updated_at)
                 VALUES (:platform_id, :tenant_id, :vendor, :plan, :profile, :now, :now2)',
                [
                    ':platform_id' => $at['platform_id'], ':tenant_id' => $tenantId, ':vendor' => $at['vendor_id'], ':plan' => $at['plan_id'],
                    ':profile' => $profileId, ':now' => $this->now(), ':now2' => $this->now(),
                ]
            );
        } catch (\PDOException $e) {
            if (!InventoryDb::isUniqueViolation($e)) { // Somebody else is paying at this moment.
                throw $e;
            }
        }
    }

    /** @param array{platform_id: int, vendor_id: int, plan_id: int} $at */
    private function started(array $at): bool
    {
        return $this->db->one(
            'SELECT s.id FROM platform_subscriptions s WHERE s.platform_id = :platform_id AND s.platform_vendor_id = :vendor AND s.plan_id = :plan',
            [':platform_id' => $at['platform_id'], ':vendor' => $at['vendor_id'], ':plan' => $at['plan_id']]
        ) !== null;
    }

    /** @param array{platform_id: int, vendor_id: int, plan_id: int} $at */
    private function record(array $at, AccessSnapshot $snapshot): void
    {
        if (!$snapshot->hasAccess && $snapshot->subscriptionRef === null && $snapshot->status === null) {
            return; // It has never heard of it, so nobody has paid yet. That is no news.
        }
        $status = in_array($snapshot->status, self::KNOWN, true) ? $snapshot->status : ($snapshot->hasAccess ? 'active' : 'expired');
        $this->db->run(
            "UPDATE platform_subscriptions SET status = :status, paid = :paid, renews = :renews, paid_until = :until, updated_at = :now
              WHERE platform_id = :platform_id AND platform_vendor_id = :vendor AND plan_id = :plan",
            [
                ':status' => $status, ':paid' => $snapshot->hasAccess, ':renews' => self::renews($snapshot), ':until' => self::moment($snapshot->accessUntil), ':now' => $this->now(),
                ':platform_id' => $at['platform_id'], ':vendor' => $at['vendor_id'], ':plan' => $at['plan_id'],
            ]
        );
    }

    /** A subscription the provider may still charge, whatever it calls it. */
    private static function renews(AccessSnapshot $snapshot): bool
    {
        return ($snapshot->hasAccess || $snapshot->subscriptionRef !== null) && !$snapshot->cancelAtPeriodEnd && !in_array($snapshot->status, self::OVER, true);
    }

    private static function moment(?string $said): ?string
    {
        try {
            return $said === null ? null : PlatformInput::stamp(static fn (): \DateTimeImmutable => new \DateTimeImmutable($said));
        } catch (\Exception) {
            return null;
        }
    }

    private static function unreachable(): PlatformRejectedException
    {
        return new PlatformRejectedException('Payments can\'t be reached right now. Try again in a few minutes.', 503);
    }

    /** @param array<string, int> $at */
    private function failed(string $doing, array $at, BillingPortalException $e): void
    {
        $this->logger->error('[platform] could not ' . $doing, $at + ['reason' => $e->reason]);
    }

    private function now(): string
    {
        return PlatformInput::stamp($this->clock);
    }
}
