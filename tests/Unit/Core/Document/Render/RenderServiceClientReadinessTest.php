<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Render\DocumentRenderRejectedException;
use Whity\Core\Document\Render\RenderContract;
use Whity\Core\Document\Render\RenderReadiness;
use Whity\Core\Document\Render\RenderServiceClient;
use Whity\Core\Document\Render\RenderServiceUnavailableException;

/**
 * The questions the print paths ask before they print (WHIT-1001), against a
 * scripted transport: configured, reachable, the same release, and accepting
 * the shared secret. Each failure must come back as its own state with a fix,
 * because "rendering is unavailable" was the whole complaint.
 */
final class RenderServiceClientReadinessTest extends TestCase
{
    private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789';
    private const APP = '0.2.27';

    /** @var list<array{0: string, 1: array<string, string>}> */
    private array $requests = [];

    protected function setUp(): void
    {
        RenderServiceClient::resetReadinessCache();
        $this->requests = [];
    }

    protected function tearDown(): void
    {
        RenderServiceClient::resetReadinessCache();
    }

    /**
     * @param array<string, array{0: int, 1: string}|null> $answers by path
     */
    private function client(array $answers, string $url = 'http://render:8130', string $secret = self::SECRET, int $contract = RenderContract::CURRENT): RenderServiceClient
    {
        $get = function (string $requested, array $headers, int $timeout) use ($answers): ?array {
            $this->requests[] = [$requested, $headers];
            $path = (string) parse_url($requested, PHP_URL_PATH);

            return $answers[$path] ?? null;
        };

        return new RenderServiceClient($url, $secret, 30, 1024, \Closure::fromCallable($get), self::APP, $contract);
    }

    /**
     * @param array{0: int, 1: int}|null $serves The oldest and current contract; null for an image from before them.
     * @return array{0: int, 1: string}
     */
    private static function health(?string $version, ?array $serves = null): array
    {
        return [200, (string) json_encode(['status' => 'ok', 'core_version' => $version] + ($serves === null ? [] : [
            'render_contract_oldest' => $serves[0],
            'render_contract' => $serves[1],
        ]))];
    }

    public function testReadyWhenReachableMatchedAndTheSecretIsAccepted(): void
    {
        $readiness = $this->client(['/health' => self::health(self::APP), '/auth-check' => [204, '']])->readiness();

        self::assertTrue($readiness->isReady());
        self::assertSame(self::APP, $readiness->renderVersion);
        self::assertSame(self::SECRET, $this->requests[1][1]['X-Render-Secret']);
    }

    public function testNoUrlIsNotConfiguredAndAsksNothing(): void
    {
        $readiness = $this->client([], '')->readiness();

        self::assertSame(RenderReadiness::NOT_CONFIGURED, $readiness->state);
        self::assertSame([], $this->requests);
    }

    public function testAShortSecretIsMissingAndAsksNothing(): void
    {
        $readiness = $this->client([], 'http://render:8130', 'short')->readiness();

        self::assertSame(RenderReadiness::SECRET_MISSING, $readiness->state);
        self::assertStringContainsString('RENDER_SHARED_SECRET', $readiness->fix);
        self::assertSame([], $this->requests);
    }

    public function testNothingAnsweringIsUnreachable(): void
    {
        $readiness = $this->client([])->readiness();

        self::assertSame(RenderReadiness::UNREACHABLE, $readiness->state);
        self::assertStringContainsString('COMPOSE_PROFILES', $readiness->fix);
    }

    public function testAnotherReleaseIsAVersionMismatchNamingTheTagToRun(): void
    {
        $readiness = $this->client(['/health' => self::health('0.2.26'), '/auth-check' => [204, '']])->readiness();

        self::assertSame(RenderReadiness::VERSION_MISMATCH, $readiness->state);
        self::assertSame('0.2.26', $readiness->renderVersion);
        self::assertStringContainsString('render:v0.2.27', $readiness->fix);
        // The secret is never sent to a renderer that is not this release.
        self::assertCount(1, $this->requests);
    }

    public function testARendererThatCannotSayItsVersionIsAMismatch(): void
    {
        $readiness = $this->client(['/health' => [200, '{"status":"ok"}']])->readiness();

        self::assertSame(RenderReadiness::VERSION_MISMATCH, $readiness->state);
        self::assertNull($readiness->renderVersion);
    }

    /** WHIT-1720: one renderer serves apps of several releases. */
    public function testAnotherReleaseThatServesTheAppsContractIsReady(): void
    {
        foreach (['0.1.0', '0.9.9'] as $renderer) {
            $readiness = $this->client(
                ['/health' => self::health($renderer, [2, 4]), '/auth-check' => [204, '']],
                contract: 3,
            )->readiness(true);

            self::assertTrue($readiness->isReady(), $renderer);
            self::assertSame($renderer, $readiness->renderVersion);
        }
    }

    public function testARendererThatIsTooOldOrTooNewIsRefusedAndSaysWhich(): void
    {
        foreach ([[[1, 2], 'too old'], [[4, 6], 'too new']] as [$serves, $why]) {
            $this->requests = [];
            $readiness = $this->client(
                ['/health' => self::health('0.9.9', $serves), '/auth-check' => [204, '']],
                contract: 3,
            )->readiness(true);

            self::assertSame(RenderReadiness::VERSION_MISMATCH, $readiness->state);
            self::assertStringContainsString($why, $readiness->fix);
            self::assertStringContainsString('render:check --url=', $readiness->fix);
            self::assertCount(1, $this->requests, 'the secret was sent to a refused renderer');
        }
    }

    public function testTwoAppsOfDifferentContractsDoNotShareACachedAnswer(): void
    {
        $answers = ['/health' => self::health('0.9.9', [2, 4]), '/auth-check' => [204, '']];
        self::assertTrue($this->client($answers, contract: 3)->readiness()->isReady());
        self::assertFalse($this->client($answers, contract: 5)->readiness()->isReady());
    }

    public function testOnlyNothingConfiguredCountsAsNotSetUp(): void
    {
        self::assertFalse($this->client([], '')->readiness()->isSetUp());
        self::assertFalse($this->client([], secret: '')->readiness()->isSetUp());
        // A secret someone set, but too short: printing is meant to work and doesn't.
        self::assertTrue($this->client([], secret: 'short')->readiness()->isSetUp());
        self::assertTrue($this->client([])->readiness()->isSetUp());
    }

    /**
     * A renderer swapped after readiness said yes: the answer itself is held to
     * the same rule, over a real connection.
     *
     * @param list<string> $headers
     */
    #[DataProvider('answers')]
    public function testAPdfIsOnlyTakenFromARendererThatServesTheApp(array $headers, bool $taken): void
    {
        $answer = "HTTP/1.1 200 OK\r\nContent-Type: application/pdf\r\nConnection: close\r\n"
            . implode('', array_map(static fn (string $h): string => $h . "\r\n", $headers)) . "\r\n%PDF-1.4";
        $serveOnce = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n";'
            . '$c = stream_socket_accept($s, 10); fread($c, 65536); fwrite($c, base64_decode("' . base64_encode($answer) . '"));';
        $process = proc_open([PHP_BINARY, '-r', $serveOnce], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        try {
            $url = 'http://' . trim((string) fgets($pipes[1]));
            $pdf = (new RenderServiceClient($url, self::SECRET, 10, 1024, null, self::APP, 3))->renderFlow([])->bytes;
            self::assertTrue($taken);
            self::assertSame('%PDF-1.4', $pdf);
        } catch (RenderServiceUnavailableException) {
            self::assertFalse($taken);
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    /** The new app, and a renderer one contract behind it: only the new kind of label is refused. */
    public function testAnOlderRendererPrintsEverythingButTheNewLabel(): void
    {
        $older = ['/health' => self::health('0.2.26', [1, RenderContract::ORDINARY]), '/auth-check' => [204, '']];
        self::assertTrue($this->client($older)->readiness()->isReady());

        $header = 'X-Render-Contract: 1-' . RenderContract::ORDINARY;
        self::assertSame('%PDF-1.4', $this->printsOn($header, static fn (RenderServiceClient $c): string => $c->renderFlow(['content' => []])->bytes));
        self::assertSame('%PDF-1.4', $this->printsOn($header, static fn (RenderServiceClient $c): string => $c->renderLabels(['labels' => []])->bytes));

        // Also when it is the same release by name: two builds of one release can differ.
        foreach (['0.2.26', self::APP] as $version) {
            try {
                $this->printsOn($header, static fn (RenderServiceClient $c): string => $c->renderLabels(['labels' => [], 'layout' => 'band'])->bytes, $version);
                self::fail('a plain label was taken for a banded one');
            } catch (DocumentRenderRejectedException $e) {
                self::assertSame('print_layout_unsupported', $e->reason);
                self::assertStringContainsString('Choose the plain arrangement', $e->clientMessage);
            }
        }
        self::assertSame('%PDF-1.4', $this->printsOn('X-Render-Contract: 1-9', static fn (RenderServiceClient $c): string => $c->renderLabels(['labels' => [], 'layout' => 'band'])->bytes));
    }

    /** @param \Closure(RenderServiceClient): string $print */
    private function printsOn(string $contractHeader, \Closure $print, string $version = '0.2.26'): string
    {
        $answer = "HTTP/1.1 200 OK\r\nContent-Type: application/pdf\r\nConnection: close\r\nX-Render-Core-Version: {$version}\r\n{$contractHeader}\r\n\r\n%PDF-1.4";
        $serveOnce = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n";'
            . '$c = stream_socket_accept($s, 10); fread($c, 65536); fwrite($c, base64_decode("' . base64_encode($answer) . '"));';
        $process = proc_open([PHP_BINARY, '-r', $serveOnce], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            return $print(new RenderServiceClient('http://' . trim((string) fgets($pipes[1])), self::SECRET, 10, 1024, null, self::APP));
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    /** @return array<string, array{0: list<string>, 1: bool}> */
    public static function answers(): array
    {
        return [
            'another release that serves it' => [['X-Render-Core-Version: 0.9.9', 'X-Render-Contract: 2-4'], true],
            'another release that does not' => [['X-Render-Core-Version: 0.9.9', 'X-Render-Contract: 4-4'], false],
            'another release from before contracts' => [['X-Render-Core-Version: 0.9.9'], false],
            'the same release from before contracts' => [['X-Render-Core-Version: ' . self::APP], true],
        ];
    }

    public function testARefusedSecretIsASecretMismatch(): void
    {
        $readiness = $this->client(['/health' => self::health(self::APP), '/auth-check' => [401, '{"error":"x"}']])->readiness();

        self::assertSame(RenderReadiness::SECRET_MISMATCH, $readiness->state);
        self::assertStringNotContainsString(self::SECRET, $readiness->fix . $readiness->message);
    }

    public function testTheAnswerIsCachedUntilAskedAfresh(): void
    {
        $client = $this->client(['/health' => self::health(self::APP), '/auth-check' => [204, '']]);
        $client->readiness();
        $client->readiness();
        self::assertCount(2, $this->requests);

        $client->readiness(true);
        self::assertCount(4, $this->requests);
    }
}
