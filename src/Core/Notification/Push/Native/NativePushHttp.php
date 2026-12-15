<?php

declare(strict_types=1);

namespace Whity\Core\Notification\Push\Native;

/**
 * How a native push leaves the server (WHIT-1594). The real one is
 * {@see CurlNativePushHttp}; tests hand in a recording one, so nothing is sent
 * to Google or Apple from a test.
 */
interface NativePushHttp
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string} status 0 when the service could not be reached
     */
    public function post(string $url, array $headers, string $body, bool $http2 = false): array;
}
