<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AppSignInHandler;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\NativeSignInCodes;
use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\Request;

/**
 * Two things at the same moment (WHIT-2117): Continue pressed twice makes one
 * code, and a password changed while the app fetches its session leaves none
 * that works. SQLite lets one writer in at a time, so there is nothing to prove there.
 */
final class AppSignInAtOncePostgresTest extends TestCase
{
    private const SECRET = 'app_sign_in_twice_0123456789abcdef0123456789';

    /** @var resource|null */
    private $second = null;

    protected function tearDown(): void
    {
        if ($this->second !== null) {
            proc_terminate($this->second);
        }
        $_COOKIE = [];
    }

    /** The password change has begun and is not finished when the app comes; whoever ends first, no session outlives it. */
    public function testAPasswordChangedAtTheSameMomentLeavesNoWorkingSession(): void
    {
        [$pdo, $person] = $this->start();
        $pdo->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Northwind', 'northwind', NOW())");
        $tenant = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at)
                    SELECT {$person}, {$tenant}, id, 'active', NOW() FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        $app = new PDO($this->sameDatabase($pdo), $this->env('PHPUNIT_PG_USER', 'whity'), $this->env('PHPUNIT_PG_PASSWORD', 'whity_dev'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $app->exec('SET search_path TO "' . $this->value($pdo, 'SELECT current_schema()') . '", public');
        $jwt = new JwtParser(self::SECRET);
        $codes = new NativeSignInCodes($app);
        $code = $codes->issue($person, 'sara@northwind.example', 1, 0, false, str_repeat('c', 43), 0);

        $pdo->beginTransaction();
        (new AuthMethod($pdo))->setPasswordHash($person, 'another');
        $row = $codes->consume($code);
        self::assertNotNull($row);
        self::assertTrue($row['current'], 'the change is not there yet');
        $during = $this->session($app, $jwt, $person, $row['token_epoch']);
        self::assertNotNull((new TokenValidator($jwt, $app))->validateAccessTokenFromBearer($during), 'it works until the change is finished');
        $pdo->commit();
        $after = $this->session($app, $jwt, $person, $row['token_epoch']);

        foreach (['made during the change' => $during, 'made right after it' => $after] as $when => $token) {
            self::assertNull((new TokenValidator($jwt, $app))->validateAccessTokenFromBearer($token), $when);
        }
        $late = $codes->consume($codes->issue($person, 'sara@northwind.example', 1, 0, false, str_repeat('c', 43), 0));
        self::assertFalse($late['current'] ?? null, 'Continue answered at the old state, written after the change');
    }

    private function session(PDO $pdo, JwtParser $jwt, int $person, int $atEpoch): string
    {
        $auth = new AuthHandler($pdo, $jwt, null, null, null, new NullLogger(), new AuditLogger($pdo, new NullLogger()), null);
        $answer = $auth->completeFederatedLogin($person, 'sara@northwind.example', new Request('POST', '/api/v1/auth/sso/native/exchange', ['X-Auth-Mode' => 'token'], ''), null, false, atEpoch: $atEpoch);
        self::assertSame(200, $answer->getStatusCode(), $answer->getBody());

        return (string) (json_decode($answer->getBody(), true)['access_token'] ?? '');
    }

    /** @return array{0: PDO, 1: int} */
    private function start(): array
    {
        if ($this->env('PHPUNIT_PG_DSN', '') === '') {
            self::markTestSkipped('Needs PostgreSQL: two connections that write at the same time.');
        }
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES ('Sara Haddad', 'x', false, NULL, 0, 0, 'active', NOW(), NOW())"
        );

        return [$pdo, (int) $pdo->lastInsertId()];
    }

    public function testTwoAnswersAtOnceMakeOneCode(): void
    {
        [$pdo, $person] = $this->start();
        $page = new AppSignInHandler($pdo, new JwtParser(self::SECRET), new NativeSignInCodes($pdo), 'https://app.example.test', static fn (int $profileId): string => 'en', null, static function (string $token): void {
            $_COOKIE['app_sign_in_token'] = $token;
        });
        $page->ask($person, 'sara@northwind.example', 1, 'work', 0, false, ['port' => 43127, 'challenge' => str_repeat('c', 43), 'state' => 'app-state-12345678']);
        self::assertSame(1, preg_match('/name="check" value="([0-9a-f]{32})"/', $page->show(new Request('GET', AppSignInHandler::PAGE, [], ''))->getBody(), $m));
        $body = (string) json_encode(['check' => $m[1] ?? '', 'answer' => 'continue']);

        $pdo->beginTransaction();
        self::assertSame(303, $page->answer(new Request('POST', AppSignInHandler::PAGE, [], $body))->getStatusCode());
        $process = proc_open([PHP_BINARY, __DIR__ . '/app-sign-in-at-once-worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        self::assertIsResource($process);
        $this->second = $process;
        fwrite($pipes[0], json_encode([
            'dsn' => $this->sameDatabase($pdo),
            'user' => $this->env('PHPUNIT_PG_USER', 'whity'),
            'password' => $this->env('PHPUNIT_PG_PASSWORD', 'whity_dev'),
            'schema' => $this->value($pdo, 'SELECT current_schema()'),
            'secret' => self::SECRET, 'cookie' => $_COOKIE['app_sign_in_token'], 'body' => $body,
        ], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);

        $until = microtime(true) + 30;
        do {
            usleep(50_000);
            // Inside a transaction the list of connections stays as first read.
            $pdo->query('SELECT pg_stat_clear_snapshot()');
            $waits = $this->value($pdo, "SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND application_name = 'second-press' AND wait_event_type = 'Lock'");
        } while ($waits === '0' && proc_get_status($process)['running'] && microtime(true) < $until);
        self::assertSame('1', $waits, 'the second press waits for the first');
        $pdo->commit();

        self::assertSame('410', trim((string) stream_get_contents($pipes[1])));
        self::assertSame('1', $this->value($pdo, 'SELECT COUNT(*) FROM native_sign_in_codes'));
    }

    /** A second connection's address: each test has a database of its own. */
    private function sameDatabase(PDO $pdo): string
    {
        return (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $this->value($pdo, 'SELECT current_database()'), $this->env('PHPUNIT_PG_DSN', ''));
    }

    private function value(PDO $pdo, string $sql): string
    {
        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);

        return (string) $stmt->fetchColumn();
    }

    private function env(string $name, string $default): string
    {
        $value = $_ENV[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
