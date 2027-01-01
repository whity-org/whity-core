<?php

declare(strict_types=1);

namespace Whity\Core\Document\Render;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\CoreVersion;

/**
 * Internal HTTP client for the `whity_render` microservice (ADR 0012 /
 * WC-docdesigner Track 2): POSTs the assembled render payload
 * (`{template, dataRows, sheet, blocks}`) to the service's `POST /render` and
 * returns the raw PDF bytes.
 *
 * Uses the codebase's established `file_get_contents` + `stream_context` idiom
 * (mirrors {@see \Whity\Storage\S3\StreamObjectHttpTransport}) rather than curl
 * or a new Composer HTTP-client dependency. Like that transport, this
 * deliberately applies NO public-IP/SSRF guard (unlike
 * {@see \Whity\Core\Http\HttpFetcher}) — the target is OPERATOR-configured
 * internal infrastructure (the `RENDER_SERVICE_URL` env var, typically the
 * `render` compose service's in-network address), not user input.
 *
 * Every failure mode — connection refused (service/profile not running),
 * DNS failure, timeout, non-200 status, or a 200 body that does not look like
 * a PDF — is normalised to {@see RenderServiceUnavailableException}. The
 * caller (the document renderers) catches this and returns a generic 503;
 * the real reason is logged here (server-side only) via error_log, never
 * leaked to the client (WC-186).
 */
final class RenderServiceClient implements RenderServiceClientInterface, PageImagesInterface
{
    /** Largest error body {@see clientErrorFrom()} will even parse. */
    private const MAX_ERROR_BODY_BYTES = 8192;

    /** Longest relayed sentence. A field name and a rule, not a document. */
    private const MAX_ERROR_CHARS = 500;

    /** How long a READY answer is trusted before the service is asked again. */
    private const READY_TTL_SECONDS = 60;

    /**
     * How long a NOT-ready answer is trusted. Short, so a renderer that comes
     * up after the app is picked up within seconds, without a restart.
     */
    private const NOT_READY_TTL_SECONDS = 10;

    /** Ceiling on each readiness request. A health check must not hang a print. */
    private const PROBE_TIMEOUT_SECONDS = 2;

    /**
     * Readiness answers, per base URL, secret, app version and contract, shared by every
     * client in this process. In FrankenPHP worker mode one process serves many
     * requests, so this is what keeps the check off the hot path.
     *
     * @var array<string, array{0: int, 1: RenderReadiness}>
     */
    private static array $readinessCache = [];

    /** @var \Closure(string, array<string, string>, int): (array{0: int, 1: string}|null) */
    private readonly \Closure $httpGet;

    /**
     * @param (\Closure(string, array<string, string>, int): (array{0: int, 1: string}|null))|null $httpGet
     *        GET transport for the readiness check: url, headers and timeout in;
     *        status and body out, or null when nothing answered. Tests replace it.
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $sharedSecret,
        private readonly int $timeoutSeconds = 30,
        private readonly int $maxBytes = 52428800, // 50 MiB PDF read cap
        ?\Closure $httpGet = null,
        private readonly string $appVersion = CoreVersion::VERSION,
        private readonly int $appContract = RenderContract::CURRENT,
    ) {
        $this->httpGet = $httpGet ?? self::defaultGet(...);
    }

    /** Forgets every cached readiness answer. For tests. */
    public static function resetReadinessCache(): void
    {
        self::$readinessCache = [];
    }

    public function readiness(bool $fresh = false): RenderReadiness
    {
        $key = hash('sha256', $this->baseUrl . "\0" . $this->sharedSecret . "\0" . $this->appVersion . "\0" . $this->appContract);
        $now = time();
        if (!$fresh && isset(self::$readinessCache[$key]) && self::$readinessCache[$key][0] > $now) {
            return self::$readinessCache[$key][1];
        }

        $readiness = $this->probe();
        $ttl = $readiness->isReady() ? self::READY_TTL_SECONDS : self::NOT_READY_TTL_SECONDS;
        self::$readinessCache[$key] = [$now + $ttl, $readiness];

        return $readiness;
    }

    /**
     * Asks the service, in the order an operator fixes things: is there a URL
     * and a secret, does anything answer, does it print what this app expects
     * ({@see RenderContract::accepts()}), and does it take this app's secret.
     *
     * The contract is asked before the secret on purpose: a render image from
     * before WHIT-1001 has no `/auth-check`, and "wrong version" is the true and
     * more useful answer for it.
     */
    private function probe(): RenderReadiness
    {
        $app = $this->appVersion;
        if (trim($this->baseUrl) === '') {
            return RenderReadiness::notConfigured($app);
        }
        if (strlen($this->sharedSecret) < RenderReadiness::MIN_SECRET_LENGTH) {
            return RenderReadiness::secretMissing($app, $this->sharedSecret !== '');
        }

        $base = rtrim($this->baseUrl, '/');
        $health = ($this->httpGet)($base . '/health', [], self::PROBE_TIMEOUT_SECONDS);
        if ($health === null || $health[0] !== 200) {
            error_log('[RenderServiceClient] readiness: GET ' . $base . '/health did not answer 200');

            return RenderReadiness::unreachable($app, $base);
        }

        $decoded = json_decode($health[1], true);
        $reported = is_array($decoded) && is_string($decoded['core_version'] ?? null) && $decoded['core_version'] !== ''
            ? $decoded['core_version']
            : null;
        $contract = RenderContract::fromHealth(is_array($decoded) ? $decoded : []);
        if (!$contract->accepts($this->appContract, $app, $reported)) {
            error_log('[RenderServiceClient] readiness: render service reports core ' . ($reported ?? 'unknown')
                . ', render contract ' . $contract->describe() . '; app is ' . $app . ', contract ' . $this->appContract);

            return RenderReadiness::versionMismatch($app, $reported, $contract, $this->appContract);
        }

        $auth = ($this->httpGet)($base . '/auth-check', ['X-Render-Secret' => $this->sharedSecret], self::PROBE_TIMEOUT_SECONDS);
        if ($auth === null) {
            return RenderReadiness::unreachable($app, $base);
        }
        if ($auth[0] === 401 || $auth[0] === 403) {
            error_log('[RenderServiceClient] readiness: render service refused the shared secret');

            return RenderReadiness::secretMismatch($app, $reported);
        }
        if ($auth[0] < 200 || $auth[0] >= 300) {
            error_log('[RenderServiceClient] readiness: GET ' . $base . '/auth-check answered HTTP ' . $auth[0]);

            return RenderReadiness::unreachable($app, $base);
        }

        return RenderReadiness::ready($app, $reported, $contract->current);
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: string}|null
     */
    private static function defaultGet(string $url, array $headers, int $timeout): ?array
    {
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name . ': ' . $value . "\r\n";
        }
        $context = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'header'          => $lines,
                'timeout'         => $timeout,
                'ignore_errors'   => true,
                'max_redirects'   => 0,
                'follow_location' => 0,
            ],
        ]);
        $http_response_header = [];
        $body = @file_get_contents($url, false, $context, 0, 65536);
        /** @var list<string> $responseLines */
        $responseLines = $http_response_header;
        if ($responseLines === []) {
            return null;
        }

        return [self::parseStatus($responseLines), is_string($body) ? $body : ''];
    }

    /** A failed print means a cached "ready" may be stale: ask again next time. */
    private function forgetReadiness(): void
    {
        self::$readinessCache = [];
    }

    /**
     * Whether this client is USABLE: a non-empty base URL and a shared secret
     * of at least 32 chars (the project's minimum-secret-length rule). A
     * caller should treat an unusable client the same as "render disabled" —
     * calling {@see render()} anyway still fails safely, but checking this
     * first avoids even attempting the request and lets the handler log a
     * clearer diagnostic.
     */
    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && strlen($this->sharedSecret) >= 32;
    }

    /**
     * The flowing mode: POST to `/render/flow` and return the bytes together
     * with the page counts the service reports in its response headers.
     *
     * @param array<string, mixed> $payload {page, direction, content, ...}
     * @throws RenderServiceUnavailableException On any transport failure, a
     *         non-200 response, or a 200 body that is not a PDF.
     */
    public function renderFlow(array $payload): RenderedDocument
    {
        // Columns and a code in the letterhead print in an older way on an older
        // renderer, rather than not at all.
        $older = RenderContract::neededBy($payload) >= 10 ? RenderContract::forOlder($payload) : null;
        $simplified = $older !== null && $this->servesLessThan(10, false);
        try {
            [$pdf, $lines] = $this->postForPdf('/render/flow', $simplified ? $older : $payload);
        } catch (DocumentRenderRejectedException $e) {
            // The renderer was swapped for an older one since it was last asked.
            if ($older === null || $simplified || !$this->servesLessThan(10, true)) {
                throw $e;
            }
            $simplified = true;
            [$pdf, $lines] = $this->postForPdf('/render/flow', $older);
        }

        return new RenderedDocument(
            $pdf,
            self::headerInt($lines, 'x-render-page-count'),
            self::headerInt($lines, 'x-render-front-matter-pages'),
            simplified: $simplified,
        );
    }

    /** Whether a renderer that is ready to print is older than `$contract`. */
    private function servesLessThan(int $contract, bool $fresh): bool
    {
        $readiness = $this->readiness($fresh);

        return $readiness->isReady() && ($readiness->contract ?? 0) < $contract;
    }

    /**
     * Label sheets (E.43): POST to `/render/labels`; the sheet count and how
     * many labels were cut at their edge come back as headers.
     *
     * @param array<string, mixed> $payload {sheet, grid, labels, ...}
     * @throws RenderServiceUnavailableException
     */
    public function renderLabels(array $payload): RenderedDocument
    {
        [$pdf, $lines] = $this->postForPdf('/render/labels', $payload);

        return new RenderedDocument(
            $pdf,
            self::headerInt($lines, 'x-render-page-count'),
            0,
            self::headerInt($lines, 'x-render-labels-clipped'),
        );
    }

    /**
     * Pictures of a PDF's pages (WHIT-2155): POST to `/render/images`. The service
     * is asked first whether it can: one from before this has no such route,
     * and goes on making PDFs as always.
     */
    public function pageImages(string $pdf, int $dpi, bool $roll): ?PageImages
    {
        if (!$this->isConfigured()) {
            throw new RenderServiceUnavailableException('RenderServiceClient is not configured');
        }
        $base = rtrim($this->baseUrl, '/');
        $health = ($this->httpGet)($base . '/health', [], self::PROBE_TIMEOUT_SECONDS);
        if ($health === null || $health[0] !== 200) {
            throw new RenderServiceUnavailableException('GET ' . $base . '/health did not answer 200');
        }
        $says = json_decode($health[1], true);
        if (!is_array($says) || !is_array($says['features'] ?? null) || !in_array('images', $says['features'], true)) {
            return null;
        }

        $http_response_header = [];
        $raw = @file_get_contents($base . '/render/images?dpi=' . $dpi . '&trim=' . ($roll ? '1' : '0'), false, stream_context_create(['http' => [
            'method'          => 'POST',
            'header'          => "Content-Type: application/pdf\r\nX-Render-Secret: " . $this->sharedSecret . "\r\n",
            'content'         => $pdf,
            'timeout'         => $this->timeoutSeconds,
            'ignore_errors'   => true,
            'max_redirects'   => 0,
            'follow_location' => 0,
        ]]), 0, max(0, $this->maxBytes));
        /** @var list<string> $lines */
        $lines = $http_response_header;
        $status = self::parseStatus($lines);
        if ($status === 422) {
            throw DocumentRenderRejectedException::because(self::clientErrorFrom((string) $raw) ?? 'The render service refused this PDF');
        }
        if ($status !== 200 || !is_string($raw) || !str_starts_with($raw, 'WPG1')) {
            ScrubbedErrorLog::write('[RenderServiceClient] POST /render/images failed with HTTP ' . $status);
            throw new RenderServiceUnavailableException('Render service returned HTTP ' . $status . ' for page images');
        }

        return new PageImages($raw, self::headerInt($lines, 'x-render-page-count'), self::headerInt($lines, 'x-render-width-mm'));
    }

    /**
     * The transport both modes share: encode, POST, and refuse anything that
     * is not a 200 carrying a PDF.
     *
     * Returns the bytes AND the raw response header lines, because the flowing
     * mode's page counts arrive as headers and the fixed-canvas mode's do not
     * exist — reading them here, once, keeps a single place that knows how the
     * service answers.
     *
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: list<string>}
     * @throws RenderServiceUnavailableException
     * @throws DocumentRenderRejectedException When the service refuses the document.
     */
    private function postForPdf(string $path, array $payload): array
    {
        if (!$this->isConfigured()) {
            throw new RenderServiceUnavailableException(
                'RenderServiceClient is not configured (missing RENDER_SERVICE_URL / RENDER_SHARED_SECRET, or the secret is under 32 chars)'
            );
        }

        // A sign or an area code stays with its number in an Arabic line (contract 6).
        $body = json_encode($payload + ['signedNumbers' => true], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            throw new RenderServiceUnavailableException('Failed to encode the render payload as JSON: ' . json_last_error_msg());
        }

        $url = rtrim($this->baseUrl, '/') . $path;
        $headerLines = "Content-Type: application/json\r\n"
            . "Accept: application/pdf\r\n"
            . 'X-Render-Secret: ' . $this->sharedSecret . "\r\n";

        $context = stream_context_create([
            'http' => [
                'method'          => 'POST',
                'header'          => $headerLines,
                'content'         => $body,
                'timeout'         => $this->timeoutSeconds,
                'ignore_errors'   => true, // read the body on 4xx/5xx instead of failing
                'max_redirects'   => 0,
                'follow_location' => 0,
            ],
        ]);

        // Pre-declare so it is always defined; the stream wrapper overwrites it
        // in the local scope with the response header lines after the fetch.
        $http_response_header = [];
        $raw = @file_get_contents($url, false, $context, 0, max(0, $this->maxBytes));
        /** @var list<string> $lines */
        $lines = $http_response_header;

        if (!is_string($raw) && $lines === []) {
            error_log('[RenderServiceClient] request failed: POST ' . $url . ' (connection/transport error)');
            $this->forgetReadiness();
            throw new RenderServiceUnavailableException('POST ' . $url . ' failed (connection/transport error)');
        }

        $status = self::parseStatus($lines);

        // A 422 is the CALLER's problem, and it is the only status where the
        // service's own words are worth more than ours.
        //
        // Every other non-200 stays "unavailable". This one does not, because
        // collapsing it there tells a caller who sent an unacceptable payload to
        // retry a request that can never succeed — a 503 "temporarily
        // unavailable" for a permanent, entirely fixable fault, with the sentence
        // naming the offending field discarded on this line. The flowing mode
        // makes that acute: `POST /render/flow` validates a whole content TREE
        // (block types, heading levels, table row shapes, figure `data:` URIs,
        // front-matter kinds) and answers `"content[3].level" must be a whole
        // number 1-6`. Nothing core knows can reconstruct that string, and the
        // alternative — a second copy of those rules in PHP — is two validators
        // that drift, which is how this repository has already shipped a limit
        // enforced in one place and not the other.
        //
        // WHAT IS RELAYED IS BOUNDED ON PURPOSE (WC-186). Only a 422, only the
        // `error` STRING of a JSON body, and only up to a sane length: these are
        // strings authored in render-service/src/{limits,flow/document}.js to be
        // read by a caller, not wrapped internal errors. A 422 with any other
        // body shape falls through to the generic rejection rather than
        // forwarding whatever arrived.
        if ($status === 422) {
            error_log('[RenderServiceClient] render service rejected the payload (422) for POST ' . $url);

            throw DocumentRenderRejectedException::because(
                self::clientErrorFrom(is_string($raw) ? $raw : '')
                    ?? 'The render service rejected this payload'
            );
        }

        if ($status !== 200) {
            error_log('[RenderServiceClient] render service returned HTTP ' . $status . ' for POST ' . $url);
            $this->forgetReadiness();
            throw new RenderServiceUnavailableException('Render service returned HTTP ' . $status);
        }

        // A renderer of another contract may print another layout. Readiness is
        // cached for a minute, so a renderer swapped in between checks is caught
        // here, on the answer itself, by the same rule (WHIT-1001, WHIT-1720).
        // An image too old to send any header was refused by readiness already.
        $renderVersion = self::headerString($lines, 'x-render-core-version');
        $contract = RenderContract::fromHeader(self::headerString($lines, RenderContract::HEADER));
        if (($renderVersion !== null || $contract->current !== null)
            && !$contract->accepts($this->appContract, $this->appVersion, $renderVersion)) {
            $was = 'core ' . ($renderVersion ?? 'unknown') . ', render contract ' . $contract->describe();
            error_log('[RenderServiceClient] render service answered as ' . $was . '; app is ' . $this->appVersion
                . ', contract ' . $this->appContract . '; PDF refused');
            $this->forgetReadiness();
            throw new RenderServiceUnavailableException('Render service is ' . $was . ', app is ' . $this->appVersion);
        }
        // It prints this app's ordinary documents but not this one: say which
        // part, and leave every other print alone.
        $needed = RenderContract::neededBy($payload);
        if ($needed > RenderContract::ORDINARY && ($contract->current ?? 0) < $needed) {
            ScrubbedErrorLog::write('[RenderServiceClient] this payload needs render contract ' . $needed . '; the render service serves '
                . $contract->describe() . '; PDF refused');
            throw DocumentRenderRejectedException::because(
                $needed === 9
                    ? 'The print service here is older than this app and cannot print labels with a dark band yet. Choose the '
                        . 'plain arrangement, or ask the person who runs this server to update the print service.'
                    : 'The print service here is older than this app and cannot print this layout yet. Ask the person who '
                        . 'runs this server to update the print service.',
                'print_layout_unsupported',
            );
        }

        if (!is_string($raw) || !str_starts_with($raw, '%PDF-')) {
            error_log('[RenderServiceClient] render service returned a 200 response that is not a PDF');
            throw new RenderServiceUnavailableException('Render service response does not look like a PDF');
        }

        return [$raw, $lines];
    }

    /**
     * The client-safe sentence out of a render-service error body, or null when
     * the body is not the shape this service documents.
     *
     * Null rather than a best-effort excerpt: an unrecognised body is, by
     * definition, not a string anyone wrote for a caller, and forwarding it
     * would be the leak WC-186 forbids. The length cap is the same reasoning
     * applied to a body that IS the right shape but has grown unreasonably —
     * a validator naming a field needs a sentence, not a kilobyte.
     */
    private static function clientErrorFrom(string $body): ?string
    {
        if ($body === '' || strlen($body) > self::MAX_ERROR_BODY_BYTES) {
            return null;
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !is_string($decoded['error'] ?? null)) {
            return null;
        }

        $message = trim($decoded['error']);

        return $message === '' ? null : mb_substr($message, 0, self::MAX_ERROR_CHARS);
    }

    /**
     * A non-negative integer response header, or 0 when it is absent or not a
     * number.
     *
     * Zero rather than null on purpose: every caller of this wants a count to
     * store, and "the service did not say" and "the service said nothing was
     * produced" are the same non-answer as far as a stored page count goes.
     *
     * @param list<string> $lines Raw response header lines.
     */
    private static function headerInt(array $lines, string $name): int
    {
        $needle = strtolower($name) . ':';
        foreach ($lines as $line) {
            if (!str_starts_with(strtolower($line), $needle)) {
                continue;
            }
            $value = trim(substr($line, strlen($needle)));
            if (preg_match('/^\d+$/', $value) === 1) {
                return (int) $value;
            }
        }

        return 0;
    }

    /**
     * A response header's trimmed value, or null when it is absent or empty.
     *
     * @param list<string> $lines Raw response header lines.
     */
    private static function headerString(array $lines, string $name): ?string
    {
        $needle = strtolower($name) . ':';
        foreach ($lines as $line) {
            if (str_starts_with(strtolower($line), $needle)) {
                $value = trim(substr($line, strlen($needle)));

                return $value === '' ? null : $value;
            }
        }

        return null;
    }

    /**
     * @param list<string> $lines Raw response header lines ($http_response_header).
     */
    private static function parseStatus(array $lines): int
    {
        $status = 0;
        foreach ($lines as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                // A redirect chain would reset this; max_redirects=0 keeps one status.
                $status = (int) $m[1];
            }
        }

        return $status;
    }
}
