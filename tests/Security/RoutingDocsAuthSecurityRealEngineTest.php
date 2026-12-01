<?php

declare(strict_types=1);

namespace Tests\Security;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\NotificationSummaryApiHandler;
use Whity\Auth\TenantConfinement;
use Whity\Auth\TokenValidator;
use Whity\Core\Convening\DecisionNumbers;
use Whity\Core\Document\Theme\DocumentThemeRepository;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Notification\Push\PushSubscriptionRepository;
use Whity\Core\Promotion\PromotionRepository;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\SequenceCounters;

/**
 * Security regressions for routing, chat, documents, promotions, notifications,
 * decision numbers, and auth/tenant deletion (#2516, #2517, #2533, #2535, #2536,
 * #2576, #2578, #2579, #2581, #2582, #2584).
 */
final class RoutingDocsAuthSecurityRealEngineTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
    }

    public function testDecisionNumbersRejectsHugeSequenceTailToPreventBigintExhaustion(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Board Co', 'board-co')");
        $numbers = new DecisionNumbers(new SequenceCounters($this->pdo));

        // 19-digit tail near PHP_INT_MAX must be ignored (#2536).
        self::assertNull(DecisionNumbers::sequenceOf('bod/2026/9223372036854775807', 'bod', 2026));
        self::assertNull(DecisionNumbers::sequenceOf('bod/2026/1000000000', 'bod', 2026));
        self::assertSame(42, DecisionNumbers::sequenceOf('bod/2026/42', 'bod', 2026));

        $numbers->reserveIfAllocatable(1, 'bod', 2026, 'bod/2026/9223372036854775807');
        // Next automatic allocation must still be 1 (not overflowed).
        self::assertSame('bod/2026/1', $numbers->allocate(1, 'bod', 2026));
    }

    public function testPromotionInsertRollsBackOnInvalidPlanId(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
        $repo = new PromotionRepository($this->pdo);

        $threw = false;
        try {
            $repo->createPercentOff(
                name: 'Broken Promo',
                percentOff: 20,
                code: 'BROKEN2026',
                startsAt: null,
                endsAt: null,
                maxRedemptions: 10,
                maxPerTenant: 1,
                planIds: [999999],
            );
        } catch (\Throwable $e) {
            self::assertInstanceOf(\PDOException::class, $e);
            $threw = true;
        }
        self::assertTrue($threw);

        // Must NOT leave a live blanket promotion behind (#2582).
        $stmt = $this->pdo->query("SELECT COUNT(*) FROM promotions WHERE code = 'BROKEN2026'");
        self::assertNotFalse($stmt);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testPromotionRedeemIfEligibleEnforcesGlobalAndPerTenantCaps(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'T1', 't1'), (2, 'T2', 't2')");
        $repo = new PromotionRepository($this->pdo);
        $promoId = $repo->createPercentOff(
            name: 'Early Bird',
            percentOff: 15,
            code: 'EARLY1',
            startsAt: null,
            endsAt: null,
            maxRedemptions: 2,
            maxPerTenant: 1,
            planIds: [],
        );

        // Tenant 1 first redemption succeeds.
        self::assertNotNull($repo->redeemIfEligible($promoId, 1, 1500, 'USD'));
        // Tenant 1 second redemption hits max_redemptions_per_tenant=1 (#2578).
        self::assertNull($repo->redeemIfEligible($promoId, 1, 1500, 'USD'));
        // Tenant 2 first redemption succeeds (global count = 2).
        self::assertNotNull($repo->redeemIfEligible($promoId, 2, 1500, 'USD'));
        // Any further redemption hits global max_redemptions=2.
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (3, 'T3', 't3')");
        self::assertNull($repo->redeemIfEligible($promoId, 3, 1500, 'USD'));
    }

    public function testNotificationSummaryEnforcesTenantConfinement(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'T1', 't1'), (2, 'T2', 't2')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'member', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'User', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 1, 901, 'active', 'member', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 2, 901, 'active', 'member', CURRENT_TIMESTAMP)");

        $validator = $this->createStub(TokenValidator::class);
        $validator->method('validateAccessToken')->willReturn([
            'profile_id' => 11,
            'active_tenant_id' => 1,
            TenantConfinement::CLAIM => 1,
        ]);

        $handler = new NotificationSummaryApiHandler(
            $validator,
            $this->pdo,
            new NotificationPreferenceRepository($this->pdo),
            new PushSubscriptionRepository($this->pdo),
        );

        $res = $handler->summary(new Request('GET', '/api/me/notification-summary'));
        self::assertSame(200, $res->getStatusCode());
        $body = json_decode($res->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $tenantIds = array_column($body['data'], 'tenant_id');
        // Confined session for tenant 1 must ONLY see tenant 1, never tenant 2 (#2579).
        self::assertSame([1], $tenantIds);
    }

    public function testDocumentThemeUsageFiltersPersonalAndPermissionRestrictedDrafts(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'T1', 't1')");
        foreach ([11 => 'Alice', 12 => 'Bob'] as $id => $name) {
            $this->pdo->exec(
                "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            );
        }
        $themeJson = json_encode(['ref' => 'whity.standard'], JSON_THROW_ON_ERROR);
        $stmt = $this->pdo->prepare(
            "INSERT INTO document_sources (tenant_id, kind, title, lang, scope, created_by, required_permission, theme, blocks)
             VALUES (1, 'document', :title, 'en', :scope, :creator, :perm, :theme, '[]')"
        );
        // Alice's personal draft.
        $stmt->execute([':title' => 'Alice Personal', ':scope' => 'personal', ':creator' => 11, ':perm' => null, ':theme' => $themeJson]);
        // Tenant draft gated by a special permission.
        $stmt->execute([':title' => 'HR Confidential', ':scope' => 'tenant', ':creator' => 11, ':perm' => 'hr:salaries', ':theme' => $themeJson]);
        // Public tenant draft.
        $stmt->execute([':title' => 'General Memo', ':scope' => 'tenant', ':creator' => 11, ':perm' => null, ':theme' => $themeJson]);

        $repo = new DocumentThemeRepository($this->pdo);

        // Bob (12) must only see General Memo, not Alice's personal draft or HR Confidential (#2581).
        $bobUsage = $repo->usage(1, 'whity.standard', 12);
        self::assertSame(['General Memo'], array_column($bobUsage['drafts'], 'title'));

        // Alice (11, creator) sees all three.
        $aliceUsage = $repo->usage(1, 'whity.standard', 11);
        self::assertCount(3, $aliceUsage['drafts']);

        // Unfiltered (null, used by delete guard) sees all three.
        $allUsage = $repo->usage(1, 'whity.standard', null);
        self::assertCount(3, $allUsage['drafts']);
    }
}
