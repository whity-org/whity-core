<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\Render;

use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Render\DocumentRenderRejectedException;
use Whity\Core\Document\Render\PageImages;
use Whity\Core\Document\Render\RenderContract;
use Whity\Core\Document\Render\RenderServiceClient;
use Whity\Core\Document\Render\RenderServiceUnavailableException;

/**
 * Asking the render service for pictures of pages (WHIT-2155), and what
 * happens when only one of the two sides is new.
 */
final class PageImagesClientTest extends TestCase
{
    private const SECRET = 'a-secret-of-at-least-32-characters';
    private const APP = '9.9.9';

    /** The service from before pictures: the health answer it gives, and a PDF as always. */
    public function testAnOlderServiceMakesPdfsAndIsNotAskedForPictures(): void
    {
        RenderServiceClient::resetReadinessCache();
        $old = ['status' => 'ok', 'core_version' => self::APP, 'render_contract' => RenderContract::CURRENT, 'render_contract_oldest' => 1];
        self::assertNull($this->client('http://127.0.0.1:1', $old)->pageImages('%PDF', 203, true), 'nothing was sent to it');
        self::assertTrue($this->client('http://127.0.0.1:1', $old)->readiness(true)->isReady());
        [$url, $stop] = $this->serve("HTTP/1.1 200 OK\r\nContent-Type: application/pdf\r\nX-Render-Core-Version: " . self::APP . "\r\n\r\n%PDF-1.4");
        self::assertSame('%PDF-1.4', $this->client($url, $old)->renderFlow([])->bytes);
        $stop();
    }

    /** Two columns go to an older service one under the other, and the answer says so (WHIT-2331). */
    public function testAnOlderServiceIsSentColumnsOneUnderTheOther(): void
    {
        $one = ['type' => 'paragraph', 'text' => 'One'];
        $two = ['type' => 'paragraph', 'text' => 'Two'];
        $payload = ['content' => [['type' => 'columns', 'columns' => [[$one], [$two]]]]];
        foreach ([9 => [$one, $two], 10 => $payload['content']] as $contract => $sent) {
            RenderServiceClient::resetReadinessCache();
            $health = ['status' => 'ok', 'core_version' => self::APP, 'render_contract' => $contract, 'render_contract_oldest' => 1];
            [$url, $stop] = $this->serve("HTTP/1.1 200 OK\r\nContent-Type: application/pdf\r\nX-Render-Contract: 1-{$contract}\r\nX-Render-Core-Version: " . self::APP . "\r\n\r\n%PDF-1.4");
            $client = $this->client($url, $health);
            self::assertTrue($client->readiness()->isReady());
            self::assertSame($contract === 9, $client->renderFlow($payload)->simplified);
            self::assertSame($sent, json_decode(explode("\r\n\r\n", $stop(), 2)[1], true)['content']);
        }
    }

    /** An older app reads the same health answer, with a field it doesn't know. */
    public function testANewServiceChangesNothingForAnOlderApp(): void
    {
        $health = ['status' => 'ok', 'core_version' => '10.0.0', 'render_contract' => RenderContract::CURRENT, 'render_contract_oldest' => RenderContract::OLDEST_SERVED, 'features' => ['images']];
        self::assertTrue(RenderContract::fromHealth($health)->accepts(RenderContract::CURRENT, self::APP, '10.0.0'));
        self::assertSame([10, 1], [RenderContract::CURRENT, RenderContract::OLDEST_SERVED], 'pictures are no part of the contract, so they did not move it');
    }

    public function testItSendsThePdfAndReadsThePictures(): void
    {
        [$url, $stop] = $this->serve("HTTP/1.1 200 OK\r\nX-Render-Page-Count: 2\r\nX-Render-Width-Mm: 80\r\n\r\nWPG1 and more");
        $images = $this->client($url)->pageImages("%PDF \x00\xFF", 203, true);
        $asked = $stop();
        self::assertEquals(new PageImages('WPG1 and more', 2, 80), $images);
        self::assertStringStartsWith('POST /render/images?dpi=203&trim=1 HTTP/1.', $asked);
        self::assertStringContainsString('X-Render-Secret: ' . self::SECRET, $asked);
        self::assertStringEndsWith("%PDF \x00\xFF", $asked);
    }

    public function testRefusalsAndFailuresAreToldApart(): void
    {
        foreach ([
            ["HTTP/1.1 422 X\r\n\r\n{\"error\":\"This PDF cannot be read\"}", DocumentRenderRejectedException::class, 'This PDF cannot be read'],
            ["HTTP/1.1 500 X\r\n\r\n{}", RenderServiceUnavailableException::class, '500'],
            ["HTTP/1.1 200 OK\r\n\r\n<html>", RenderServiceUnavailableException::class, '200'],
        ] as [$answer, $class, $words]) {
            [$url, $stop] = $this->serve($answer);
            try {
                $this->client($url)->pageImages('%PDF', 300, false);
                self::fail($answer);
            } catch (DocumentRenderRejectedException | RenderServiceUnavailableException $e) {
                self::assertSame($class, $e::class);
                self::assertStringContainsString($words, $e->getMessage());
            } finally {
                $stop();
            }
        }
        $this->expectException(RenderServiceUnavailableException::class);
        (new RenderServiceClient('http://render:8130', self::SECRET, 5, 1024, static fn (): ?array => null))->pageImages('%PDF', 300, false);
    }

    /** @param array<string, mixed> $health */
    private function client(string $url, array $health = ['features' => ['images']]): RenderServiceClient
    {
        $get = static fn (string $asked): array => str_ends_with($asked, '/health') ? [200, (string) json_encode($health)] : [204, ''];

        return new RenderServiceClient($url, self::SECRET, 10, 1024, $get, self::APP);
    }

    /**
     * Answers one request over a real connection.
     *
     * @return array{0: string, 1: \Closure(): string} the address, and what ends it and gives the request
     */
    private function serve(string $answer): array
    {
        $script = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n";'
            . '$c = stream_socket_accept($s, 10); $r = ""; do { $r .= fread($c, 65536); $at = strpos($r, "\r\n\r\n"); preg_match("/content-length: (\d+)/i", $r, $m); }'
            . 'while ($at === false || strlen($r) < $at + 4 + (int) ($m[1] ?? 0)); fwrite($c, base64_decode("' . base64_encode(str_replace("\r\n\r\n", "\r\nConnection: close\r\n\r\n", $answer)) . '")); fclose($c); echo base64_encode($r);';
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $url = 'http://' . trim((string) fgets($pipes[1]));

        return [$url, static function () use ($process, $pipes): string {
            $asked = (string) base64_decode((string) stream_get_contents($pipes[1]), true);
            fclose($pipes[1]);
            proc_close($process);

            return $asked;
        }];
    }
}
