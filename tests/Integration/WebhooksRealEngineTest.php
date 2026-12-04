<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ContactsApiHandler;
use Whity\Api\WebhooksApiHandler;
use Whity\Auth\ActiveTenantMembershipGuard;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\ApiKeys\ApiKeys;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Contacts\ContactEvents;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Contacts\ContactService;
use Whity\Core\Contacts\ContactTags;
use Whity\Core\Contacts\Import\ContactImportRepository;
use Whity\Core\Contacts\Import\ContactImportService;
use Whity\Core\Events\DomainEventStore;
use Whity\Core\Events\EventRelay;
use Whity\Core\Events\PublicEvents;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Keys\KeyLockout;
use Whity\Core\Keys\KeySecret;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Usage\UsageLedger;
use Whity\Core\Webhooks\WebhookAnswer;
use Whity\Core\Webhooks\WebhookMessages;
use Whity\Core\Webhooks\WebhookRecords;
use Whity\Core\Webhooks\WebhookSender;
use Whity\Core\Webhooks\WebhooksInboxSource;
use Whity\Core\Webhooks\WebhookStore;
use Whity\Core\Webhooks\WebhookTransport;
use Whity\Database\Database;
use Whity\Http\Middleware\ApiKeyCalls;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Http\RbacMiddleware;
use Whity\Mcp\Tools\McpCallKeys;
use Whity\Sdk\Http\Outbound\AddressPolicy;
use Whity\Sdk\Http\Response;

/**
 * Outgoing webhooks against the real schema (WHIT-1505, design section 46 §4,
 * §9, §10): the round trip of a small outside program, retries, pausing, what a
 * webhook may send, and who may touch one.
 */
final class WebhooksRealEngineTest extends TestCase
{
    private const OWNER = 11;
    private const SALES = 12;
    private const HELPER = 13;
    private const URL = 'https://shop.example.com/hooks/whity?token=abc';

    private PDO $pdo;
    private RoleChecker $roles;
    private Router $router;
    private HookManager $hooks;
    private WebhookStore $store;
    private WebhookSender $sender;
    private WebhooksApiHandler $api;
    private ApiKeys $keys;
    /** The clock, moved by the tests. */
    private int $time;
    /** @var list<array{url: string, headers: array<string, string>, body: string}> what arrived */
    private array $received = [];
    /** @var (\Closure(string): WebhookAnswer)|null what the program answers; 200 without one */
    private ?\Closure $answers = null;
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $audited = [];

    protected function setUp(): void
    {
        $this->clear();
        $this->time = time();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->role(101, [CorePermissions::WEBHOOKS_MANAGE, CorePermissions::API_KEYS_USE, CorePermissions::CONTACTS_READ, CorePermissions::CONTACTS_WRITE, CorePermissions::DEALS_READ, CorePermissions::QUOTES_READ]);
        $this->role(102, [CorePermissions::API_KEYS_USE, CorePermissions::CONTACTS_READ, CorePermissions::CONTACTS_WRITE]);
        $this->role(103, [CorePermissions::WEBHOOKS_MANAGE, CorePermissions::CONTACTS_READ]);
        $this->pdo->exec(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES
             (11, 1, 101, 'active', 'member', CURRENT_TIMESTAMP), (12, 1, 102, 'active', 'member', CURRENT_TIMESTAMP),
             (13, 1, 103, 'active', 'member', CURRENT_TIMESTAMP), (11, 2, 101, 'active', 'member', CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;
        $this->roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);
        $this->keys = new ApiKeys($this->pdo);
        $this->hooks = new HookManager(new DomainEventStore($this->pdo));

        $repository = new ContactRepository($this->pdo);
        $tags = new ContactTags($this->pdo);
        $contacts = new ContactsApiHandler(
            new ContactService($repository, $tags, null, new ContactEvents($this->hooks)),
            $tags,
            new ContactImportService($this->pdo, $repository, $tags, new ContactImportRepository($this->pdo)),
            $this->roles,
        );
        $this->router = new Router('/v1');
        $this->router->register('GET', '/api/contacts/{id:\d+}', [$contacts, 'show'], null, null, CorePermissions::CONTACTS_READ);
        $this->router->register('POST', '/api/contacts', [$contacts, 'create'], null, null, CorePermissions::CONTACTS_WRITE);

        $secrets = new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1');
        $this->store = new WebhookStore($this->pdo, static fn (): EncryptedSecretStore => $secrets);
        $messages = new WebhookMessages('https://bakery.test');
        $clock = fn (): int => $this->time;
        $transport = new class (function (string $url, array $headers, string $body): WebhookAnswer {
            $this->received[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

            return $this->answers === null ? WebhookAnswer::code(200, 12) : ($this->answers)($url);
        }) implements WebhookTransport {
            public function __construct(private readonly \Closure $receiver)
            {
            }

            public function post(string $url, array $headers, string $body): WebhookAnswer
            {
                return ($this->receiver)($url, $headers, $body);
            }
        };
        $this->sender = new WebhookSender($this->pdo, $this->store, $transport, new WebhookRecords($this->router, $this->roles), $messages, $this->roles, $this->audit(), $clock);
        $addresses = AddressPolicy::publicOnly(static fn (string $host): array => str_ends_with($host, 'example.com') ? ['93.184.215.14'] : ['10.0.0.5']);
        $this->api = new WebhooksApiHandler($this->store, $this->sender, $messages, $addresses, $this->roles, new ArraySharedStore(), $this->audit(), $clock);
        foreach (PublicEvents::ALL as $name => $event) {
            $this->hooks->listen($event['hook'], function (array $data, array $context) use ($name): array {
                $this->sender->happened($name, $data, (string) ($context['event_id'] ?? ''));

                return $data;
            });
        }
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $this->clear();
    }

    /** Section 46 §10: the proof, with the program outside everything but its key and its secret. */
    public function testAnOutsideProgramMakesAContactIsToldChecksTheSignatureAndReadsItBack(): void
    {
        $made = $this->ok(201, $this->as(self::OWNER, 'create', ['name' => 'Shop', 'url' => self::URL, 'events' => ['contact.created']]));
        $key = $this->keys->create(1, self::SALES, ApiKeys::PERSONAL, self::SALES, 'Shop', ['contacts' => 'write'], KeySecret::EXPIRY_1_YEAR)['secret'];

        $contact = $this->ok(201, $this->withKey($key, 'POST', 'https://bakery.test/api/v1/contacts', ['name' => 'Example Clinic']));
        self::assertSame([], $this->received, 'nothing is sent while the contact is being saved');
        $this->relay();
        self::assertTrue($this->sender->sendNext());
        self::assertFalse($this->sender->sendNext());

        // The program's side of it, from the standard's own words.
        [$delivery] = $this->received;
        self::assertSame(self::URL, $delivery['url']);
        $h = $delivery['headers'];
        $signed = $h['webhook-id'] . '.' . $h['webhook-timestamp'] . '.' . $delivery['body'];
        $secret = base64_decode(substr($made['secret'], strlen('whsec_')), true);
        self::assertNotFalse($secret);
        self::assertSame('v1,' . base64_encode(hash_hmac('sha256', $signed, $secret, true)), $h['webhook-signature']);
        self::assertSame((string) $this->time, $h['webhook-timestamp']);

        $told = json_decode($delivery['body'], true);
        self::assertSame('contact.created', $told['type']);
        self::assertSame(['workspace_id' => 1, 'record' => 'contact', 'id' => $contact['id'], 'url' => 'https://bakery.test/api/v1/contacts/' . $contact['id']], $told['data']);
        self::assertStringNotContainsString('Example Clinic', $delivery['body'], 'thin unless asked');

        self::assertSame('Example Clinic', $this->ok(200, $this->withKey($key, 'GET', $told['data']['url']))['name']);

        // Another workspace's record, with this key.
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (900, 2, 'Theirs', true, false)");
        self::assertSame(404, $this->withKey($key, 'GET', 'https://bakery.test/api/v1/contacts/900')->getStatusCode());
        // And a key reaches no webhook.
        self::assertSame(403, $this->withKey($key, 'GET', 'https://bakery.test/api/v1/connections/webhooks')->getStatusCode());
    }

    public function testAnEventDeliveredTwiceIsSentOnceAndAnotherWorkspaceHearsNothing(): void
    {
        $this->webhook(['contact.created']);
        $theirs = $this->store->create(2, self::OWNER, 'Cafe', self::URL, ['contact.created'], false, $this->now());
        $payload = ['tenant_id' => 1, 'contact_id' => $this->contact(), 'acting_profile_id' => null];
        foreach ([1, 2] as $_) {
            $this->sender->happened('contact.created', $payload, 'event-1');
        }
        $this->sendAll();

        self::assertCount(1, $this->received);
        self::assertSame([], $this->store->log(2, $theirs['webhook']['id'], 10));
        $this->sender->happened('contact.updated', $payload, 'event-2');
        self::assertFalse($this->sender->sendNext(), 'only what it asked for');
    }

    public function testTheFullRecordIsWhatItsOwnerMaySeeThen(): void
    {
        $id = $this->webhook(['contact.created'], true);
        $this->happens($this->contact('Example Mill'));
        $this->sendAll();
        $details = json_decode($this->received[0]['body'], true)['data']['details'];
        self::assertSame('Example Mill', $details['name']);

        // The record as it is when it is sent, not when it happened.
        $this->pdo->exec("UPDATE contacts SET name = 'Example Mill and Co'");
        $delivery = $this->store->log(1, $id, 1)[0];
        self::assertSame(200, $this->as(self::OWNER, 'sendAgain', null, ['id' => (string) $id, 'delivery' => (string) $delivery['id']])->getStatusCode());
        self::assertStringContainsString('Example Mill and Co', $this->received[1]['body']);
        self::assertSame($this->received[0]['headers']['webhook-id'], $this->received[1]['headers']['webhook-id'], 'the same delivery');

        // Its owner can't see contacts any more: nothing goes out, and it waits for someone.
        $this->role(101, [CorePermissions::WEBHOOKS_MANAGE]);
        $this->happens($this->contact());
        $this->sendAll();
        self::assertCount(2, $this->received);
        $after = $this->store->get(1, $id);
        self::assertSame(['paused', 'owner'], [$after['status'] ?? null, $after['pause_reason'] ?? null]);
        self::assertSame(409, $this->as(self::OWNER, 'sendAgain', null, ['id' => (string) $id, 'delivery' => (string) $delivery['id']])->getStatusCode());
        self::assertSame(403, $this->as(self::OWNER, 'resume', null, ['id' => (string) $id])->getStatusCode());

        // Someone who can see them resumes it, and it goes on as them.
        $resumed = $this->ok(200, $this->as(self::HELPER, 'resume', null, ['id' => (string) $id]));
        self::assertSame(['active', self::HELPER], [$resumed['status'], $resumed['owner']['profile_id']]);
    }

    public function testItTriesForThreeDaysThenPausesOnceAndWaitsInTheInbox(): void
    {
        $id = $this->webhook(['contact.created']);
        $this->happens($this->contact());
        $this->answers = static fn (): WebhookAnswer => WebhookAnswer::none(WebhookAnswer::TIMEOUT, 10000);
        $start = $this->time;
        $tries = [];
        while (($this->store->get(1, $id)['status'] ?? null) === 'active') {
            if ($this->sender->sendNext()) {
                $tries[] = $this->time - $start;
                continue;
            }
            $this->time += 60;
            self::assertLessThan($start + 5 * 86400, $this->time, 'it never stopped');
        }

        self::assertSame(0, $tries[0]);
        self::assertSame(60, $tries[1]);
        self::assertGreaterThanOrEqual(3 * 86400, end($tries), 'it tries for three days');
        self::assertLessThanOrEqual(3 * 86400 + 3600, end($tries));
        self::assertLessThan(15, count($tries));
        $gaps = array_map(static fn (int $a, int $b): int => $b - $a, array_slice($tries, 0, 6), array_slice($tries, 1, 6));
        $sorted = $gaps;
        sort($sorted);
        self::assertSame($sorted, $gaps, 'further and further apart');

        $delivery = $this->store->log(1, $id, 1)[0];
        self::assertSame('failed', $delivery['status']);
        self::assertSame(['code' => null, 'ms' => 10000, 'reason' => 'timeout'], array_diff_key($delivery['attempts'][0], ['at' => 1]));
        self::assertSame(['webhook.paused'], array_column(array_slice($this->audited, 1), 0));

        $inbox = new WebhooksInboxSource($this->store, fn (int $p, string $permission, int $t): bool => $this->roles->hasPermissionForProfile($p, $permission, $t));
        self::assertSame(1, $inbox->count(1, self::OWNER, true));
        self::assertSame(1, $inbox->count(1, self::HELPER, true));
        self::assertSame(0, $inbox->count(1, self::SALES, true), 'only who can fix it');
        self::assertSame(0, $inbox->count(2, self::OWNER, true));
        self::assertSame(
            ['text' => 'webhook_paused', 'name' => 'Shop', 'host' => 'shop.example.com', 'reason' => 'failing', 'url' => '/admin/settings/connections/webhooks/' . $id],
            $inbox->list(1, self::OWNER, true, 10, 0)[0]->meta
        );

        // What happens while it is paused is not kept for later.
        $this->happens($this->contact());
        $this->ok(200, $this->as(self::OWNER, 'resume', null, ['id' => (string) $id]));
        self::assertFalse($this->sender->sendNext());
        self::assertSame(0, $inbox->count(1, self::OWNER, true));
    }

    public function testOneSlowProgramHoldsUpNobodyElse(): void
    {
        $slow = $this->webhook(['contact.created'], false, 'https://slow.example.com/');
        $quick = $this->webhook(['contact.created'], false, 'https://quick.example.com/');
        foreach ([1, 2, 3] as $_) {
            $this->happens($this->contact());
        }
        $this->answers = static fn (string $url): WebhookAnswer => str_contains($url, 'slow') ? WebhookAnswer::code(503, 9000) : WebhookAnswer::code(204, 20);
        $this->sendAll();

        self::assertSame(
            ['https://slow.example.com/', 'https://quick.example.com/', 'https://quick.example.com/', 'https://quick.example.com/'],
            array_column($this->received, 'url'),
            'the slow one is tried once and left alone'
        );
        self::assertSame('failing', $this->ok(200, $this->as(self::OWNER, 'show', null, ['id' => (string) $slow]))['status']);
        self::assertSame('active', $this->ok(200, $this->as(self::OWNER, 'show', null, ['id' => (string) $quick]))['status']);

        // It comes back, and gets all of it.
        $this->answers = null;
        $this->received = [];
        $this->time += 120;
        $this->sendAll();
        self::assertCount(3, $this->received);
        self::assertSame('active', $this->ok(200, $this->as(self::OWNER, 'show', null, ['id' => (string) $slow]))['status']);
    }

    public function testARefusalOfOneDeliveryDoesNotPauseAWebhookThatWorks(): void
    {
        $id = $this->webhook(['contact.created']);
        $this->happens($this->contact());
        $this->answers = static fn (): WebhookAnswer => WebhookAnswer::code(302, 5);
        $this->sendAll();
        $this->answers = null;
        $this->happens($this->contact());
        $this->sendAll();
        self::assertCount(2, $this->received, 'a redirect is not taken, and holds up nothing');

        $this->answers = static fn (): WebhookAnswer => WebhookAnswer::code(400, 5);
        for ($i = 0; $i < 4 * 24; $i++) {
            $this->time += 3600;
            $this->sendAll();
        }
        self::assertSame(['sent', 'failed'], array_column($this->store->log(1, $id, 5), 'status'));
        self::assertSame('active', $this->store->get(1, $id)['status'] ?? null);

        // 410 is the program asking for it to end.
        $this->happens($this->contact());
        $this->answers = static fn (): WebhookAnswer => WebhookAnswer::code(410, 5);
        $this->sendAll();
        self::assertSame('gone', $this->store->get(1, $id)['pause_reason'] ?? null);
    }

    public function testBothSecretsSignWhileOneIsReplaced(): void
    {
        $made = $this->ok(201, $this->as(self::OWNER, 'create', ['name' => 'Shop', 'url' => self::URL, 'events' => ['contact.created']]));
        $rows = $this->pdo->query('SELECT * FROM webhook_subscriptions');
        self::assertNotFalse($rows);
        $row = $rows->fetch(PDO::FETCH_ASSOC);
        self::assertStringNotContainsString($made['secret'], (string) json_encode($row, JSON_UNESCAPED_SLASHES));
        $params = ['id' => (string) $made['id']];
        self::assertArrayNotHasKey('secret', $this->ok(200, $this->as(self::OWNER, 'show', null, $params)));

        $new = $this->ok(200, $this->as(self::OWNER, 'replaceSecret', null, $params));
        self::assertNotSame($made['secret'], $new['secret']);
        self::assertNotNull($new['old_secret_until']);
        $this->ok(200, $this->as(self::OWNER, 'test', null, $params));
        self::assertSame([$this->signature($new['secret']), $this->signature($made['secret'])], explode(' ', $this->received[0]['headers']['webhook-signature']));

        $this->time += 3 * 86400 + 1;
        $this->ok(200, $this->as(self::OWNER, 'test', null, $params));
        self::assertSame($this->signature($new['secret'], 1), $this->received[1]['headers']['webhook-signature']);
    }

    public function testATestIsSentOnceAndSaysWhatCameBack(): void
    {
        $id = $this->webhook(['contact.created']);
        $this->answers = static fn (): WebhookAnswer => WebhookAnswer::code(500, 5);
        $test = $this->ok(200, $this->as(self::OWNER, 'test', null, ['id' => (string) $id]));
        self::assertSame(['webhook.test', 'failed', 500], [$test['event'], $test['status'], $test['attempts'][0]['code']]);
        self::assertSame(['type' => 'webhook.test', 'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $this->time), 'data' => ['workspace_id' => 1]], json_decode($this->received[0]['body'], true));
        $this->time += 86400;
        self::assertFalse($this->sender->sendNext(), 'a test is never tried again');
        self::assertSame(409, $this->as(self::OWNER, 'sendAgain', null, ['id' => (string) $id, 'delivery' => (string) $test['id']])->getStatusCode());

        for ($i = 0; $i < 20; $i++) {
            $last = $this->as(self::OWNER, 'test', null, ['id' => (string) $id]);
        }
        self::assertSame(429, $last->getStatusCode());
    }

    public function testAnAddressMustBeHttpsAndPublic(): void
    {
        foreach ([
            'http://shop.example.com/', 'shop.example.com', '', 'ftp://shop.example.com/', 'https://user:pw@shop.example.com/',
            'https://localhost/', 'https://127.0.0.1/', 'https://[::1]/', 'https://169.254.169.254/latest/meta-data/', 'https://10.0.0.5/', 'https://2130706433/',
            'https://inside.bakery.test/', 'https://shop.example.com/' . str_repeat('a', 2000),
        ] as $url) {
            $refused = $this->as(self::OWNER, 'create', ['name' => 'Shop', 'url' => $url, 'events' => ['contact.created']]);
            self::assertSame(422, $refused->getStatusCode(), $url);
            self::assertSame('url', json_decode($refused->getBody(), true)['details']['field'] ?? null, $refused->getBody());
        }
        self::assertSame(0, $this->store->count(1));
    }

    public function testNobodyIsSentWhatTheyCannotSee(): void
    {
        $refused = $this->as(self::HELPER, 'create', ['name' => 'Mine', 'url' => self::URL, 'events' => ['contact.created', 'deal.won']]);
        self::assertSame(403, $refused->getStatusCode());
        self::assertFalse(array_column($this->ok(200, $this->as(self::HELPER, 'events')), 'can_choose', 'name')['deal.won']);

        // Nor by pointing someone else's webhook at an address of their own.
        $id = (string) $this->webhook(['deal.won'], true);
        self::assertSame(403, $this->as(self::HELPER, 'update', ['url' => 'https://mine.example.com/'], ['id' => $id])->getStatusCode());
        self::assertSame(self::OWNER, $this->ok(200, $this->as(self::HELPER, 'update', ['name' => 'Renamed'], ['id' => $id]))['owner']['profile_id']);
        $changed = $this->ok(200, $this->as(self::HELPER, 'update', ['url' => 'https://mine.example.com/', 'events' => ['contact.created']], ['id' => $id]));
        self::assertSame(self::HELPER, $changed['owner']['profile_id'], 'from then on it sends what they may see');
    }

    public function testWhoMayLookAndWhoMayChange(): void
    {
        $id = (string) $this->webhook(['contact.created']);
        self::assertSame(403, $this->as(self::SALES, 'list')->getStatusCode());
        self::assertSame(404, $this->as(self::OWNER, 'show', null, ['id' => $id], 2)->getStatusCode(), 'another workspace');

        $seen = $this->ok(200, $this->as(self::OWNER, 'show', null, ['id' => $id], 1, 'mcp'));
        self::assertSame([null, 'shop.example.com'], [$seen['url'], $seen['host']], 'an agent sees the host only');
        foreach (['create', 'update', 'delete', 'replaceSecret', 'pause', 'resume', 'test', 'sendAgain'] as $change) {
            self::assertSame(403, $this->as(self::OWNER, $change, ['name' => 'x'], ['id' => $id, 'delivery' => '1'], 1, 'mcp')->getStatusCode(), $change);
        }

        $this->ok(200, $this->as(self::OWNER, 'pause', null, ['id' => $id]));
        $this->ok(200, $this->as(self::OWNER, 'resume', null, ['id' => $id]));
        $this->ok(200, $this->as(self::OWNER, 'delete', null, ['id' => $id]));
        self::assertSame(['webhook.created', 'webhook.paused', 'webhook.resumed', 'webhook.deleted'], array_column($this->audited, 0));
        foreach ($this->audited as [, $options]) {
            self::assertStringNotContainsString('token=abc', (string) json_encode($options), 'the host, never the whole address');
        }
    }

    public function testTheLogIsPagedAndKeptThirtyDays(): void
    {
        $id = $this->webhook(['contact.created']);
        for ($i = 0; $i < 30; $i++) {
            $this->happens($this->contact());
        }
        $first = $this->ok(200, $this->as(self::OWNER, 'show', null, ['id' => (string) $id]));
        self::assertSame([25, true], [count($first['deliveries']), $first['more']]);
        $_GET['before'] = (string) end($first['deliveries'])['id'];
        $rest = $this->ok(200, $this->as(self::OWNER, 'deliveries', null, ['id' => (string) $id]));
        self::assertSame([5, false], [count($rest['deliveries']), $rest['more']]);

        self::assertSame(0, $this->store->prune($this->now()));
        $this->time += 31 * 86400;
        self::assertSame(30, $this->store->prune($this->now()));
    }

    public function testEveryEventHasASchemaItsExampleMatches(): void
    {
        $events = $this->ok(200, $this->as(self::OWNER, 'events'));
        self::assertSame(array_keys(PublicEvents::ALL), array_column($events, 'name'));
        foreach ($events as $event) {
            $schema = $event['schema'];
            self::assertSame([], array_diff($schema['required'], array_keys($event['example'])), $event['name']);
            self::assertSame([], array_diff($schema['properties']['data']['required'], array_keys($event['example']['data'])), $event['name']);
            self::assertSame($schema['properties']['type']['const'], $event['example']['type']);
            self::assertSame($schema['properties']['data']['properties']['record']['const'], $event['example']['data']['record']);
        }
    }

    // ---- helpers ----

    /** @param list<string> $events */
    private function webhook(array $events, bool $full = false, string $url = self::URL): int
    {
        return $this->ok(201, $this->as(self::OWNER, 'create', ['name' => 'Shop', 'url' => $url, 'events' => $events, 'full_record' => $full]))['id'];
    }

    private function contact(string $name = 'Example Clinic'): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO contacts (tenant_id, name, is_customer, is_supplier) VALUES (1, ?, true, false) RETURNING id');
        $stmt->execute([$name]);

        return (int) $stmt->fetchColumn();
    }

    private function happens(int $contactId): void
    {
        static $n = 100;
        $this->sender->happened('contact.created', ['tenant_id' => 1, 'contact_id' => $contactId, 'acting_profile_id' => null], 'event-' . $n++);
    }

    private function relay(): void
    {
        $relay = new EventRelay(new DomainEventStore($this->pdo), $this->hooks);
        while ($relay->relayNext()) {
        }
        $this->clear();
    }

    private function sendAll(): void
    {
        while ($this->sender->sendNext()) {
        }
    }

    private function signature(string $secret, int $delivery = 0): string
    {
        $d = $this->received[$delivery];

        return 'v1,' . base64_encode(hash_hmac('sha256', $d['headers']['webhook-id'] . '.' . $d['headers']['webhook-timestamp'] . '.' . $d['body'], (string) base64_decode(substr($secret, 6)), true));
    }

    /**
     * A person in the app, or an agent of theirs.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, string> $params
     */
    private function as(int $profileId, string $action, ?array $body = null, array $params = [], int $tenantId = 1, string $type = 'access'): Response
    {
        $this->clear();
        TenantContext::setTenantId($tenantId);
        $request = new Request('POST', '/api/v1/connections/webhooks', ['Host' => 'bakery.test'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId, 'type' => $type];
        try {
            return $params === [] ? $this->api->{$action}($request) : $this->api->{$action}($request, $params);
        } finally {
            $this->clear();
        }
    }

    /** @return array<array-key, mixed> */
    private function ok(int $status, Response $response): array
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }

    /**
     * A call from outside, through what a real one goes through.
     *
     * @param array<string, mixed>|null $body
     */
    private function withKey(string $key, string $method, string $url, ?array $body = null): Response
    {
        $this->clear();
        $parser = $this->createStub(JwtParser::class);
        $lockout = new KeyLockout(new ArraySharedStore(), str_repeat('p', 32), 'apikey');
        $isolation = new EnforceTenantIsolation($parser, null, new ActiveTenantMembershipGuard($this->pdo), null, null, new ApiKeyGate($this->keys, $lockout, $this->roles));
        $calls = new ApiKeyCalls(new McpCallKeys($this->pdo), $this->keys, UsageLedger::forDatabase($this->pdo), $lockout, static fn (int $tenant): string => '2026-12-04', $this->audit());
        $rbac = new RbacMiddleware($parser, $this->roles);
        $request = new Request(
            $method,
            (string) parse_url($url, PHP_URL_PATH),
            ['Host' => 'bakery.test', 'X-Forwarded-Proto' => 'https', 'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $key],
            $body === null ? '' : (string) json_encode($body)
        );
        $request->setAttribute(\Whity\Core\RateLimit\ClientIp::ATTRIBUTE, '198.51.100.7');
        try {
            return $isolation->handle($request, fn (Request $r): Response => $calls->handle($r, function (Request $r) use ($rbac): Response {
                $route = $this->router->match($r);

                return $route === null
                    ? Response::error('Not found', 404)
                    : $rbac->handle($r, static fn (Request $r): Response => ($route['handler'])($r, $route['params']), null, $route['requiredPermission']);
            }));
        } finally {
            $this->clear();
        }
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', $this->time);
    }

    private function clear(): void
    {
        ActiveApiKey::reset();
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    /** @param list<string> $permissions */
    private function role(int $id, array $permissions): void
    {
        $this->pdo->prepare("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (?, ?, '', NULL, CURRENT_TIMESTAMP) ON CONFLICT (id) DO NOTHING")
            ->execute([$id, 'Role ' . $id]);
        $this->pdo->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$id]);
        foreach ($permissions as $permission) {
            $this->pdo->prepare("INSERT INTO permissions (name, description, created_at) VALUES (?, '', CURRENT_TIMESTAMP) ON CONFLICT (name) DO NOTHING")->execute([$permission]);
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT ?, id, CURRENT_TIMESTAMP FROM permissions WHERE name = ?')->execute([$id, $permission]);
        }
    }

    private function audit(): AuditLoggerInterface
    {
        $note = function (string $action, array $options): void {
            if (str_starts_with($action, 'webhook.')) {
                $this->audited[] = [$action, $options];
            }
        };

        return new class ($note) implements AuditLoggerInterface {
            public function __construct(private readonly \Closure $note)
            {
            }

            public function record(string $action, array $options = []): void
            {
                ($this->note)($action, $options);
            }
        };
    }
}
