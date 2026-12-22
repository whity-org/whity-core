<?php

declare(strict_types=1);

namespace Tests\Core\Setup;

use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Cli\Commands\DoctorCommand;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\Setup\ErrorCollectionCheck;
use Whity\Core\Setup\SetupChecks;
use Whity\Core\Setup\VisitorAddressCheck;

/** WHIT-1760: an operator is told when everybody is recorded under one private address. */
final class SetupChecksTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, action TEXT, actor_user_id INTEGER, ip_address TEXT, created_at TEXT)');
        $this->pdo->exec('CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
        $this->pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('error_tracking.enabled', 'true')");
    }

    private function signIn(int $person, ?string $ip, string $when = '-1 hour'): void
    {
        $this->pdo->prepare('INSERT INTO audit_log (action, actor_user_id, ip_address, created_at) VALUES (?, ?, ?, ?)')
            ->execute(['auth.login.success', $person, $ip, gmdate('Y-m-d H:i:s', (int) strtotime($when))]);
    }

    /** @param array<string, string> $env */
    private function check(array $env = []): ?\Whity\Core\Setup\SetupCheck
    {
        return (new SetupChecks($this->pdo, $env))->run()[0] ?? null;
    }

    public function testSeveralPeopleUnderOnePrivateAddressIsReported(): void
    {
        foreach ([1, 2, 3, 1] as $person) {
            $this->signIn($person, '172.18.0.4');
        }

        $check = $this->check();
        self::assertNotNull($check);
        self::assertSame(VisitorAddressCheck::NOT_TRUSTED, $check->key);
        self::assertSame(['people' => 3, 'address' => '172.18.0.4'], $check->values);
        self::assertStringContainsString('WHITY_TRUSTED_PROXIES', $check->fix);
    }

    public function testErrorsThatAreRecordedNowhereAreReported(): void
    {
        $this->pdo->exec('DELETE FROM app_settings');
        self::assertSame(ErrorCollectionCheck::KEY, $this->check()?->key);
        self::assertNull($this->check(['ERROR_TRACKER_DSN' => 'https://key@errors.example.com/1']));

        // An outside service was chosen and never given an address.
        $this->pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('error_tracking.enabled', 'true'), ('error_tracking.provider', 'sentry')");
        self::assertSame(ErrorCollectionCheck::KEY, $this->check()?->key);
    }

    public function testATrustedProxyThatSendsNothingNamesTheOtherSetting(): void
    {
        foreach ([1, 2, 3] as $person) {
            $this->signIn($person, '172.18.0.4');
        }

        $check = $this->check([ClientIp::PROXIES_ENV => '172.18.0.0/16']);
        self::assertNotNull($check);
        self::assertSame(VisitorAddressCheck::NOT_SENT, $check->key);
        self::assertStringContainsString('TRUSTED_PROXY_HOPS', $check->fix);
    }

    public function testOrdinarySignInsAreNotReported(): void
    {
        $this->signIn(1, '172.18.0.4');
        $this->signIn(2, '172.18.0.4');
        self::assertNull($this->check(), 'two people can share a computer');

        $this->signIn(3, '172.18.0.4', '-9 days');
        self::assertNull($this->check(), 'old sign-ins do not count');

        $this->signIn(3, '172.18.0.4');
        self::assertNotNull($this->check());
        $this->signIn(4, '203.0.113.7');
        self::assertNull($this->check(), 'one public address means it works now');
    }

    public function testPeopleOnAnOfficeNetworkAreNotReported(): void
    {
        foreach ([1 => '10.0.0.11', 2 => '10.0.0.12', 3 => '10.0.0.13'] as $person => $ip) {
            $this->signIn($person, $ip);
        }
        self::assertNull($this->check());
    }

    public function testDoctorSaysWhatToChangeAndExitsAccordingly(): void
    {
        $doctor = new DoctorCommand(fn (): SetupChecks => new SetupChecks($this->pdo, []));
        ob_start();
        $clean = $doctor->execute([]);
        foreach ([1, 2, 3] as $person) {
            $this->signIn($person, '172.18.0.4');
        }
        $found = $doctor->execute([]);
        $said = (string) ob_get_clean();

        self::assertSame([0, 1], [$clean, $found]);
        self::assertStringContainsString('Nothing to change.', $said);
        self::assertStringContainsString('Fix: Set WHITY_TRUSTED_PROXIES', $said);
    }
}
