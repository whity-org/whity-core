<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\i18n\LocalizedText;

/**
 * A workspace's own place on a platform (WHIT-1519, design section 45 §4.2): it
 * applies, accepts or declines an invitation, sees its terms, and leaves. It
 * sees nothing of the other vendors, and every statement here is bound to its
 * own `tenant_id`.
 *
 * A workspace is on ONE platform at a time (Q10). A partial unique index holds
 * that when two applications race; here it becomes a plain answer.
 */
final class PlatformMembership
{
    /** On a platform, or waiting for one's answer. */
    private const HOLDS_A_PLACE = ['applied', 'approved', 'suspended'];

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly PlatformRules $rules,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * Where this workspace stands: the platform it is on or applied to, the
     * invitations waiting for it, and the last one that ended.
     *
     * @return array{current: array<string, mixed>|null, invitations: list<array<string, mixed>>, last: array<string, mixed>|null}
     */
    public function of(int $tenantId): array
    {
        $rows = $this->db->all(
            'SELECT v.id, v.platform_id, v.status, v.plan_id, v.applied_at, v.decided_at, v.updated_at, v.reason,
                    p.name AS platform_name, p.status AS platform_status, o.slug AS platform_handle,
                    pl.name AS plan_name, pl.price_minor, pl.currency, pl.interval, pl.limits
               FROM platform_vendors v
               JOIN platforms p ON p.id = v.platform_id
               JOIN tenants o ON o.id = p.owner_tenant_id
          LEFT JOIN platform_plans pl ON pl.platform_id = v.platform_id AND pl.id = v.plan_id
              WHERE v.tenant_id = :tenant_id
              ORDER BY v.updated_at DESC, v.id DESC',
            [':tenant_id' => $tenantId]
        );
        $now = ['current' => null, 'invitations' => [], 'last' => null];
        foreach ($rows as $row) {
            if ($row['status'] === 'invited') {
                $now['invitations'][] = $this->present($row);
            } else {
                $now[in_array($row['status'], self::HOLDS_A_PLACE, true) ? 'current' : 'last'] ??= $this->present($row);
            }
        }

        return $now;
    }

    /**
     * The place this workspace holds: on a platform, or waiting for its answer.
     *
     * @return array{platform_id: int, vendor_id: int, status: string}|null
     */
    public function holds(int $tenantId): ?array
    {
        $row = $this->db->one("SELECT id, platform_id, status FROM platform_vendors WHERE tenant_id = :tenant_id AND status IN ('applied', 'approved', 'suspended')", [':tenant_id' => $tenantId]);

        return $row === null ? null : ['platform_id' => (int) $row['platform_id'], 'vendor_id' => (int) $row['id'], 'status' => (string) $row['status']];
    }

    /** The platform this workspace sells on now, or null: what its orders and posts there are stamped with. */
    public function platformId(int $tenantId): ?int
    {
        $row = $this->db->one("SELECT platform_id FROM platform_vendors WHERE tenant_id = :tenant_id AND status = 'approved'", [':tenant_id' => $tenantId]);

        return InventoryDb::int($row['platform_id'] ?? null);
    }

    /**
     * Refuses what `apply()` would refuse whatever was answered, so nobody fills
     * in a form for nothing. `apply()` checks it all again.
     */
    public function mayApply(int $ownerTenantId, int $tenantId): void
    {
        if ($tenantId <= 0) {
            throw self::notTheInstallation();
        }
        $platform = $this->db->one('SELECT id, status, join_mode FROM platforms WHERE owner_tenant_id = :owner', [':owner' => $ownerTenantId]);
        if ($platform === null || $platform['status'] !== Platforms::LIVE) {
            throw PlatformRejectedException::notFound('Platform');
        }
        $places = array_column($this->db->all('SELECT platform_id, status FROM platform_vendors WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId]), 'status', 'platform_id');
        self::open((string) $platform['join_mode'], $places[$platform['id']] ?? null);
        if (array_intersect($places, self::HOLDS_A_PLACE) !== []) {
            throw self::taken('applied');
        }
    }

    /**
     * Apply to the platform this workspace owns, which must be live. Where it is
     * open a workspace may join at once the first time (`at_once`, then
     * {@see admit()}). One that was here before waits for a person like any
     * other, so leaving is no way out of a suspension or of terms it agreed to.
     * The caller has checked that this person may speak for the workspace.
     *
     * @param array<string, mixed> $answers          to what plugins asked, beside the form
     * @param int|null             $formSubmissionId this person's answers to the platform's own form, needed when it has one
     * @return array{vendor_id: int, application_id: int, platform_id: int, at_once: bool}
     */
    public function apply(int $ownerTenantId, int $tenantId, ?int $profileId, array $answers = [], ?int $formSubmissionId = null): array
    {
        $encoded = self::encodedAnswers($answers);

        return $this->db->transaction(function () use ($ownerTenantId, $tenantId, $profileId, $encoded, $formSubmissionId): array {
            $platform = $this->db->one(
                'SELECT id, status, join_mode, settings FROM platforms WHERE owner_tenant_id = :owner' . ($this->db->isPostgres() ? ' FOR SHARE' : ''),
                [':owner' => $ownerTenantId]
            );
            if ($platform === null || $platform['status'] !== Platforms::LIVE) {
                throw PlatformRejectedException::notFound('Platform');
            }
            $platformId = (int) $platform['id'];
            $was = $this->db->one('SELECT status FROM platform_vendors WHERE tenant_id = :tenant_id AND platform_id = :platform_id', [':tenant_id' => $tenantId, ':platform_id' => $platformId])['status'] ?? null;
            self::open((string) $platform['join_mode'], $was);
            $form = PlatformInput::json($platform['settings'])['signup_form_id'] ?? null;
            if ($form !== null || $formSubmissionId !== null) {
                $this->checkSubmission($ownerTenantId, $form, $profileId, $formSubmissionId);
            }
            $atOnce = $platform['join_mode'] === 'open' && $was === null;

            // Only a row made here may skip the wait: another request may have made and left one since.
            return $this->join($platformId, $tenantId, $profileId, false, $encoded, $formSubmissionId, $atOnce ? [null] : [null, 'refused', 'left'])
                + ['platform_id' => $platformId, 'at_once' => $atOnce];
        });
    }

    /** @param array<string, mixed> $answers */
    public static function encodedAnswers(array $answers): string
    {
        $encoded = $answers === [] ? '{}' : PlatformInput::encode($answers);

        return strlen($encoded) <= 20000 ? $encoded : throw PlatformRejectedException::field('answers', 'The answers are too long', code: 'answers_long');
    }

    /**
     * Let in a workspace that has just applied to an open platform, on no plan.
     * False, and it waits for a person, when the platform has closed or decided
     * since.
     */
    public function admit(int $ownerTenantId, int $tenantId, int $vendorId, int $applicationId): bool
    {
        return $this->db->transaction(function () use ($ownerTenantId, $tenantId, $vendorId, $applicationId): bool {
            $platform = $this->db->one(
                'SELECT id, status, join_mode FROM platforms WHERE owner_tenant_id = :owner' . ($this->db->isPostgres() ? ' FOR SHARE' : ''),
                [':owner' => $ownerTenantId]
            );
            if ($platform === null || $platform['status'] !== Platforms::LIVE || $platform['join_mode'] !== 'open') {
                return false;
            }
            $now = $this->now();
            // The vendor first, as everywhere, so this and a decision can't wait for each other.
            $in = $this->db->run(
                "UPDATE platform_vendors SET status = 'approved', decided_at = :now, updated_at = :now2
                  WHERE tenant_id = :tenant_id AND platform_id = :platform_id AND id = :id AND status = 'applied'",
                [':now' => $now, ':now2' => $now, ':tenant_id' => $tenantId, ':platform_id' => (int) $platform['id'], ':id' => $vendorId]
            )->rowCount() === 1;
            if (!$in) {
                return false;
            }
            $closed = $this->db->run(
                "UPDATE platform_applications SET outcome = 'approved', decided_at = :now
                  WHERE tenant_id = :tenant_id AND platform_vendor_id = :vendor AND id = :id AND outcome IS NULL",
                [':now' => $now, ':tenant_id' => $tenantId, ':vendor' => $vendorId, ':id' => $applicationId]
            )->rowCount();
            if ($closed !== 1) {
                throw PlatformRejectedException::conflict('wrong_status', 'This has just changed. Load the page again to see how it is now.');
            }

            return true;
        });
    }

    /**
     * The platform one of this workspace's own places or invitations is on.
     *
     * @return array{platform_id: int, owner_tenant_id: int}
     */
    public function at(int $tenantId, int $vendorId): array
    {
        $row = $this->db->one(
            'SELECT p.id, p.owner_tenant_id FROM platform_vendors v JOIN platforms p ON p.id = v.platform_id WHERE v.tenant_id = :tenant_id AND v.id = :id',
            [':tenant_id' => $tenantId, ':id' => $vendorId]
        ) ?? throw PlatformRejectedException::notFound('Invitation');

        return ['platform_id' => (int) $row['id'], 'owner_tenant_id' => (int) $row['owner_tenant_id']];
    }

    /** The name of the platform one of this workspace's places is on, for its activity log. */
    public function platformName(int $tenantId, int $vendorId): string
    {
        $row = $this->db->one(
            'SELECT p.name FROM platform_vendors v JOIN platforms p ON p.id = v.platform_id WHERE v.tenant_id = :tenant_id AND v.id = :id',
            [':tenant_id' => $tenantId, ':id' => $vendorId]
        );
        $name = LocalizedText::decode($row['name'] ?? null);

        return $name['en'] ?? $name['ar'] ?? '';
    }

    /**
     * An invitation that is still waiting for this workspace.
     *
     * @return array<string, mixed>
     */
    public function invitation(int $tenantId, int $vendorId): array
    {
        return array_column($this->of($tenantId)['invitations'], null, 'id')[$vendorId] ?? throw PlatformRejectedException::notFound('Invitation');
    }

    /**
     * Accept an invitation on the terms that were shown. A platform that has not
     * opened yet may gather its first vendors this way; a paused one takes nobody.
     *
     * @param string $terms the invitation's `terms`, from {@see of()}
     */
    public function accept(int $tenantId, int $vendorId, string $terms, ?int $profileId): void
    {
        $this->db->transaction(function () use ($tenantId, $vendorId, $terms, $profileId): void {
            // The owner can't change the offer or take it back until this is done.
            $platform = $this->db->one(
                'SELECT p.id, p.status FROM platform_vendors v JOIN platforms p ON p.id = v.platform_id WHERE v.tenant_id = :tenant_id AND v.id = :id'
                . ($this->db->isPostgres() ? ' FOR SHARE OF p' : ''),
                [':tenant_id' => $tenantId, ':id' => $vendorId]
            );
            $invitation = $this->invitation($tenantId, $vendorId);
            if ($platform === null) {
                throw PlatformRejectedException::notFound('Invitation');
            }
            if ($platform['status'] === Platforms::PAUSED) {
                throw PlatformRejectedException::conflict('not_open', 'This platform is paused, so nobody can join it now.');
            }
            if ($invitation['terms'] !== $terms) {
                throw PlatformRejectedException::conflict('terms_changed', 'The platform has changed what it offers. Read the invitation again.');
            }

            $this->join((int) $platform['id'], $tenantId, $profileId, true, '{}', null, ['invited']);
        });
    }

    /** Say no to an invitation. */
    public function decline(int $tenantId, int $vendorId): void
    {
        if (!$this->end($tenantId, $vendorId, 'invited')) {
            throw PlatformRejectedException::notFound('Invitation');
        }
    }

    /**
     * Leave the platform, or take back an application.
     *
     * @return array{vendor_id: int, platform_id: int, was: string}
     */
    public function leave(int $tenantId): array
    {
        $place = $this->holds($tenantId) ?? throw PlatformRejectedException::conflict('wrong_status', 'This workspace is not on a platform.');
        $this->db->transaction(function () use ($tenantId, $place): void {
            if (!$this->end($tenantId, $place['vendor_id'], $place['status'])) {
                throw PlatformRejectedException::conflict('wrong_status', 'The platform has just changed this. Load the page again to see how it is now.');
            }
            $this->db->run(
                "UPDATE platform_applications SET outcome = 'withdrawn', decided_at = :now WHERE tenant_id = :tenant_id AND platform_vendor_id = :vendor AND outcome IS NULL",
                [':now' => $this->now(), ':tenant_id' => $tenantId, ':vendor' => $place['vendor_id']]
            );
        });

        return ['vendor_id' => $place['vendor_id'], 'platform_id' => $place['platform_id'], 'was' => $place['status']];
    }

    /**
     * Put a workspace's row at invited, applied or approved, making it the first
     * time. One that comes back keeps its row and starts with no plan, category
     * or commission of its own; one that accepts an invitation gets what it was
     * offered.
     *
     * @internal for this class and {@see PlatformVendors::invite()}, inside a transaction
     *
     * @param list<string|null> $from the statuses it may have now; null is no row yet
     */
    public static function place(InventoryDb $db, PlatformRules $rules, int $platformId, int $tenantId, string $status, string $now, array $from): int
    {
        if ($tenantId <= 0) {
            throw self::notTheInstallation();
        }
        $params = [
            ':platform_id' => $platformId, ':tenant_id' => $tenantId, ':status' => $status, ':applied' => $status === 'invited' ? null : $now,
            ':decided' => $status === 'approved' ? $now : null, ':now' => $now,
        ];
        try {
            $row = $db->one('SELECT id, status FROM platform_vendors WHERE tenant_id = :tenant_id AND platform_id = :platform_id', [':tenant_id' => $tenantId, ':platform_id' => $platformId]);
            if (!in_array($row['status'] ?? null, $from, true)) {
                throw self::taken($status);
            }
            if ($row === null) {
                return $db->insert(
                    'INSERT INTO platform_vendors (platform_id, tenant_id, status, applied_at, decided_at, created_at, updated_at)
                     VALUES (:platform_id, :tenant_id, :status, :applied, :decided, :now, :now2)',
                    $params + [':now2' => $now]
                );
            }
            $changed = $db->run(
                'UPDATE platform_vendors SET status = :status, applied_at = :applied, decided_at = :decided, decided_by_profile_id = NULL, reason = NULL, updated_at = :now'
                . ($row['status'] === 'invited' ? '' : ", plan_id = NULL, category_ids = '[]', commission_rule_id = NULL")
                . ' WHERE tenant_id = :tenant_id AND platform_id = :platform_id AND status = :was',
                $params + [':was' => (string) $row['status']]
            )->rowCount();
            if ($changed === 0) {
                throw self::taken($status);
            }
            if ($row['status'] !== 'invited') {
                $rules->endVendorCommission($platformId, (int) $row['id']);
            }

            return (int) $row['id'];
        } catch (\PDOException $e) {
            // Another platform has it, or this one took it a moment ago.
            throw InventoryDb::isUniqueViolation($e) ? self::taken($status) : $e;
        }
    }

    // ---- helpers ----

    /**
     * @param list<string|null> $from
     * @return array{vendor_id: int, application_id: int}
     */
    private function join(int $platformId, int $tenantId, ?int $profileId, bool $approved, string $answers, ?int $formSubmissionId, array $from): array
    {
        $now = $this->now();
        $id = self::place($this->db, $this->rules, $platformId, $tenantId, $approved ? 'approved' : 'applied', $now, $from);
        $application = $this->db->insert(
            'INSERT INTO platform_applications (platform_id, tenant_id, platform_vendor_id, applicant_profile_id, form_submission_id, answers, outcome, decided_at, created_at)
             VALUES (:platform_id, :tenant_id, :vendor, :profile, :submission, :answers, :outcome, :decided, :now)',
            [
                ':platform_id' => $platformId, ':tenant_id' => $tenantId, ':vendor' => $id, ':profile' => $profileId, ':submission' => $formSubmissionId,
                ':answers' => $answers, ':outcome' => $approved ? 'approved' : null, ':decided' => $approved ? $now : null, ':now' => $now,
            ]
        );

        return ['vendor_id' => $id, 'application_id' => $application];
    }

    /** The answers are to this platform's form, from this person, and not used before. */
    private function checkSubmission(int $ownerTenantId, mixed $formId, ?int $profileId, ?int $submissionId): void
    {
        $theirs = is_int($formId) && $profileId !== null && $submissionId !== null ? $this->db->one(
            'SELECT id FROM form_submissions WHERE tenant_id = :tenant_id AND id = :id AND form_id = :form AND submitted_by_profile_id = :profile',
            [':tenant_id' => $ownerTenantId, ':id' => $submissionId, ':form' => $formId, ':profile' => $profileId]
        ) : null;
        $used = $theirs === null ? null : $this->db->one(
            'SELECT a.id FROM platforms p JOIN platform_applications a ON a.platform_id = p.id WHERE p.owner_tenant_id = :owner AND a.form_submission_id = :id',
            [':owner' => $ownerTenantId, ':id' => $submissionId]
        );
        if ($theirs === null || $used !== null) {
            throw PlatformRejectedException::field('form_submission_id', 'Fill in this platform\'s form to apply', code: 'form_needed');
        }
    }

    private function end(int $tenantId, int $vendorId, string $was): bool
    {
        $now = $this->now();

        return $this->db->run(
            "UPDATE platform_vendors SET status = 'left', decided_at = :now, decided_by_profile_id = NULL, reason = NULL, updated_at = :now2
              WHERE tenant_id = :tenant_id AND id = :id AND status = :was",
            [':now' => $now, ':now2' => $now, ':tenant_id' => $tenantId, ':id' => $vendorId, ':was' => $was]
        )->rowCount() > 0;
    }

    /** @param mixed $was the workspace's status on this platform */
    private static function open(string $joinMode, mixed $was): void
    {
        if ($was === 'invited') {
            throw PlatformRejectedException::conflict('invited', 'This platform has invited your workspace. Accept the invitation instead.');
        }
        if ($joinMode === 'closed') {
            throw PlatformRejectedException::conflict('not_open', 'This platform adds its vendors by invitation.');
        }
    }

    private static function notTheInstallation(): PlatformRejectedException
    {
        return new PlatformRejectedException('The installation\'s own workspace can\'t be a vendor.', 409);
    }

    private static function taken(string $wanted): PlatformRejectedException
    {
        return PlatformRejectedException::conflict('already_vendor', $wanted === 'invited'
            ? 'This workspace is already on the platform, or has applied to it.'
            : 'This workspace is already on a platform, or has applied to one. It can be on one at a time.', $wanted === 'invited' ? ['here' => true] : []);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $plan = InventoryDb::int($row['plan_id']);
        $commission = $this->rules->commission((int) $row['platform_id'], (int) $row['id'], $plan);

        return [
            'id' => (int) $row['id'],
            'platform' => [
                'handle' => (string) $row['platform_handle'],
                'name' => LocalizedText::decode($row['platform_name']),
                'status' => (string) $row['platform_status'],
            ],
            'status' => (string) $row['status'],
            'plan' => $plan === null ? null : [
                'name' => LocalizedText::decode($row['plan_name']), 'price_minor' => (int) $row['price_minor'], 'currency' => (string) $row['currency'],
                'interval' => (string) $row['interval'], 'limits' => array_filter(PlatformInput::json($row['limits']), 'is_int'),
            ],
            'commission_bp' => $commission,
            // accept() compares it, so nobody accepts an offer that changed while they read it.
            'terms' => substr(hash('sha256', (string) json_encode([$plan, $row['price_minor'], $row['currency'], $row['interval'], $row['limits'], $commission])), 0, 16),
            'invited_at' => $row['status'] === 'invited' ? PlatformInput::iso($row['updated_at']) : null,
            'applied_at' => PlatformInput::iso($row['applied_at']),
            'decided_at' => PlatformInput::iso($row['decided_at']),
            'reason' => $row['reason'] === null ? null : (string) $row['reason'],
        ];
    }

    private function now(): string
    {
        return PlatformInput::stamp($this->clock);
    }
}
