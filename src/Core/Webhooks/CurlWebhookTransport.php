<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

use Whity\Sdk\Http\Outbound\AddressPolicy;
use Whity\Sdk\Http\Outbound\HttpFailure;

/**
 * Posts a delivery (WHIT-1505, design section 46 §4, §9). The address was typed
 * by a person, so:
 *
 * - HTTPS only, with the certificate checked, and no redirect is followed;
 * - the host is looked up once, refused unless every address it has is allowed,
 *   and that same address is the one connected to;
 * - the whole call has 10 seconds, however slowly the other side answers. The
 *   SDK's StreamHttpClient limits each read, so a program that sends a byte at a
 *   time could hold a worker;
 * - what it answers is never read past a little, and never kept.
 */
final class CurlWebhookTransport implements WebhookTransport
{
    private const CONNECT_SECONDS = 5;
    private const READ_BYTES = 16384;

    public function __construct(private readonly AddressPolicy $addresses, private readonly int $seconds = 10)
    {
    }

    public function post(string $url, array $headers, string $body): WebhookAnswer
    {
        $started = hrtime(true);
        $ms = static fn (): int => (int) round((hrtime(true) - $started) / 1_000_000);
        $parts = parse_url($url);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if ($url === '' || $host === '' || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return WebhookAnswer::none(WebhookAnswer::ADDRESS, 0);
        }
        try {
            $address = $this->addresses->resolve($host);
        } catch (HttpFailure) {
            return WebhookAnswer::none(WebhookAnswer::ADDRESS, $ms());
        }
        $curl = curl_init();
        if ($curl === false) {
            return WebhookAnswer::none(WebhookAnswer::CONNECT, $ms());
        }
        $lines = [];
        foreach ($headers + ['Expect' => ''] as $name => $value) {
            $lines[] = $name . ':' . ($value === '' ? '' : ' ' . $value);
        }
        $read = 0;
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_RESOLVE => [trim($host, '[]') . ':' . ($parts['port'] ?? 443) . ':' . (str_contains($address, ':') ? '[' . $address . ']' : $address)],
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_SECONDS,
            CURLOPT_TIMEOUT => $this->seconds,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$read): int {
                $read += strlen($chunk);

                return $read > self::READ_BYTES ? 0 : strlen($chunk);
            },
        ]);
        \Whity\Core\Http\Outcome::done();
        curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($curl);

        // The answer is in once its first line is, however the rest of it ended.
        return $code > 0 ? WebhookAnswer::code($code, $ms()) : WebhookAnswer::none(match ($error) {
            CURLE_OPERATION_TIMEDOUT => WebhookAnswer::TIMEOUT,
            CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER, CURLE_SSL_CACERT => WebhookAnswer::CERTIFICATE,
            default => WebhookAnswer::CONNECT,
        }, $ms());
    }
}
