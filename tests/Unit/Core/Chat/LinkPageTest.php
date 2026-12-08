<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Chat;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Chat\ChatLinks;
use Whity\Core\Chat\LinkPage;
use Whity\Sdk\Http\Outbound\HttpClient;
use Whity\Sdk\Http\Outbound\HttpFailure;
use Whity\Sdk\Http\Outbound\HttpResponse;

/** What Whity takes from a page somebody linked to, and where it doesn't look (WHIT-1502). */
final class LinkPageTest extends TestCase
{
    public const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAEAAAABACAIAAAAlC+aJAAAAS0lEQVR42u3PMQ0AAAwDoPo33UrYvQQckD4XAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAYHLAFKCAjvUQnJ5AAAAAElFTkSuQmCC';

    /** @param array<string, array{0: int, 1: string, 2?: array<string, string>}> $web */
    private static function web(array $web): HttpClient
    {
        return new class ($web) implements HttpClient {
            /** @param array<string, array{0: int, 1: string, 2?: array<string, string>}> $web */
            public function __construct(private readonly array $web)
            {
            }

            public function send(string $method, string $url, array $headers, ?string $body = null): HttpResponse
            {
                $answer = $this->web[$url] ?? throw new HttpFailure('Not reached: ' . $url);

                return new HttpResponse($answer[0], $answer[1], $answer[2] ?? ['content-type' => 'text/html; charset=utf-8']);
            }
        };
    }

    public function testThePagesOwnWordsAreTaken(): void
    {
        $page = new LinkPage(self::web([
            'https://bakery.example/bread?x=1' => [301, '', ['location' => '/new']],
            'https://bakery.example/new' => [200, '<html><head><title>Plain</title><meta property="og:title" content="  Sourdough &amp; rye  "><meta property="og:site_name" content="Example Bakery"><meta property="og:image" content="pics/loaf.png"></head></html>'],
            'https://bakery.example/pics/loaf.png' => [200, (string) base64_decode(self::PNG), ['content-type' => 'application/octet-stream']],
        ]));
        $found = $page->read('https://bakery.example/bread?x=1#top');
        self::assertNotNull($found);
        self::assertSame(['Sourdough & rye', 'Example Bakery', 'image/png'], [$found['title'], $found['site'], $found['picture']['type'] ?? null]);
    }

    public function testATitleAloneIsEnoughAndAPictureThatIsNotOneIsLeftOut(): void
    {
        $page = new LinkPage(self::web([
            'https://www.news.example/a' => [200, '<title>خبز اليوم</title><meta name="twitter:image" content="https://www.news.example/x.svg">'],
            'https://www.news.example/x.svg' => [200, '<svg onload="alert(1)"></svg>', ['content-type' => 'image/svg+xml']],
        ]));
        self::assertSame(['title' => 'خبز اليوم', 'site' => 'news.example', 'picture' => null], $page->read('https://www.news.example/a'));
    }

    /** @param array{0: int, 1: string, 2?: array<string, string>} $answer */
    #[DataProvider('nothing')]
    public function testNothingToShow(array $answer): void
    {
        self::assertNull((new LinkPage(self::web(['https://x.example/a' => $answer])))->read('https://x.example/a'));
    }

    /** @return array<string, array{array{0: int, 1: string, 2?: array<string, string>}}> */
    public static function nothing(): array
    {
        return [
            'an error page' => [[404, '<title>Not found</title>']],
            'no title' => [[200, '<p>Hello</p>']],
            'another kind of file' => [[200, '%PDF', ['content-type' => 'application/pdf']]],
            'a redirect to a private name' => [[302, '', ['location' => 'http://localhost/admin']]],
            'a redirect to another port' => [[302, '', ['location' => 'https://x.example:8443/admin']]],
            'a redirect to a file' => [[302, '', ['location' => 'file:///etc/passwd']]],
            'round and round' => [[302, '', ['location' => '/a']]],
        ];
    }

    #[DataProvider('addresses')]
    public function testWhereWhityLooks(string $url, ?string $asked): void
    {
        self::assertSame($asked, LinkPage::address($url));
    }

    /** @return list<array{string, ?string}> */
    public static function addresses(): array
    {
        return [
            ['HTTPS://Example.com', 'https://example.com/'],
            ['https://example.com/a?b=خبز#c', 'https://example.com/a?b=%D8%AE%D8%A8%D8%B2'],
            ['http://example.com:80/a', 'http://example.com/a'],
            ['http://example.com:8080/a', null],
            ['https://me:secret@example.com/', null],
            ['https://localhost/', null],
            ['ftp://example.com/', null],
        ];
    }

    #[DataProvider('messages')]
    public function testTheFirstLinkOfAMessage(string $body, ?string $link): void
    {
        self::assertSame($link, ChatLinks::first($body));
    }

    /** @return list<array{string, ?string}> */
    public static function messages(): array
    {
        return [
            ['No link here', null],
            ['Look: https://a.example/x, then https://b.example', 'https://a.example/x'],
            ['(see https://a.example/x_(y))', 'https://a.example/x_(y)'],
            ['«https://a.example/خبز»؟', 'https://a.example/خبز'],
            ['Run `curl https://a.example` or https://b.example.', 'https://b.example'],
            ["```\nhttps://a.example\n```", null],
            ['https://', null],
        ];
    }
}
