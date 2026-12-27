<?php

declare(strict_types=1);

namespace Tests\Sdk\Http;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Http\RecordVersion;
use Whity\Sdk\Http\Request;

/**
 * WHIT-1986: the version the pages send and the refusal they read are a
 * published contract.
 */
final class RecordVersionTest extends TestCase
{
    public function testItChangesWithAValueAndNotWithTheOrder(): void
    {
        $version = RecordVersion::of(['title' => 'A', 'text' => ['ar' => 'أ', 'en' => 'B']]);

        self::assertSame($version, RecordVersion::of(['text' => ['en' => 'B', 'ar' => 'أ'], 'title' => 'A']));
        self::assertSame($version, RecordVersion::of(['title' => 'A', 'text' => ['ar' => 'أ', 'en' => 'B'], '_version' => 'x']), 'never of itself');
        self::assertNotSame($version, RecordVersion::of(['title' => 'A', 'text' => ['ar' => 'أ', 'en' => 'C']]));
        self::assertNotSame(RecordVersion::of(['tags' => ['a', 'b']]), RecordVersion::of(['tags' => ['b', 'a']]), 'the order of a list is a value');
        self::assertNotSame(RecordVersion::of(['n' => null]), RecordVersion::of(['n' => '']));
    }

    public function testOnlyAVersionThatWasSentIsCompared(): void
    {
        foreach ([null, '', '*', '"*"'] as $header) {
            self::assertTrue(RecordVersion::matches($this->saving($header), 'v2'), 'not sent: ' . var_export($header, true));
        }
        foreach (['v2', '"v2"', 'W/"v2"'] as $header) {
            self::assertTrue(RecordVersion::matches($this->saving($header), 'v2'), $header);
        }
        self::assertTrue(RecordVersion::matches($this->saving('"7"'), 7));
        self::assertFalse(RecordVersion::matches($this->saving('"v1"'), 'v2'));
    }

    public function testTheRefusal(): void
    {
        $response = RecordVersion::conflict(['id' => 1, '_version' => 'v2'], 'Rana', new \DateTimeImmutable('2026-12-25 13:30:00 +03:00'));

        self::assertSame(409, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        self::assertSame(['reason' => 'record_changed', 'savedBy' => 'Rana', 'savedAt' => '2026-12-25T10:30:00Z'], $body['details']);
        self::assertSame(['id' => 1, '_version' => 'v2'], $body['current']);
    }

    private function saving(?string $ifMatch): Request
    {
        return new Request('PATCH', '/api/notices/1', $ifMatch === null ? [] : ['If-Match' => $ifMatch], '{}');
    }
}
