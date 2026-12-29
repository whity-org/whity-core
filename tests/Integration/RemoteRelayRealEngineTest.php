<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\RemoteApiHandler;
use Whity\Auth\AuthHandler;
use Whity\Auth\DeviceCredentialService;
use Whity\Auth\JwtParser;
use Whity\Auth\SessionService;
use Whity\Auth\TokenValidator;
use Whity\Core\Notification\Push\Native\NativePush;
use Whity\Core\Notification\Push\Native\NativePushSender;
use Whity\Core\Notification\Push\Native\PushDeviceRepository;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Remote\RemoteCaller;
use Whity\Core\Remote\RemoteRelay;
use Whity\Core\Remote\WaitingPlaces;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\ArraySharedStore;

/**
 * The remote relay on a real database (whity-desktop ADR 0006, WHIT-1672):
 * a desktop shows a code, the same person's phone pairs with it, the person
 * confirms at the desktop, and ciphertext frames go both ways through core.
 *
 * Example Bakery (1): Amro (10) and Awss (11). Example Couriers (2): Emad (12).
 * The desktop signs in exactly as the app does: a device credential exchanged
 * at POST /devices/token for an access token naming its device.
 */
final class RemoteRelayRealEngineTest extends TestCase
{
    private const SECRET = 'test-secret-key-for-the-remote-relay-padded-hs256-min-32-bytes';
    private const BAKERY = 1;
    private const COURIERS = 2;
    private const AMRO = 10;
    private const AWSS = 11;
    private const EMAD = 12;
    private const CODE = 'K7Q2-9XMB-31TA';

    private PDO $pdo;
    private JwtParser $jwt;
    private int $now;
    private RemoteRelay $relay;
    private RemoteFakeSender $fcm;
    /** @var list<array{topics: array<mixed>, data: string}> */
    private array $published = [];
    private bool $hubUp = true;
    private int $slept = 0;
    private bool $sleepFails = false;
    /** @var (\Closure(RemoteCaller): ((\Closure(): void)|null))|null */
    private ?\Closure $place = null;
    private ?ArraySharedStore $store = null;

    protected function setUp(): void
    {
        unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
        $this->pdo = SchemaFromMigrations::make(true);
        $this->jwt = new JwtParser(self::SECRET);
        $this->now = time();
        $this->relay = new RemoteRelay($this->pdo, fn (): int => $this->now);
        $this->fcm = new RemoteFakeSender();
        $this->seed();
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
    }

    public function testCodePairConfirmAndFramesBothWays(): void
    {
        [$desktop, $deviceId] = $this->desktop(self::AMRO);
        [$phone] = $this->phone(self::AMRO);

        $code = $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);
        self::assertSame(201, $code->getStatusCode(), $code->getBody());
        self::assertSame(gmdate('c', $this->now + 120), $this->json($code)['data']['expires_at']);

        $paired = $this->pair($phone, $deviceId);
        self::assertSame(201, $paired->getStatusCode(), $paired->getBody());
        $pairing = $this->json($paired)['data'];
        self::assertSame('pending', $pairing['status']);
        self::assertSame($deviceId, $pairing['device_id']);
        self::assertSame('Amro laptop', $pairing['device_name']);
        self::assertSame('Amro Pixel', $pairing['phone_name']);
        self::assertSame(base64_encode('phone-public-key'), $pairing['phone_public_key']);
        self::assertNull($pairing['confirmed_at']);
        self::assertSame(gmdate('c', $this->now + 600), $pairing['expires_at'], 'a pending pairing waits ten minutes');
        $id = $pairing['id'];

        $listed = $this->json($this->call('desktopPairings', 'GET', '/api/remote/desktop/pairings', $desktop));
        self::assertSame([$id], array_column($listed['data'], 'id'));

        $early = $this->frame($phone, $id, 'hello');
        self::assertSame(409, $early->getStatusCode(), 'nothing relays before the person confirms at the desktop');

        $confirmed = $this->call('confirm', 'POST', "/api/remote/desktop/pairings/{$id}/confirm", $desktop, [], ['id' => $id]);
        self::assertSame(200, $confirmed->getStatusCode(), $confirmed->getBody());
        $active = $this->json($confirmed)['data'];
        self::assertSame('active', $active['status']);
        self::assertSame(gmdate('c', $this->now), $active['confirmed_at']);
        self::assertSame(gmdate('c', $this->now + 90 * 86400), $active['expires_at']);

        $up = $this->frame($phone, $id, 'ciphertext from the phone');
        self::assertSame(202, $up->getStatusCode(), $up->getBody());
        $seqUp = $this->json($up)['data']['seq'];

        $read = $this->json($this->call('frames', 'GET', '/api/remote/frames?after=0&wait=0', $desktop));
        self::assertSame([[
            'seq' => $seqUp, 'pairing' => $id, 'frame' => base64_encode('ciphertext from the phone'), 'at' => gmdate('c', $this->now),
        ]], $read['data']);
        self::assertSame($seqUp, $read['next']);
        self::assertSame([], $this->json($this->call('frames', 'GET', '/api/remote/frames?after=0&wait=0', $phone))['data'], 'a frame goes only to the other side');

        $down = $this->frame($desktop, $id, 'ciphertext from the desktop');
        self::assertSame(202, $down->getStatusCode(), $down->getBody());
        $seqDown = $this->json($down)['data']['seq'];
        $phoneRead = $this->json($this->call('frames', 'GET', '/api/remote/frames?after=0&wait=1', $phone));
        self::assertSame([$seqDown], array_column($phoneRead['data'], 'seq'));
        self::assertSame(base64_encode('ciphertext from the desktop'), $phoneRead['data'][0]['frame']);

        $after = $this->json($this->call('frames', 'GET', "/api/remote/frames?after={$seqUp}&wait=0", $desktop));
        self::assertSame(['data' => [], 'next' => $seqUp], $after, 'nothing after what the desktop has');

        // The hub heard only that frames are waiting, on each side's own topic.
        $sessionId = $this->scalar('SELECT session_id FROM remote_pairings');
        self::assertSame([
            ['topics' => [RealtimeHub::remoteDeviceTopic(self::BAKERY, $deviceId)], 'data' => json_encode(['remote' => 'frames', 'seq' => $seqUp])],
            ['topics' => [RealtimeHub::remoteSessionTopic(self::BAKERY, $sessionId)], 'data' => json_encode(['remote' => 'frames', 'seq' => $seqDown])],
        ], $this->published);

        self::assertSame([$id], array_column($this->json($this->call('phonePairings', 'GET', '/api/remote/phone/pairings', $phone))['data'], 'id'));
        self::assertNotNull($this->json($this->call('phonePairings', 'GET', '/api/remote/phone/pairings', $phone))['data'][0]['last_seen_at']);

        self::assertSame(204, $this->call('phoneRemove', 'DELETE', "/api/remote/phone/pairings/{$id}", $phone, [], ['id' => $id])->getStatusCode());
        self::assertSame([], $this->json($this->call('desktopPairings', 'GET', '/api/remote/desktop/pairings', $desktop))['data']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM remote_frames'), 'its frames go with it');
        self::assertSame(204, $this->call('desktopRemove', 'DELETE', "/api/remote/desktop/pairings/{$id}", $desktop, [], ['id' => $id])->getStatusCode());
    }

    /** WHIT-2079: whoever waits holds a worker, so only a few may at once. */
    public function testOnlyAFewWaitAtOnceAndMessagesThatAreThereAlwaysCome(): void
    {
        [$desktop, , $pairing] = $this->activePairing();
        $phone = $this->lastPhone;
        $free = 1;
        $this->place = static function () use (&$free): ?\Closure {
            if ($free === 0) {
                return null;
            }
            $free--;

            return static function () use (&$free): void {
                $free++;
            };
        };
        $ask = fn (string $token): Response => $this->call('frames', 'GET', '/api/remote/frames?after=0&wait=25', $token);

        self::assertSame(200, $ask($desktop)->getStatusCode());
        self::assertSame(25, $this->slept);
        self::assertSame(1, $free, 'the place is given back');

        $free = 0;
        $this->slept = 0;
        $full = $ask($desktop);
        self::assertSame(429, $full->getStatusCode());
        self::assertSame('20', $full->getHeaders()['retry-after'] ?? null);
        self::assertSame(['data' => [], 'next' => 0], $this->json($ask($phone)), 'a phone goes on asking');
        self::assertSame(200, $this->call('frames', 'GET', '/api/remote/frames?after=0&wait=2', $desktop)->getStatusCode(), 'pairing goes on');
        self::assertSame(200, $this->call('frames', 'GET', '/api/remote/frames?after=0&wait=0', $desktop)->getStatusCode(), 'asking without waiting needs no place');
        $this->frame($phone, $pairing, 'hello');
        self::assertCount(1, $this->json($ask($desktop))['data']);
        self::assertSame(0, $this->slept, 'nobody held a worker');
    }

    public function testPhonesHaveOnePlaceMoreThanComputers(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('The places are shared between connections of PostgreSQL.');
        }
        $desktop = RemoteCaller::desktop(self::BAKERY, self::AMRO, 1);
        $phone = RemoteCaller::phone(self::BAKERY, self::AMRO, 1);
        $others = RemoteCaller::desktop(self::BAKERY, 9002, 2);
        $here = new WaitingPlaces($this->otherConnection(), 1);
        $there = new WaitingPlaces($this->otherConnection(), 1);

        $giveBack = $here->take($desktop);
        self::assertNotNull($giveBack);
        self::assertNull($there->take($others));
        self::assertNotNull($there->take($phone));
        $giveBack();
        self::assertNotNull((new WaitingPlaces($this->otherConnection(), 1))->take($others));
    }

    public function testOnePersonDoesNotTakeAllThePlaces(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('The places are shared between connections of PostgreSQL.');
        }
        $places = fn (): WaitingPlaces => new WaitingPlaces($this->otherConnection(), 5);
        $here = $places();
        $giveBack = $here->take(RemoteCaller::desktop(self::BAKERY, self::AMRO, 1));
        self::assertNotNull($giveBack);
        $there = $places();
        self::assertNull($there->take(RemoteCaller::desktop(self::BAKERY, self::AMRO, 1)), 'the same computer again');
        self::assertNull($there->take(RemoteCaller::desktop(self::BAKERY, self::AMRO, 2)), 'a second computer');
        self::assertNotNull($there->take(RemoteCaller::phone(self::BAKERY, self::AMRO, 1)));
        self::assertNull($places()->take(RemoteCaller::phone(self::BAKERY, self::AMRO, 2)), 'a second phone');
        self::assertNotNull($places()->take(RemoteCaller::desktop(self::BAKERY, 9002, 3)), 'somebody else');
        $giveBack();
        self::assertNotNull($places()->take(RemoteCaller::desktop(self::BAKERY, self::AMRO, 2)));
    }

    public function testAWorkerThatEndsGivesItsPlaceBack(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('The places are shared between connections of PostgreSQL.');
        }
        $computer = RemoteCaller::desktop(self::BAKERY, self::AMRO, 1);
        $worker = $this->otherConnection();
        $id = $worker->query('SELECT pg_backend_pid()');
        self::assertNotFalse($id);
        $id = (int) $id->fetchColumn();
        self::assertNotNull((new WaitingPlaces($worker, 1))->take($computer));
        $next = new WaitingPlaces($this->otherConnection(), 1);
        self::assertNull($next->take($computer));

        // Nothing is given back by hand: the connection just ends.
        $this->pdo->exec("SELECT pg_terminate_backend({$id})");
        for ($try = 0, $place = null; $place === null && $try < 50; $try++) {
            usleep(100_000);
            $place = $next->take($computer);
        }
        self::assertNotNull($place);
    }

    public function testOneWorkerAlwaysStaysFree(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('The places are shared between connections of PostgreSQL.');
        }
        foreach ([1 => 0, 2 => 1, 4 => 3] as $workers => $most) {
            $held = [];
            for ($i = 1; $i <= 6; $i++) {
                foreach ([RemoteCaller::desktop(self::BAKERY, 9000 + $i, $i), RemoteCaller::phone(self::BAKERY, 9000 + $i, $i)] as $caller) {
                    $held[] = WaitingPlaces::fromEnv($this->otherConnection(), ['REMOTE_WAITS' => '50', 'FRANKENPHP_WORKERS' => (string) $workers])->take($caller);
                }
            }
            $held = array_filter($held);
            self::assertCount($most, $held, "with {$workers} workers");
            foreach ($held as $giveBack) {
                $giveBack();
            }
        }
    }

    /** Today's apps ask again at once after an empty answer, and give up after three refusals. */
    public function testWithoutAPlaceAnAppIsMadeToPauseButNeverRefusedTwiceInARow(): void
    {
        $this->activePairing();
        $phone = $this->lastPhone;
        $this->store = new ArraySharedStore();
        $this->place = static fn (): ?\Closure => null;
        $ask = fn (): int => $this->call('frames', 'GET', '/api/remote/frames?after=0&wait=25', $phone)->getStatusCode();

        $answers = [];
        for ($i = 0; $i < 6; $i++) {
            $answers[] = $answer = $ask();
            if ($answer === 429) {
                $this->store = new ArraySharedStore(); // the phone app waits two seconds, and the count is over
            }
        }
        self::assertSame([200, 429, 200, 429, 200, 429], $answers);
        self::assertSame(0, $this->slept);
    }

    public function testAWaitThatFailsGivesThePlaceBack(): void
    {
        [$desktop] = $this->activePairing();
        $free = 1;
        $this->place = static function () use (&$free): \Closure {
            $free--;

            return static function () use (&$free): void {
                $free++;
            };
        };
        $this->sleepFails = true;
        try {
            $this->call('frames', 'GET', '/api/remote/frames?after=0&wait=25', $desktop);
        } catch (\Throwable) {
            // The answer itself is not what this is about.
        }
        self::assertSame(1, $free);
    }

    private function otherConnection(): PDO
    {
        $user = (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity');
        $password = (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev');
        $base = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN'));
        // Advisory locks are kept per database, so it has to be the same one.
        $db = $this->pdo->query('SELECT current_database()');
        self::assertNotFalse($db);
        $dsn = preg_replace('/dbname=[^;]+/', 'dbname=' . $db->fetchColumn(), $base) ?? $base;

        return new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    public function testEachSideCallsOnlyItsOwnRoutes(): void
    {
        [$desktop] = $this->desktop(self::AMRO);
        [$phone] = $this->phone(self::AMRO);

        $phoneAtDesktop = $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $phone, ['code_hash' => hash('sha256', self::CODE)]);
        self::assertSame(403, $phoneAtDesktop->getStatusCode());
        self::assertSame('desktop_only', $this->json($phoneAtDesktop)['details']['code']);
        self::assertSame(403, $this->call('desktopPairings', 'GET', '/api/remote/desktop/pairings', $phone)->getStatusCode());
        self::assertSame(403, $this->call('wake', 'POST', '/api/remote/desktop/push', $phone, [])->getStatusCode());

        $desktopAtPhone = $this->call('phonePairings', 'GET', '/api/remote/phone/pairings', $desktop);
        self::assertSame(403, $desktopAtPhone->getStatusCode());
        self::assertSame('phone_only', $this->json($desktopAtPhone)['details']['code']);

        self::assertSame(401, $this->call('frames', 'GET', '/api/remote/frames', null)->getStatusCode());

        // A token from no recorded sign-in (a hand-minted one) is not a phone.
        $loose = $this->jwt->create(['profile_id' => self::AMRO, 'active_tenant_id' => self::BAKERY, 'email' => 'amro@example.com', 'role' => 'user', 'token_epoch' => 0], 900, 'access');
        self::assertSame(403, $this->call('phonePairings', 'GET', '/api/remote/phone/pairings', $loose)->getStatusCode());

        self::assertSame(422, $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => strtoupper(hash('sha256', 'x'))])->getStatusCode());
    }

    public function testAWrongCodeIsCountedAndFiveLockIt(): void
    {
        [$desktop, $deviceId] = $this->desktop(self::AMRO);
        [$phone] = $this->phone(self::AMRO);
        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);

        for ($i = 0; $i < RemoteRelay::CODE_MAX_FAILURES; $i++) {
            $wrong = $this->pair($phone, $deviceId, 'WRONG-' . $i);
            self::assertSame(422, $wrong->getStatusCode());
            self::assertSame('invalid_code', $this->json($wrong)['details']['code']);
        }
        self::assertSame(422, $this->pair($phone, $deviceId)->getStatusCode(), 'five wrong tries kill the code');

        // An unknown computer answers exactly like a wrong code.
        $unknown = $this->pair($phone, 999_999);
        self::assertSame(422, $unknown->getStatusCode());
        self::assertSame($this->json($wrong)['error'], $this->json($unknown)['error']);

        // A new code works, once.
        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);
        self::assertSame(201, $this->pair($phone, $deviceId)->getStatusCode());
        self::assertSame(422, $this->pair($phone, $deviceId)->getStatusCode(), 'a code is used once');
    }

    public function testAnExpiredOrReplacedCodeDoesNotWork(): void
    {
        [$desktop, $deviceId] = $this->desktop(self::AMRO);
        [$phone] = $this->phone(self::AMRO);
        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);
        $this->now += RemoteRelay::CODE_SECONDS + 1;
        self::assertSame(422, $this->pair($phone, $deviceId)->getStatusCode(), 'two minutes, then gone');

        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);
        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', 'A-NEWER-CODE')]);
        self::assertSame(422, $this->pair($phone, $deviceId)->getStatusCode(), 'a newer code replaces the old one');
        self::assertSame(201, $this->pair($phone, $deviceId, 'A-NEWER-CODE')->getStatusCode());
    }

    public function testOnlyTheSamePersonPairs(): void
    {
        [$desktop, $deviceId] = $this->desktop(self::AMRO);
        [$awssPhone] = $this->phone(self::AWSS);
        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);

        $other = $this->pair($awssPhone, $deviceId);
        self::assertSame(403, $other->getStatusCode());
        self::assertSame('other_person', $this->json($other)['details']['code']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM remote_pairings'));

        // Someone in another workspace never finds the computer at all.
        [$emadPhone] = $this->phone(self::EMAD, self::COURIERS);
        self::assertSame(422, $this->pair($emadPhone, $deviceId)->getStatusCode());
    }

    public function testALockedDeviceIsRefusedAndItsPairingsStop(): void
    {
        [$desktop, $deviceId, $id] = $this->activePairing();
        [$phone] = [$this->lastPhone];

        // Revoked: the device's current access token still validates for its
        // last minutes, but the relay refuses the computer.
        (new DeviceCredentialService($this->pdo, $this->jwt))->revokeById($deviceId, self::AMRO, self::BAKERY);
        $locked = $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);
        self::assertSame(423, $locked->getStatusCode());
        self::assertSame('device_locked', $this->json($locked)['details']['code']);
        self::assertSame(423, $this->call('frames', 'GET', '/api/remote/frames', $desktop)->getStatusCode());

        self::assertSame(404, $this->frame($phone, $id, 'still there?')->getStatusCode());
        self::assertSame([], $this->json($this->call('phonePairings', 'GET', '/api/remote/phone/pairings', $phone))['data']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM remote_pairings'), 'revoking cleans up');
    }

    public function testAnExpiredDeviceIsRefusedEvenWithoutTheHook(): void
    {
        [$desktop, , $id] = $this->activePairing();
        $phone = $this->lastPhone;
        $this->pdo->exec("UPDATE devices SET expires_at = '2000-01-01 00:00:00'");

        self::assertSame(423, $this->call('desktopPairings', 'GET', '/api/remote/desktop/pairings', $desktop)->getStatusCode());
        self::assertSame(404, $this->frame($phone, $id, 'x')->getStatusCode(), 'the relay checks the device on every call');
    }

    public function testSigningThePhoneOutCutsThePairing(): void
    {
        [$desktop, , $id] = $this->activePairing();
        $phone = $this->lastPhone;
        $this->frame($desktop, $id, 'waiting for the phone');

        $claims = $this->jwt->parse($phone);
        self::assertIsArray($claims);
        self::assertTrue((new SessionService($this->pdo))->revokeByJti((string) ($claims['jti'] ?? '')));

        self::assertSame(401, $this->call('phonePairings', 'GET', '/api/remote/phone/pairings', $phone)->getStatusCode());
        self::assertSame([], $this->json($this->call('desktopPairings', 'GET', '/api/remote/desktop/pairings', $desktop))['data']);
        self::assertSame(404, $this->frame($desktop, $id, 'anyone there?')->getStatusCode());
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM remote_pairings'), 'signing out cleans up');
    }

    public function testAnEndedSessionOrMembershipStopsRelayingEvenWithoutTheHook(): void
    {
        [$desktop, , $id] = $this->activePairing();
        $phone = $this->lastPhone;
        $this->frame($desktop, $id, 'one');

        // "Log out everywhere" raises the profile's number without touching the rows.
        $this->pdo->exec('UPDATE profiles SET token_epoch = 0 WHERE id = ' . self::AMRO);
        $this->pdo->exec('UPDATE sessions SET token_epoch = 7');
        self::assertSame([], $this->json($this->call('desktopPairings', 'GET', '/api/remote/desktop/pairings', $desktop))['data']);
        $this->pdo->exec('UPDATE sessions SET token_epoch = NULL');
        self::assertCount(1, $this->json($this->call('desktopPairings', 'GET', '/api/remote/desktop/pairings', $desktop))['data']);

        // Leaving the workspace: the token itself stops working, and the
        // pairing stops relaying for the other side too.
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::AMRO);
        self::assertSame(401, $this->call('frames', 'GET', '/api/remote/frames', $phone)->getStatusCode());
        self::assertSame([], $this->relay->pairingsForDevice(self::BAKERY, $this->scalar('SELECT device_id FROM remote_pairings')));
    }

    public function testPairingsExpire(): void
    {
        [$desktop, $deviceId] = $this->desktop(self::AMRO);
        [$phone] = $this->phone(self::AMRO);
        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);
        $id = $this->json($this->pair($phone, $deviceId))['data']['id'];

        $this->now += RemoteRelay::PENDING_SECONDS + 1;
        self::assertSame([], $this->json($this->call('desktopPairings', 'GET', '/api/remote/desktop/pairings', $desktop))['data'], 'unconfirmed for ten minutes');
        self::assertSame(404, $this->call('confirm', 'POST', "/api/remote/desktop/pairings/{$id}/confirm", $desktop, [], ['id' => $id])->getStatusCode());

        [, , $active] = $this->activePairing($desktop, $deviceId, $phone);
        $this->pdo->prepare('UPDATE remote_pairings SET confirmed_at = ?, last_seen_at = ? WHERE id = ?')
            ->execute([gmdate('Y-m-d H:i:s', $this->now - 90 * 86400 - 1), gmdate('Y-m-d H:i:s', $this->now - 90 * 86400 - 1), $active]);
        self::assertSame([], $this->json($this->call('desktopPairings', 'GET', '/api/remote/desktop/pairings', $desktop))['data'], '90 days unused');
        self::assertSame(404, $this->frame($phone, $active, 'x')->getStatusCode());
    }

    public function testADesktopHoldsAtMostTenPairings(): void
    {
        [$desktop, $deviceId] = $this->desktop(self::AMRO);
        [$phone] = $this->phone(self::AMRO);
        for ($i = 0; $i < RemoteRelay::MAX_PAIRINGS_PER_DEVICE; $i++) {
            $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE . $i)]);
            self::assertSame(201, $this->pair($phone, $deviceId, self::CODE . $i)->getStatusCode());
        }
        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);
        $full = $this->pair($phone, $deviceId);
        self::assertSame(409, $full->getStatusCode());
        self::assertSame('too_many_pairings', $this->json($full)['details']['code']);
    }

    public function testThePairingRequestIsChecked(): void
    {
        [$desktop, $deviceId] = $this->desktop(self::AMRO);
        [$phone] = $this->phone(self::AMRO);
        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);
        $body = ['device_id' => $deviceId, 'code' => self::CODE, 'name' => 'Amro Pixel', 'public_key' => base64_encode('k')];

        foreach ([
            ['name' => ''],
            ['name' => str_repeat('n', 81)],
            ['public_key' => 'not base64!'],
            ['public_key' => base64_encode(str_repeat('k', 4097))],
            ['device_id' => '5'],
        ] as $bad) {
            self::assertSame(422, $this->call('pair', 'POST', '/api/remote/phone/pairings', $phone, $bad + $body)->getStatusCode(), (string) json_encode(array_keys($bad)));
        }
        self::assertSame(201, $this->call('pair', 'POST', '/api/remote/phone/pairings', $phone, ['name' => str_repeat('n', 80)] + $body)->getStatusCode());
    }

    public function testFramesAreCappedAndRateLimited(): void
    {
        [$desktop, , $id] = $this->activePairing();
        $phone = $this->lastPhone;

        self::assertSame(413, $this->frame($phone, $id, str_repeat('x', RemoteRelay::FRAME_MAX_BYTES + 1))->getStatusCode());
        self::assertSame(202, $this->frame($phone, $id, str_repeat('x', RemoteRelay::FRAME_MAX_BYTES))->getStatusCode());
        self::assertSame(422, $this->call('postFrame', 'POST', '/api/remote/frames', $phone, ['pairing' => $id, 'frame' => 'not base64!'])->getStatusCode());
        self::assertSame(422, $this->call('postFrame', 'POST', '/api/remote/frames', $phone, ['pairing' => 'nope', 'frame' => 'eA=='])->getStatusCode());
        self::assertSame(404, $this->frame($phone, '00000000-0000-4000-8000-000000000000', 'x')->getStatusCode());

        for ($i = 1; $i < RemoteRelay::FRAMES_PER_MINUTE; $i++) {
            self::assertSame(202, $this->frame($phone, $id, 'f' . $i)->getStatusCode());
        }
        $busy = $this->frame($phone, $id, 'one too many');
        self::assertSame(429, $busy->getStatusCode());
        self::assertSame('60', $busy->getHeaders()['retry-after'] ?? null);
        self::assertSame(202, $this->frame($desktop, $id, 'the other direction has its own limit')->getStatusCode());

        $this->now += 61;
        self::assertSame(202, $this->frame($phone, $id, 'a minute later')->getStatusCode());

        // A page is at most 100 frames, and frames go after five minutes.
        $page = $this->json($this->call('frames', 'GET', '/api/remote/frames?after=0', $desktop));
        self::assertCount(RemoteRelay::PAGE, $page['data']);
        $this->now += RemoteRelay::FRAME_KEEP_SECONDS + 1;
        self::assertSame([], $this->json($this->call('frames', 'GET', '/api/remote/frames?after=0', $desktop))['data']);
        $this->frame($phone, $id, 'prunes the old ones');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM remote_frames WHERE to_side = 'desktop'"));
    }

    public function testThePushIsContentFreeAndGoesToThePairedPhone(): void
    {
        [$desktop, , $id] = $this->activePairing();
        $sessionId = $this->scalar('SELECT session_id FROM remote_pairings');
        $devices = new PushDeviceRepository($this->pdo);
        $devices->register(self::AMRO, $sessionId, 'fcm', 'android', 'tok-paired', '', 'Amro Pixel', '1.0.0');
        $devices->register(self::AMRO, null, 'fcm', 'android', 'tok-tablet', '', 'Amro tablet', '1.0.0');
        $this->fcm->answers = ['tok-paired' => NativePushSender::SENT, 'tok-tablet' => NativePushSender::SENT];

        $woke = $this->call('wake', 'POST', '/api/remote/desktop/push', $desktop, []);
        self::assertSame(202, $woke->getStatusCode(), $woke->getBody());
        self::assertSame(['data' => ['sent' => 1]], $this->json($woke));
        self::assertSame([[
            'token' => 'tok-paired',
            'push' => [
                'title' => 'Amro laptop', 'body' => 'Needs you', 'url' => '', 'tag' => 'remote.wake',
                'tenant_id' => self::BAKERY, 'urgent' => true, 'type' => 'remote.wake', 'pairing' => $id,
            ],
        ]], $this->fcm->sent, 'only the desktop\'s name and "needs you", to the phone that paired');

        self::assertSame(['data' => ['sent' => 0]], $this->json($this->call('wake', 'POST', '/api/remote/desktop/push', $desktop, [])), 'once per 30 seconds');

        $this->now += RemoteRelay::PUSH_GAP_SECONDS + 1;
        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = " . self::AMRO);
        self::assertSame(['data' => ['sent' => 1]], $this->json($this->call('wake', 'POST', '/api/remote/desktop/push', $desktop, [])));
        self::assertSame('بحاجة إليك', $this->fcm->lastBody());
    }

    public function testThePushFallsBackToThePersonsPhonesAndSkipsPendingPairings(): void
    {
        [$desktop, $deviceId] = $this->desktop(self::AMRO);
        [$phone] = $this->phone(self::AMRO);
        (new PushDeviceRepository($this->pdo))->register(self::AMRO, null, 'fcm', 'android', 'tok-any', '', 'Amro Pixel', '1.0.0');
        $this->fcm->answers = ['tok-any' => NativePushSender::SENT];
        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);
        $id = $this->json($this->pair($phone, $deviceId))['data']['id'];

        self::assertSame(['data' => ['sent' => 0]], $this->json($this->call('wake', 'POST', '/api/remote/desktop/push', $desktop, [])), 'a pending pairing gets no push');
        $this->call('confirm', 'POST', "/api/remote/desktop/pairings/{$id}/confirm", $desktop, [], ['id' => $id]);
        self::assertSame(['data' => ['sent' => 1]], $this->json($this->call('wake', 'POST', '/api/remote/desktop/push', $desktop, [])));
    }

    public function testSubscribeOpensOnlyTheCallersTopic(): void
    {
        [$desktop, $deviceId] = $this->desktop(self::AMRO);
        $sub = $this->call('subscribe', 'GET', '/api/remote/subscribe', $desktop);
        self::assertSame(200, $sub->getStatusCode(), $sub->getBody());
        $data = $this->json($sub)['data'];
        self::assertSame('https://whity.example/.well-known/mercure', $data['hub']);
        self::assertSame(RealtimeHub::remoteDeviceTopic(self::BAKERY, $deviceId), $data['topic']);
        $payload = json_decode(base64_decode(strtr(explode('.', $data['token'])[1], '-_', '+/')), true);
        self::assertSame([['match' => $data['topic']]], $payload['authorization_details'][0]['topics']);

        $this->hubUp = false;
        self::assertSame(404, $this->call('subscribe', 'GET', '/api/remote/subscribe', $desktop)->getStatusCode(), 'no hub: poll instead');
    }

    public function testAnotherWorkspaceNeverReachesThePairing(): void
    {
        [, $deviceId, $id] = $this->activePairing();
        $sessionId = $this->scalar('SELECT session_id FROM remote_pairings');

        // The same device and session ids, read as a caller in another workspace.
        $outsiderDesktop = RemoteCaller::desktop(self::COURIERS, self::AMRO, $deviceId);
        $outsiderPhone = RemoteCaller::phone(self::COURIERS, self::AMRO, $sessionId);
        self::assertSame([], $this->relay->pairingsFor($outsiderDesktop));
        self::assertSame([], $this->relay->pairingsFor($outsiderPhone));
        self::assertNull($this->relay->confirm($outsiderDesktop, $id));
        self::assertFalse($this->relay->remove($outsiderDesktop, $id));
        self::assertFalse($this->relay->remove($outsiderPhone, $id));
        self::assertSame(['refused' => 'missing'], $this->relay->post($outsiderPhone, $id, 'eA=='));
        self::assertSame([], $this->relay->frames($outsiderDesktop, 0));
        self::assertNull($this->relay->device(self::COURIERS, self::AMRO, $deviceId));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM remote_pairings'), 'untouched');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private string $lastPhone = '';

    /**
     * An active pairing between Amro's desktop and phone.
     *
     * @return array{0: string, 1: int, 2: string} the desktop's token, its device id, the pairing id
     */
    private function activePairing(?string $desktop = null, ?int $deviceId = null, ?string $phone = null): array
    {
        if ($desktop === null || $deviceId === null) {
            [$desktop, $deviceId] = $this->desktop(self::AMRO);
        }
        if ($phone === null) {
            [$phone] = $this->phone(self::AMRO);
        }
        $this->lastPhone = $phone;
        $this->call('storeCode', 'POST', '/api/remote/desktop/codes', $desktop, ['code_hash' => hash('sha256', self::CODE)]);
        $paired = $this->pair($phone, $deviceId);
        self::assertSame(201, $paired->getStatusCode(), $paired->getBody());
        $id = $this->json($paired)['data']['id'];
        self::assertSame(200, $this->call('confirm', 'POST', "/api/remote/desktop/pairings/{$id}/confirm", $desktop, [], ['id' => $id])->getStatusCode());

        return [$desktop, $deviceId, $id];
    }

    /**
     * The desktop app's own sign-in: enrol, then exchange the credential.
     *
     * @return array{0: string, 1: int} its access token and device id
     */
    private function desktop(int $profileId): array
    {
        $issued = (new DeviceCredentialService($this->pdo, $this->jwt))->issue($profileId, self::BAKERY, 'amro@example.com', 'Amro laptop', 'windows', null);
        $res = (new AuthHandler($this->pdo, $this->jwt, $this->validator()))->handleDeviceTokenExchange(
            new Request('POST', '/api/devices/token', ['Authorization' => 'Bearer ' . $issued['token']])
        );
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        $token = (string) $this->json($res)['access_token'];
        $claims = $this->jwt->parse($token);
        self::assertSame($issued['id'], $claims[AuthHandler::DEVICE_CLAIM] ?? null, 'the exchanged token names its device');

        return [$token, $issued['id']];
    }

    /**
     * A phone signed in as the person: an access token and its session row.
     *
     * @return array{0: string, 1: int} its access token and session id
     */
    private function phone(int $profileId, int $tenantId = self::BAKERY): array
    {
        $token = $this->jwt->create(['profile_id' => $profileId, 'active_tenant_id' => $tenantId, 'email' => "p{$profileId}@example.com", 'role' => 'user', 'token_epoch' => 0], 900, 'access');
        $jti = (string) ($this->jwt->parse($token)['jti'] ?? '');
        $this->pdo->prepare('INSERT INTO sessions (profile_id, tenant_id, refresh_jti, access_jti, expires_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$profileId, $tenantId, 'r-' . $jti, $jti, gmdate('Y-m-d H:i:s', time() + 86400)]);

        return [$token, (int) $this->pdo->lastInsertId()];
    }

    private function pair(string $phone, int $deviceId, string $code = self::CODE): Response
    {
        return $this->call('pair', 'POST', '/api/remote/phone/pairings', $phone, [
            'device_id' => $deviceId, 'code' => $code, 'name' => 'Amro Pixel', 'public_key' => base64_encode('phone-public-key'),
        ]);
    }

    private function frame(string $token, string $pairing, string $bytes): Response
    {
        return $this->call('postFrame', 'POST', '/api/remote/frames', $token, ['pairing' => $pairing, 'frame' => base64_encode($bytes)]);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $params
     */
    private function call(string $method, string $verb, string $path, ?string $token, ?array $body = null, array $params = []): Response
    {
        $headers = $token !== null ? ['Authorization' => 'Bearer ' . $token] : [];
        $request = new Request($verb, $path, $headers, $body !== null ? (string) json_encode($body) : '');

        return $this->handler()->{$method}($request, $params);
    }

    private function handler(): RemoteApiHandler
    {
        $hub = new RealtimeHub(self::SECRET, $this->hubUp ? function (array $topics, string $data): void {
            $this->published[] = ['topics' => $topics, 'data' => $data];
        } : null);
        if (!$this->hubUp && function_exists('mercure_publish')) {
            self::markTestSkipped('This PHP has a built-in Mercure hub.');
        }

        return new RemoteApiHandler(
            $this->validator(),
            $this->relay,
            $this->pdo,
            new NativePush(new PushDeviceRepository($this->pdo), [$this->fcm]),
            $hub,
            'https://whity.example/.well-known/mercure',
            function (int $seconds): void {
                if ($this->sleepFails) {
                    throw new \RuntimeException('The wait was cut short.');
                }
                $this->slept += $seconds;
            },
            null,
            $this->place,
            $this->store,
        );
    }

    private function validator(): TokenValidator
    {
        return new TokenValidator($this->jwt, $this->pdo);
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $data = json_decode($response->getBody(), true);
        self::assertIsArray($data, $response->getBody());

        return $data;
    }

    private function scalar(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Couriers', 'couriers')");
        $role = $this->scalar("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        foreach ([self::AMRO => ['Amro Saleh', self::BAKERY], self::AWSS => ['Awss Haddad', self::BAKERY], self::EMAD => ['Emad Nasser', self::COURIERS]] as $id => [$name, $tenant]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES ({$id}, 'p{$id}@example.com', true, true, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, {$tenant}, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
    }
}

/** A push provider that answers from a script, by token, and remembers what it was sent. */
final class RemoteFakeSender implements NativePushSender
{
    /** @var array<string, 'sent'|'gone'|'retry'|'failed'> */
    public array $answers = [];
    /** @var list<array{token: string, push: array<string, mixed>}> */
    public array $sent = [];

    public function provider(): string
    {
        return 'fcm';
    }

    /** The body of the last push it was sent. */
    public function lastBody(): ?string
    {
        $last = $this->sent[count($this->sent) - 1] ?? null;
        $body = $last['push']['body'] ?? null;

        return is_string($body) ? $body : null;
    }

    public function configured(): bool
    {
        return true;
    }

    public function send(array $device, array $push): string
    {
        $this->sent[] = ['token' => $device['token'], 'push' => $push];

        return $this->answers[$device['token']] ?? NativePushSender::RETRY;
    }
}
