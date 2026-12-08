<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Webhooks;

use PHPUnit\Framework\TestCase;
use Whity\Core\Webhooks\CurlWebhookTransport;
use Whity\Core\Webhooks\WebhookAddresses;
use Whity\Core\Webhooks\WebhookAnswer;
use Whity\Core\Webhooks\WebhookSignature;
use Whity\Sdk\Http\Outbound\AddressPolicy;

/** The signature other programs check, and where a delivery may go (WHIT-1505, design section 46 §4). */
final class WebhookSendingTest extends TestCase
{
    /** The example in the Standard Webhooks specification. */
    public function testItSignsAsStandardWebhooksSays(): void
    {
        self::assertSame([
            'webhook-id' => 'msg_p5jXN8AQM9LWM0D4loKWxJek',
            'webhook-timestamp' => '1614265330',
            'webhook-signature' => 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
        ], WebhookSignature::headers('msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}', ['whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw']));
    }

    public function testASecretIsThirtyTwoBytesAndNeverTheSame(): void
    {
        $secret = WebhookSignature::newSecret();
        self::assertMatchesRegularExpression('#^whsec_[A-Za-z0-9+/]{43}=$#', $secret);
        self::assertNotSame($secret, WebhookSignature::newSecret());
        $this->expectException(\InvalidArgumentException::class);
        WebhookSignature::headers('msg_1', 1, '{}', ['not a secret']);
    }

    /** Checked again at the moment of sending: a name may point somewhere else by then. */
    public function testItConnectsToNothingThatIsNotPublicAndHttps(): void
    {
        $transport = new CurlWebhookTransport(AddressPolicy::publicOnly(static fn (string $host): array => ['93.184.215.14', '10.0.0.5']), 1);
        foreach (['https://shop.example.com/', 'https://127.0.0.1/', 'https://169.254.169.254/', 'http://93.184.215.14/', 'file:///etc/passwd', ''] as $url) {
            $answer = $transport->post($url, [], '{}');
            self::assertSame([null, WebhookAnswer::ADDRESS], [$answer->code, $answer->reason], $url);
        }
    }

    /** Nothing listens there, and saying so is not the same as refusing the address. */
    public function testItSaysWhenNothingAnswers(): void
    {
        $transport = new CurlWebhookTransport(WebhookAddresses::fromEnv(['WEBHOOKS_ALLOWED_NETWORKS' => ' 127.0.0.0/8, ']), 2);
        self::assertSame(WebhookAnswer::CONNECT, $transport->post('https://127.0.0.1:1/', [], '{}')->reason);
        self::assertSame(WebhookAnswer::ADDRESS, (new CurlWebhookTransport(WebhookAddresses::fromEnv([]), 2))->post('https://127.0.0.1:1/', [], '{}')->reason);
    }

    public function testWhatAnAnswerMeans(): void
    {
        self::assertTrue(WebhookAnswer::code(204, 1)->taken());
        self::assertFalse(WebhookAnswer::code(301, 1)->taken(), 'a redirect is never followed');
        self::assertTrue(WebhookAnswer::code(410, 1)->gone());
        self::assertTrue(WebhookAnswer::none(WebhookAnswer::TIMEOUT, 1)->everythingWaits());
        self::assertFalse(WebhookAnswer::code(400, 1)->everythingWaits());
    }
}
