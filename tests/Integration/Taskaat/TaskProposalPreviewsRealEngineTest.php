<?php

declare(strict_types=1);

namespace Tests\Integration\Taskaat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Taskaat\TaskaatClient;
use Whity\Core\Taskaat\TaskaatConnection;
use Whity\Core\Taskaat\TaskProposalPreviews;

/** WHIT-2294: a new task is shown by its title, and its project by the name Taskaat has for it. */
final class TaskProposalPreviewsRealEngineTest extends TestCase
{
    private const BAKERY = 4;
    private const CAFE   = 5;

    private TaskProposalPreviews $previews;
    private int $asked = 0;
    private int $now = 2_000_000_000;
    private bool $down = false;

    protected function setUp(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (4, 'Example Bakery', 'example-bakery'), (5, 'Example Cafe', 'example-cafe')");
        $connection = new TaskaatConnection(
            new TenantSettingsRepository($pdo),
            new EncryptedSecretStore(['v1' => 'unit-test-encryption-key-please-ignore-0123456789'], 'v1'),
            'https://taskaat.test',
            'https://bakery.example.test/tasks/connect',
            'Whity',
            static fn (string $url, array $headers = []): array => [
                'authorization_endpoint' => 'https://taskaat.test/oauth/authorize',
                'token_endpoint' => 'https://taskaat.test/api/oauth/token',
                'registration_endpoint' => 'https://taskaat.test/api/oauth/register',
            ],
            static fn (string $url, array $params): array => ['access_token' => 'at_1', 'refresh_token' => 'rt_1', 'expires_in' => 30 * 86400],
            static fn (string $url, array $payload): array => ['client_id' => 'c1'],
            fn (): int => $this->now,
        );
        parse_str((string) parse_url($connection->start(self::BAKERY, 41), PHP_URL_QUERY), $query);
        $state = $query['state'] ?? '';
        self::assertIsString($state);
        $connection->complete(self::BAKERY, 'code', $state, 41);

        $client = new TaskaatClient($connection, function (string $url, array $payload, array $headers): ?array {
            $this->asked++;
            $boards = ['boards' => [['id' => 'b1', 'prefix' => 'SHOP', 'name' => 'Shop opening'], ['id' => 'b2', 'prefix' => 'OVEN', 'name' => 'New oven']]];

            return $this->down ? null : ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => json_encode($boards)]], 'structuredContent' => $boards]];
        });
        $this->previews = new TaskProposalPreviews($client, fn (): int => $this->now);
    }

    public function testAListAsksForTheProjectsOnce(): void
    {
        $rows = [];
        foreach (['Order the shop sign', 'Count the plates', 'Print the price list'] as $title) {
            $rows[] = $this->previews->newTask(['project_id' => 'shop', 'text' => $title], self::BAKERY);
        }
        self::assertSame([['label' => 'title', 'after' => 'Order the shop sign'], ['label' => 'project', 'after' => 'Shop opening']], $rows[0]);
        self::assertSame(1, $this->asked);
        self::assertSame('Shop opening', TaskProposalPreviews::placeOf(TaskProposalPreviews::TOOL, $rows));

        // Two projects, one it doesn't know, or another tool: no place is said.
        $other = $this->previews->newTask(['project_id' => 'OVEN', 'text' => 'Measure it'], self::BAKERY);
        self::assertNull(TaskProposalPreviews::placeOf(TaskProposalPreviews::TOOL, [...$rows, $other]));
        $unknown = $this->previews->newTask(['project_id' => 'Trust me', 'text' => 'Measure it'], self::BAKERY);
        self::assertSame([['label' => 'title', 'after' => 'Measure it']], $unknown, 'What the assistant calls it is never shown as the project.');
        self::assertNull(TaskProposalPreviews::placeOf(TaskProposalPreviews::TOOL, [...$rows, $unknown]));
        self::assertNull(TaskProposalPreviews::placeOf('lessons_publish', $rows));
    }

    public function testAWorkspaceNeverReadsAnothersProjects(): void
    {
        $this->previews->newTask(['project_id' => 'SHOP', 'text' => 'Ours'], self::BAKERY);
        self::assertSame([['label' => 'title', 'after' => 'Theirs']], $this->previews->newTask(['project_id' => 'SHOP', 'text' => 'Theirs'], self::CAFE));
    }

    public function testTaskaatBeingAwayStillShowsTheTask(): void
    {
        $this->down = true;
        self::assertSame([['label' => 'title', 'after' => 'Order the shop sign']], $this->previews->newTask(['project_id' => 'SHOP', 'text' => 'Order the shop sign'], self::BAKERY));
        self::assertNull($this->previews->newTask(['project_id' => 'SHOP'], self::BAKERY));
        self::assertSame('Order the sign', $this->previews->newTask(['text' => "Order\n\u{202E}the sign "], self::BAKERY)[0]['after'] ?? null, 'one line, in its own direction');
    }
}
