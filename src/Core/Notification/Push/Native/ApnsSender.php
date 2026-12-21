<?php

declare(strict_types=1);

namespace Whity\Core\Notification\Push\Native;

use Firebase\JWT\JWT;

/**
 * Push to iPhones through Apple's push service, with a token key (WHIT-1594).
 *
 * `WHITY_APNS_KEY_FILE` (the .p8 key, mounted read-only), `WHITY_APNS_KEY_ID`,
 * `WHITY_APNS_TEAM_ID` and `WHITY_APNS_TOPIC` (the app's bundle id);
 * `WHITY_APNS_SANDBOX=1` for development builds. Without them, Apple's service
 * is off and iPhones get nothing. The signed provider token is kept in memory
 * and made again every 50 minutes, as Apple asks.
 */
final class ApnsSender implements NativePushSender
{
    private ?string $providerToken = null;
    private int $tokenAt = 0;

    /** @param \Closure(): int|null $clock */
    public function __construct(
        private readonly string $keyFile,
        private readonly string $keyId,
        private readonly string $teamId,
        private readonly string $topic,
        private readonly bool $sandbox,
        private readonly NativePushHttp $http,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** @param array<string, mixed> $env */
    public static function fromEnv(array $env, NativePushHttp $http): self
    {
        $get = static fn (string $name): string => trim((string) ($env[$name] ?? getenv($name) ?: ''));

        return new self(
            $get('WHITY_APNS_KEY_FILE'),
            $get('WHITY_APNS_KEY_ID'),
            $get('WHITY_APNS_TEAM_ID'),
            $get('WHITY_APNS_TOPIC'),
            in_array(strtolower($get('WHITY_APNS_SANDBOX')), ['1', 'true', 'yes'], true),
            $http,
        );
    }

    public function provider(): string
    {
        return 'apns';
    }

    public function configured(): bool
    {
        return $this->keyFile !== '' && is_readable($this->keyFile)
            && preg_match('/^[A-Z0-9]{10}$/', $this->keyId) === 1
            && preg_match('/^[A-Z0-9]{10}$/', $this->teamId) === 1
            && preg_match('/^[A-Za-z0-9.-]{3,155}$/', $this->topic) === 1;
    }

    public function send(array $device, array $push): string
    {
        if (preg_match('/^[0-9a-fA-F]{32,200}$/', $device['token']) !== 1) {
            return self::GONE;
        }
        $jwt = $this->providerToken();
        if ($jwt === null) {
            return self::FAILED;
        }
        // A client's own build (later) has its own bundle id; until then every device is Whity's app.
        $topic = $device['app_id'] !== '' && preg_match('/^[A-Za-z0-9.-]{3,155}$/', $device['app_id']) === 1 ? $device['app_id'] : $this->topic;
        $alert = ['title' => $push['title']];
        if ($push['body'] !== '') {
            $alert['body'] = $push['body'];
        }
        $body = [
            'aps' => [
                'alert' => $alert,
                'sound' => 'default',
                'thread-id' => $push['tag'],
            ],
            'tenant_id' => $push['tenant_id'],
        ];
        // WHIT-1607: the kind and the id let the app fetch the rest (event: the
        // public event by the feed's name, WHIT-1600); a private
        // push carries nothing else of what it is about.
        if ($push['url'] !== '') {
            $body['url'] = $push['url'];
        }
        foreach (['type', 'id', 'event', 'pairing'] as $key) {
            if (($push[$key] ?? '') !== '') {
                $body[$key] = (string) $push[$key];
            }
        }
        if (($push['private'] ?? false) === true) {
            $body['private'] = true;
        }
        $host = $this->sandbox ? 'https://api.sandbox.push.apple.com' : 'https://api.push.apple.com';
        $response = $this->http->post($host . '/3/device/' . $device['token'], [
            'authorization' => 'bearer ' . $jwt,
            'apns-topic' => $topic,
            'apns-push-type' => 'alert',
            'apns-priority' => $push['urgent'] ? '10' : '5',
            'apns-collapse-id' => $push['tag'],
            'apns-expiration' => (string) ($this->now() + 86400),
            'content-type' => 'application/json',
        ], (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true);

        return self::outcome($response['status'], $response['body']);
    }

    /**
     * What Apple's answer means for the device.
     *
     * @return self::SENT|self::GONE|self::RETRY|self::FAILED
     */
    public static function outcome(int $status, string $body): string
    {
        if ($status === 200) {
            return self::SENT;
        }
        if ($status === 410 || ($status === 400 && (str_contains($body, 'BadDeviceToken') || str_contains($body, 'DeviceTokenNotForTopic')))) {
            return self::GONE;
        }
        if ($status === 0 || $status === 429 || $status >= 500) {
            return self::RETRY;
        }

        return self::FAILED;
    }

    private function providerToken(): ?string
    {
        $now = $this->now();
        if ($this->providerToken !== null && $now - $this->tokenAt < 50 * 60) {
            return $this->providerToken;
        }
        $key = is_readable($this->keyFile) ? file_get_contents($this->keyFile) : false;
        if (!is_string($key) || $key === '') {
            return null;
        }
        try {
            $this->providerToken = JWT::encode(['iss' => $this->teamId, 'iat' => $now], $key, 'ES256', $this->keyId);
        } catch (\Throwable) {
            return null;
        }
        $this->tokenAt = $now;

        return $this->providerToken;
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
