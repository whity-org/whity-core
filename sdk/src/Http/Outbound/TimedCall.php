<?php

declare(strict_types=1);

namespace Whity\Sdk\Http\Outbound;

/**
 * One request over curl with a limit for the whole call.
 *
 * PHP's own streams limit each read only, so a server that sends a byte now and
 * then could hold the process for as long as it likes, in the headers too.
 *
 * It connects to the address it is given, follows no redirect, uses no proxy
 * and checks the certificate against the host in the URL.
 *
 * @internal Use {@see StreamHttpClient}.
 */
final class TimedCall
{
    /** A slow but honest answer may take this many times the wait for one part of it. */
    public const WHOLE_CALL = 3;

    public static function possible(): bool
    {
        return function_exists('curl_init');
    }

    /**
     * @param list<string> $headers Whole lines, already checked.
     * @param string|null  $address The checked address to connect to; null looks the host up.
     * @param int          $seconds How long to wait for the connection and for the next part of the answer.
     * @return array{lines: list<string>, body: string, timed_out: bool}|null Null when nothing usable came.
     *         `body` holds at most `$maxBytes`.
     */
    public static function send(
        string $method,
        string $url,
        #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] ?string $body,
        ?string $address,
        int $seconds,
        int $maxBytes,
        bool $allowHttp = false,
    ): ?array {
        $curl = curl_init();
        if ($curl === false || $url === '' || $method === '') {
            return null;
        }
        $lines = [];
        $answer = '';
        $full = false;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            // Curl adds these two by itself; the caller did not ask for them.
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:', 'Connection: close'],
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_PROTOCOLS => $allowHttp ? CURLPROTO_HTTPS | CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => $seconds,
            CURLOPT_TIMEOUT => $seconds * self::WHOLE_CALL,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => $seconds,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$lines): int {
                if (trim($line) !== '') {
                    $lines[] = rtrim($line, "\r\n");
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$answer, &$full, $maxBytes): int {
                $answer .= substr($chunk, 0, $maxBytes - strlen($answer));
                $full = strlen($answer) >= $maxBytes;

                // Anything but the chunk's own length ends the call.
                return $full ? 0 : strlen($chunk);
            },
        ];
        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if ($address !== null) {
            // For whatever host and port the URL names, however it is spelled.
            $options[CURLOPT_CONNECT_TO] = ['::' . (str_contains($address, ':') ? '[' . $address . ']' : $address) . ':'];
        }
        curl_setopt_array($curl, $options);
        $done = curl_exec($curl) !== false;
        if (!$done && !$full) {
            return curl_errno($curl) === CURLE_OPERATION_TIMEDOUT ? ['lines' => [], 'body' => '', 'timed_out' => true] : null;
        }

        return ['lines' => $lines, 'body' => $answer, 'timed_out' => false];
    }
}
