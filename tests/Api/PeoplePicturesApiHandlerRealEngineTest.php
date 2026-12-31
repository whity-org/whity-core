<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecipientProfiles;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PeoplePicturesApiHandler;
use Whity\Auth\TenantConfinement;
use Whity\Auth\TokenValidator;
use Whity\Core\Identity\PersonPicture;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * A person's own picture (WHIT-2301): a pattern they picked or their photo, seen
 * by the people of a workspace they share and by nobody else.
 */
final class PeoplePicturesApiHandlerRealEngineTest extends TestCase
{
    private const ME = 101;
    private const COLLEAGUE = 202;
    private const ELSEWHERE = 303;
    private const CUSTOMER = 404;

    /** 4 by 4 pixels, all blue. */
    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDABsSFBcUERsXFhceHBsgKEIrKCUlKFE6PTBCYFVlZF9VXVtqeJmBanGQc1tdhbWGkJ6jq62rZ4C8ybqmx5moq6T/2wBDARweHigjKE4rK06kbl1upKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKT/wAARCAAEAAQDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAT/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAABAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCEBRAf/9k=';

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        RecipientProfiles::seed($this->pdo);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Northwind', 'northwind'), (2, 'Orbit', 'orbit')");
        SchemaFromMigrations::syncSequences($this->pdo);
        $role = (int) $this->value("SELECT id FROM roles WHERE name = 'user' ORDER BY id LIMIT 1");
        foreach ([[self::ME, 1, 'member'], [self::COLLEAGUE, 1, 'member'], [self::ELSEWHERE, 2, 'member'], [self::CUSTOMER, 1, 'customer']] as [$person, $tenant, $kind]) {
            $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind) VALUES (?, ?, ?, 'active', ?)")
                ->execute([$person, $tenant, $role, $kind]);
        }
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAPersonPicksAPatternAndGoesBackToTheirFirst(): void
    {
        self::assertSame(['seed' => null, 'photo' => null], self::data($this->as(self::ME)->mine(new Request('GET', '/api/me/picture'))));
        self::assertSame(['seed' => 'own-k3x9q2', 'photo' => null], self::data($this->put(self::ME, ['seed' => 'own-k3x9q2'])));
        self::assertSame([['id' => self::ME, 'seed' => 'own-k3x9q2', 'photo' => null]], $this->people(self::COLLEAGUE, [self::ME, self::COLLEAGUE]));

        self::assertSame(['seed' => null, 'photo' => null], self::data($this->put(self::ME, ['seed' => null])));
        self::assertSame([], $this->people(self::COLLEAGUE, [self::ME]));
    }

    public function testNobodyPicksThePatternOfSomebodyElse(): void
    {
        foreach (['202', 'contact-41', 'own-', 'own-ABCDEF', "own-k3x9q2\n", 'rana@example.test', 7, ''] as $seed) {
            self::assertSame(422, $this->put(self::ME, ['seed' => $seed])->getStatusCode(), (string) $seed);
        }
        self::assertSame(422, $this->put(self::ME, [])->getStatusCode());
        self::assertSame(['seed' => null, 'photo' => null], (new PersonPicture($this->pdo))->of(self::ME));
    }

    public function testAPhotoIsSeenByColleaguesAndGoneWhenItIsRemoved(): void
    {
        $this->put(self::ME, ['seed' => 'own-k3x9q2']);
        $first = self::data($this->put(self::ME, ['photo' => self::JPEG]));
        self::assertNotNull($first['photo']);

        $shown = $this->photo(self::COLLEAGUE, self::ME);
        self::assertSame(200, $shown->getStatusCode());
        self::assertSame(base64_decode(self::JPEG, true), $shown->getBody());
        $headers = array_change_key_case($shown->getHeaders());
        self::assertSame('image/jpeg', $headers['content-type'] ?? null);
        self::assertStringStartsWith('private', (string) ($headers['cache-control'] ?? ''));

        $second = self::data($this->put(self::ME, ['photo' => self::JPEG]));
        self::assertNotSame($first['photo'], $second['photo'], 'a browser asks for the new one');

        self::assertSame(['seed' => 'own-k3x9q2', 'photo' => null], self::data($this->put(self::ME, ['photo' => null])), 'the pattern before it is back');
        self::assertSame(404, $this->photo(self::ME, self::ME)->getStatusCode());
        self::assertNull($this->value('SELECT photo FROM person_pictures'), 'nothing of it is left');
    }

    public function testAPatternTakesAPhotosPlace(): void
    {
        $this->put(self::ME, ['photo' => self::JPEG]);
        self::assertSame(['seed' => 'own-abcdef', 'photo' => null], self::data($this->put(self::ME, ['seed' => 'own-abcdef'])));
        $this->put(self::ME, ['photo' => self::JPEG]);
        $this->put(self::ME, ['seed' => null]);
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM person_pictures'));
    }

    public function testOnlyThePeopleOfASharedWorkspaceSeeIt(): void
    {
        foreach ([self::ME, self::COLLEAGUE, self::ELSEWHERE] as $person) {
            $this->put($person, ['photo' => self::JPEG]);
        }

        self::assertSame([self::ME, self::COLLEAGUE], array_column($this->people(self::ME, [self::ME, self::COLLEAGUE, self::ELSEWHERE]), 'id'));
        self::assertSame(404, $this->photo(self::ME, self::ELSEWHERE)->getStatusCode(), 'somebody of another workspace');
        self::assertSame([], $this->people(self::CUSTOMER, [self::ME]), 'a customer');
        self::assertSame(404, $this->photo(self::CUSTOMER, self::ME)->getStatusCode());

        $this->pdo->exec('UPDATE roles SET private_set_by = 101 WHERE id = (SELECT role_id FROM memberships WHERE profile_id = 202)');
        self::assertSame([self::COLLEAGUE], array_column($this->people(self::COLLEAGUE, [self::ME, self::COLLEAGUE]), 'id'), 'a private person sees their own');

        $nobody = $this->createStub(TokenValidator::class);
        $handler = new PeoplePicturesApiHandler($nobody, new PersonPicture($this->pdo));
        self::assertSame(401, $handler->photo(new Request('GET', '/api/people/101/picture'), ['id' => '101'])->getStatusCode());
        self::assertSame(401, $handler->people(new Request('GET', '/api/people/pictures?ids=101'))->getStatusCode());
        self::assertSame(401, $handler->update(new Request('PUT', '/api/me/picture', [], '{"seed":null}'))->getStatusCode());
    }

    public function testASessionOfOneWorkspacesOwnSignInDoesNotChangeIt(): void
    {
        $confined = $this->as(self::ME, [TenantConfinement::CLAIM => 1]);

        self::assertSame(403, $confined->update(new Request('PUT', '/api/me/picture', [], '{"seed":"own-k3x9q2"}'))->getStatusCode());
        self::assertSame(200, $confined->mine(new Request('GET', '/api/me/picture'))->getStatusCode());
    }

    public function testAPhotoThatStillSaysWhereItWasTakenIsCleanedOrRefused(): void
    {
        $plain = (string) base64_decode(self::JPEG, true);
        $notes = "Exif\0\0MM\0\x2A" . 'GPS 31.95 N 35.93 E';
        $tagged = substr($plain, 0, 2) . "\xFF\xE1" . pack('n', strlen($notes) + 2) . $notes . substr($plain, 2);

        self::assertSame($plain, PersonPicture::photo($tagged), 'the notes are taken out');
        self::assertNull(PersonPicture::photo($plain . $tagged), 'a second picture behind the first');
    }

    public function testWhatIsNotASmallSquarePhotoIsRefused(): void
    {
        $plain = (string) base64_decode(self::JPEG, true);
        // The height and width stand after the frame marker: 5 bytes on, two bytes each.
        $frame = (int) strpos($plain, "\xFF\xC0");
        $sized = static fn (int $height, int $width): string => substr_replace($plain, pack('nn', $height, $width), $frame + 5, 4);

        self::assertNotNull(PersonPicture::photo($sized(400, 400)));
        foreach ([
            'too large' => $sized(401, 401), 'not square' => $sized(300, 400), 'too heavy' => $plain . str_repeat("\0", PersonPicture::PHOTO_MAX_BYTES),
            'nothing' => '', 'words' => 'not a picture', 'a drawing' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
        ] as $what => $bytes) {
            self::assertNull(PersonPicture::photo($bytes), $what);
        }
        self::assertSame(422, $this->put(self::ME, ['photo' => 'not base64!'])->getStatusCode());
        self::assertSame(422, $this->put(self::ME, ['photo' => ['a']])->getStatusCode());
    }

    public function testAsksAboutAHundredPeopleAtMost(): void
    {
        $asks = fn (string $query): int => $this->as(self::ME)->people(new Request('GET', '/api/people/pictures' . $query))->getStatusCode();

        self::assertSame(200, $asks('?ids=' . implode(',', range(1, 100))));
        foreach (['?ids=' . implode(',', range(1, 101)), '', '?ids=', '?ids=1,x', '?ids[]=1'] as $query) {
            self::assertSame(422, $asks($query), $query);
        }
    }

    private function value(string $sql): mixed
    {
        $rows = $this->pdo->query($sql);
        self::assertNotFalse($rows);

        return $rows->fetchColumn();
    }

    /** @param array<string, mixed> $claims */
    private function as(int $person, array $claims = []): PeoplePicturesApiHandler
    {
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateAccessToken')->willReturn(['profile_id' => $person, 'active_tenant_id' => 1] + $claims);

        return new PeoplePicturesApiHandler($tokens, new PersonPicture($this->pdo));
    }

    /** @param array<string, mixed> $body */
    private function put(int $person, array $body): Response
    {
        return $this->as($person)->update(new Request('PUT', '/api/me/picture', [], (string) json_encode($body)));
    }

    private function photo(int $viewer, int $person): Response
    {
        return $this->as($viewer)->photo(new Request('GET', "/api/people/{$person}/picture"), ['id' => (string) $person]);
    }

    /**
     * @param list<int> $ids
     * @return list<array{id: int, seed: string|null, photo: string|null}>
     */
    private function people(int $viewer, array $ids): array
    {
        return self::data($this->as($viewer)->people(new Request('GET', '/api/people/pictures?ids=' . implode(',', $ids))));
    }

    private static function data(Response $response): mixed
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);

        return $body['data'];
    }
}
