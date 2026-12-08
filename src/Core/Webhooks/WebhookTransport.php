<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

/** How a delivery leaves the server; tests answer from a script. */
interface WebhookTransport
{
    /** @param array<string, string> $headers */
    public function post(string $url, array $headers, string $body): WebhookAnswer;
}
