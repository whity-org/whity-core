<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Audit\AuditLoggerInterface;

/**
 * A vendor's way onto a platform and off it (WHIT-1519, design section 45
 * §4.2): each step makes the change, then asks or tells plugins
 * ({@see VendorEvents}), tells the vendor ({@see VendorNotifier}) and writes the
 * activity log of the workspace that ACTED. {@see PlatformVendors} and
 * {@see PlatformMembership} decide what is allowed; this only says it happened.
 *
 * @phpstan-import-type Vendor from PlatformVendors
 */
final class VendorLifecycle
{
    public function __construct(
        private readonly PlatformVendors $vendors,
        private readonly PlatformMembership $membership,
        private readonly VendorEvents $events,
        private readonly ?VendorNotifier $notifier = null,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?VendorBilling $billing = null,
    ) {
    }

    // ---- the owner ----

    /**
     * @param array<string, mixed> $terms
     * @return Vendor
     */
    public function invite(OwnedPlatform $platform, string $handle, array $terms, ?int $actor): array
    {
        return $this->logged($platform, 'platform.vendor_invited', $this->vendors->invite($platform, $handle, $terms, $actor), $actor);
    }

    public function withdraw(OwnedPlatform $platform, int $id, ?int $actor): void
    {
        $vendor = $this->vendors->get($platform, $id);
        $this->vendors->withdrawInvitation($platform, $id);
        $this->logged($platform, 'platform.invitation_withdrawn', $vendor, $actor);
    }

    /**
     * @param array<string, mixed> $terms
     * @return Vendor
     */
    public function approve(OwnedPlatform $platform, int $id, int $applicationId, array $terms, ?int $actor): array
    {
        $application = array_column($this->vendors->applications($platform, $id), null, 'id')[$applicationId] ?? null;
        // Only a decision that can still be made is put to plugins; the change below checks it again.
        if ($application !== null && $application['outcome'] === null) {
            $this->ask(self::at($platform), $id, 'applied', $application['answers'], $application['form_submission_id'], $actor);
        }
        $vendor = $this->vendors->approve($platform, $id, $applicationId, $terms, $actor);
        $this->events->vendor(self::at($platform), 'approved', $id, $actor, ['way' => 'applied']);
        $this->notifier?->decided($platform, $id, 'approved');

        return $this->logged($platform, 'platform.vendor_approved', $vendor, $actor);
    }

    /** @return Vendor */
    public function refuse(OwnedPlatform $platform, int $id, int $applicationId, mixed $reason, ?int $actor): array
    {
        $vendor = $this->vendors->refuse($platform, $id, $applicationId, $reason, $actor);
        $this->events->vendor(self::at($platform), 'refused', $id, $actor, ['reason' => $vendor['reason']]);
        $this->notifier?->decided($platform, $id, 'refused', $vendor['reason']);

        return $this->logged($platform, 'platform.vendor_refused', $vendor, $actor);
    }

    /** @return Vendor */
    public function suspend(OwnedPlatform $platform, int $id, mixed $reason, ?int $actor): array
    {
        $vendor = $this->vendors->suspend($platform, $id, $reason, $actor);
        $this->events->vendor(self::at($platform), 'suspended', $id, $actor, ['reason' => $vendor['reason']]);
        $this->notifier?->decided($platform, $id, 'suspended', $vendor['reason']);

        return $this->logged($platform, 'platform.vendor_suspended', $vendor, $actor);
    }

    /** @return Vendor */
    public function resume(OwnedPlatform $platform, int $id, ?int $actor): array
    {
        $vendor = $this->vendors->resume($platform, $id, $actor);
        $this->events->vendor(self::at($platform), 'approved', $id, $actor, ['way' => 'resumed']);
        $this->notifier?->decided($platform, $id, 'resumed');

        return $this->logged($platform, 'platform.vendor_resumed', $vendor, $actor);
    }

    /** @return Vendor */
    public function remove(OwnedPlatform $platform, int $id, mixed $reason, ?int $actor): array
    {
        $was = $this->vendors->get($platform, $id)['status'];
        $vendor = $this->vendors->remove($platform, $id, $reason, $actor);
        $this->billing?->settle($platform->id, $id, $actor);
        $this->events->vendor(self::at($platform), 'left', $id, $actor, ['was' => $was, 'removed' => true, 'reason' => $vendor['reason']]);
        $this->notifier?->decided($platform, $id, 'removed', $vendor['reason']);

        return $this->logged($platform, 'platform.vendor_removed', $vendor, $actor);
    }

    /**
     * @param array<string, mixed> $terms
     * @return Vendor
     */
    public function update(OwnedPlatform $platform, int $id, array $terms, ?int $actor): array
    {
        $vendor = $this->vendors->update($platform, $id, $terms, $actor);
        $this->billing?->settle($platform->id, $id, $actor);

        return $this->logged($platform, 'platform.vendor_changed', $vendor, $actor);
    }

    // ---- the vendor ----

    /**
     * Apply, and join at once where the platform lets everyone in and no plugin
     * objects. Otherwise the application waits for a person.
     *
     * @param array<string, mixed> $answers to plugins' questions
     */
    public function apply(int $ownerTenantId, int $tenantId, ?int $actor, array $answers, ?int $formSubmissionId): void
    {
        $applied = $this->membership->apply($ownerTenantId, $tenantId, $actor, $answers, $formSubmissionId);
        $at = ['owner_tenant_id' => $ownerTenantId, 'platform_id' => $applied['platform_id']];
        $this->events->vendor($at, 'applied', $applied['vendor_id'], $actor);
        $this->logVendor('platform.applied', $tenantId, $applied['vendor_id'], $actor);
        if (!$applied['at_once'] || $this->events->objection($at, $applied['vendor_id'], 'open', $answers, $formSubmissionId, $actor) !== null) {
            return;
        }
        if ($this->membership->admit($ownerTenantId, $tenantId, $applied['vendor_id'], $applied['application_id'])) {
            $this->events->vendor($at, 'approved', $applied['vendor_id'], $actor, ['way' => 'open']);
            $this->logVendor('platform.joined', $tenantId, $applied['vendor_id'], $actor);
        }
    }

    public function accept(int $tenantId, int $vendorId, string $terms, ?int $actor): void
    {
        $at = $this->membership->at($tenantId, $vendorId);
        $this->membership->invitation($tenantId, $vendorId);
        $this->ask($at, $vendorId, 'invited', [], null, $actor);
        $this->membership->accept($tenantId, $vendorId, $terms, $actor);
        $this->events->vendor($at, 'approved', $vendorId, $actor, ['way' => 'invited']);
        $this->logVendor('platform.joined', $tenantId, $vendorId, $actor);
    }

    public function decline(int $tenantId, int $vendorId, ?int $actor): void
    {
        $this->membership->decline($tenantId, $vendorId);
        $this->logVendor('platform.declined', $tenantId, $vendorId, $actor);
    }

    public function leave(int $tenantId, ?int $actor): void
    {
        // Who left is the vendor's own matter; the owner's plugins hear that it did.
        $left = $this->membership->leave($tenantId);
        $this->billing?->settle($left['platform_id'], $left['vendor_id'], $actor);
        $this->events->vendor($this->membership->at($tenantId, $left['vendor_id']), 'left', $left['vendor_id'], null, ['was' => $left['was'], 'removed' => false, 'reason' => null]);
        $this->logVendor('platform.left', $tenantId, $left['vendor_id'], $actor);
    }

    // ---- helpers ----

    /**
     * @param array{owner_tenant_id: int, platform_id: int} $at
     * @param array<string, mixed>                          $answers
     */
    private function ask(array $at, int $vendorId, string $way, array $answers, ?int $formSubmissionId, ?int $actor): void
    {
        $objection = $this->events->objection($at, $vendorId, $way, $answers, $formSubmissionId, $actor);
        if ($objection !== null) {
            throw PlatformRejectedException::conflict('vetoed', $objection);
        }
    }

    /** @return array{owner_tenant_id: int, platform_id: int} */
    private static function at(OwnedPlatform $platform): array
    {
        return ['owner_tenant_id' => $platform->ownerTenantId, 'platform_id' => $platform->id];
    }

    /**
     * @param Vendor $vendor
     * @return Vendor
     */
    private function logged(OwnedPlatform $platform, string $action, array $vendor, ?int $actor): array
    {
        $this->audit?->record($action, [
            'tenant_id' => $platform->ownerTenantId, 'actor_user_id' => $actor, 'target_type' => 'platform_vendor', 'target_id' => $vendor['id'],
            'metadata' => ['name' => $vendor['name']],
        ]);

        return $vendor;
    }

    private function logVendor(string $action, int $tenantId, int $vendorId, ?int $actor): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId, 'actor_user_id' => $actor, 'target_type' => 'platform_vendor', 'target_id' => $vendorId,
            'metadata' => ['name' => $this->membership->platformName($tenantId, $vendorId)],
        ]);
    }
}
