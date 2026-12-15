<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Notification\Push\Native;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;
use Whity\Core\Notification\Push\Native\ApnsSender;
use Whity\Core\Notification\Push\Native\FcmSender;
use Whity\Core\Notification\Push\Native\NativePushHttp;
use Whity\Core\Notification\Push\Native\NativePushSender;

/**
 * What FCM and Apple are sent, and what their answers mean for the phone
 * (WHIT-1594). Keys are made for the test; nothing leaves the process.
 */
final class NativePushSendersTest extends TestCase
{
    private const PUSH = ['title' => 'Order 42', 'body' => 'Amro Saleh: Your cake is in the oven.', 'url' => '/conversations/7', 'tag' => 'conversation7', 'tenant_id' => 1, 'urgent' => false];

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testFcmSignsInWithTheServiceAccountThenSendsToTheToken(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $public = (string) $details['key'];
        $credentials = $this->file((string) json_encode(['client_email' => 'push@example-bakery.iam.gserviceaccount.com', 'private_key' => $pem]));
        $http = new RecordingHttp([
            ['status' => 200, 'body' => '{"access_token":"ya29.test","expires_in":3600}'],
            ['status' => 200, 'body' => '{"name":"projects/example-bakery/messages/1"}'],
            ['status' => 200, 'body' => '{"name":"projects/example-bakery/messages/2"}'],
        ]);
        $fcm = new FcmSender('example-bakery', $credentials, $http, static fn (): int => time());

        self::assertTrue($fcm->configured());
        self::assertSame(NativePushSender::SENT, $fcm->send(['token' => 'fcm-token-1', 'platform' => 'android', 'app_id' => ''], self::PUSH));
        self::assertSame(NativePushSender::SENT, $fcm->send(['token' => 'fcm-token-2', 'platform' => 'android', 'app_id' => ''], self::PUSH));

        self::assertCount(3, $http->calls, 'the access token is kept for the second push');
        [$tokenCall, $send] = $http->calls;
        self::assertSame('https://oauth2.googleapis.com/token', $tokenCall['url']);
        parse_str($tokenCall['body'], $form);
        self::assertIsString($form['assertion']);
        $claims = JWT::decode($form['assertion'], new Key($public, 'RS256'));
        self::assertSame('push@example-bakery.iam.gserviceaccount.com', $claims->iss);

        self::assertSame('https://fcm.googleapis.com/v1/projects/example-bakery/messages:send', $send['url']);
        self::assertSame('Bearer ya29.test', $send['headers']['Authorization']);
        $message = json_decode($send['body'], true)['message'];
        self::assertSame('fcm-token-1', $message['token']);
        self::assertSame(['title' => 'Order 42', 'body' => 'Amro Saleh: Your cake is in the oven.'], $message['notification']);
        self::assertSame(['url' => '/conversations/7', 'tag' => 'conversation7', 'tenant_id' => '1'], $message['data']);
        self::assertSame('conversation7', $message['android']['collapse_key']);
    }

    public function testAPrivatePushSaysOnlyTheKindAndTheId(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $credentials = $this->file((string) json_encode(['client_email' => 'push@example-bakery.iam.gserviceaccount.com', 'private_key' => $pem]));
        $http = new RecordingHttp([
            ['status' => 200, 'body' => '{"access_token":"ya29.test","expires_in":3600}'],
            ['status' => 200, 'body' => '{"name":"projects/example-bakery/messages/1"}'],
        ]);
        $fcm = new FcmSender('example-bakery', $credentials, $http, static fn (): int => time());
        $private = ['title' => 'You have something new', 'body' => '', 'url' => '', 'tag' => 'n77', 'tenant_id' => 1, 'urgent' => false, 'type' => 'chat.message', 'id' => '77', 'private' => true];

        self::assertSame(NativePushSender::SENT, $fcm->send(['token' => 'fcm-token-1', 'platform' => 'android', 'app_id' => ''], $private));
        $message = json_decode($http->calls[1]['body'], true)['message'];
        self::assertSame(['title' => 'You have something new'], $message['notification']);
        self::assertSame(['tag' => 'n77', 'tenant_id' => '1', 'type' => 'chat.message', 'id' => '77', 'private' => '1'], $message['data']);
    }

    public function testAPushAboutAPublicEventCarriesTheFeedsName(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $credentials = $this->file((string) json_encode(['client_email' => 'push@example-bakery.iam.gserviceaccount.com', 'private_key' => $pem]));
        $http = new RecordingHttp([
            ['status' => 200, 'body' => '{"access_token":"ya29.test","expires_in":3600}'],
            ['status' => 200, 'body' => '{"name":"projects/example-bakery/messages/1"}'],
        ]);
        $fcm = new FcmSender('example-bakery', $credentials, $http, static fn (): int => time());

        // WHIT-1600: the same name GET /api/v1/me/events serves.
        self::assertSame(NativePushSender::SENT, $fcm->send(['token' => 'fcm-token-1', 'platform' => 'android', 'app_id' => ''], self::PUSH + ['event' => 'deal.won']));
        $message = json_decode($http->calls[1]['body'], true)['message'];
        self::assertSame('deal.won', $message['data']['event']);
    }

    public function testFcmIsNotConfiguredWithoutAProjectOrCredentials(): void
    {
        $http = new RecordingHttp([]);
        self::assertFalse((new FcmSender('', '', $http))->configured());
        self::assertFalse((new FcmSender('example-bakery', '/nowhere/key.json', $http))->configured());
        self::assertFalse(FcmSender::fromEnv([], $http)->configured());
    }

    public function testApnsSignsWithTheTokenKeyAndSendsOverHttp2(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $public = (string) $details['key'];
        $http = new RecordingHttp([['status' => 200, 'body' => ''], ['status' => 410, 'body' => '{"reason":"Unregistered"}']]);
        $apns = new ApnsSender($this->file($pem), 'ABC123DEFG', 'TEAM123456', 'dev.whity.app', true, $http, static fn (): int => time());
        $token = str_repeat('a1', 32);

        self::assertTrue($apns->configured());
        self::assertSame(NativePushSender::SENT, $apns->send(['token' => $token, 'platform' => 'ios', 'app_id' => ''], self::PUSH + ['urgent' => true]));
        self::assertSame(NativePushSender::GONE, $apns->send(['token' => $token, 'platform' => 'ios', 'app_id' => ''], self::PUSH));
        self::assertSame(NativePushSender::GONE, $apns->send(['token' => 'not-hex', 'platform' => 'ios', 'app_id' => ''], self::PUSH), 'not an Apple token');
        self::assertCount(2, $http->calls);

        $call = $http->calls[0];
        self::assertSame('https://api.sandbox.push.apple.com/3/device/' . $token, $call['url']);
        self::assertTrue($call['http2']);
        self::assertSame('dev.whity.app', $call['headers']['apns-topic']);
        self::assertSame('conversation7', $call['headers']['apns-collapse-id']);
        $claims = JWT::decode(substr($call['headers']['authorization'], 7), new Key($public, 'ES256'));
        self::assertSame('TEAM123456', $claims->iss);
        $body = json_decode($call['body'], true);
        self::assertSame(['title' => 'Order 42', 'body' => 'Amro Saleh: Your cake is in the oven.'], $body['aps']['alert']);
        self::assertSame('/conversations/7', $body['url']);
    }

    public function testApnsIsNotConfiguredWithoutItsKeyAndIds(): void
    {
        $http = new RecordingHttp([]);
        self::assertFalse(ApnsSender::fromEnv([], $http)->configured());
        self::assertFalse((new ApnsSender($this->file('x'), 'short', 'TEAM123456', 'dev.whity.app', false, $http))->configured());
    }

    /** @return iterable<string, array{string, int, string, string}> */
    public static function answers(): iterable
    {
        yield 'fcm took it' => ['fcm', 200, '{}', NativePushSender::SENT];
        yield 'fcm unregistered' => ['fcm', 404, '{"error":{"status":"NOT_FOUND","details":[{"errorCode":"UNREGISTERED"}]}}', NativePushSender::GONE];
        yield 'fcm bad token' => ['fcm', 400, '{"error":{"status":"INVALID_ARGUMENT","message":"The registration token is not a valid FCM registration token"}}', NativePushSender::GONE];
        yield 'fcm too many' => ['fcm', 429, '{}', NativePushSender::RETRY];
        yield 'fcm down' => ['fcm', 503, '', NativePushSender::RETRY];
        yield 'fcm no connection' => ['fcm', 0, '', NativePushSender::RETRY];
        yield 'fcm our credentials' => ['fcm', 403, '{"error":{"status":"PERMISSION_DENIED"}}', NativePushSender::FAILED];
        yield 'apns took it' => ['apns', 200, '', NativePushSender::SENT];
        yield 'apns gone' => ['apns', 410, '{"reason":"Unregistered"}', NativePushSender::GONE];
        yield 'apns bad token' => ['apns', 400, '{"reason":"BadDeviceToken"}', NativePushSender::GONE];
        yield 'apns other app' => ['apns', 400, '{"reason":"DeviceTokenNotForTopic"}', NativePushSender::GONE];
        yield 'apns bad message' => ['apns', 400, '{"reason":"PayloadTooLarge"}', NativePushSender::FAILED];
        yield 'apns our key' => ['apns', 403, '{"reason":"InvalidProviderToken"}', NativePushSender::FAILED];
        yield 'apns too many' => ['apns', 429, '{"reason":"TooManyRequests"}', NativePushSender::RETRY];
        yield 'apns down' => ['apns', 503, '', NativePushSender::RETRY];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testWhatAnAnswerMeans(string $provider, int $status, string $body, string $expected): void
    {
        self::assertSame($expected, $provider === 'fcm' ? FcmSender::outcome($status, $body) : ApnsSender::outcome($status, $body));
    }

    private function file(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'push');
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return $path;
    }
}

/** Records what would be sent, and answers from a script. */
final class RecordingHttp implements NativePushHttp
{
    /** @var list<array{url: string, headers: array<string, string>, body: string, http2: bool}> */
    public array $calls = [];

    /** @param list<array{status: int, body: string}> $answers */
    public function __construct(private array $answers)
    {
    }

    public function post(string $url, array $headers, string $body, bool $http2 = false): array
    {
        $this->calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body, 'http2' => $http2];

        return array_shift($this->answers) ?? ['status' => 0, 'body' => ''];
    }
}
