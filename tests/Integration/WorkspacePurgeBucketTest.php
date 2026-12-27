<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\FullWorkspaces;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Tenant\Deletion\DeletionProgress;
use Whity\Core\Tenant\Deletion\PurgeResult;
use Whity\Core\Tenant\Deletion\WorkspacePurge;
use Whity\Core\Tenant\TenantContext;
use Whity\Storage\S3\ObjectHttpResponse;
use Whity\Storage\S3\ObjectHttpTransport;
use Whity\Storage\S3\S3Config;
use Whity\Storage\S3\S3StorageDriver;
use Whity\Storage\S3\SigV4Signer;
use Whity\Storage\S3\StreamObjectHttpTransport;
use Whity\Storage\StorageException;

/**
 * Deleting a workspace whose files are in a bucket (WHIT-1368), against a real
 * S3-compatible server. CI starts one and runs this file with
 * `--fail-on-skipped`; without WHITY_TEST_S3_ENDPOINT it skips.
 */
final class WorkspacePurgeBucketTest extends TestCase
{
    private const GONE = 9_000_001;
    private const STAYS = 90_000_011;

    /** Names people give their files, and one with nothing in it. */
    private const NAMES = [
        'documents/a.pdf' => 'A',
        'documents/عقد الإيجار 2026.pdf' => 'ARABIC',
        "documents/Q1 + Q2 & 50% (final) 'v2' #3?.pdf" => 'SIGNS',
        'documents/100%2Fpercent.pdf' => 'PERCENT',
        'branding/logo.png' => 'LOGO',
        'uploads/empty.txt' => '',
    ];

    private PDO $pdo;
    private string $endpoint;
    private string $accessKey;
    private string $secretKey;
    private string $bucket;
    private S3StorageDriver $files;

    protected function setUp(): void
    {
        $this->endpoint = (string) getenv('WHITY_TEST_S3_ENDPOINT');
        if ($this->endpoint === '') {
            self::markTestSkipped('Needs an S3-compatible server in WHITY_TEST_S3_ENDPOINT.');
        }
        $this->accessKey = (string) getenv('WHITY_TEST_S3_ACCESS_KEY');
        $this->secretKey = (string) getenv('WHITY_TEST_S3_SECRET_KEY');
        TenantContext::reset();
        $this->pdo = FullWorkspaces::database();
        $this->bucket = $this->makeBucket();
        $this->files = $this->driver($this->bucket);
    }

    /** As the hourly job runs it, with the storage from the installation's own configuration. */
    public function testOnlyTheFilesOfThisWorkspaceGoAndACustomersOwnBucketIsNotTouched(): void
    {
        $own = $this->makeBucket();
        // Its subscription is over: nothing here could stop one that is not (WHIT-2130).
        $this->fillBoth(['tenant_plan' => ['status' => 'canceled'], 'tenant_storage_config' => ['driver' => 's3', 'endpoint' => $this->endpoint, 'bucket' => $own, 'access_key' => $this->accessKey]]);
        $theirs = $this->driver($own);
        $theirs->put('tenants/' . self::GONE . '/documents/a.pdf', 'IN THEIR OWN BUCKET');
        foreach (self::NAMES as $name => $contents) {
            $this->files->put('tenants/' . self::GONE . '/' . $name, $contents);
            $this->files->put('tenants/' . self::STAYS . '/' . $name, $contents);
        }
        // A list comes a thousand at a time.
        for ($i = 0; $i < 1001; $i++) {
            $this->files->put('tenants/' . self::GONE . "/many/{$i}.txt", 'x');
        }
        $this->files->put('branding/installation.png', 'THE INSTALLATION');
        self::assertCount(1001 + count(self::NAMES), $this->files->list('tenants/' . self::GONE . '/'));

        $env = [
            'STORAGE_DRIVER' => 's3', 'STORAGE_S3_ENDPOINT' => $this->endpoint, 'STORAGE_S3_REGION' => 'us-east-1',
            'STORAGE_S3_BUCKET' => $this->bucket, 'STORAGE_S3_ACCESS_KEY' => $this->accessKey, 'STORAGE_S3_SECRET_KEY' => $this->secretKey,
        ];
        $before = $_ENV;
        $_ENV = [...$_ENV, ...$env];
        try {
            $result = WorkspacePurge::forInstallation($this->pdo, new HookManager(), static fn (): array => [], lookAgain: 0)->run(self::GONE);
        } finally {
            $_ENV = $before;
        }

        self::assertSame(PurgeResult::DELETED, $result->state, implode(' ', $result->reasons));
        self::assertSame([], $this->files->list('tenants/' . self::GONE . '/'));
        self::assertCount(count(self::NAMES), $this->files->list('tenants/' . self::STAYS . '/'));
        foreach (self::NAMES as $name => $contents) {
            self::assertSame($contents, $this->files->get('tenants/' . self::STAYS . '/' . $name), $name);
        }
        self::assertSame('THE INSTALLATION', $this->files->get('branding/installation.png'));
        self::assertCount(1, $this->files->list('deleted-workspaces/' . self::GONE . '-'));
        self::assertSame('IN THEIR OWN BUCKET', $theirs->get('tenants/' . self::GONE . '/documents/a.pdf'));
        self::assertSame(['tenants/' . self::GONE . '/documents/a.pdf'], $theirs->list(''));
    }

    /** The rest goes, the deletion does not end, the operator reads why, and the next run finishes it. */
    public function testAFileThatCanNotBeDeletedIsTriedAgainAndHoldsTheEnd(): void
    {
        $this->fillBoth();
        $stuck = 'tenants/' . self::GONE . '/documents/a.pdf';
        foreach (['documents/a.pdf', 'documents/b.pdf', 'uploads/c.pdf'] as $name) {
            $this->files->put('tenants/' . self::GONE . '/' . $name, 'OURS');
        }
        $this->files->put('tenants/' . self::STAYS . '/documents/a.pdf', 'THEIRS');
        $transport = new class (new StreamObjectHttpTransport()) implements ObjectHttpTransport {
            public ?string $refuse = null;
            public int $refused = 0;

            public function __construct(private readonly ObjectHttpTransport $server)
            {
            }

            public function send(string $method, string $url, array $headers, ?string $body): ObjectHttpResponse
            {
                if ($method === 'DELETE' && $this->refuse !== null && str_ends_with($url, $this->refuse)) {
                    $this->refused++;

                    return new ObjectHttpResponse(503, [], '');
                }

                return $this->server->send($method, $url, $headers, $body);
            }
        };
        $transport->refuse = $stuck;
        $purge = fn (): PurgeResult => (new WorkspacePurge($this->pdo, $this->driver($this->bucket, $transport), static fn (): array => [], new HookManager(), lookAgain: 0))->run(self::GONE);

        $result = $purge();
        self::assertSame(PurgeResult::STUCK, $result->state);
        self::assertStringContainsString("Files can't be deleted from the file storage.", implode(' ', $result->reasons));
        self::assertStringNotContainsString('a.pdf', implode(' ', $result->reasons), 'The activity log keeps this for good.');
        self::assertSame([['code' => 'files', 'details' => [$stuck], 'more' => 0]], DeletionProgress::waiting($this->pdo)[0]['waits']['reasons'] ?? []);
        self::assertGreaterThan(1, $transport->refused, 'It tried more than once.');
        self::assertSame([$stuck], $this->files->list('tenants/' . self::GONE . '/'), 'One file does not keep the others.');
        self::assertSame(0, $this->contacts(self::GONE), 'Nor the rows.');
        self::assertSame('purging', $this->lifecycle(), 'It is not called deleted.');
        self::assertSame(PurgeResult::STUCK, $purge()->state, 'An hour later, still.');

        $transport->refuse = null;
        $result = $purge();
        self::assertSame(PurgeResult::DELETED, $result->state, implode(' ', $result->reasons));
        self::assertSame([], $this->files->list('tenants/' . self::GONE . '/'));
        self::assertSame('deleted', $this->lifecycle());
        self::assertSame(1, $this->contacts(self::STAYS));
        self::assertSame('THEIRS', $this->files->get('tenants/' . self::STAYS . '/documents/a.pdf'));
    }

    /** A bucket that can't be read must not look empty. */
    public function testABucketThatDoesNotAnswerStopsItBeforeAnythingIsGone(): void
    {
        $this->fillBoth();
        $purge = new WorkspacePurge($this->pdo, $this->driver('no-such-bucket-' . bin2hex(random_bytes(4))), static fn (): array => [], new HookManager(), lookAgain: 0);
        $result = $purge->run(self::GONE);
        self::assertSame(PurgeResult::HELD, $result->state);
        self::assertStringContainsString('file storage', implode(' ', $result->reasons));
        self::assertSame('closing', $this->lifecycle());
        self::assertSame(1, $this->contacts(self::GONE));
    }

    /** @param array<string, array<string, int|string|null>> $values for the one to be deleted */
    private function fillBoth(array $values = []): void
    {
        FullWorkspaces::fill($this->pdo, self::GONE, [...$values, 'tenants' => [
            'slug' => 'northwind', 'lifecycle' => 'closing', 'deletion_purge_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'deletion_progress' => null,
        ]]);
        FullWorkspaces::fill($this->pdo, self::STAYS, ['tenants' => ['deletion_progress' => null]]);
        FullWorkspaces::strict($this->pdo);
    }

    /** A server that lets anybody in would prove nothing about how requests are signed. */
    public function testTheServerRefusesAWrongKey(): void
    {
        $wrong = new S3StorageDriver(new S3Config($this->endpoint, 'us-east-1', $this->bucket, $this->accessKey, 'wrong'), new StreamObjectHttpTransport());
        $this->expectException(StorageException::class);
        $wrong->list('tenants/');
    }

    private function driver(string $bucket, ?ObjectHttpTransport $transport = null): S3StorageDriver
    {
        return new S3StorageDriver(
            new S3Config($this->endpoint, 'us-east-1', $bucket, $this->accessKey, $this->secretKey),
            $transport ?? new StreamObjectHttpTransport(),
        );
    }

    /** The driver never makes buckets, so the test signs that request itself. */
    private function makeBucket(): string
    {
        $bucket = 'purge-' . bin2hex(random_bytes(8));
        $parts = parse_url($this->endpoint);
        self::assertIsArray($parts);
        $at = gmdate('Ymd\THis\Z');
        $nothing = hash('sha256', '');
        $headers = ['Host' => ($parts['host'] ?? '') . ':' . ($parts['port'] ?? 80), 'x-amz-date' => $at, 'x-amz-content-sha256' => $nothing];
        $headers['Authorization'] = (new SigV4Signer($this->accessKey, $this->secretKey, 'us-east-1'))
            ->authorizationHeader('PUT', '/' . $bucket, [], $headers, $nothing, $at);
        $made = (new StreamObjectHttpTransport())->send('PUT', $this->endpoint . '/' . $bucket, [...$headers, 'Content-Length' => '0'], null);
        self::assertSame(200, $made->status, $made->body);

        return $bucket;
    }

    private function lifecycle(): string
    {
        $stmt = $this->pdo->prepare('SELECT lifecycle FROM tenants WHERE id = ?');
        $stmt->execute([self::GONE]);

        return (string) $stmt->fetchColumn();
    }

    private function contacts(int $tenantId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM contacts WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);

        return (int) $stmt->fetchColumn();
    }
}
