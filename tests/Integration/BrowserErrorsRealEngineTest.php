<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\BrowserErrorsApiHandler;
use Whity\Core\Observability\BrowserError;
use Whity\Core\Observability\ErrorTrackerFactory;
use Whity\Core\Observability\SettingKeys;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Store\ArraySharedStore;

/** WHIT-1765: an error in a browser reaches the error list, and nothing a person typed does. */
final class BrowserErrorsRealEngineTest extends TestCase
{
    private PDO $pdo;
    private BrowserErrorsApiHandler $handler;

    /** @var list<int> */
    private array $alerts = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $settings = new GlobalSettingsRepository($this->pdo);
        $settings->set(SettingKeys::ENABLED, 'true');
        $tracker = ErrorTrackerFactory::live(
            $this->pdo,
            static fn (string $key): ?string => $settings->get($key),
            static fn (string $ciphertext): string => $ciphertext,
            [],
            function (int $id): void {
                $this->alerts[] = $id;
            },
        );
        $this->handler = new BrowserErrorsApiHandler(
            new ArraySharedStore(),
            static fn (BrowserError $error) => $tracker->captureException($error, ['page' => $error->page, 'calls' => $error->calls]),
        );
    }

    /**
     * @param array<string, mixed> $report
     *
     * @phpstan-impure
     */
    private function send(array $report, string $from = '203.0.113.7'): int
    {
        $request = new Request('POST', '/api/v1/public/browser-errors', [], (string) json_encode($report));
        $request->setAttribute(\Whity\Core\RateLimit\ClientIp::ATTRIBUTE, $from);

        return $this->handler->report($request)->getStatusCode();
    }

    /** @return list<array<string, mixed>> */
    private function entries(): array
    {
        $rows = $this->pdo->prepare('SELECT * FROM error_groups ORDER BY id');
        $rows->execute();

        return array_values($rows->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @var array<string, mixed> */
    private const REPORT = [
        'kind' => 'TypeError',
        'page' => '/forms/[id]',
        'calls' => ['/_next/static/chunks/1a2b.js:4:1200', '/_next/static/chunks/9f.js:1:77'],
    ];

    public function testItIsOnTheListOnceWithItsPlaceAndPageAndEmailsNobody(): void
    {
        self::assertSame(204, $this->send(self::REPORT));
        self::assertSame(204, $this->send(self::REPORT));

        $entries = $this->entries();
        self::assertCount(1, $entries);
        self::assertSame('TypeError in the browser on /forms/[id]', $entries[0]['message']);
        self::assertSame('/_next/static/chunks/1a2b.js', $entries[0]['file']);
        self::assertSame(4, (int) $entries[0]['line']);
        self::assertSame(2, (int) $entries[0]['occurrences']);
        self::assertSame([], $this->alerts, 'The route is open, so nothing sent to it may send mail.');
        $references = $this->pdo->prepare('SELECT COUNT(*) FROM error_references');
        $references->execute();
        self::assertSame(0, (int) $references->fetchColumn());
    }

    public function testNothingFreeIsKept(): void
    {
        $token = str_repeat('ab12', 16);
        self::assertSame(204, $this->send([
            'kind' => 'my private answer',
            'message' => 'my private answer',
            'page' => '/verify/' . $token . '/Orbit Study/x?email=someone@example.test#private',
            'calls' => ['/a.js:1:2', 'my private answer', '/b.js?token=' . $token . ':1:2'],
            'react' => 418,
            'more' => 'my private answer',
        ]));

        $entries = $this->entries();
        self::assertSame('Error in the browser on /verify/[…]/[…]/x (React error 418)', $entries[0]['message']);
        foreach (['private', $token, 'someone', 'Orbit'] as $typed) {
            self::assertStringNotContainsString($typed, (string) json_encode($entries));
        }
    }

    public function testWhatIsNotAReportIsRefused(): void
    {
        self::assertSame(422, $this->send([]));
        self::assertSame(422, $this->send(['calls' => []] + self::REPORT));
        self::assertSame(422, $this->send(['calls' => ['https://elsewhere.test/a.js:1:2']] + self::REPORT));
        self::assertSame(422, $this->send(['more' => str_repeat('x', 9000)] + self::REPORT));
        self::assertSame([], $this->entries());
    }

    public function testOneAddressAndTheWholeListAreLimited(): void
    {
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(204, $this->send(self::REPORT));
        }
        self::assertSame(429, $this->send(self::REPORT));
        self::assertSame(204, $this->send(self::REPORT, '203.0.113.8'));

        $add = $this->pdo->prepare('INSERT INTO error_groups (fingerprint, type, message) VALUES (?, ?, ?)');
        for ($i = 0; $i < BrowserError::MAX_ENTRIES; $i++) {
            $add->execute(['f' . $i, BrowserError::class, 'x']);
        }
        $before = count($this->entries());
        self::assertSame(204, $this->send(['kind' => 'RangeError'] + self::REPORT, '203.0.113.9'));
        self::assertSame(204, $this->send(['kind' => 'SyntaxError'] + self::REPORT, '203.0.113.9'));
        self::assertSame(204, $this->send(self::REPORT, '203.0.113.9'));

        $entries = $this->entries();
        self::assertCount($before + 1, $entries, 'New kinds are left out, and one entry says so.');
        self::assertSame(32, (int) $entries[0]['occurrences'], 'A listed one is still counted.');
        self::assertSame(BrowserError::LIMIT_TYPE, $entries[$before]['type']);
        self::assertSame(2, (int) $entries[$before]['occurrences']);
    }
}
