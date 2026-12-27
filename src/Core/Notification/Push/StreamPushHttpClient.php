<?php

declare(strict_types=1);

namespace Whity\Core\Notification\Push;

use Whity\Core\Http\HttpFetcher;

/**
 * The push client on PHP streams, no HTTP library (WHIT-1074).
 *
 * The endpoint was checked when it was stored (a known push service, https);
 * it is checked again here to resolve only to public addresses, with no
 * redirects and TLS verification on, the same guard {@see HttpFetcher} puts in
 * front of every URL the server fetches.
 */
final class StreamPushHttpClient implements PushHttpClient
{
    public function __construct(private readonly int $timeoutSeconds = 10)
    {
    }

    public function post(string $url, array $headers, string $body): int
    {
        $parts = parse_url($url);
        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return 0;
        }
        $host = (string) ($parts['host'] ?? '');
        $bare = trim($host, '[]');
        if ($bare === '') {
            return 0;
        }
        // #2564: resolve once through AddressPolicy and pin the validated IP
        // into the connection URL so DNS rebinding cannot occur between check
        // and connect.
        try {
            $address = \Whity\Sdk\Http\Outbound\AddressPolicy::publicOnly()->resolve($bare);
        } catch (\Whity\Sdk\Http\Outbound\HttpFailure) {
            return 0;
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $target = str_contains($address, ':') ? '[' . $address . ']' : $address;
        $at = strpos($url, $host, strlen('https://'));
        if ($at === false) {
            return 0;
        }
        $pinnedUrl = substr($url, 0, $at) . $target . substr($url, $at + strlen($host));
        $hostHeader = (str_contains($bare, ':') ? '[' . $bare . ']' : $bare) . $port;

        $lines = ['Host: ' . $hostHeader];
        foreach ($headers + ['Content-Length' => (string) strlen($body)] as $name => $value) {
            if (strtolower($name) === 'host') {
                continue;
            }
            $lines[] = $name . ': ' . str_replace(["\r", "\n"], '', $value);
        }
        $context = stream_context_create([
            'http' => [
                'method'          => 'POST',
                'header'          => implode("\r\n", $lines),
                'content'         => $body,
                'timeout'         => $this->timeoutSeconds,
                'ignore_errors'   => true,
                'follow_location' => 0,
                'max_redirects'   => 0,
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
                'peer_name'        => $bare,
                'SNI_enabled'      => true,
            ],
        ]);

        \Whity\Core\Http\Outcome::done();
        $result = @file_get_contents($pinnedUrl, false, $context, 0, 65536);
        if ($result === false) {
            return 0;
        }
        // Filled by the stream wrapper on any completed response; with
        // ignore_errors a 4xx/5xx still completes, so its status is read too.
        $responseHeaders = $http_response_header;

        return self::status($responseHeaders);
    }

    /** @param list<string> $headers */
    private static function status(array $headers): int
    {
        $status = 0;
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return $status;
    }
}
