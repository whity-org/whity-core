<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\GrantedPermissions;
use Tests\Support\SchemaFromMigrations;
use Tests\Unit\Core\Chat\LinkPageTest;
use Whity\Api\ChatApiHandler;
use Whity\Core\Chat\ChannelRepository;
use Whity\Core\Chat\ChatChannels;
use Whity\Core\Chat\ChatInbox;
use Whity\Core\Chat\ChatLinkJob;
use Whity\Core\Chat\ChatLinks;
use Whity\Core\Chat\ChatRecordLinks;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Chat\LinkPage;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Outbound\HttpClient;
use Whity\Sdk\Http\Outbound\HttpFailure;
use Whity\Sdk\Http\Outbound\HttpResponse;
use Whity\Sdk\Http\Response;
use Whity\Storage\LocalStorageDriver;

/**
 * Link previews on the real schema (design section 47 §6, WHIT-1502; migration
 * 400): a web page is looked at once, by a worker; a link to a Whity record
 * shows each reader what its own screen would.
 */
final class ChatLinkPreviewsRealEngineTest extends TestCase
{
    private const A = 1;
    private const AMRO = 10;
    private const AWSS = 11;
    private const EMAD = 12;
    private const SITE = 'https://app.whity.example';
    private const PAGE = 'https://bakery.example/bread';

    private PDO $pdo;
    private ChatService $chat;
    private ChatApiHandler $handler;
    private ChatLinks $links;
    private GrantedPermissions $permissions;
    private TenantSettingsRepository $settings;
    private string $root;
    private int $group = 0;
    private int $looked = 0;

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::A);
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $this->root = sys_get_temp_dir() . '/whity-links-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        $this->permissions = new GrantedPermissions();
        $this->settings = new TenantSettingsRepository($this->pdo);
        $this->links = new ChatLinks(
            $this->pdo,
            $this->settings,
            new ChatRecordLinks($this->pdo, $this->permissions->chatRecordAccess($this->pdo), self::SITE),
            new QueueService(new JobRepository($this->pdo)),
            null,
            new LocalStorageDriver($this->root),
        );
        $repo = new ChatRepository($this->pdo);
        $this->chat = new ChatService($repo, isAdmin: static fn (int $tenantId, int $profileId): bool => $profileId === self::AMRO, links: $this->links);
        $this->handler = new ChatApiHandler(
            $this->chat,
            new ChatInbox($this->pdo, $this->chat),
            channels: new ChatChannels($this->chat, new ChannelRepository($this->pdo, $repo), $this->settings, static fn (): string => 'en'),
        );
        $this->group = $this->chat->createGroup(self::A, ChatViewer::person(self::AMRO), 'Abdali team', [self::AWSS, self::EMAD], null);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAWorkerLooksOnceAndEveryoneSeesIt(): void
    {
        $sent = $this->say(self::AMRO, 'Try this ' . self::PAGE . '!');
        self::assertSame(['type' => 'waiting', 'can_remove' => true], $sent['preview']);
        $this->work();

        $seen = $this->read(self::AWSS, $sent['id'])['preview'];
        self::assertSame(
            ['type' => 'link', 'url' => self::PAGE, 'title' => 'Sourdough', 'site' => 'Example Bakery', 'can_remove' => false],
            array_diff_key($seen, ['picture' => true]),
        );
        self::assertMatchesRegularExpression('#^/api/v1/chat/link-pictures/[0-9a-f]{64}$#', $seen['picture']);
        $picture = $this->handler->linkPicture($this->as(self::EMAD), ['hash' => basename($seen['picture'])]);
        self::assertSame([200, 'image/png', 'nosniff'], [$picture->getStatusCode(), $picture->getHeaders()['content-type'] ?? null, $picture->getHeaders()['x-content-type-options'] ?? null]);
        self::assertSame('private, no-cache', $picture->getHeaders()['cache-control'] ?? null, 'a copy is checked before each use');
        self::assertSame(404, $this->handler->linkPicture($this->as(self::EMAD), ['hash' => str_repeat('0', 64)])->getStatusCode());

        // Sent again: nobody looks again.
        self::assertSame('Sourdough', $this->say(self::AWSS, self::PAGE . '#crumb')['preview']['title']);
        $this->work();
        self::assertSame(1, $this->looked);
    }

    public function testAPageWithNothingToShowStaysAPlainLink(): void
    {
        $sent = $this->say(self::AMRO, 'https://gone.example/x');
        $this->work();
        self::assertNull($this->read(self::AMRO, $sent['id'])['preview']);
        self::assertNull($this->say(self::AMRO, 'http://10.0.0.1:9000/x')['preview'], 'never looked at');
        self::assertNull($this->say(self::AMRO, 'No link')['preview']);
    }

    public function testAnOldPageIsLookedAtAgainAndItsOldPictureGoes(): void
    {
        $this->say(self::AMRO, self::PAGE);
        $this->work();
        $this->pdo->exec("UPDATE chat_link_previews SET fetched_at = '2026-01-01 00:00:00'");
        $this->say(self::AMRO, self::PAGE);
        $this->work();
        self::assertSame(2, $this->looked);
        $files = $this->pdo->query("SELECT COUNT(*) FROM stored_files WHERE kind = 'chat_link_picture'");
        self::assertNotFalse($files);
        self::assertSame(1, (int) $files->fetchColumn());
    }

    public function testItsAuthorTakesItAwayAndAnEditToAnotherLinkBringsOne(): void
    {
        $sent = $this->say(self::AMRO, self::PAGE);
        $this->work();
        $id = ['id' => (string) $sent['id']];
        self::assertSame(403, $this->handler->removePreview($this->as(self::AWSS, [], 'DELETE'), $id)->getStatusCode());
        self::assertNull($this->ok($this->handler->removePreview($this->as(self::AMRO, [], 'DELETE'), $id))['preview']);
        self::assertNull($this->read(self::AWSS, $sent['id'])['preview']);
        self::assertNull($this->chat->edit(self::A, ChatViewer::person(self::AMRO), $sent['id'], 'Again: ' . self::PAGE)['preview']);
        self::assertSame('waiting', $this->chat->edit(self::A, ChatViewer::person(self::AMRO), $sent['id'], self::PAGE . '/rye')['preview']['type'] ?? null);
    }

    public function testAdminsTurnThemOff(): void
    {
        $sent = $this->say(self::AMRO, self::PAGE);
        $this->work();
        self::assertSame(403, $this->handler->channelSettings($this->as(self::AWSS, ['link_previews' => false], 'PUT'))->getStatusCode());
        self::assertSame(422, $this->handler->channelSettings($this->as(self::AMRO, ['link_previews' => 'no'], 'PUT'))->getStatusCode());
        self::assertSame(['link_previews' => false], $this->ok($this->handler->channelSettings($this->as(self::AMRO, ['link_previews' => false], 'PUT'))));
        self::assertNull($this->read(self::AMRO, $sent['id'])['preview']);
        $this->say(self::AMRO, self::PAGE . '/new');
        $this->work();
        self::assertSame(1, $this->looked);
        $answer = json_decode((string) $this->handler->browseChannels($this->as(self::AMRO))->getBody(), true);
        self::assertSame([false, false], [$answer['link_previews'], $answer['admins_only']]);
    }

    public function testARecordShowsEachReaderWhatTheyMaySee(): void
    {
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (5, 1, 'Example Clinic'), (6, 1, 'Example Mill')");
        $this->pdo->exec("INSERT INTO acc_invoices (id, tenant_id, kind, number, contact_id, issue_date, due_date, status, currency, total_minor)
            VALUES (7, 1, 'sale', 'INV-7', 5, '2026-01-01', '2026-01-31', 'issued', 'JOD', 312000), (8, 1, 'purchase', NULL, 6, '2026-01-01', NULL, 'draft', 'USD', 100)");
        $this->permissions->grants = [self::AMRO => [CorePermissions::INVOICES_READ]];
        $sent = $this->say(self::AMRO, 'Late: ' . self::SITE . '/money/invoices/7?tab=lines');
        self::assertSame([
            'type' => 'record', 'record' => 'invoice', 'id' => 7, 'href' => '/money/invoices/7', 'seen' => true,
            'title' => 'Example Clinic', 'number' => 'INV-7', 'who' => null, 'status' => 'issued', 'overdue' => true,
            'amount_minor' => 312000, 'currency' => 'JOD', 'at' => '2026-01-31', 'can_remove' => true,
        ], $sent['preview']);
        $hidden = ['type' => 'record', 'record' => 'invoice', 'id' => 7, 'href' => '/money/invoices/7', 'seen' => false, 'can_remove' => false];
        self::assertSame($hidden, $this->read(self::EMAD, $sent['id'])['preview']);
        self::assertSame(false, $this->say(self::AMRO, self::SITE . '/money/invoices/99')['preview']['seen'], 'gone and hidden answer the same');
        self::assertSame(false, $this->say(self::AMRO, self::SITE . '/money/invoices/8')['preview']['seen'], 'a bill is not an invoice');
        self::assertNull($this->say(self::AMRO, self::SITE . '/settings/7')['preview']);

        // The card is what the record is now.
        $this->pdo->exec("UPDATE acc_invoices SET status = 'paid' WHERE id = 7");
        $now = $this->read(self::AMRO, $sent['id'])['preview'];
        self::assertSame(['paid', false], [$now['status'], $now['overdue']]);
        $this->work();
        self::assertSame(0, $this->looked, 'nothing asks this Whity for its own pages');
    }

    public function testSomeoneWhoSeesOnlyTheirOwnDealsSeesOnlyThose(): void
    {
        $this->pdo->exec("INSERT INTO crm_pipelines (id, tenant_id, name) VALUES (1, 1, 'Sales')");
        $this->pdo->exec("INSERT INTO crm_stages (id, tenant_id, pipeline_id, name, position) VALUES (1, 1, 1, 'New', 1)");
        $this->pdo->exec("INSERT INTO crm_deals (id, tenant_id, number, title, pipeline_id, stage_id, value_minor, currency, owner_profile_id) VALUES (3, 1, 'D-3', 'New ovens', 1, 1, 900, 'USD', " . self::AWSS . ')');
        $this->pdo->exec("INSERT INTO crm_leads (id, tenant_id, name, currency, owner_profile_id) VALUES (4, 1, 'Ahmad Khalil', 'USD', " . self::AWSS . ')');
        $reads = [CorePermissions::DEALS_READ, CorePermissions::LEADS_READ];
        $this->permissions->grants = [self::AMRO => [...$reads, CorePermissions::DEALS_MANAGE], self::AWSS => $reads, self::EMAD => $reads];
        foreach (['/sales/deals/3' => 'New ovens', '/sales/leads/4' => 'Ahmad Khalil'] as $page => $title) {
            $this->settings->set(self::A, SettingsRegistry::CRM_OWN_DEALS_ONLY, 'false');
            $id = $this->say(self::AMRO, self::SITE . $page)['id'];
            self::assertSame($title, $this->read(self::EMAD, $id)['preview']['title'] ?? null);
            $this->settings->set(self::A, SettingsRegistry::CRM_OWN_DEALS_ONLY, 'true');
            self::assertSame([true, true, false], array_map(fn (int $who): bool => $this->read($who, $id)['preview']['seen'], [self::AMRO, self::AWSS, self::EMAD]));
        }
    }

    /** Every kind's own statement runs on the real tables. */
    public function testEveryKindOfRecordCanBeAskedFor(): void
    {
        $this->permissions->grants = [self::AMRO => array_values(array_filter((new \ReflectionClass(CorePermissions::class))->getConstants(), 'is_string'))];
        $this->pdo->exec('INSERT INTO documents (id, tenant_id, template_name, title, created_by, created_at) VALUES (21, 1, \'Letter\', \'Salary letter\', ' . self::AMRO . ', CURRENT_TIMESTAMP)');
        $this->pdo->exec("INSERT INTO convening_bodies (id, tenant_id, body_key, name) VALUES (1, 1, 'board', 'Board')");
        $this->pdo->exec("INSERT INTO meetings (id, tenant_id, body_id, meeting_number, title, scheduled_at, status) VALUES (22, 1, 1, 1, 'December meeting', '2026-12-10 08:00:00', 'scheduled')");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, contact_person) VALUES (23, 1, 'Example Mill', 'Ibrahim Mansour')");
        $card = fn (string $page): array => $this->say(self::AMRO, self::SITE . $page)['preview'];
        self::assertSame(['Salary letter', 'Letter', 'issued'], array_map(static fn (string $k): mixed => $card('/admin/document-library/21')[$k], ['title', 'who', 'status']));
        self::assertSame(['December meeting', '2026-12-10T08:00:00'], array_map(static fn (string $k): mixed => $card('/calendar/meetings/22/')[$k], ['title', 'at']));
        self::assertSame(['Example Mill', 'Ibrahim Mansour', null], array_map(static fn (string $k): mixed => $card('/contacts/23')[$k], ['title', 'who', 'amount_minor']));
        foreach (['sales/quotes' => 'quote', 'sales/proposals' => 'proposal', 'money/bills' => 'bill', 'inventory/items' => 'item', 'inventory/purchase-orders' => 'purchase_order'] as $page => $kind) {
            self::assertSame([$kind, false], [$card("/{$page}/1")['record'], $card("/{$page}/1")['seen']]);
        }
    }

    /** Runs what sending queued, against a web of two pages. */
    private function work(): void
    {
        $web = new class ($this->looked) implements HttpClient {
            public function __construct(private int &$looked)
            {
            }

            public function send(string $method, string $url, array $headers, ?string $body = null): HttpResponse
            {
                if (str_ends_with($url, '.png')) {
                    return new HttpResponse(200, (string) base64_decode(LinkPageTest::PNG), ['content-type' => 'image/png']);
                }
                if (!str_starts_with($url, 'https://bakery.example/')) {
                    throw new HttpFailure('Not reached');
                }
                $this->looked++;

                return new HttpResponse(200, '<meta property="og:title" content="Sourdough"><meta property="og:site_name" content="Example Bakery"><meta property="og:image" content="/loaf.png">', ['content-type' => 'text/html']);
            }
        };
        $job = new ChatLinkJob(fn (): array => [$this->links, new LinkPage($web), new ChatRepository($this->pdo)]);
        $stmt = $this->pdo->prepare('SELECT id, payload FROM jobs WHERE name = :name ORDER BY id');
        $stmt->execute([':name' => ChatLinkJob::NAME]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $job->handle(json_decode((string) $row['payload'], true));
            $this->pdo->exec('DELETE FROM jobs WHERE id = ' . (int) $row['id']);
        }
    }

    /** @return array<string, mixed> */
    private function say(int $who, string $body): array
    {
        return $this->chat->post(self::A, ChatViewer::person($who), $this->group, $body);
    }

    /** @return array<string, mixed> */
    private function read(int $who, int $messageId): array
    {
        foreach ($this->chat->messages(self::A, ChatViewer::person($who), $this->group, null, null, 50) as $m) {
            if ($m['id'] === $messageId) {
                return $m;
            }
        }
        self::fail('The message is not there.');
    }

    /** @param array<string, mixed> $body */
    private function as(int $profileId, array $body = [], string $method = 'GET'): Request
    {
        $request = new Request($method, '/x', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    private function ok(Response $response): mixed
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['data'];
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec('INSERT INTO tenants (id, name, slug) VALUES (' . self::A . ", 'Example Bakery', 'bakery')");
        $stmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        $stmt->execute();
        $role = (int) $stmt->fetchColumn();
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad', self::EMAD => 'Emad Nasser'] as $id => $name) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, " . self::A . ", {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
    }
}
