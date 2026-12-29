<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Whity\Core\Request;
use Whity\Http\QueryString;

final class QueryStringTest extends TestCase
{
    /** @var array<int|string, mixed> */
    private array $before = [];

    protected function setUp(): void
    {
        $this->before = $_GET;
        $_GET = [];
    }

    protected function tearDown(): void
    {
        $_GET = $this->before;
    }

    public function testReadsWhatHttpLeavesInGet(): void
    {
        $_GET = ['state' => 'open', 'limit' => '10'];

        self::assertSame(['state' => 'open', 'limit' => '10'], QueryString::of(new Request('GET', '/api/v1/things')));
    }

    public function testTheQueryOnThePathWins(): void
    {
        $_GET = ['state' => 'open', 'limit' => '10'];

        self::assertSame(
            ['state' => 'closed', 'limit' => '10'],
            QueryString::of(new Request('GET', '/api/v1/things?state=closed')),
        );
    }

    /**
     * A handler that takes its query from the path alone works in every test and ignores
     * it over HTTP, so it must read `$_GET` too, or use {@see QueryString}.
     */
    public function testNoHandlerReadsItsQueryFromThePathAlone(): void
    {
        $root = dirname(__DIR__, 3);
        $alone = [];
        foreach (glob($root . '/src/Api/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (str_contains($source, 'PHP_URL_QUERY') && !str_contains($source, '$_GET')) {
                $alone[] = basename($file);
            }
        }

        // It hands the call on to handlers that read `$_GET` themselves.
        self::assertSame(['CustomerPrivateChats.php'], $alone);
    }
}
