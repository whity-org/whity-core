<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Observability\ErrorGroupRepository;
use Whity\Core\Observability\ErrorReferenceRepository;
use Whity\Core\Observability\ErrorTrackerFactory;
use Whity\Core\Observability\HandledServerError;
use Whity\Core\Observability\Jobs\PruneErrorsJob;
use Whity\Core\Observability\SettingKeys;
use Whity\Core\Settings\GlobalSettingsRepository;

/** WHIT-1761: the reference a person was shown finds its entry in the error list. */
final class ErrorReferencesRealEngineTest extends TestCase
{
    private PDO $pdo;
    private ErrorGroupRepository $groups;
    private ErrorReferenceRepository $references;
    private GlobalSettingsRepository $settings;

    /** @var list<array{int, string}> */
    private array $alerts = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco')");
        $this->groups = new ErrorGroupRepository($this->pdo);
        $this->references = new ErrorReferenceRepository($this->pdo);
        $this->settings = new GlobalSettingsRepository($this->pdo);
    }

    private function tracker(): \Whity\Core\Observability\ErrorTracker
    {
        return ErrorTrackerFactory::live(
            $this->pdo,
            fn (string $key): ?string => $this->settings->get($key),
            static fn (string $ciphertext): string => $ciphertext,
            [],
            function (int $id, string $why): void {
                $this->alerts[] = [$id, $why];
            },
        );
    }

    public function testEveryReferenceOfARepeatingErrorFindsItAndNotOnlyTheLast(): void
    {
        $this->settings->set(SettingKeys::ENABLED, 'true');
        $tracker = $this->tracker();
        foreach (['aaaa-0001', 'aaaa-0002', 'aaaa-0003'] as $reference) {
            $tracker->captureException(
                new HandledServerError(500, 'GET', '/api/v1/orders/{id}', 'Failed to load the order'),
                ['request_id' => $reference, 'tenant_id' => 1]
            );
        }

        $id = $this->references->groupId('aaaa-0001');
        self::assertNotNull($id);
        self::assertSame($id, $this->references->groupId('aaaa-0003'));
        self::assertSame($id, $this->references->groupId(' AAAA0002 '));
        self::assertNull($this->references->groupId('ffff-ffff'));
        self::assertNull($this->references->groupId("' OR 1=1"));

        $entry = $this->groups->summary($id);
        self::assertNotNull($entry);
        self::assertSame(3, (int) $entry['occurrences']);
        self::assertSame('GET /api/v1/orders/{id}', $entry['file']);
        self::assertNull($entry['line']);
        self::assertSame([[$id, 'new']], $this->alerts, 'One email for a new error, by default, and none for a repeat.');
    }

    public function testTheEntryNamesTheCauseTheHandlerLogged(): void
    {
        $this->settings->set(SettingKeys::ENABLED, 'true');
        $cause = new \LogicException('Undefined array key "total_due"');
        $this->tracker()->captureException(new HandledServerError(500, 'GET', '/api/v1/x', 'Failed', $cause), ['request_id' => 'abcd-0001']);

        $entry = $this->groups->summary((int) $this->references->groupId('abcd-0001'));
        self::assertNotNull($entry);
        self::assertSame(\LogicException::class, $entry['type']);
        self::assertSame('GET /api/v1/x answered 500: Failed (Undefined array key "total_due")', $entry['message']);
        self::assertSame($cause->getLine(), (int) $entry['line']);
    }

    public function testTurningCollectingOnReachesAWorkerThatIsAlreadyRunning(): void
    {
        $tracker = $this->tracker();
        $tracker->captureException(new \RuntimeException('before'), ['request_id' => 'bbbb-0001']);
        self::assertNull($this->references->groupId('bbbb-0001'));

        $this->settings->set(SettingKeys::ENABLED, 'true');
        $tracker->captureException(new \RuntimeException('after'), ['request_id' => 'bbbb-0002']);
        self::assertNotNull($this->references->groupId('bbbb-0002'));
    }

    public function testAnAnswerOnPurposeIsListedAndNobodyIsEmailed(): void
    {
        $this->settings->set(SettingKeys::ENABLED, 'true');
        $this->tracker()->captureException(new HandledServerError(503, 'GET', '/api/v1/x', 'Not set up'), ['request_id' => 'cccc-0001']);

        self::assertNotNull($this->references->groupId('cccc-0001'));
        self::assertSame([], $this->alerts);
    }

    public function testOnlyTheNewestReferencesOfOneEntryAreKept(): void
    {
        $few = new ErrorReferenceRepository($this->pdo, 3, 1);
        $storm = $this->entry('storm');
        $other = $this->entry('other');
        $few->add($other, 'dddd-0000', null);
        foreach (range(1, 5) as $n) {
            $few->add($storm, 'dddd-000' . $n, 1);
        }

        self::assertNull($few->groupId('dddd-0002'));
        self::assertSame($storm, $few->groupId('dddd-0003'));
        self::assertSame($storm, $few->groupId('dddd-0005'));
        self::assertSame($other, $few->groupId('dddd-0000'));
    }

    public function testOldErrorsAndOldReferencesGo(): void
    {
        $old = $this->entry('old');
        $this->references->add($old, 'eeee-0001', 1);
        $current = $this->entry('current');
        $this->references->add($current, 'eeee-0002', 1);
        $this->references->add($current, 'eeee-0003', 1);
        $long = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
        $this->pdo->prepare('UPDATE error_groups SET last_seen_at = ? WHERE id = ?')->execute([$long, $old]);
        $this->pdo->prepare("UPDATE error_references SET created_at = ? WHERE reference = 'eeee-0002'")->execute([$long]);

        $done = (new PruneErrorsJob($this->groups, $this->references, static fn (): int => 30))->handle([]);

        self::assertSame(1, $done['errors']);
        self::assertNull($this->groups->summary($old));
        self::assertNull($this->references->groupId('eeee-0002'));
        self::assertSame($current, $this->references->groupId('eeee-0003'));
    }

    private function entry(string $name): int
    {
        return $this->groups->record($name, 'RuntimeException', $name, null, null, null, [], null)['id'];
    }
}
