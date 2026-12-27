<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Observability\BrowserError;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;

/**
 * Errors in people's browsers, for the operator's error list (WHIT-1765). Open, because
 * pages break for people who are not signed in too. It writes nothing but
 * {@see BrowserError}'s fixed shape, and answers nothing.
 */
final class BrowserErrorsApiHandler
{
    private const MAX_BODY = 8192;

    /** @param \Closure(BrowserError): void $record */
    public function __construct(
        private readonly SharedStoreInterface $store,
        private readonly \Closure $record,
    ) {
    }

    /** @param array<string, string> $params */
    public function report(Request $request, array $params = []): Response
    {
        try {
            $ip = ClientIp::fromRequest($request);
            $limited = ($ip === null || $ip === '' ? null : RateLimits::browserErrorsPerAddress()->take($this->store, 'browser_errors:' . ClientIp::countingKey($ip)))
                ?? RateLimits::browserErrorsAltogether()->take($this->store, 'browser_errors:all');
            if ($limited !== null) {
                return $limited;
            }
            $body = $request->getBody();
            $error = strlen($body) > self::MAX_BODY ? null : BrowserError::fromReport(json_decode($body, true));
            if ($error === null) {
                return Response::error('Not an error report.', 422);
            }
            ($this->record)($error);
        } catch (\Exception $e) {
            // The person's page already broke once; it hears nothing about this.
            ScrubbedErrorLog::failure('[BrowserErrorsApiHandler] report failed', $e);
        }

        return new Response(204, '');
    }
}
