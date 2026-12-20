<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ChatApiHandler;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Plugin\HostLiveUpdates;
use Whity\Core\Realtime\PluginLiveTopics;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Request;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;
use Whity\Sdk\Rbac\PermissionResolver;

/**
 * Plugin topics on the live-updates line, on the real schema (#2862, SDK
 * 1.223). The hub delivers a nudge only to tokens that name its topic, so the
 * token is where both guarantees live and where they are tested:
 *
 *  - a person's token opens a plugin topic only when they hold the topic's
 *    permission in the workspace their session is in;
 *  - a topic carries its workspace, so a nudge in one workspace never matches
 *    a token made in another, even for the same person with the same
 *    permission there.
 */
final class PluginLiveTopicsRealEngineTest extends TestCase
{
    private const SECRET = 'a_test_secret_of_at_least_32_characters';
    private const A = 1;
    private const B = 2;
    private const AMRO = 10;   // holds exams:read in A and in B
    private const AWSS = 11;   // in A, without exams:read
    private const AHMAD = 20;  // in B only, holds exams:read there

    private ChatApiHandler $handler;
    private RealtimeHub $hub;
    private PluginLiveTopics $topics;

    /** @var list<string> */
    private array $nudged = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        $pdo = SchemaFromMigrations::make(true);
        self::seed($pdo);
        $this->hub = new RealtimeHub(self::SECRET, function (array $topics, string $data): void {
            array_push($this->nudged, ...$topics);
        });
        $this->topics = new PluginLiveTopics();
        $this->topics->registerPlugin('exam_board', ['results' => 'exams:read'], ['exams:read'], static fn (): bool => false, static fn (int $t): bool => true);
        $this->topics->registerPlugin('kitchen', ['orders' => 'kitchen:read'], ['kitchen:read'], static fn (): bool => false, static fn (int $t): bool => $t === self::A);

        $grants = [
            self::A => [self::AMRO => ['exams:read', 'kitchen:read'], self::AWSS => []],
            self::B => [self::AMRO => ['exams:read', 'kitchen:read'], self::AHMAD => ['exams:read']],
        ];
        $permissions = new class ($grants) implements PermissionResolver {
            /** @param array<int, array<int, list<string>>> $grants */
            public function __construct(private readonly array $grants)
            {
            }

            public function hasPermission(int $profileId, int $tenantId, string $permission, ?string $resourceType = null, ?int $resourceId = null): bool
            {
                return in_array($permission, $this->grants[$tenantId][$profileId] ?? [], true);
            }

            public function hasRole(int $profileId, int $tenantId, string $role, ?string $resourceType = null, ?int $resourceId = null): bool
            {
                return false;
            }

            public function effectivePermissions(int $profileId, int $tenantId, ?string $resourceType = null, ?int $resourceId = null): array
            {
                return $this->grants[$tenantId][$profileId] ?? [];
            }
        };

        $chat = new ChatService(new ChatRepository($pdo), null, new DatabaseSharedStore($pdo), null, null, null, $this->hub);
        $this->handler = new ChatApiHandler($chat, permissions: $permissions, live: $this->hub, pluginTopics: $this->topics);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testATokenOpensAPluginTopicOnlyForPeopleWhoHoldItsPermission(): void
    {
        $this->in(self::A);
        $amro = $this->token(self::AMRO);
        $awss = $this->token(self::AWSS);

        self::assertContains(self::topic(self::A, 'exam_board', 'results'), $amro['topics']);
        self::assertContains(self::topic(self::A, 'kitchen', 'orders'), $amro['topics']);
        self::assertSame([], self::pluginTopics($awss['topics']), 'no exams:read, no exam topics');
        // The hub reads the token, not the list the browser was given.
        self::assertSame($amro['topics'], $amro['opens']);
        self::assertSame($awss['topics'], $awss['opens']);
    }

    public function testANudgeInOneWorkspaceNeverReachesATokenFromAnother(): void
    {
        $this->in(self::A);
        $this->publish('exam_board', 'results');
        $nudgedInA = $this->nudged;

        $this->in(self::B);
        $ahmad = $this->token(self::AHMAD);
        $amroInB = $this->token(self::AMRO);

        self::assertSame([self::topic(self::A, 'exam_board', 'results')], $nudgedInA);
        foreach ([$ahmad, $amroInB] as $token) {
            self::assertSame([], array_intersect($nudgedInA, $token['opens']), 'a token from workspace B never opens a topic of workspace A');
            foreach ($token['opens'] as $topic) {
                self::assertStringContainsString('/workspaces/' . self::B . '/', $topic);
            }
        }
        self::assertContains(self::topic(self::B, 'exam_board', 'results'), $ahmad['opens']);
        self::assertNotContains(self::topic(self::B, 'kitchen', 'orders'), $amroInB['opens'], 'kitchen is off in workspace B');
    }

    public function testThePermissionIsReadEachTimeTheTokenIsMade(): void
    {
        $this->in(self::A);
        self::assertSame([], self::pluginTopics($this->token(self::AWSS)['topics']));

        // A person outside the workspace gets no token at all.
        $this->in(self::B);
        self::assertSame(403, $this->handler->liveToken($this->as(self::AWSS))->getStatusCode());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function publish(string $plugin, string $topic): void
    {
        $hub = $this->hub;
        $topics = $this->topics;
        (new HostLiveUpdates($plugin, [$topic => 'exams:read'], static fn (): RealtimeHub => $hub, static fn (): PluginLiveTopics => $topics, static fn (): ?int => TenantContext::getTenantId()))
            ->changed($topic);
    }

    /** @return array{topics: list<string>, opens: list<string>} */
    private function token(int $who): array
    {
        $response = $this->handler->liveToken($this->as($who));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = json_decode((string) $response->getBody(), true)['data'];
        $claims = json_decode((string) json_encode(JWT::decode($data['token'], new Key(self::SECRET, 'HS256'))), true);

        return ['topics' => $data['topics'], 'opens' => array_column($claims['authorization_details'][0]['topics'], 'match')];
    }

    /**
     * @param list<string> $topics
     * @return list<string>
     */
    private static function pluginTopics(array $topics): array
    {
        return array_values(array_filter($topics, static fn (string $t): bool => str_contains($t, '/plugins/')));
    }

    private static function topic(int $tenantId, string $plugin, string $topic): string
    {
        return "https://realtime.whity.invalid/workspaces/{$tenantId}/plugins/{$plugin}/topics/{$topic}";
    }

    private function in(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
        $this->nudged = [];
    }

    private function as(int $profileId): Request
    {
        $request = new Request('GET', '/x', ['Content-Type' => 'application/json'], '');
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    private static function seed(PDO $pdo): void
    {
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec('INSERT INTO tenants (id, name, slug) VALUES (' . self::A . ", 'Example Bakery', 'bakery'), (" . self::B . ", 'Example Clinic', 'clinic')");
        $stmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        $stmt->execute();
        $role = (int) $stmt->fetchColumn();
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad', self::AHMAD => 'Ahmad Khalil'] as $id => $name) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        $memberships = [[self::AMRO, self::A], [self::AWSS, self::A], [self::AMRO, self::B], [self::AHMAD, self::B]];
        foreach ($memberships as [$profile, $tenant]) {
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$profile}, {$tenant}, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
    }
}
