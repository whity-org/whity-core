<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use Whity\Auth\SignedInPerson;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Loyalty\Account;
use Whity\Sdk\Loyalty\Accounts;
use Whity\Sdk\Loyalty\Entry;
use Whity\Sdk\Loyalty\LoyaltyRefused;
use Whity\Sdk\Loyalty\Reward;
use Whity\Sdk\Loyalty\Tier;

/**
 * Loyalty for plugins (SDK 1.212, WHIT-1576, design section 45 §11.1), in the
 * workspace the call runs in. Every write goes through {@see LoyaltyAccounts},
 * the same lock and checks as the counter, and needs the caller's
 * `external_ref`, so a retry never counts twice.
 */
final class HostLoyaltyAccounts implements Accounts
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;
    /** @var \Closure(int): bool */
    private readonly \Closure $isHere;

    /**
     * @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     * @param (\Closure(int): bool)|null $isHere whether this person is making the request themselves; {@see SignedInPerson} by default
     */
    public function __construct(
        private readonly LoyaltyAccounts $accounts,
        private readonly LoyaltyPrograms $programs,
        private readonly \Closure $hasPermission,
        ?\Closure $workspace = null,
        private readonly ?AuditLoggerInterface $audit = null,
        ?\Closure $isHere = null,
    ) {
        $this->isHere = $isHere ?? SignedInPerson::is(...);
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function find(string $code): ?Account
    {
        $tenantId = $this->tenant();
        $id = $this->accounts->idForCode($tenantId, $code);

        return $id === null ? null : $this->account($tenantId, $id);
    }

    public function get(int $accountId): ?Account
    {
        $tenantId = $this->tenant();
        try {
            return $this->account($tenantId, $accountId);
        } catch (LoyaltyRejectedException $e) {
            return $e->status === 404 ? null : throw self::refused($e);
        }
    }

    public function forContact(int $contactId): array
    {
        $tenantId = $this->tenant();

        return array_map(fn (int $id): Account => $this->account($tenantId, $id), $this->accounts->idsForContact($tenantId, $contactId));
    }

    public function join(int $programId, int $contactId): Account
    {
        $tenantId = $this->tenant();

        return $this->call(fn (): Account => $this->account($tenantId, $this->accounts->join($tenantId, $programId, $contactId)));
    }

    public function earn(int $accountId, int $points, string $externalRef, ?int $actingProfileId = null, string $note = ''): Entry
    {
        return $this->earning($accountId, ['points' => $points], $externalRef, $actingProfileId, $note);
    }

    public function earnForSpend(int $accountId, int $amountMinor, string $externalRef, ?int $actingProfileId = null, string $note = ''): Entry
    {
        return $this->earning($accountId, ['amount_minor' => $amountMinor], $externalRef, $actingProfileId, $note);
    }

    public function redeem(int $accountId, int $rewardId, string $externalRef, ?int $actingProfileId = null, string $note = '', ?string $checked = null): Entry
    {
        $tenantId = $this->tenant();
        $this->mayWrite($tenantId, $actingProfileId);

        return $this->call(function () use ($tenantId, $accountId, $rewardId, $externalRef, $actingProfileId, $note, $checked): Entry {
            $account = $this->accounts->get($tenantId, $accountId);
            if ($this->programs->reward($tenantId, $rewardId)['program_id'] !== $account['program_id']) {
                throw LoyaltyRejectedException::notFound('Reward');
            }

            $written = $this->accounts->redeem($tenantId, [
                'reward_id' => $rewardId, 'contact_id' => $account['contact']['id'], 'external_ref' => $externalRef, 'note' => $note, 'checked' => $checked,
            ], $actingProfileId, $actingProfileId !== null && ($this->isHere)($actingProfileId));
            RedeemCheck::record($this->audit, $tenantId, $actingProfileId, $checked, $written);

            return self::entry($written, $externalRef);
        });
    }

    public function reverse(string $externalRef, ?int $actingProfileId = null, string $note = ''): ?Entry
    {
        $tenantId = $this->tenant();
        $this->mayWrite($tenantId, $actingProfileId);
        $any = $actingProfileId === null || ($this->hasPermission)($actingProfileId, CorePermissions::LOYALTY_MANAGE, $tenantId);

        return $this->call(function () use ($tenantId, $externalRef, $actingProfileId, $note, $any): ?Entry {
            $written = $this->accounts->reverseByRef($tenantId, $externalRef, $note, $actingProfileId, $any);

            return $written === null ? null : self::entry($written, null);
        });
    }

    // ── inside ───────────────────────────────────────────────────────────

    /** @param array<string, int> $what `points` or `amount_minor` */
    private function earning(int $accountId, array $what, string $externalRef, ?int $actingProfileId, string $note): Entry
    {
        $tenantId = $this->tenant();
        $this->mayWrite($tenantId, $actingProfileId);

        return $this->call(function () use ($tenantId, $accountId, $what, $externalRef, $actingProfileId, $note): Entry {
            $account = $this->accounts->get($tenantId, $accountId);

            return self::entry($this->accounts->earn($tenantId, $what + [
                'program_id' => $account['program_id'], 'contact_id' => $account['contact']['id'], 'external_ref' => $externalRef, 'note' => $note,
            ], $actingProfileId), $externalRef);
        });
    }

    private function account(int $tenantId, int $id): Account
    {
        $row = $this->accounts->get($tenantId, $id);
        $program = $this->programs->get($tenantId, (int) $row['program_id']);
        $rewards = array_values(array_filter($this->programs->rewards($tenantId), static fn (array $r): bool => $r['program_id'] === $program['id'] && !$r['archived']));
        usort($rewards, static fn (array $a, array $b): int => [$a['cost'], $a['id']] <=> [$b['cost'], $b['id']]);
        $tier = $row['tier'];

        return new Account(
            (int) $row['id'],
            $program['id'],
            $program['kind'],
            $program['status'],
            (int) $row['contact']['id'],
            (string) $row['code'],
            (int) $row['balance'],
            (int) $row['lifetime'],
            is_array($tier) ? new Tier((int) $tier['from'], $tier['names'], (int) $tier['earn_percent']) : null,
            array_map(static fn (array $r): Reward => new Reward($r['id'], $r['names'], $r['cost'], $program['status'] !== 'ended' && (int) $row['balance'] >= $r['cost']), $rewards),
            (string) $row['contact']['name'],
            RedeemCheck::mobileEnd((string) $row['contact']['mobile']),
            $this->accounts->asksName($tenantId),
        );
    }

    /** @param array{account: array<string, mixed>, entry: array<string, mixed>, repeated: bool} $written */
    private static function entry(array $written, ?string $ref): Entry
    {
        $entry = $written['entry'];

        return new Entry(
            (int) $entry['id'],
            (int) $written['account']['id'],
            (string) $entry['kind'],
            (int) $entry['points'],
            (int) $written['account']['balance'],
            $ref,
            $entry['reverses_entry_id'] === null ? null : (int) $entry['reverses_entry_id'],
            new \DateTimeImmutable((string) $entry['at']),
            $written['repeated'],
        );
    }

    private function mayWrite(int $tenantId, ?int $profileId): void
    {
        if ($profileId !== null && !($this->hasPermission)($profileId, CorePermissions::LOYALTY_WRITE, $tenantId)) {
            throw new LoyaltyRefused('This person can\'t add to or take from loyalty here.', LoyaltyRefused::NOT_ALLOWED);
        }
    }

    /**
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    private function call(\Closure $do): mixed
    {
        try {
            return $do();
        } catch (LoyaltyRejectedException $e) {
            throw self::refused($e);
        }
    }

    private static function refused(LoyaltyRejectedException $e): LoyaltyRefused
    {
        $field = isset($e->extra['field']) && is_string($e->extra['field']) ? $e->extra['field'] : null;
        $code = isset($e->extra['code']) && is_string($e->extra['code']) ? $e->extra['code'] : null;
        $reason = match (true) {
            $e->status === 404 => LoyaltyRefused::NOT_FOUND,
            // A value that can't be used stays "invalid" for a plugin; its code is for our own screens.
            $field !== null => LoyaltyRefused::INVALID,
            $code !== null => $code,
            default => LoyaltyRefused::INVALID,
        };

        return new LoyaltyRefused($e->clientMessage, $reason, $field);
    }

    private function tenant(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new LoyaltyRefused('Loyalty needs a workspace, and this call has none.', LoyaltyRefused::NO_WORKSPACE);
        }

        return $id;
    }
}
