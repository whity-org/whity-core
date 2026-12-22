<?php

declare(strict_types=1);

namespace Tests\Unit\Observability;

use PHPUnit\Framework\TestCase;
use Whity\Core\Observability\ErrorScrubber;

/**
 * The scrubber is a SECURITY boundary, not a formatting nicety
 * (WC-error-tracking).
 *
 * Everything an error tracker stores or transmits passes through it. In a
 * multi-tenant deployment whose isolation is CI-enforced, an unscrubbed payload
 * is a cross-tenant exfiltration path — and when the provider is remote, it
 * exfiltrates into someone else's UI. These tests pin the redactions that matter
 * rather than the exact replacement text.
 */
final class ErrorScrubberTest extends TestCase
{
    private ErrorScrubber $scrubber;

    protected function setUp(): void
    {
        $this->scrubber = new ErrorScrubber();
    }

    /** @return iterable<string, array{string, string}> */
    public static function whatPeopleWrote(): iterable
    {
        yield 'a duplicate row' => ["SQLSTATE[23505]: duplicate key value violates unique constraint \"people_name\"\nDETAIL:  Key (name)=(Lina (Sunrise)) already exists.", 'Lina'];
        yield 'a whole row' => ["null value in column \"note\"\nDETAIL:  Failing row contains (7, my private answer, null).", 'private answer'];
        yield 'an answer of the wrong kind' => ['invalid input syntax for type integer: "seventeen"', 'seventeen'];
        yield 'a bound value' => ["CONTEXT:  unnamed portal parameter $1 = 'Lina'", 'Lina'];
        yield 'a quoted sentence' => ['Could not send "see you at noon"', 'noon'];
        yield 'a name in quotes' => ['Unknown person "Lina"', 'Lina'];
        yield 'a name with a hyphen' => ["Unknown person 'Lina-Rose'", 'Rose'];
        yield 'a quoted word in Arabic' => ['Unknown answer "نعم"', 'نعم'];
        yield 'an IPv4 address' => ['refused from 203.0.113.7', '203.0.113.7'];
        yield 'an IPv6 address' => ['refused from 2001:db8::7', 'db8'];
        yield 'a phone number' => ['no route to +1 555 010 0199', '0199'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('whatPeopleWrote')]
    public function testWhatPeopleWroteIsNotStored(string $message, string $private): void
    {
        self::assertStringNotContainsString($private, $this->scrubber->message($message));
    }

    public function testWhatADeveloperNeedsStays(): void
    {
        $message = "Undefined array key \"user_id\" of type \"string\" in Whity\\Core\\Abe::call at 12:30:45, constraint 'people_name', version 1.2.3";

        self::assertSame($message, $this->scrubber->message($message));
    }

    public function testATraceHasTheCallsAndNotWhatTheyWereGiven(): void
    {
        $fail = static function (string $answer): \Throwable {
            return new \RuntimeException('no');
        };
        $trace = $this->scrubber->trace($fail('my private answer'));

        self::assertStringNotContainsString('private', $trace);
        self::assertStringContainsString(__FUNCTION__, $trace);
    }

    public function testTextADatabaseWouldRefuseIsMadeStorable(): void
    {
        self::assertSame('class@anonymous/a.php', $this->scrubber->text("class@anonymous\0/a.php"));
        self::assertTrue(mb_check_encoding($this->scrubber->text("bad \xC3\x28"), 'UTF-8'));
    }

    public function testRedactsCredentialsEmbeddedInADsn(): void
    {
        $out = $this->scrubber->text('failed connecting to https://abc123key@errors.example.com/42');

        self::assertStringNotContainsString('abc123key', $out);
    }

    public function testRedactsJwts(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJwcm9maWxlX2lkIjoyfQ.c2lnbmF0dXJlX2hlcmU';
        $out = $this->scrubber->text("token was {$jwt} when it failed");

        self::assertStringNotContainsString('eyJwcm9maWxlX2lkIjoyfQ', $out);
    }

    public function testRedactsEmailAddresses(): void
    {
        // Personal data, and in this system almost always a tenant's user.
        $out = $this->scrubber->text('no account for alice@customer.example');

        self::assertStringNotContainsString('alice@customer.example', $out);
    }

    public function testRedactsLongHexRunsSuchAsKeysAndSessionIds(): void
    {
        $out = $this->scrubber->text('session 9f8e7d6c5b4a39281706f5e4d3c2b1a0 expired');

        self::assertStringNotContainsString('9f8e7d6c5b4a39281706f5e4d3c2b1a0', $out);
    }

    public function testRedactsInlineAssignmentsOfSecrets(): void
    {
        $out = $this->scrubber->text('connect failed (password=hunter2 user=root)');

        self::assertStringNotContainsString('hunter2', $out);
    }

    public function testDropsValuesOfSensitiveContextKeys(): void
    {
        $out = $this->scrubber->context([
            'db_password' => 'hunter2',
            'Authorization' => 'Bearer abc',
            'ENCRYPTION_KEY' => 'k',
            'tenant_id' => 7,
        ]);

        self::assertSame(ErrorScrubber::REDACTED, $out['db_password']);
        self::assertSame(ErrorScrubber::REDACTED, $out['Authorization']);
        self::assertSame(ErrorScrubber::REDACTED, $out['ENCRYPTION_KEY']);
        // Diagnostics that are not secrets survive — a scrubber that redacts
        // everything makes the tracker useless.
        self::assertSame(7, $out['tenant_id']);
    }

    public function testScrubsNestedContextValues(): void
    {
        $out = $this->scrubber->context([
            'request' => ['user' => 'bob@example.com', 'api_key' => 'secret'],
        ]);

        self::assertIsArray($out['request']);
        self::assertStringNotContainsString('bob@example.com', (string) $out['request']['user']);
        self::assertSame(ErrorScrubber::REDACTED, $out['request']['api_key']);
    }

    public function testStopsRecursingOnDeeplyNestedStructures(): void
    {
        // A self-referential or pathologically deep payload must not spin.
        $deep = ['v' => 'x'];
        for ($i = 0; $i < 40; $i++) {
            $deep = ['child' => $deep];
        }

        $out = $this->scrubber->context($deep);

        self::assertArrayHasKey('child', $out);
    }

    public function testTruncatesEnormousStrings(): void
    {
        $out = $this->scrubber->text(str_repeat('a', 20000));

        self::assertLessThan(20000, mb_strlen($out));
    }

    public function testReplacesObjectsRatherThanSerialisingThem(): void
    {
        $out = $this->scrubber->context(['payload' => new \stdClass()]);

        self::assertSame('[object]', $out['payload']);
    }
}
