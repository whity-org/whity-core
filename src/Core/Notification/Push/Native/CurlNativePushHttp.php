<?php

declare(strict_types=1);

namespace Whity\Core\Notification\Push\Native;

/**
 * {@see NativePushHttp} over curl. Apple's push service speaks only HTTP/2.
 * Only the providers' own hosts are called, and never a redirect.
 */
final class CurlNativePushHttp implements NativePushHttp
{
    public const HOSTS = ['fcm.googleapis.com', 'oauth2.googleapis.com', 'api.push.apple.com', 'api.sandbox.push.apple.com'];

    public function post(string $url, array $headers, string $body, bool $http2 = false): array
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!str_starts_with($url, 'https://') || !in_array($host, self::HOSTS, true) || !function_exists('curl_init')) {
            return ['status' => 0, 'body' => ''];
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTP_VERSION => $http2 ? CURL_HTTP_VERSION_2_0 : CURL_HTTP_VERSION_1_1,
        ]);
        \Whity\Core\Http\Outcome::done();
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ['status' => $response === false ? 0 : $status, 'body' => is_string($response) ? mb_substr($response, 0, 4000) : ''];
    }
}
