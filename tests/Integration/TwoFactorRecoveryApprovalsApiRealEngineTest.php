<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Tests\Unit\Core\Mail\CapturingMailer;
use Whity\Api\TwoFactorRecoveryApprovalsApiHandler;
use Whity\Auth\BackupCodesService;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\PasswordResetMailer;
use Whity\Core\Identity\PasswordResetService;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Identity\TwoFactorRecoveryService;
use Whity\Core\Mail\AccountSecurityMailer;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Document\Signing\SigningChallengeRepository;
use Whity\Core\Request;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Security\IdentityCheck;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * Real-engine integration tests for the tenant-scoped 2FA-recovery approval
 * queue (WC-password-reset-2fa-recovery).
 *
 * Drives the REAL {@see TwoFactorRecoveryApprovalsApiHandler} + a REAL
 * {@see RoleChecker} against the full migration-built schema (migrations
 * 077/079 create the table and grant `two_factor_recovery:approve` to the
 * seeded `admin` role). Proves:
 *  1. TENANT SCOPING — mirrors PasswordResetApprovalsApiRealEngineTest.
 *  2. PERMISSION GATING.
 *  3. Approve clears EXACTLY the target's 2FA fields (never the caller's) and
 *     issues a fresh, usable password-reset token; reject leaves the target
 *     completely untouched.
 *  4. The secondary admin-direct force-reset fallback (no prior request).
 */
final class TwoFactorRecoveryApprovalsApiRealEngineTest extends TestCase
{
    private const TENANT_A = 1;
    private const TENANT_B = 2;

    private const ADMIN_A = 10;
    private const ADMIN_B = 11;
    private const NOPERM_A = 12;
    private const ADMIN_A2 = 13;
    private const CODE = '123456';

    private PDO $pdo;
    private TwoFactorRecoveryService $service;
    private PasswordResetService $passwordResets;
    private CapturingMailer $mail;
    private TwoFactorRecoveryApprovalsApiHandler $handler;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = $this->makeSchema();
        $this->passwordResets = new PasswordResetService($this->pdo);
        $dbWrapper = new class ($this->pdo) {
            public function __construct(private readonly PDO $pdo) {}

            /**
             * @param array<int|string, mixed> $params
             */
            public function query(string $sql, array $params = []): PDOStatement
            {
                $stmt = $this->pdo->prepare($sql);
                if ($stmt === false) {
                    throw new \RuntimeException('prepare failed');
                }
                $stmt->execute($params);

                return $stmt;
            }
        };
        $this->service = new TwoFactorRecoveryService($this->pdo, $this->passwordResets, new BackupCodesService($dbWrapper));
        $this->mail = new CapturingMailer();
        $this->handler = $this->makeHandler();
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
    }

    // ==================== list ====================

    public function testListPendingIsScopedToTheCallersOwnTenant(): void
    {
        $inA = $this->seedProfileWithTwoFactor('inA@acme.test', self::TENANT_A);
        $inB = $this->seedProfileWithTwoFactor('inB@acme.test', self::TENANT_B);
        $this->confirmRequestFor($inA);
        $this->confirmRequestFor($inB);

        TenantContext::setTenantId(self::TENANT_A);
        $res = $this->handler->listPending($this->req(self::ADMIN_A, self::TENANT_A));
        $items = $this->decode($res)['data'];
        self::assertCount(1, $items);
        self::assertSame('inA@acme.test', $items[0]['email']);
    }

    public function testListPendingRejectsCallerWithoutThePermission(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $res = $this->handler->listPending($this->req(self::NOPERM_A, self::TENANT_A));
        self::assertSame(403, $res->getStatusCode());
    }

    // ==================== approve ====================

    public function testApproveClearsExactlyTheTargetsTwoFactorAndIssuesAUsableResetToken(): void
    {
        $target = $this->seedProfileWithTwoFactor('target@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);

        TenantContext::setTenantId(self::TENANT_A);
        $res = $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        self::assertSame('waiting_for_second_admin', $this->decode($res)['data']['status']);
        $still = $this->fetchOneRow("SELECT two_factor_enabled FROM profiles WHERE id = {$target}");
        self::assertContains((string) $still['two_factor_enabled'], ['1', 't', 'true'], 'one admin changes nothing');
        self::assertSame(0, $this->auditCount('auth.2fa_recovery.two_factor_cleared'));

        $res = $this->handler->approve($this->req(self::ADMIN_A2, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        self::assertSame('approved', $this->decode($res)['data']['status']);

        $row = $this->fetchOneRow(
            "SELECT two_factor_enabled, two_factor_secret, two_factor_backup_codes_version FROM profiles WHERE id = {$target}"
        );
        self::assertContains((string) $row['two_factor_enabled'], ['0', 'f', 'false', '']);
        self::assertNull($row['two_factor_secret']);
        self::assertSame('0', (string) $row['two_factor_backup_codes_version']);

        // Distinct audit trail: approved, 2FA cleared, reset link sent.
        self::assertSame(1, $this->auditCount('auth.2fa_recovery.approved'));
        self::assertSame(1, $this->auditCount('auth.2fa_recovery.two_factor_cleared'));
        self::assertSame(1, $this->auditCount('auth.2fa_recovery.reset_link_sent'));

        // A fresh, USABLE password-reset token now exists for the target.
        self::assertSame(1, (int) $this->col(
            "SELECT COUNT(*) FROM password_resets WHERE profile_id = {$target} AND status = 'pending'"
        ));
    }

    public function testApproveNeverTouchesTheAdminCallersOwnTwoFactor(): void
    {
        // The admin caller ALSO has 2FA enabled on their own profile — approving
        // someone else's recovery request must never touch the caller's own 2FA.
        $target = $this->seedProfileWithTwoFactor('victim@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);
        $this->enableTwoFactorOn(self::ADMIN_A);

        TenantContext::setTenantId(self::TENANT_A);
        $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        $this->handler->approve($this->req(self::ADMIN_A2, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);

        $adminRow = $this->fetchOneRow(
            "SELECT two_factor_enabled, two_factor_secret FROM profiles WHERE id = " . self::ADMIN_A
        );
        self::assertContains((string) $adminRow['two_factor_enabled'], ['1', 't', 'true']);
        self::assertSame('admin-own-secret', (string) $adminRow['two_factor_secret']);
    }

    public function testApproveRejectsAnotherTenantsAdmin(): void
    {
        $target = $this->seedProfileWithTwoFactor('protected2fa@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);

        TenantContext::setTenantId(self::TENANT_B);
        $res = $this->handler->approve($this->req(self::ADMIN_B, self::TENANT_B, ['code' => self::CODE]), ['id' => (string) $requestId]);
        self::assertSame(404, $res->getStatusCode());

        $row = $this->fetchOneRow("SELECT two_factor_enabled FROM profiles WHERE id = {$target}");
        self::assertContains((string) $row['two_factor_enabled'], ['1', 't', 'true']);
    }

    // ==================== reject ====================

    public function testRejectLeavesTheTargetCompletelyUntouched(): void
    {
        $target = $this->seedProfileWithTwoFactor('reject2fa@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);

        TenantContext::setTenantId(self::TENANT_A);
        $res = $this->handler->reject($this->req(self::ADMIN_A, self::TENANT_A), ['id' => (string) $requestId]);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());

        $row = $this->fetchOneRow(
            "SELECT two_factor_enabled, two_factor_secret FROM profiles WHERE id = {$target}"
        );
        self::assertContains((string) $row['two_factor_enabled'], ['1', 't', 'true']);
        self::assertSame('encrypted-secret-blob', (string) $row['two_factor_secret']);
        self::assertSame('rejected', (string) $this->col(
            "SELECT status FROM two_factor_recovery_requests WHERE id = {$requestId}"
        ));
    }

    // ==================== secondary fallback: force-reset ====================

    public function testForceResetIsTheFirstApprovalAndASecondAdminClearsIt(): void
    {
        $target = $this->seedProfileWithTwoFactor('forced@acme.test', self::TENANT_A);

        TenantContext::setTenantId(self::TENANT_A);
        $res = $this->handler->forceReset($this->req(self::ADMIN_A, self::TENANT_A, ['profile_id' => $target, 'code' => self::CODE, 'reason' => 'Lost his phone']));
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        $data = $this->decode($res)['data'];
        self::assertSame('waiting_for_second_admin', $data['status']);
        self::assertSame(1, $this->auditCount('auth.2fa_recovery.forced'));

        $row = $this->fetchOneRow("SELECT two_factor_enabled FROM profiles WHERE id = {$target}");
        self::assertContains((string) $row['two_factor_enabled'], ['1', 't', 'true'], 'starting a reset clears nothing');

        $listed = $this->decode($this->handler->listPending($this->req(self::ADMIN_A2, self::TENANT_A)))['data'];
        self::assertSame('admin-a', $listed[0]['first_approval']['display_name']);
        self::assertSame('Lost his phone', $listed[0]['reason']);

        self::assertSame(409, $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $data['id']])->getStatusCode(), 'the admin who started it cannot finish it');
        $res = $this->handler->approve($this->req(self::ADMIN_A2, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $data['id']]);
        self::assertSame('approved', $this->decode($res)['data']['status'], $res->getBody());

        $row = $this->fetchOneRow("SELECT two_factor_enabled FROM profiles WHERE id = {$target}");
        self::assertContains((string) $row['two_factor_enabled'], ['0', 'f', 'false', '']);
    }

    // ==================== two admins (AG.1) ====================

    public function testOneAdminCannotGiveBothApprovals(): void
    {
        $target = $this->seedProfileWithTwoFactor('once@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);

        TenantContext::setTenantId(self::TENANT_A);
        $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        $again = $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);

        self::assertSame(409, $again->getStatusCode(), $again->getBody());
        $row = $this->fetchOneRow("SELECT two_factor_enabled FROM profiles WHERE id = {$target}");
        self::assertContains((string) $row['two_factor_enabled'], ['1', 't', 'true']);
        self::assertSame('pending', (string) $this->col("SELECT status FROM two_factor_recovery_requests WHERE id = {$requestId}"));
    }

    public function testTheRequesterCannotApproveTheirOwnReset(): void
    {
        $this->enableTwoFactorOn(self::ADMIN_A2);
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (" . self::ADMIN_A2 . ", 'a2@acme.test', true, true, datetime('now'))");
        $requestId = $this->confirmRequestFor(self::ADMIN_A2);

        TenantContext::setTenantId(self::TENANT_A);
        $own = $this->handler->approve($this->req(self::ADMIN_A2, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        self::assertSame(403, $own->getStatusCode(), 'not as the first approval');

        $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        $own = $this->handler->approve($this->req(self::ADMIN_A2, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        self::assertSame(403, $own->getStatusCode(), 'nor as the second');

        $own = $this->handler->forceReset($this->req(self::ADMIN_A2, self::TENANT_A, ['profile_id' => self::ADMIN_A2, 'code' => self::CODE]));
        self::assertSame(403, $own->getStatusCode(), 'nor by starting one');

        $row = $this->fetchOneRow('SELECT two_factor_enabled FROM profiles WHERE id = ' . self::ADMIN_A2);
        self::assertContains((string) $row['two_factor_enabled'], ['1', 't', 'true']);
    }

    public function testEveryApprovalNeedsTheAdminToConfirmItsThem(): void
    {
        $target = $this->seedProfileWithTwoFactor('unverified@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);

        TenantContext::setTenantId(self::TENANT_A);
        foreach ([[], ['code' => '000000']] as $body) {
            $res = $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, $body), ['id' => (string) $requestId]);
            self::assertSame(403, $res->getStatusCode());
            self::assertStringContainsString('identity_check_failed', $res->getBody());
        }
        self::assertNull($this->col("SELECT first_approver_profile_id FROM two_factor_recovery_requests WHERE id = {$requestId}"));
        self::assertSame(403, $this->handler->forceReset($this->req(self::ADMIN_A, self::TENANT_A, ['profile_id' => $target]))->getStatusCode());
    }

    public function testChecksAreRecordedWithWhoMadeThem(): void
    {
        $target = $this->seedProfileWithTwoFactor('checked@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);

        TenantContext::setTenantId(self::TENANT_A);
        $res = $this->handler->addCheck($this->req(self::ADMIN_A, self::TENANT_A, ['text' => 'Called him on the number on file']), ['id' => (string) $requestId]);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());

        $listed = $this->decode($this->handler->listPending($this->req(self::ADMIN_A, self::TENANT_A)))['data'][0];
        self::assertSame('Called him on the number on file', $listed['checks'][0]['text']);
        self::assertSame('admin-a', $listed['checks'][0]['by_name']);
        self::assertNull($listed['first_approval']);
    }

    public function testForceResetRejectsTargetInAnotherTenant(): void
    {
        $target = $this->seedProfileWithTwoFactor('crossforce@acme.test', self::TENANT_A);

        TenantContext::setTenantId(self::TENANT_B);
        $res = $this->handler->forceReset($this->req(self::ADMIN_B, self::TENANT_B, ['profile_id' => $target, 'code' => self::CODE]));
        self::assertSame(404, $res->getStatusCode());

        $row = $this->fetchOneRow("SELECT two_factor_enabled FROM profiles WHERE id = {$target}");
        self::assertContains((string) $row['two_factor_enabled'], ['1', 't', 'true']);
    }

    // ==================== one workspace, still standing (AG.1) ====================

    public function testAFirstApprovalFromAnotherWorkspaceDoesNotCount(): void
    {
        // Since #2226 the only other workspace that can act for A's staff is the
        // platform one. B's admin is a platform admin and an admin in A too, so
        // only the workspace the approval was given in tells them apart.
        $target = $this->seedProfileWithTwoFactor('both@acme.test', self::TENANT_A);
        $this->pdo->exec('INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (' . self::ADMIN_B . ', ' . self::TENANT_A . ", 1, 'active', datetime('now'))");
        $this->pdo->exec('INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (' . self::ADMIN_B . ", 0, 1, 'active', datetime('now'))");

        TenantContext::setTenantId(0);
        $started = $this->decode($this->handler->forceReset($this->req(self::ADMIN_B, 0, ['profile_id' => $target, 'code' => self::CODE])))['data'];

        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT_A);
        $listed = $this->decode($this->handler->listPending($this->req(self::ADMIN_A, self::TENANT_A)))['data'][0];
        self::assertNull($listed['first_approval'], "workspace B's approval is not shown in A");

        $res = $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $started['id']]);
        self::assertSame('waiting_for_second_admin', $this->decode($res)['data']['status'], 'it becomes the first approval in A');
        $this->assertTwoFactorOn($target);

        $res = $this->handler->approve($this->req(self::ADMIN_A2, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $started['id']]);
        self::assertSame('approved', $this->decode($res)['data']['status']);
    }

    public function testAFirstApprovalFromSomeoneNoLongerAnAdminDoesNotCount(): void
    {
        $target = $this->seedProfileWithTwoFactor('demoted@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);

        TenantContext::setTenantId(self::TENANT_A);
        $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        $this->pdo->exec('UPDATE memberships SET role_id = 101 WHERE profile_id = ' . self::ADMIN_A . ' AND tenant_id = ' . self::TENANT_A);
        RoleChecker::clearCache();

        $res = $this->handler->approve($this->req(self::ADMIN_A2, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);

        self::assertSame('waiting_for_second_admin', $this->decode($res)['data']['status'], $res->getBody());
        $this->assertTwoFactorOn($target);
    }

    public function testAnExpiredRequestCannotBeApprovedOrSeen(): void
    {
        $target = $this->seedProfileWithTwoFactor('late@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);

        TenantContext::setTenantId(self::TENANT_A);
        $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        $this->pdo->exec("UPDATE two_factor_recovery_requests SET expires_at = '2000-01-01 00:00:00' WHERE id = {$requestId}");

        $res = $this->handler->approve($this->req(self::ADMIN_A2, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        self::assertSame(404, $res->getStatusCode());
        $this->assertTwoFactorOn($target);
        self::assertSame([], $this->decode($this->handler->listPending($this->req(self::ADMIN_A, self::TENANT_A)))['data']);
    }

    public function testAConfirmedRequestStaysApprovableForAWeek(): void
    {
        $target = $this->seedProfileWithTwoFactor('week@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);

        $until = strtotime((string) $this->col("SELECT expires_at FROM two_factor_recovery_requests WHERE id = {$requestId}") . ' UTC');
        self::assertGreaterThan(time() + 6 * 86400, $until);
    }

    public function testChecksMadeInAnotherWorkspaceAreNotShown(): void
    {
        $target = $this->seedProfileWithTwoFactor('checks@acme.test', self::TENANT_A);
        $this->pdo->exec('INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (' . self::ADMIN_B . ", 0, 1, 'active', datetime('now'))");
        $requestId = $this->confirmRequestFor($target);

        TenantContext::setTenantId(0);
        $this->handler->addCheck($this->req(self::ADMIN_B, 0, ['text' => 'Called the number on file']), ['id' => (string) $requestId]);

        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT_A);
        self::assertSame([], $this->decode($this->handler->listPending($this->req(self::ADMIN_A, self::TENANT_A)))['data'][0]['checks']);
    }

    /**
     * #2226: two-step sign-in is the person's everywhere. Two admins of one
     * workspace can't clear it for somebody who also belongs to another
     * workspace (here the platform one) or who is only their customer. Only the
     * platform workspace's break-glass can.
     */
    public function testAWorkspaceCannotClearTwoStepForSomeoneItDoesNotAloneAnswerFor(): void
    {
        $platformAdmin = $this->seedProfileWithTwoFactor('super@acme.test', self::TENANT_A);
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ({$platformAdmin}, 0, 1, 'active', datetime('now'))");
        $customer = $this->seedProfileWithTwoFactor('customer@acme.test', self::TENANT_A);
        $this->pdo->exec("UPDATE memberships SET kind = 'customer' WHERE profile_id = {$customer}");

        foreach ([$platformAdmin, $customer] as $target) {
            TenantContext::reset();
            TenantContext::setTenantId(self::TENANT_A);
            $res = $this->handler->forceReset($this->req(self::ADMIN_A, self::TENANT_A, ['profile_id' => $target, 'code' => self::CODE]));
            self::assertSame(404, $res->getStatusCode(), $res->getBody());

            $requestId = $this->confirmRequestFor($target);
            $listed = $this->decode($this->handler->listPending($this->req(self::ADMIN_A, self::TENANT_A)))['data'];
            self::assertNotContains($requestId, array_column($listed, 'id'));
            $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
            $res = $this->handler->approve($this->req(self::ADMIN_A2, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
            self::assertSame(404, $res->getStatusCode());
            $this->assertTwoFactorOn($target);
        }

        // The platform workspace can still help them.
        $this->pdo->exec('INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (' . self::ADMIN_B . ", 0, 1, 'active', datetime('now'))");
        $this->pdo->exec('INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (' . self::ADMIN_A2 . ", 0, 1, 'active', datetime('now'))");
        TenantContext::reset();
        TenantContext::setTenantId(0);
        $started = $this->decode($this->handler->forceReset($this->req(self::ADMIN_B, 0, ['profile_id' => $customer, 'code' => self::CODE])))['data'];
        $res = $this->handler->approve($this->req(self::ADMIN_A2, 0, ['code' => self::CODE]), ['id' => (string) $started['id']]);
        self::assertSame('approved', $this->decode($res)['data']['status'], $res->getBody());
    }

    // ==================== WHIT-1781: only for somebody with no more access ====================

    public function testAnAdminWithLessAccessCannotStartOrApproveAReset(): void
    {
        $target = $this->seedProfileWithTwoFactor('records@acme.test', self::TENANT_A);
        $this->giveVisitNotes($target);
        $requestId = $this->confirmRequestFor($target);
        TenantContext::setTenantId(self::TENANT_A);
        $body = ['code' => self::CODE];

        foreach ([
            $this->handler->identityCheck($this->req(self::ADMIN_A, self::TENANT_A, ['request_id' => $requestId])),
            $this->handler->identityCheck($this->req(self::ADMIN_A, self::TENANT_A, ['profile_id' => $target])),
            $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, $body), ['id' => (string) $requestId]),
            $this->handler->forceReset($this->req(self::ADMIN_A, self::TENANT_A, $body + ['profile_id' => $target])),
        ] as $res) {
            self::assertSame(403, $res->getStatusCode(), $res->getBody());
            self::assertSame('person_has_more_access', $this->decode($res)['details']['reason'] ?? null);
            self::assertStringContainsString('people who run this Whity site', $res->getBody());
        }
        self::assertSame(1, (int) $this->col("SELECT COUNT(*) FROM two_factor_recovery_requests WHERE profile_id = {$target} AND first_approver_profile_id IS NULL"));
        $this->assertTwoFactorOn($target);

        // Saying no stays open to every admin.
        self::assertSame(200, $this->handler->reject($this->req(self::ADMIN_A, self::TENANT_A), ['id' => (string) $requestId])->getStatusCode());
    }

    public function testBothAdminsNeedTheAccessAndAFirstApprovalWithoutItDoesNotCount(): void
    {
        $target = $this->seedProfileWithTwoFactor('later@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);
        TenantContext::setTenantId(self::TENANT_A);
        $approve = fn (int $admin) => $this->handler->approve($this->req($admin, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);

        self::assertSame(200, $approve(self::ADMIN_A)->getStatusCode());
        // The person gets more access after the first approval; only the second admin has it too.
        $this->giveVisitNotes($target);
        $this->giveVisitNotes(self::ADMIN_A2);

        $res = $approve(self::ADMIN_A2);
        self::assertSame('waiting_for_second_admin', $this->decode($res)['data']['status'], 'the first approval no longer counts');
        $this->assertTwoFactorOn($target);
        self::assertSame(403, $approve(self::ADMIN_A)->getStatusCode());

        $this->giveVisitNotes(self::ADMIN_A);
        self::assertSame('approved', $this->decode($approve(self::ADMIN_A))['data']['status']);
    }

    public function testOwningTheWorkspaceIsAccessTooAndDoesNotReplaceIt(): void
    {
        $owner = $this->seedProfileWithTwoFactor('owner@acme.test', self::TENANT_A);
        $this->own($owner);
        $ownerRequest = $this->confirmRequestFor($owner);
        $reader = $this->seedProfileWithTwoFactor('reader@acme.test', self::TENANT_A);
        $this->giveVisitNotes($reader);
        $readerRequest = $this->confirmRequestFor($reader);
        TenantContext::setTenantId(self::TENANT_A);
        $body = ['code' => self::CODE];

        self::assertSame(403, $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, $body), ['id' => (string) $ownerRequest])->getStatusCode());
        $this->own(self::ADMIN_A);
        self::assertSame(200, $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, $body), ['id' => (string) $ownerRequest])->getStatusCode());
        self::assertSame(403, $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, $body), ['id' => (string) $readerRequest])->getStatusCode());
    }

    public function testThePlatformWorkspaceCanAlwaysHelpAWorkspaceWithOneAdministrator(): void
    {
        // The only administrator of a small workspace: they own it and read visit records.
        $this->pdo->exec('UPDATE memberships SET role_id = 101 WHERE tenant_id = ' . self::TENANT_A . ' AND profile_id IN (' . self::ADMIN_A . ', ' . self::ADMIN_A2 . ')');
        $only = $this->seedProfileWithTwoFactor('only@acme.test', self::TENANT_A);
        $this->pdo->exec('UPDATE memberships SET role_id = 1 WHERE profile_id = ' . $only);
        $this->own($only);
        $this->giveVisitNotes($only);
        $requestId = $this->confirmRequestFor($only);
        $this->pdo->exec('INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ('
            . self::ADMIN_B . ", 0, 1, 'active', datetime('now')), (" . self::ADMIN_A2 . ", 0, 1, 'active', datetime('now'))");
        RoleChecker::clearCache();
        TenantContext::setTenantId(0);

        $first = $this->handler->approve($this->req(self::ADMIN_B, 0, ['code' => self::CODE]), ['id' => (string) $requestId]);
        self::assertSame(200, $first->getStatusCode(), $first->getBody());
        $second = $this->handler->approve($this->req(self::ADMIN_A2, 0, ['code' => self::CODE]), ['id' => (string) $requestId]);
        self::assertSame('approved', $this->decode($second)['data']['status']);
    }

    public function testThePersonIsToldWhenTheirTwoStepIsReset(): void
    {
        $target = $this->seedProfileWithTwoFactor('told@acme.test', self::TENANT_A);
        $requestId = $this->confirmRequestFor($target);
        TenantContext::setTenantId(self::TENANT_A);

        $this->handler->approve($this->req(self::ADMIN_A, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);
        self::assertSame([], $this->mailed(), 'nothing happened to the account yet');
        $this->handler->approve($this->req(self::ADMIN_A2, self::TENANT_A, ['code' => self::CODE]), ['id' => (string) $requestId]);

        self::assertSame(['told@acme.test: Your two-step sign-in was reset'], $this->mailed());
    }

    /** @return list<string> who was written to, and the subject */
    private function mailed(): array
    {
        return array_map(static fn (array $m): string => $m[0] . ': ' . $m[1], $this->mail->sent);
    }

    private function giveVisitNotes(int $profileId): void
    {
        $this->pdo->exec("INSERT INTO permissions (name) SELECT 'calendar:visit_notes' WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = 'calendar:visit_notes')");
        $this->pdo->exec("INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES (102, 'records', '', " . self::TENANT_A . ", datetime('now'))");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT 102, p.id FROM permissions p WHERE p.name = 'calendar:visit_notes'
                          AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = 102 AND rp.permission_id = p.id)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, is_primary, created_at) VALUES ({$profileId}, " . self::TENANT_A . ", 102, 'active', false, datetime('now'))");
        RoleChecker::clearCache();
    }

    private function own(int $profileId): void
    {
        (new \Whity\Core\Tenant\WorkspaceOwners($this->pdo))->add(self::TENANT_A, $profileId, null);
    }

    private function assertTwoFactorOn(int $profileId): void
    {
        $row = $this->fetchOneRow("SELECT two_factor_enabled FROM profiles WHERE id = {$profileId}");
        self::assertContains((string) $row['two_factor_enabled'], ['1', 't', 'true']);
    }

    // ==================== helpers ====================

    private function confirmRequestFor(int $profileId): int
    {
        $token = $this->service->issue($profileId);
        $result = $this->service->confirm($token);
        self::assertNotNull($result);

        return $result['request_id'];
    }

    private function enableTwoFactorOn(int $profileId): void
    {
        $this->pdo->exec(
            "UPDATE profiles SET two_factor_enabled = 1, two_factor_secret = 'admin-own-secret',
                two_factor_backup_codes_version = 1 WHERE id = {$profileId}"
        );
    }

    private function auditCount(string $action): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM audit_log WHERE action = :a');
        $stmt->execute([':a' => $action]);

        return (int) $stmt->fetchColumn();
    }

    private function col(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            self::fail("query failed: {$sql}");
        }

        return $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchOneRow(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            self::fail("query failed: {$sql}");
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    private function seedProfileWithTwoFactor(string $email, int $tenantId): int
    {
        $this->pdo->exec(
            "INSERT INTO profiles
                (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES ('2fa user', 'x', true, 'encrypted-secret-blob', 1, 0, datetime('now'), datetime('now'))"
        );
        $profileId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
             VALUES ({$profileId}, '{$email}', true, true, datetime('now'))"
        );
        $this->pdo->exec(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at)
             VALUES ({$profileId}, {$tenantId}, 1, 'active', datetime('now'))"
        );

        return $profileId;
    }

    private function makeHandler(): TwoFactorRecoveryApprovalsApiHandler
    {
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $roleChecker = new RoleChecker($this->databaseFor($this->pdo), $registry);

        $settings = new SettingsService(
            new GlobalSettingsRepository($this->pdo),
            new TenantSettingsRepository($this->pdo)
        );
        $settings->setGlobal(SettingsRegistry::MAIL_EVENT_PASSWORD_RESET, 'true');

        $noopMailer = new class implements Mailer {
            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void {}
        };
        $resetMailer = new PasswordResetMailer(new \Whity\Core\Mail\BrandedEmailSender($noopMailer, new EmailLayout(), $settings), 'https://app.test/reset-password');

        return new TwoFactorRecoveryApprovalsApiHandler(
            $this->service,
            $roleChecker,
            new AuditLogger($this->pdo, new NullLogger()),
            new \Whity\Core\Identity\RecoveryAccessRule(new \Whity\Core\RBAC\RoleGrantGuard($roleChecker), new \Whity\Core\Tenant\WorkspaceOwners($this->pdo)),
            $resetMailer,
            // The admin's own check is IdentityCheck's to prove (IdentityCheckTest); here a fixed code stands in.
            // Only a code for a two-step reset counts here (GatedApproval binds the kind).
            new GatedApproval(new class ($this->pdo) extends IdentityCheck {
                public function __construct(PDO $pdo)
                {
                    parent::__construct($pdo, new SigningChallengeRepository($pdo));
                }

                public function verify(int $tenantId, int $profileId, string $purpose, ?string $code): ?string
                {
                    return $code === '123456' && str_starts_with($purpose, GatedApproval::TWO_FACTOR_RECOVERY . ':') ? self::TOTP : null;
                }
            }),
            new AccountSecurityMailer(
                new \Whity\Core\Mail\BrandedEmailSender($this->mail, new EmailLayout(), $settings),
                new ProfileEmailRepository($this->pdo),
                $this->pdo,
                'https://app.test/settings',
            ),
        );
    }

    private function databaseFor(PDO $pdo): Database
    {
        $db = Database::withFactory(static fn (): PDO => $pdo, 86400, 86400);
        $db->forceConnect();

        return $db;
    }

    /** @param array<string, mixed> $body */
    private function req(int $userId, int $tenantId, array $body = []): Request
    {
        $request = new Request('POST', '/api/2fa-recovery/pending', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $userId, 'active_tenant_id' => $tenantId];

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(\Whity\Sdk\Http\Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function makeSchema(): PDO
    {
        $pdo = SchemaFromMigrations::make(true);

        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (" . self::TENANT_A . ", 'tenant-a', 'tenant-a')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (" . self::TENANT_B . ", 'tenant-b', 'tenant-b')");

        $pdo->exec("INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES (1, 'admin', '', NULL, datetime('now'))");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (101, 'no-perm', '', 0, datetime('now'))");

        $pdo->exec("
            INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
                (" . self::ADMIN_A . ", 'admin-a', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (" . self::ADMIN_B . ", 'admin-b', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (" . self::NOPERM_A . ", 'noperm-a', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (" . self::ADMIN_A2 . ", 'admin-a2', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ");

        $pdo->exec("
            INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES
                (" . self::ADMIN_A . ", " . self::TENANT_A . ", 1,   'active', datetime('now')),
                (" . self::ADMIN_B . ", " . self::TENANT_B . ", 1,   'active', datetime('now')),
                (" . self::NOPERM_A . ", " . self::TENANT_A . ", 101, 'active', datetime('now')),
                (" . self::ADMIN_A2 . ", " . self::TENANT_A . ", 1,   'active', datetime('now'))
        ");

        return $pdo;
    }
}
