<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Log;

use PHPUnit\Framework\TestCase;
use Whity\Core\Log\ErrorLogLogger;

/**
 * LOG_LEVEL drops records below a level, and LOG_FORMAT=json writes one JSON
 * object per record (WHIT-180). The defaults keep the historical behaviour:
 * every level, `[level] message {json-context}` lines.
 */
final class ErrorLogLoggerFormatTest extends TestCase
{
    private string $file;
    private string|false $previous;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'errlog');
        $this->previous = ini_set('error_log', $this->file);

        foreach (['LOG_LEVEL', 'LOG_FORMAT'] as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
            unset($_ENV[$name]);
        }
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previous === false ? '' : $this->previous);
        @unlink($this->file);

        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
            unset($_ENV[$name]);
        }
    }

    /**
     * PHP prefixes each error_log line written to a file with its own date
     * stamp; strip it so the test sees only what the logger wrote.
     *
     * @return list<string>
     */
    private function lines(): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) file_get_contents($this->file)) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $out[] = (string) preg_replace('/^\[[^\]]*\d{2}:\d{2}:\d{2}[^\]]*\] /', '', $line);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyJsonRecord(): array
    {
        $lines = $this->lines();
        self::assertCount(1, $lines);
        $decoded = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testByDefaultEveryLevelIsWrittenAsALine(): void
    {
        $logger = new ErrorLogLogger();
        $logger->debug('quiet detail');
        $logger->error('loud failure', ['code' => 7]);

        self::assertSame(['[debug] quiet detail', '[error] loud failure {"code":7}'], $this->lines());
    }

    public function testRecordsBelowTheConfiguredLevelAreDropped(): void
    {
        $logger = new ErrorLogLogger('warning');
        $logger->debug('d');
        $logger->info('i');
        $logger->notice('n');
        $logger->warning('w');
        $logger->error('e');
        $logger->emergency('m');

        self::assertSame(['[warning] w', '[error] e', '[emergency] m'], $this->lines());
    }

    public function testTheLevelIsReadFromTheEnvironment(): void
    {
        putenv('LOG_LEVEL=ERROR');

        $logger = new ErrorLogLogger();
        $logger->warning('dropped');
        $logger->critical('kept');

        self::assertSame(['[critical] kept'], $this->lines());
    }

    public function testAnUnknownLevelSettingLogsEverything(): void
    {
        $logger = new ErrorLogLogger('verbose');
        $logger->debug('still here');

        self::assertSame(['[debug] still here'], $this->lines());
    }

    public function testANonPsrRecordLevelIsNeverDropped(): void
    {
        (new ErrorLogLogger('emergency'))->log('audit', 'custom level');

        self::assertSame(['[audit] custom level'], $this->lines());
    }

    public function testJsonFormatWritesOneObjectPerRecord(): void
    {
        putenv('LOG_FORMAT=json');

        (new ErrorLogLogger())->info("Order {id} placed\nsecond line", ['id' => 42, 'tags' => ['a', 'b']]);

        $record = $this->onlyJsonRecord();
        self::assertSame(['ts', 'level', 'message', 'context'], array_keys($record));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $record['ts']);
        self::assertSame('info', $record['level']);
        self::assertSame("Order 42 placed\nsecond line", $record['message']);
        self::assertSame(['id' => 42, 'tags' => ['a', 'b']], $record['context']);
    }

    public function testJsonWithoutContextHasAnEmptyObject(): void
    {
        (new ErrorLogLogger(null, 'json'))->notice('plain');

        $lines = $this->lines();
        self::assertCount(1, $lines);
        self::assertStringEndsWith('"context":{}}', $lines[0]);
    }

    public function testJsonReducesAnExceptionToClassMessageFileAndLine(): void
    {
        $previous = new \LogicException('root cause');
        $e = new \RuntimeException('it broke', 3, $previous);

        (new ErrorLogLogger(null, 'json'))->error('failed', ['exception' => $e, 'nested' => ['err' => $previous]]);

        $context = $this->onlyJsonRecord()['context'];
        self::assertSame(\RuntimeException::class, $context['exception']['class']);
        self::assertSame('it broke', $context['exception']['message']);
        self::assertSame(__FILE__, $context['exception']['file']);
        self::assertSame($e->getLine(), $context['exception']['line']);
        self::assertSame(\LogicException::class, $context['exception']['previous']['class']);
        self::assertArrayNotHasKey('trace', $context['exception']);
        self::assertSame('root cause', $context['nested']['err']['message']);
    }

    public function testJsonIsScrubbedAndSurvivesBadValues(): void
    {
        (new ErrorLogLogger(null, 'json'))->warning('Sign-in for {email} failed', [
            'email'    => 'amro@example.com',
            'password' => 'hunter22',
            'bytes'    => "\xB1\x31",
            'ratio'    => NAN,
            'object'   => new \stdClass(),
            'error'    => new \RuntimeException('Key (email)=(emad@example.com)'),
        ]);

        $raw = $this->lines()[0];
        self::assertStringNotContainsString('amro@example.com', $raw);
        self::assertStringNotContainsString('emad@example.com', $raw);
        self::assertStringNotContainsString('hunter22', $raw);

        $record = $this->onlyJsonRecord();
        self::assertStringContainsString('Sign-in for', $record['message']);
        self::assertSame('[object]', $record['context']['object']);
        self::assertSame(\RuntimeException::class, $record['context']['error']['class']);
    }
}
