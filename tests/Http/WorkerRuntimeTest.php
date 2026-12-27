<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Whity\Http\WorkerRuntime;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for the FrankenPHP worker runtime decisions (WC-182).
 *
 * The worker loop in public/index.php is not directly unit-testable (it needs
 * frankenphp_handle_request), so the per-request logging gate and the
 * opportunistic-GC cadence are extracted into pure, deterministic functions
 * here and exercised in isolation.
 */
class WorkerRuntimeTest extends TestCase
{
    /**
     * Production (the default when APP_ENV is unset) must NOT emit the
     * per-request lifecycle log lines that previously spammed the log.
     */
    public function testLifecycleLoggingIsDisabledInProductionByDefault(): void
    {
        self::assertFalse(WorkerRuntime::shouldLogLifecycle([]));
        self::assertFalse(WorkerRuntime::shouldLogLifecycle(['APP_ENV' => 'production']));
    }

    /**
     * Development enables the per-request lifecycle logging.
     */
    public function testLifecycleLoggingIsEnabledInDevelopment(): void
    {
        self::assertTrue(WorkerRuntime::shouldLogLifecycle(['APP_ENV' => 'development']));
    }

    /**
     * A truthy DEBUG flag enables lifecycle logging even outside development,
     * so an operator can opt into verbose tracing on a production-mode worker.
     */
    #[DataProvider('truthyDebugProvider')]
    public function testLifecycleLoggingIsEnabledByTruthyDebugFlag(mixed $debug): void
    {
        self::assertTrue(WorkerRuntime::shouldLogLifecycle(['APP_ENV' => 'production', 'DEBUG' => $debug]));
    }

    /**
     * A falsy DEBUG flag in production keeps lifecycle logging off.
     */
    #[DataProvider('falsyDebugProvider')]
    public function testLifecycleLoggingStaysOffForFalsyDebugFlag(mixed $debug): void
    {
        self::assertFalse(WorkerRuntime::shouldLogLifecycle(['APP_ENV' => 'production', 'DEBUG' => $debug]));
    }

    /**
     * In production, a forced cycle collection must NOT happen on most
     * requests; it is opportunistic and runs only on the fixed cadence.
     */
    public function testCycleCollectionIsOpportunisticInProduction(): void
    {
        $env = ['APP_ENV' => 'production'];

        // Request 0 is the first iteration: no forced sweep yet.
        self::assertFalse(WorkerRuntime::shouldCollectCycles(0, $env));
        // A handful of ordinary requests below the cadence: still no forced sweep.
        self::assertFalse(WorkerRuntime::shouldCollectCycles(1, $env));
        self::assertFalse(WorkerRuntime::shouldCollectCycles(49, $env));
        self::assertFalse(WorkerRuntime::shouldCollectCycles(99, $env));
    }

    /**
     * On the chosen cadence boundary in production, a forced sweep runs.
     */
    public function testCycleCollectionRunsOnCadenceBoundaryInProduction(): void
    {
        $env = ['APP_ENV' => 'production'];

        self::assertTrue(WorkerRuntime::shouldCollectCycles(WorkerRuntime::GC_CADENCE, $env));
        self::assertTrue(WorkerRuntime::shouldCollectCycles(WorkerRuntime::GC_CADENCE * 2, $env));
        self::assertTrue(WorkerRuntime::shouldCollectCycles(WorkerRuntime::GC_CADENCE * 3, $env));
    }

    /**
     * In development every request forces a sweep (eager reclamation while
     * iterating helps surface leaks early).
     */
    public function testCycleCollectionRunsEveryRequestInDevelopment(): void
    {
        $env = ['APP_ENV' => 'development'];

        self::assertTrue(WorkerRuntime::shouldCollectCycles(0, $env));
        self::assertTrue(WorkerRuntime::shouldCollectCycles(1, $env));
        self::assertTrue(WorkerRuntime::shouldCollectCycles(7, $env));
    }

    /**
     * A truthy DEBUG flag also forces a per-request sweep regardless of env.
     */
    public function testCycleCollectionRunsEveryRequestUnderDebug(): void
    {
        $env = ['APP_ENV' => 'production', 'DEBUG' => '1'];

        self::assertTrue(WorkerRuntime::shouldCollectCycles(1, $env));
        self::assertTrue(WorkerRuntime::shouldCollectCycles(3, $env));
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function truthyDebugProvider(): iterable
    {
        yield 'string 1' => ['1'];
        yield 'string true' => ['true'];
        yield 'string TRUE' => ['TRUE'];
        yield 'string yes' => ['yes'];
        yield 'string on' => ['on'];
        yield 'bool true' => [true];
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function falsyDebugProvider(): iterable
    {
        yield 'string 0' => ['0'];
        yield 'string false' => ['false'];
        yield 'string off' => ['off'];
        yield 'string no' => ['no'];
        yield 'empty string' => [''];
        yield 'bool false' => [false];
    }

    public function testWorkersThatStartTogetherDontReachTheirAgeTogether(): void
    {
        $ages = array_map(static fn (): int => WorkerRuntime::spread(1800), range(1, 50));
        self::assertGreaterThanOrEqual(1440, min($ages));
        self::assertLessThanOrEqual(1800, max($ages));
        self::assertGreaterThan(10, count(array_unique($ages)));
        self::assertSame(0, WorkerRuntime::spread(0), 'a new connection each time stays that');
    }

    public function testAWorkerDoesNotWaitForeverForItsTurn(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'turn');
        $other = fopen($file, 'c');
        self::assertIsResource($other);
        self::assertTrue(flock($other, LOCK_EX));
        $from = microtime(true);
        WorkerRuntime::waitForTurn($file, 1000, 0.3);
        self::assertEqualsWithDelta(0.4, microtime(true) - $from, 0.2);
        fclose($other);
        @unlink($file);
    }

    /** Four processes that want to end at the same moment leave one after the other. */
    public function testWorkersEndOneAfterTheOther(): void
    {
        $lock = (string) tempnam(sys_get_temp_dir(), 'turn');
        $code = 'require $argv[1]; \\Whity\\Http\\WorkerRuntime::waitForTurn($argv[2]); echo microtime(true);';
        $source = (string) (new \ReflectionClass(WorkerRuntime::class))->getFileName();
        $outputs = [];
        $processes = [];
        for ($i = 0; $i < 4; $i++) {
            $process = proc_open([PHP_BINARY, '-r', str_replace('\\\\', '\\', $code), $source, $lock], [1 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $processes[] = $process;
            $outputs[] = $pipes[1];
        }
        $left = array_map(static fn ($pipe): float => (float) stream_get_contents($pipe), $outputs);
        array_map(proc_close(...), $processes);
        @unlink($lock);

        sort($left);
        for ($i = 1; $i < 4; $i++) {
            self::assertGreaterThan(0.2, $left[$i] - $left[$i - 1]);
        }
    }
}
