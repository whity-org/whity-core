<?php

declare(strict_types=1);

namespace Whity\Core\Notification\Push\Native;

use Firebase\JWT\JWT;

/**
 * Push to Android phones through Firebase Cloud Messaging, HTTP v1
 * (WHIT-1594).
 *
 * The server signs in as a Google service account: `WHITY_FCM_PROJECT_ID` and
 * `WHITY_FCM_CREDENTIALS`, the path of the account's JSON key, mounted
 * read-only. The key never leaves the server; the short-lived access token it
 * gets is kept in memory only. Without both, FCM is off and Android phones get
 * nothing (the person still has their Inbox and email).
 */
final class FcmSender implements NativePushSender
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private ?string $accessToken = null;
    private int $accessUntil = 0;

    /** @param \Closure(): int|null $clock */
    public function __construct(
        private readonly string $projectId,
        private readonly string $credentialsPath,
        private readonly NativePushHttp $http,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** @param array<string, mixed> $env */
    public static function fromEnv(array $env, NativePushHttp $http): self
    {
        return new self(
            trim((string) ($env['WHITY_FCM_PROJECT_ID'] ?? getenv('WHITY_FCM_PROJECT_ID') ?: '')),
            trim((string) ($env['WHITY_FCM_CREDENTIALS'] ?? getenv('WHITY_FCM_CREDENTIALS') ?: '')),
            $http,
        );
    }

    public function provider(): string
    {
        return 'fcm';
    }

    public function configured(): bool
    {
        return preg_match('/^[a-z][a-z0-9-]{4,62}$/', $this->projectId) === 1 && $this->credentialsPath !== '' && is_readable($this->credentialsPath);
    }

    public function send(array $device, array $push): string
    {
        $access = $this->accessToken();
        if ($access === null) {
            return self::FAILED;
        }
        // WHIT-1607: the kind and the notification's id let the app fetch the
        // rest (event: the public event by the feed's name, WHIT-1600); a private push carries nothing else of what it is about.
        $data = $push['url'] !== '' ? ['url' => $push['url']] : [];
        $data += ['tag' => $push['tag'], 'tenant_id' => (string) $push['tenant_id']];
        foreach (['type', 'id', 'event', 'pairing'] as $key) {
            if (($push[$key] ?? '') !== '') {
                $data[$key] = (string) $push[$key];
            }
        }
        if (($push['private'] ?? false) === true) {
            $data['private'] = '1';
        }
        $notification = ['title' => $push['title']];
        if ($push['body'] !== '') {
            $notification['body'] = $push['body'];
        }
        $message = [
            'message' => [
                'token' => $device['token'],
                'notification' => $notification,
                'data' => $data,
                'android' => [
                    'priority' => $push['urgent'] ? 'HIGH' : 'NORMAL',
                    'collapse_key' => $push['tag'],
                    'ttl' => '86400s',
                    'notification' => ['tag' => $push['tag']],
                ],
                'apns' => ['headers' => ['apns-collapse-id' => $push['tag']]],
            ],
        ];
        $response = $this->http->post(
            'https://fcm.googleapis.com/v1/projects/' . rawurlencode($this->projectId) . '/messages:send',
            ['Authorization' => 'Bearer ' . $access, 'Content-Type' => 'application/json; charset=UTF-8'],
            (string) json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        return self::outcome($response['status'], $response['body']);
    }

    /**
     * What FCM's answer means for the device.
     *
     * @return self::SENT|self::GONE|self::RETRY|self::FAILED
     */
    public static function outcome(int $status, string $body): string
    {
        if ($status >= 200 && $status < 300) {
            return self::SENT;
        }
        if ($status === 404 || str_contains($body, 'UNREGISTERED')) {
            return self::GONE;
        }
        if ($status === 400 && (str_contains($body, 'registration token') || str_contains($body, 'INVALID_ARGUMENT') && str_contains($body, '"token"'))) {
            return self::GONE;
        }
        if ($status === 0 || $status === 429 || $status >= 500) {
            return self::RETRY;
        }

        return self::FAILED;
    }

    private function accessToken(): ?string
    {
        $now = $this->now();
        if ($this->accessToken !== null && $now < $this->accessUntil - 60) {
            return $this->accessToken;
        }
        $raw = is_readable($this->credentialsPath) ? file_get_contents($this->credentialsPath) : false;
        $key = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($key) || !is_string($key['client_email'] ?? null) || !is_string($key['private_key'] ?? null)) {
            return null;
        }
        try {
            $assertion = JWT::encode([
                'iss' => $key['client_email'],
                'scope' => self::SCOPE,
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ], $key['private_key'], 'RS256');
        } catch (\Throwable) {
            return null;
        }
        $response = $this->http->post(
            self::TOKEN_URL,
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion]),
        );
        $answer = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($answer) || !is_string($answer['access_token'] ?? null)) {
            return null;
        }
        $this->accessToken = $answer['access_token'];
        $this->accessUntil = $now + max(60, (int) ($answer['expires_in'] ?? 3600));

        return $this->accessToken;
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
