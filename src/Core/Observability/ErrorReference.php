<?php

declare(strict_types=1);

namespace Whity\Core\Observability;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\Http\StreamedResponse;

/**
 * The reference a 500 gives a person to quote to support (TplSystemStates).
 *
 * Many handlers catch their own failure and answer 5xx themselves, so the kernel
 * adds the reference to whatever comes out rather than each one doing it. It goes
 * in the JSON body and a header, and in one log line beside the handler's own
 * message, so support can find the request from what the person copied.
 *
 * The body says nothing new: a short random value that means something only next
 * to the server's log.
 */
final class ErrorReference
{
    public const HEADER = 'X-Error-Reference';

    /** The `details.reason` of a plugin page that broke. Its sentence is in the person's language. */
    public const PLUGIN_FAULT = 'plugin_fault';

    /** Four bytes, so it reads like `7f3a-91c2` on the phone to support. */
    public static function mint(): string
    {
        $hex = bin2hex(random_bytes(4));

        return substr($hex, 0, 4) . '-' . substr($hex, 4);
    }

    /**
     * @param (\Closure(string, ?string): void)|null $record Puts the failure on the error list:
     *        the reference, and what the handler said went wrong (WHIT-1761).
     */
    public static function attach(Response $response, Request $request, ?\Closure $record = null): Response
    {
        if ($response->getStatusCode() < 500 || $response instanceof StreamedResponse) {
            return $response;
        }

        $reference = self::mint();
        // The path only: a query string can carry a token.
        error_log(sprintf(
            '[%s] %d %s %s',
            $reference,
            $response->getStatusCode(),
            $request->getMethod(),
            (string) parse_url($request->getPath(), PHP_URL_PATH)
        ));

        $withHeader = $response->withHeaders([self::HEADER => $reference]);

        // Decoded as objects, so an empty `{}` inside stays one.
        $decoded = json_decode($response->getBody());
        if ($record !== null) {
            $said = $decoded instanceof \stdClass ? ($decoded->error ?? null) : null;
            // One bug is one entry on the list, whatever language the person reads.
            if ($decoded instanceof \stdClass && ($decoded->details->reason ?? null) === self::PLUGIN_FAULT) {
                $said = 'Internal plugin error';
            }
            try {
                $record($reference, is_string($said) ? $said : null);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[' . $reference . '] could not be put on the error list', $e);
            }
        }
        if (!$decoded instanceof \stdClass) {
            return $withHeader;
        }
        $decoded->reference = $reference;

        return new Response(
            $response->getStatusCode(),
            (string) json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $withHeader->getHeaders()
        );
    }
}
