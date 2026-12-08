<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Loyalty\Referral;
use Whity\Sdk\Loyalty\Referrals;

/**
 * Customer referrals in memory, for a plugin's tests (SDK 1.211):
 *
 *     $referrals = new FakeReferrals(codes: [7 => 'K7Q2MX9D']);
 *     $referrals->add(new Referral(1, 7, 9, 'link', Referral::QUALIFIED, false, null, 'invoice', 40, 5000, 'USD', $now));
 */
final class FakeReferrals implements Referrals
{
    /** @var array<int, Referral> */
    private array $referrals = [];

    /** @param array<int, string> $codes by contact id */
    public function __construct(private array $codes = [], private readonly bool $enabled = true)
    {
    }

    public function add(Referral $referral): void
    {
        $this->referrals[$referral->id] = $referral;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function codeFor(int $contactId): ?string
    {
        if (!$this->enabled || $contactId <= 0) {
            return null;
        }

        return $this->codes[$contactId] ??= 'F' . strtoupper(substr(hash('sha256', (string) $contactId), 0, 7));
    }

    public function forContact(int $contactId): array
    {
        $mine = array_values(array_filter($this->referrals, static fn (Referral $r): bool => $r->referrerContactId === $contactId || $r->friendContactId === $contactId));
        usort($mine, static fn (Referral $a, Referral $b): int => $b->id <=> $a->id);

        return $mine;
    }

    public function find(int $id): ?Referral
    {
        return $this->referrals[$id] ?? null;
    }
}
