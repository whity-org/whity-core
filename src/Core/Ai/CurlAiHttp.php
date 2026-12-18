<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

/**
 * The providers' calls over curl (WHIT-1631).
 *
 * HTTPS only with the certificate checked, no redirects, a connect timeout and
 * a whole-call timeout. A streamed answer is handed on as it arrives; any other
 * answer is kept up to 1 MB. A failure names the host, never the path, a header
 * or a body, so it is safe to log.
 */
final class CurlAiHttp implements AiHttp
{
    private const CONNECT_SECONDS = 10;
    private const MAX_BODY = 1_048_576;

    public function post(string $url, array $headers, string $body, int $timeoutSeconds, ?callable $onChunk = null): AiHttpAnswer
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if ($url === '' || $host === '' || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new AiHttpFailure('Only https addresses are allowed.');
        }
        $curl = curl_init();
        if ($curl === false) {
            throw new AiHttpFailure("Could not reach {$host}.");
        }
        $lines = [];
        foreach ($headers + ['Expect' => ''] as $name => $value) {
            if (preg_match('/[\r\n]/', $name . $value) === 1) {
                throw new AiHttpFailure('A header may not hold a line break.');
            }
            $lines[] = $name . ':' . ($value === '' ? '' : ' ' . $value);
        }
        $received = [];
        $kept = '';
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_SECONDS,
            CURLOPT_TIMEOUT => max(1, $timeoutSeconds),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$received): int {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $received[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$kept, $onChunk): int {
                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                if ($onChunk !== null && $status >= 200 && $status < 300) {
                    $onChunk($chunk);

                    return strlen($chunk);
                }
                if (strlen($kept) + strlen($chunk) > self::MAX_BODY) {
                    return 0;
                }
                $kept .= $chunk;

                return strlen($chunk);
            },
        ]);
        curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($curl);
        if ($status === 0 || ($error !== 0 && $error !== CURLE_WRITE_ERROR)) {
            throw new AiHttpFailure(
                $error === CURLE_OPERATION_TIMEDOUT ? "No answer from {$host} in time." : "Could not reach {$host}.",
                $error === CURLE_OPERATION_TIMEDOUT,
            );
        }

        return new AiHttpAnswer($status, $kept, $received);
    }
}
