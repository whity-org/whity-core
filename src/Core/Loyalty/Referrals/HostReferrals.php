<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty\Referrals;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Core\Loyalty\LoyaltyRejectedException;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Loyalty\Referral;
use Whity\Sdk\Loyalty\Referrals as SdkReferrals;

/** Customer referrals for plugins (SDK 1.205, WHIT-1551), in the workspace the call runs in. */
final class HostReferrals implements SdkReferrals
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /** @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default */
    public function __construct(private readonly Referrals $referrals, ?\Closure $workspace = null)
    {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function enabled(): bool
    {
        $tenantId = $this->tenant();

        return $tenantId !== null && $this->referrals->settings()->get($tenantId)['enabled'];
    }

    public function codeFor(int $contactId): ?string
    {
        $tenantId = $this->tenant();
        if ($tenantId === null || !$this->enabled() || !$this->referrals->hasContact($tenantId, $contactId)) {
            return null;
        }

        return $this->referrals->codeFor($tenantId, $contactId)['code'];
    }

    public function forContact(int $contactId): array
    {
        $tenantId = $this->tenant();

        return $tenantId === null ? [] : array_map(self::of(...), $this->referrals->list($tenantId, null, $contactId, 200, 0)['data']);
    }

    public function find(int $id): ?Referral
    {
        $tenantId = $this->tenant();
        if ($tenantId === null) {
            return null;
        }
        try {
            return self::of($this->referrals->get($tenantId, $id));
        } catch (LoyaltyRejectedException) {
            return null;
        }
    }

    /** @param array<string, mixed> $r */
    private static function of(array $r): Referral
    {
        $at = static fn (mixed $v): ?DateTimeImmutable => is_string($v) ? new DateTimeImmutable($v, new DateTimeZone('UTC')) : null;
        $subject = is_array($r['subject']) ? $r['subject'] : null;

        return new Referral(
            (int) $r['id'],
            (int) $r['referrer']['contact_id'],
            (int) $r['friend']['contact_id'],
            (string) $r['source'],
            (string) $r['status'],
            $r['awaiting_approval'] === true,
            is_string($r['reject_reason']) ? $r['reject_reason'] : null,
            $subject === null ? null : (string) $subject['type'],
            $subject === null ? null : (int) $subject['id'],
            is_int($r['amount_minor']) ? $r['amount_minor'] : null,
            is_string($r['currency']) ? $r['currency'] : null,
            $at($r['joined_at']) ?? new DateTimeImmutable('@0'),
            $at($r['qualified_at']),
            $at($r['rewarded_at']),
        );
    }

    private function tenant(): ?int
    {
        $id = ($this->workspace)();

        return $id === null || $id <= 0 ? null : $id;
    }
}
