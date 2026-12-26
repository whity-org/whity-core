<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\LongWork;
use Whity\Database\QueryLimits;
use Whity\Http\HttpKernel;
use Whity\Http\RbacMiddleware;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/** WHIT-2032: what the limits are, and what a person reads when one ends a query. */
final class QueryLimitsTest extends TestCase
{
    protected function tearDown(): void
    {
        QueryLimits::takeStopped();
        TenantContext::reset();
    }

    #[DataProvider('settings')]
    public function testTheSettingIsATimeAndZeroTurnsItOff(string $value, int $milliseconds): void
    {
        self::assertSame($milliseconds, QueryLimits::fromEnv([QueryLimits::QUERY_SETTING => $value])->queryMs);
    }

    /** @return iterable<string, array{string, int}> */
    public static function settings(): iterable
    {
        yield 'not set' => ['', 25_000];
        yield 'seconds' => ['40', 40_000];
        yield 'with a unit' => ['500ms', 500];
        yield 'minutes' => ['2 min', 120_000];
        yield 'off' => ['0', 0];
    }

    public function testATypingMistakeKeepsTheDefault(): void
    {
        $log = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
        try {
            $limits = QueryLimits::fromEnv([QueryLimits::QUERY_SETTING => 'soon', QueryLimits::LOCK_SETTING => '-1']);
        } finally {
            ini_set('error_log', (string) $log);
        }

        self::assertSame([25_000, 5_000], [$limits->queryMs, $limits->lockMs]);
    }

    public function testLongWorkHasAHigherLimitAndNeverNone(): void
    {
        foreach (LongWork::cases() as $kind) {
            self::assertGreaterThan(QueryLimits::QUERY_DEFAULT_MS, $kind->queryMs(), $kind->value);
            self::assertGreaterThanOrEqual(QueryLimits::LOCK_DEFAULT_MS, $kind->lockMs(), $kind->value);
        }
    }

    public function testThePersonReadsAPlainSentenceHoweverTheHandlerDealtWithIt(): void
    {
        $caught = static function (): Response {
            self::stop('57014');

            return Response::error('Database error', 500);
        };
        $thrown = static function (): Response {
            self::stop('57014');
            throw new \RuntimeException('report failed for Lina');
        };
        foreach ([$caught, $thrown] as $handler) {
            [$answer, $log] = $this->ask($handler, 'en');
            $body = json_decode($answer->getBody(), true);
            self::assertSame(503, $answer->getStatusCode());
            self::assertStringStartsWith('This took too long, so we stopped it. Try again in a moment.', $body['error']);
            self::assertSame('took_too_long', $body['details']['reason']);
            self::assertStringNotContainsString('Lina', $answer->getBody());
            self::assertStringContainsString('[QueryLimits] GET /report/{id}: one query took longer than 25 s (WEB_QUERY_TIMEOUT)', $log);
        }

        [$answer] = $this->ask($caught, 'ar');
        self::assertStringStartsWith('استغرق هذا وقتًا طويلًا فأوقفناه.', json_decode($answer->getBody(), true)['error']);
    }

    public function testWaitingForALockHasItsOwnSentence(): void
    {
        [$answer, $log] = $this->ask(static function (): Response {
            self::stop('55P03');

            return Response::error('Database error', 500);
        }, 'en');

        self::assertSame('busy', json_decode($answer->getBody(), true)['details']['reason']);
        self::assertStringContainsString('waited for a lock longer than 5 s (WEB_LOCK_TIMEOUT)', $log);
    }

    public function testAnAnswerThatWorkedStaysAndTheNextRequestStartsClean(): void
    {
        [$answer] = $this->ask(static function (): Response {
            self::stop('57014');

            return Response::json(['rows' => []]);
        }, 'en');
        self::assertSame(200, $answer->getStatusCode());

        self::stop('57014'); // left over from outside a request
        [$answer] = $this->ask(static fn (): Response => Response::error('Something else', 500), 'en');
        self::assertSame(500, $answer->getStatusCode());
    }

    private static function stop(string $state): void
    {
        $e = new PDOException('stopped');
        $e->errorInfo = [$state, 7, 'stopped'];
        QueryLimits::note($e, new QueryLimits(25_000, 5_000));
    }

    /** @return array{Response, string} the answer and what was logged */
    private function ask(callable $handler, string $language): array
    {
        $router = new Router('');
        $router->register('GET', '/report/{id}', $handler);
        $kernel = new HttpKernel($router, new RbacMiddleware($this->createStub(JwtParser::class), $this->createStub(RoleChecker::class)));
        $request = new Request('GET', '/report/77');
        $request->setAttribute(Request::ATTR_LANGUAGE, $language);
        $file = (string) tempnam(sys_get_temp_dir(), 'whity');
        $before = ini_set('error_log', $file);
        try {
            return [$kernel->handle($request), (string) file_get_contents($file)];
        } finally {
            ini_set('error_log', (string) $before);
            unlink($file);
        }
    }
}
