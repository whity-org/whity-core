<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecipientProfiles;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\DisplayPreferencesApiHandler;
use Whity\Auth\TokenValidator;
use Whity\Core\Request;
use Whity\Mcp\McpExposure;
use Whity\OpenAPI\CoreApiSchemas;

/**
 * Real-engine tests for {@see DisplayPreferencesApiHandler}: defaults, changes
 * stored per person, validation with no write, and the 401 fail-closed.
 */
final class DisplayPreferencesApiHandlerRealEngineTest extends TestCase
{
    private const CALLER = 101;
    private const OTHER = 202;

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        RecipientProfiles::seed($this->pdo);
    }

    /** @param array<string, mixed>|null $claims */
    private function handler(?array $claims): DisplayPreferencesApiHandler
    {
        $tv = $this->createMock(TokenValidator::class);
        $tv->method('validateAccessToken')->willReturn($claims);

        return new DisplayPreferencesApiHandler($tv, $this->pdo);
    }

    private function authed(): DisplayPreferencesApiHandler
    {
        return $this->handler(['profile_id' => self::CALLER, 'active_tenant_id' => 1]);
    }

    private function put(string $json): Request
    {
        return new Request('PUT', '/api/me/display-preferences', [], $json);
    }

    /** @return array<string, mixed> */
    private function data(\Whity\Core\Response $response): array
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertIsArray($body['data']);

        return $body['data'];
    }

    public function testDefaultsAreStandardWithTechnicalDetailsOff(): void
    {
        $response = $this->authed()->get(new Request('GET', '/api/me/display-preferences'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['textSize' => 'standard', 'showTechnicalDetails' => false, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => null], $this->data($response));
    }

    public function testAChangeIsStoredAndReachesOnlyThatPerson(): void
    {
        $response = $this->authed()->update($this->put('{"textSize":"larger","showTechnicalDetails":true}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['textSize' => 'larger', 'showTechnicalDetails' => true, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => null], $this->data($response));

        $other = $this->handler(['profile_id' => self::OTHER, 'active_tenant_id' => 1])
            ->get(new Request('GET', '/api/me/display-preferences'));
        self::assertSame(['textSize' => 'standard', 'showTechnicalDetails' => false, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => null], $this->data($other));
    }

    public function testChangingOneLeavesTheOther(): void
    {
        $this->authed()->update($this->put('{"textSize":"larger"}'));
        $response = $this->authed()->update($this->put('{"showTechnicalDetails":true}'));

        self::assertSame(['textSize' => 'larger', 'showTechnicalDetails' => true, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => null], $this->data($response));
    }

    public function testAnimationsAreStoredAndLeaveTheRest(): void
    {
        $this->authed()->update($this->put('{"textSize":"larger"}'));
        $response = $this->authed()->update($this->put('{"animations":"calm"}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['textSize' => 'larger', 'showTechnicalDetails' => false, 'animations' => 'calm', 'contrast' => 'standard', 'appMode' => null], $this->data($response));

        $off = $this->authed()->update($this->put('{"animations":"off"}'));
        self::assertSame('off', $this->data($off)['animations']);

        // WHIT-1225: Higher contrast is each person's own, beside the rest.
        $high = $this->authed()->update($this->put('{"contrast":"high"}'));
        self::assertSame(200, $high->getStatusCode());
        self::assertSame('high', $this->data($high)['contrast']);
        self::assertSame('larger', $this->data($high)['textSize']);
        self::assertSame(422, $this->authed()->update($this->put('{"contrast":"max"}'))->getStatusCode());
    }

    public function testTheAppModeIsUnchosenUntilThePersonChoosesAndIsTheirsAlone(): void
    {
        $easy = $this->authed()->update($this->put('{"appMode":"easy"}'));
        self::assertSame(200, $easy->getStatusCode());
        self::assertSame(['textSize' => 'standard', 'showTechnicalDetails' => false, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => 'easy'], $this->data($easy));

        $other = $this->handler(['profile_id' => self::OTHER, 'active_tenant_id' => 1])
            ->get(new Request('GET', '/api/me/display-preferences'));
        self::assertNull($this->data($other)['appMode']);

        // The same person in another workspace keeps it.
        $elsewhere = $this->handler(['profile_id' => self::CALLER, 'active_tenant_id' => 2])
            ->get(new Request('GET', '/api/me/display-preferences'));
        self::assertSame('easy', $this->data($elsewhere)['appMode']);

        // Leaving is an answer of its own, not "hasn't chosen".
        self::assertSame('full', $this->data($this->authed()->update($this->put('{"appMode":"full"}')))['appMode']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsRefusedWithNoWrite(string $json): void
    {
        $response = $this->authed()->update($this->put($json));

        self::assertSame(422, $response->getStatusCode());
        $current = $this->authed()->get(new Request('GET', '/api/me/display-preferences'));
        self::assertSame(['textSize' => 'standard', 'showTechnicalDetails' => false, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => null], $this->data($current));
    }

    /** @return array<string, array{string}> */
    public static function invalidBodies(): array
    {
        return [
            'unknown size'      => ['{"textSize":"huge"}'],
            'non-boolean'       => ['{"showTechnicalDetails":"yes"}'],
            'unknown mode'      => ['{"appMode":"simple","textSize":"larger"}'],
            'unknown motion'    => ['{"animations":"fast"}'],
            'one bad motion'    => ['{"animations":"none","textSize":"larger"}'],
            'one bad, one good' => ['{"textSize":"huge","showTechnicalDetails":true}'],
            'nothing'           => ['{}'],
            'not json'          => ['nope'],
        ];
    }

    public function testAPersonsDisplayPreferencesAreNotAnAgentTool(): void
    {
        $found = 0;
        foreach (CoreApiSchemas::routes() as $route) {
            if ($route['path'] === '/api/me/display-preferences') {
                $found++;
                self::assertFalse(McpExposure::exposes($route), $route['method']);
            }
        }
        self::assertSame(2, $found);
    }

    public function testNoSessionIsRefused(): void
    {
        self::assertSame(401, $this->handler(null)->get(new Request('GET', '/api/me/display-preferences'))->getStatusCode());
        self::assertSame(401, $this->handler(null)->update($this->put('{"textSize":"larger"}'))->getStatusCode());
    }
}
