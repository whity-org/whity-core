<?php

declare(strict_types=1);

namespace Tests\Security;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Notification\Push\StreamPushHttpClient;
use Whity\Core\Observability\SentryErrorTracker;

/**
 * Security regressions for Sentry SSRF/DSN validation, push HTTP IP pinning,
 * backup script hardening, and MyCourses plugin isolation (#2563, #2564, #2568, #2570).
 */
final class SsrfOpsAndPluginSecurityTest extends TestCase
{
    public function testSentryDsnValidatorRejectsNonHttpsAndPrivateHosts(): void
    {
        // Reject non-https schemes, loopback, RFC1918, metadata IPs, and malformed DSNs (#2563).
        self::assertFalse(SentryErrorTracker::isValidDsn('http://key@sentry.example.com/1'));
        self::assertFalse(SentryErrorTracker::isValidDsn('https://key@127.0.0.1/1'));
        self::assertFalse(SentryErrorTracker::isValidDsn('https://key@169.254.169.254/1'));
        self::assertFalse(SentryErrorTracker::isValidDsn('https://key@10.0.0.1/1'));
        self::assertFalse(SentryErrorTracker::isValidDsn('https://key@localhost/1'));
        self::assertFalse(SentryErrorTracker::isValidDsn('file:///etc/passwd'));
        self::assertFalse(SentryErrorTracker::isValidDsn('not-a-dsn'));
        self::assertFalse(SentryErrorTracker::isValidDsn('https://@sentry.example.com/1'));
    }

    public function testStreamPushHttpClientRefusesNonHttpsAndPrivateTargets(): void
    {
        $client = new StreamPushHttpClient(1);

        // Non-https, credentials in URL, loopback, and cloud metadata must all be refused (#2564).
        self::assertSame(0, $client->post('http://127.0.0.1/push', [], 'body'));
        self::assertSame(0, $client->post('https://127.0.0.1/push', [], 'body'));
        self::assertSame(0, $client->post('https://169.254.169.254/latest/meta-data/', [], 'body'));
        self::assertSame(0, $client->post('https://user:pass@1.1.1.1/push', [], 'body'));
    }

    public function testBackupScriptsAvoidPassphraseInArgvAndSetUmask(): void
    {
        $root = dirname(__DIR__, 2);
        $backupDb = file_get_contents($root . '/scripts/backup-db.sh');
        $backupCheck = file_get_contents($root . '/scripts/lib/backup-check.sh');
        self::assertIsString($backupDb);
        self::assertIsString($backupCheck);

        // Neither script may pass -pass "pass:..." in argv (#2568).
        self::assertStringNotContainsString('-pass "pass:', $backupDb);
        self::assertStringNotContainsString('-pass "pass:', $backupCheck);
        self::assertStringContainsString('-pass env:BACKUP_ENCRYPTION_KEY', $backupDb);
        self::assertStringContainsString('-pass env:BACKUP_ENCRYPTION_KEY', $backupCheck);
        self::assertStringContainsString('umask 077', $backupDb);
    }

    public function testMyCoursesEnrolmentsVerifiesTenantContactAndIncrementsAtomically(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'T1', 't1'), (2, 'T2', 't2')");
        $pdo->exec("INSERT INTO contacts (id, tenant_id, name, email, is_customer, is_supplier) VALUES (101, 1, 'T1 Alice', 'a@t1.test', true, false)");
        $pdo->exec("INSERT INTO contacts (id, tenant_id, name, email, is_customer, is_supplier) VALUES (202, 2, 'T2 Bob', 'b@t2.test', true, false)");
        $pdo->exec(
            'CREATE TABLE mycourses_enrolments (
                id INTEGER PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                contact_id INTEGER NOT NULL,
                course VARCHAR(200) NOT NULL,
                lessons INTEGER NOT NULL,
                lessons_done INTEGER NOT NULL DEFAULT 0
            )'
        );

        require_once dirname(__DIR__, 2) . '/plugins/MyCourses/Api/Enrolments.php';
        $enrolments = new \MyCourses\Api\Enrolments($pdo);

        // Tenant 1 owns contact 101, NOT contact 202 (#2570).
        self::assertTrue($enrolments->contactExists(1, 101));
        self::assertFalse($enrolments->contactExists(1, 202));
        self::assertFalse($enrolments->contactExists(1, 999999));

        // Atomic increment caps at lessons (#2570).
        $pdo->exec("INSERT INTO mycourses_enrolments (id, tenant_id, contact_id, course, lessons, lessons_done) VALUES (1, 1, 101, 'Intro', 2, 0)");
        foreach ([1, 2, 2] as $expected) {
            self::assertSame($expected, $enrolments->incrementDone(1, 1));
        }
    }
}
