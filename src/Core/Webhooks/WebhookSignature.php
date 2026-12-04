<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

/**
 * Standard Webhooks signing (standardwebhooks.com; design section 46 §4): the
 * receiver works out the same HMAC from the id, the time and the body, and
 * knows the delivery is ours and unchanged.
 */
final class WebhookSignature
{
    private const PREFIX = 'whsec_';

    public static function newSecret(): string
    {
        return self::PREFIX . base64_encode(random_bytes(32));
    }

    /**
     * One signature for each live secret, so a receiver with either can check it.
     *
     * @param list<string> $secrets
     * @return array<string, string>
     */
    public static function headers(string $messageId, int $timestamp, string $body, array $secrets): array
    {
        $signatures = array_map(
            static fn (string $secret): string => 'v1,' . base64_encode(hash_hmac('sha256', $messageId . '.' . $timestamp . '.' . $body, self::key($secret), true)),
            $secrets,
        );

        return [
            'webhook-id' => $messageId,
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => implode(' ', $signatures),
        ];
    }

    private static function key(string $secret): string
    {
        $key = str_starts_with($secret, self::PREFIX) ? base64_decode(substr($secret, strlen(self::PREFIX)), true) : false;

        return $key === false || $key === '' ? throw new \InvalidArgumentException('Not a webhook secret') : $key;
    }
}
