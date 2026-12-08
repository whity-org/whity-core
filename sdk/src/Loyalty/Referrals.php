<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/**
 * Customer referrals, to read (SDK 1.205, WHIT-1551): a customer's code and who
 * they invited. A host service, resolved from the container:
 *
 *     $referrals = \Whity\app(\Whity\Sdk\Loyalty\Referrals::class);
 *     $code = $referrals?->codeFor($contactId);
 *
 * THE WORKSPACE is the one the call runs in, never an argument. Nothing here is
 * permission-checked: show what you read only to people who may see it. Perks
 * are given by core under the workspace's own rules; listen to
 * `referral.qualified` to add your own.
 *
 * In tests use {@see \Whity\Sdk\Testing\FakeReferrals}. Absent (null from the
 * container) on a host older than 1.205.
 */
interface Referrals
{
    /** Whether the workspace runs referrals now. */
    public function enabled(): bool;

    /**
     * A customer's code, made the first time it is asked for; null when
     * referrals are off or the contact isn't the workspace's.
     */
    public function codeFor(int $contactId): ?string;

    /**
     * Who this customer invited, and who invited them, the latest first.
     *
     * @return list<Referral>
     */
    public function forContact(int $contactId): array;

    /** One referral, or null when it isn't the workspace's. */
    public function find(int $id): ?Referral;
}
