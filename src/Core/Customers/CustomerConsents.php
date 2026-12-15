<?php

declare(strict_types=1);

namespace Whity\Core\Customers;

use Whity\Core\CustomerArea\CustomerRecords;
use Whity\Core\Db\DbBool;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Platform\InWorkspace;
use Whity\Sdk\Customers\ConsentPurpose;
use Whity\Sdk\Customers\Consents;
use Whity\Sdk\Hooks\Events;

/**
 * A customer's consents (WHIT-1593, design section 45 §5.3).
 *
 * Every answer is a new row in an append-only record; the latest one for a
 * scope and a purpose counts. A person answers only for a workspace they are a
 * customer of, or a platform they are an active customer on; anything else is
 * `not_found`, so nobody learns of a workspace through this.
 *
 * `fulfil` is not a consent: a vendor may use what it needs for the person's
 * own orders and bookings, from placing until 30 days after it ends. The
 * platform's owner may, for support, while the person is its customer.
 *
 * Withdrawing stops new use from now on. It deletes nothing a vendor already
 * keeps, such as its invoices.
 */
final class CustomerConsents
{
    /** How long after an order or booking ends its vendor still sees what it needs (§5.3). */
    public const FULFIL_DAYS = 30;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly PlatformCustomers $platforms,
        private readonly ConsentPurposes $purposes,
        private readonly CustomerRecords $records,
        private readonly ?HookManager $hooks = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    // ---- Asking ----

    /** Whether the person said yes to this workspace, is still its customer, and (for fulfil) has an order in the window. */
    public function allowsInWorkspace(int $tenantId, int $profileId, string $purpose): bool
    {
        if ($tenantId <= 0 || $profileId <= 0 || !$this->isMember($tenantId, $profileId)) {
            return false;
        }
        if ($purpose === Consents::FULFIL) {
            return $this->records->fulfilling($tenantId, $profileId, $this->now()->modify('-' . self::FULFIL_DAYS . ' days')->format('Y-m-d H:i:s'));
        }
        $row = $this->db->one(
            'SELECT granted FROM customer_consents WHERE profile_id = :profile_id AND scope_tenant_id = :tenant_id AND purpose = :purpose ORDER BY id DESC LIMIT 1',
            [':profile_id' => $profileId, ':tenant_id' => $tenantId, ':purpose' => $purpose]
        );

        return $row !== null && DbBool::of($row['granted']);
    }

    /** Whether the person said yes to the platform. The caller has checked that it asks for the platform it owns. */
    public function allowsOnPlatform(int $platformId, int $profileId, string $purpose): bool
    {
        if ($profileId <= 0 || !$this->platforms->isCustomer($platformId, $profileId)) {
            return false;
        }
        if ($purpose === Consents::FULFIL) {
            return true;
        }
        $row = $this->db->one(
            'SELECT granted FROM customer_consents WHERE profile_id = :profile_id AND scope_platform_id = :platform_id AND purpose = :purpose ORDER BY id DESC LIMIT 1',
            [':profile_id' => $profileId, ':platform_id' => $platformId, ':purpose' => $purpose]
        );

        return $row !== null && DbBool::of($row['granted']);
    }

    // ---- Answering ----

    /**
     * The person's answer to a workspace. Saying the same again changes nothing
     * and tells nobody.
     *
     * @return array{granted: bool, at: string, changed: bool}
     * @throws ConsentRejectedException
     */
    public function answerWorkspace(int $profileId, int $tenantId, string $purpose, bool $granted): array
    {
        if (!$this->isMember($tenantId, $profileId)) {
            throw ConsentRejectedException::notFound();
        }
        $known = $this->purposes->forWorkspace($tenantId)[$purpose] ?? null;
        if ($known === null) {
            throw ConsentRejectedException::purpose($purpose);
        }
        $now = $this->stamp();
        $result = $this->db->transaction(function () use ($profileId, $tenantId, $purpose, $granted, $known, $now): array {
            $last = $this->db->one(
                'SELECT granted, answered_at FROM customer_consents WHERE profile_id = :profile_id AND scope_tenant_id = :tenant_id AND purpose = :purpose ORDER BY id DESC LIMIT 1',
                [':profile_id' => $profileId, ':tenant_id' => $tenantId, ':purpose' => $purpose]
            );
            if ($last !== null && DbBool::of($last['granted']) === $granted) {
                return ['granted' => $granted, 'at' => self::iso((string) $last['answered_at']), 'changed' => false];
            }
            $this->db->run(
                'INSERT INTO customer_consents (profile_id, scope_tenant_id, purpose, granted, text_version, answered_at) VALUES (:profile_id, :tenant_id, :purpose, :granted, :version, :now)',
                [':profile_id' => $profileId, ':tenant_id' => $tenantId, ':purpose' => $purpose, ':granted' => $granted, ':version' => $known->version, ':now' => $now]
            );

            return ['granted' => $granted, 'at' => self::iso($now), 'changed' => true];
        });
        if ($result['changed']) {
            $this->tell($tenantId, [
                'tenant_id' => $tenantId, 'profile_id' => $profileId, 'scope' => ConsentPurpose::WORKSPACE, 'platform_id' => null,
                'purpose' => $purpose, 'granted' => $granted, 'text_version' => $known->version,
            ]);
        }

        return $result;
    }

    /**
     * The person's answer to a platform they are an active customer of.
     *
     * @return array{granted: bool, at: string, changed: bool}
     * @throws ConsentRejectedException
     */
    public function answerPlatform(int $profileId, int $platformId, int $ownerTenantId, string $purpose, bool $granted): array
    {
        $known = $this->purposes->forPlatform($ownerTenantId)[$purpose] ?? null;
        if ($known === null) {
            throw ConsentRejectedException::purpose($purpose);
        }
        $now = $this->stamp();
        $result = $this->db->transaction(function () use ($profileId, $platformId, $purpose, $granted, $known, $now): array {
            if (!$this->platforms->lock($platformId, $profileId)) {
                throw ConsentRejectedException::notFound();
            }
            $last = $this->db->one(
                'SELECT granted, answered_at FROM customer_consents WHERE profile_id = :profile_id AND scope_platform_id = :platform_id AND purpose = :purpose ORDER BY id DESC LIMIT 1',
                [':profile_id' => $profileId, ':platform_id' => $platformId, ':purpose' => $purpose]
            );
            if ($last !== null && DbBool::of($last['granted']) === $granted) {
                return ['granted' => $granted, 'at' => self::iso((string) $last['answered_at']), 'changed' => false];
            }
            $this->db->run(
                'INSERT INTO customer_consents (profile_id, scope_platform_id, purpose, granted, text_version, answered_at) VALUES (:profile_id, :platform_id, :purpose, :granted, :version, :now)',
                [':profile_id' => $profileId, ':platform_id' => $platformId, ':purpose' => $purpose, ':granted' => $granted, ':version' => $known->version, ':now' => $now]
            );
            if ($purpose === Consents::MARKETING) {
                $this->platforms->mirrorMarketing($platformId, $profileId, $granted ? $now : null, $now);
            } elseif ($purpose === Consents::PROFILE_SHARE) {
                $this->platforms->mirrorShare($platformId, $profileId, $granted, $now);
            }

            return ['granted' => $granted, 'at' => self::iso($now), 'changed' => true];
        });
        if ($result['changed']) {
            $this->tell($ownerTenantId, [
                'tenant_id' => $ownerTenantId, 'profile_id' => $profileId, 'scope' => ConsentPurpose::PLATFORM, 'platform_id' => $platformId,
                'purpose' => $purpose, 'granted' => $granted, 'text_version' => $known->version,
            ]);
        }

        return $result;
    }

    // ---- What the person sees ----

    /**
     * The latest answer for each purpose, per scope.
     *
     * @return array{workspaces: array<int, array<string, array{granted: bool, at: string}>>, platforms: array<int, array<string, array{granted: bool, at: string}>>}
     */
    public function current(int $profileId): array
    {
        $out = ['workspaces' => [], 'platforms' => []];
        foreach ($this->history($profileId) as $row) {
            $bucket = $row['scope'] === ConsentPurpose::PLATFORM ? 'platforms' : 'workspaces';
            $out[$bucket][$row['scope_id']][$row['purpose']] ??= ['granted' => $row['granted'], 'at' => $row['at']];
        }

        return $out;
    }

    /**
     * Every answer the person gave, newest first.
     *
     * @return list<array{scope: string, scope_id: int, purpose: string, granted: bool, text_version: string, at: string}>
     */
    public function history(int $profileId): array
    {
        $rows = $this->db->all(
            'SELECT scope_platform_id, scope_tenant_id, purpose, granted, text_version, answered_at FROM customer_consents WHERE profile_id = :profile_id ORDER BY id DESC',
            [':profile_id' => $profileId]
        );

        return array_map(static fn (array $r): array => [
            'scope' => $r['scope_platform_id'] !== null ? ConsentPurpose::PLATFORM : ConsentPurpose::WORKSPACE,
            'scope_id' => (int) ($r['scope_platform_id'] ?? $r['scope_tenant_id']),
            'purpose' => (string) $r['purpose'],
            'granted' => DbBool::of($r['granted']),
            'text_version' => (string) $r['text_version'],
            'at' => self::iso((string) $r['answered_at']),
        ], $rows);
    }

    public function purposes(): ConsentPurposes
    {
        return $this->purposes;
    }

    private function isMember(int $tenantId, int $profileId): bool
    {
        return $tenantId > 0 && $this->db->one(
            "SELECT id FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active'",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ) !== null;
    }

    /**
     * Told after it is saved, in the workspace the answer was given to; a
     * listener that fails is logged and changes nothing.
     *
     * @param array<string, mixed> $payload
     */
    private function tell(int $tenantId, array $payload): void
    {
        if ($this->hooks === null) {
            return;
        }
        foreach ([fn () => $this->hooks->dispatch(Events::CUSTOMER_CONSENT_CHANGED, $payload), fn () => $this->hooks->dispatchAsync(Events::CUSTOMER_CONSENT_CHANGED_ASYNC, $payload)] as $say) {
            try {
                InWorkspace::run($tenantId, $say);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[consents] the change could not be told', $e);
            }
        }
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function stamp(): string
    {
        return $this->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function iso(string $db): string
    {
        $at = date_create_immutable($db, new \DateTimeZone('UTC'));

        return $at === false ? $db : $at->format('Y-m-d\TH:i:s\Z');
    }
}
