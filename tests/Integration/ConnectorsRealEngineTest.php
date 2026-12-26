<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connectors\FakeCrm;
use Tests\Support\SchemaFromMigrations;
use Tests\Support\TwoConnections;
use Whity\Api\ConnectionsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Connectors\ConnectionService;
use Whity\Core\Connectors\ConnectionsInboxSource;
use Whity\Core\Connectors\ConnectionStore;
use Whity\Core\Connectors\ConnectorsDueJob;
use Whity\Core\Connectors\ConnectorSyncJob;
use Whity\Core\Connectors\ConnectorSync;
use Whity\Core\Connectors\Connectors;
use Whity\Core\Connectors\ContactRecords;
use Whity\Core\Connectors\ExternalLinks;
use Whity\Core\Connectors\OAuth;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Contacts\ContactService;
use Whity\Core\Contacts\ContactTags;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\RateLimit\SharedStoreRateLimitStore;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Connectors\ConnectorException;
use Whity\Sdk\Http\Response;
use Whity\Sdk\Testing\RecordedHttpClient;

/**
 * The connector framework against the real schema and a fake product (WHIT-1583,
 * docs/design/46-connector-framework.md): connecting by key and by OAuth with
 * PKCE, the first-sync preview, pulling and pushing contacts with cursors and
 * links, safe repeats, no echoes, nothing deleted across products, retries with
 * backoff, rate limits, the log, Waiting for you, and who may do what.
 */
final class ConnectorsRealEngineTest extends TestCase
{
    use TwoConnections;

    private const OWNER = 11;
    private const SALES = 12;

    private PDO $pdo;
    private RoleChecker $roles;
    private FakeCrm $crm;
    private FakeCrm $oauthCrm;
    private RecordedHttpClient $http;
    private ConnectionStore $store;
    private ExternalLinks $links;
    private ConnectorSync $sync;
    private ConnectionService $service;
    private ConnectionsApiHandler $api;
    private Connectors $connectors;
    private EncryptedSecretStore $secrets;
    private int $time;
    /** @var list<array{0: int, 1: int, 2: string}> */
    private array $queued = [];
    /** @var list<string> */
    private array $audited = [];
    /** @var list<\Fiber<void, void, void, string>> runs that were cut off: kept, so nothing of them goes on */
    protected array $gone = [];
    /** Cut the run off inside the transaction that keeps the link. */
    private bool $cutInTransaction = false;

    protected function setUp(): void
    {
        $this->clear();
        $this->time = 1_800_000_000;
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->role(101, [CorePermissions::CONNECTIONS_MANAGE, CorePermissions::CONTACTS_READ, CorePermissions::CONTACTS_WRITE]);
        $this->role(102, [CorePermissions::CONTACTS_READ]);
        $this->pdo->exec(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES
             (11, 1, 101, 'active', 'member', CURRENT_TIMESTAMP), (12, 1, 102, 'active', 'member', CURRENT_TIMESTAMP),
             (11, 2, 101, 'active', 'member', CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;
        $this->roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);

        $this->secrets = new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1');
        $secrets = $this->secrets;
        $this->crm = new FakeCrm();
        $this->oauthCrm = new FakeCrm(true);
        $this->http = new RecordedHttpClient();
        ['store' => $this->store, 'links' => $this->links, 'connectors' => $this->connectors, 'sync' => $this->sync, 'service' => $this->service, 'api' => $this->api] = $this->person($this->pdo);
    }

    /**
     * Everything a person's request uses, on their own connection.
     *
     * @return array{store: ConnectionStore, links: ExternalLinks, connectors: Connectors, sync: ConnectorSync, service: ConnectionService, api: ConnectionsApiHandler}
     */
    private function person(PDO $pdo): array
    {
        $secrets = $this->secrets;
        $store = new ConnectionStore($pdo, static fn (): EncryptedSecretStore => $secrets);
        $links = new ExternalLinks($pdo);
        $connectors = new Connectors();
        $connectors->addRecordType(new ContactRecords($pdo, new ContactService(new ContactRepository($pdo), new ContactTags($pdo))));
        self::assertNull($connectors->offer('FakeCrmPlugin', $this->crm));
        self::assertNull($connectors->offer('FakeCrmPlugin', $this->oauthCrm));
        $clock = function (): int {
            if ($this->cutInTransaction && $this->pdo->inTransaction() && \Fiber::getCurrent() !== null) {
                \Fiber::suspend('in the transaction');
            }

            return $this->time;
        };
        $oauth = new OAuth($this->http);
        $sync = new ConnectorSync($store, $links, $connectors, $oauth, $this->http, new SharedStoreRateLimitStore(new ArraySharedStore()), null, $clock);
        $service = new ConnectionService(
            $store,
            $connectors,
            $sync,
            $oauth,
            'https://bakery.test/admin/settings/connections/oauth',
            function (int $tenantId, int $connectionId, string $job): void {
                $this->queued[] = [$tenantId, $connectionId, $job];
            },
            $this->audit(),
            $clock,
        );
        $api = new ConnectionsApiHandler($service, $store, $connectors, $links, $this->roles);

        return compact('store', 'links', 'connectors', 'sync', 'service', 'api');
    }

    protected function tearDown(): void
    {
        $this->clear();
    }

    public function testConnectingWithAKeyShowsAPreviewAndWritesNothingUntilAccepted(): void
    {
        $this->crm->put('p1', 'Ibrahim Mansour', 'ibrahim@example.com');
        $this->crm->put('p2', 'Emad Nasser', 'emad@example.com');
        $this->crm->put('p3', 'Ahmad Khalil', 'ahmad@example.com');
        $this->contact('Ahmad Khalil', 'AHMAD@example.com');

        $refused = $this->as(self::OWNER, 'create', ['provider' => 'fake-crm', 'values' => ['api_key' => 'wrong']]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('refused that key', $refused->getBody());
        self::assertSame([], $this->store->list(1), 'a refused key leaves nothing behind');

        $made = $this->ok(201, $this->as(self::OWNER, 'create', ['provider' => 'fake-crm', 'values' => ['api_key' => FakeCrm::KEY]]));
        self::assertSame('preview', $made['status']);
        self::assertSame('Example Bakery on Fake CRM', $made['account']);
        self::assertContains('connection.created', $this->audited);
        $id = (int) $made['id'];

        // The key is kept encrypted and appears in no answer, log or audit row.
        $stored = (string) $this->value("SELECT secret_encrypted FROM connections WHERE id = {$id}");
        self::assertStringNotContainsString(FakeCrm::KEY, $stored);
        self::assertStringContainsString(FakeCrm::KEY, $this->secrets->decrypt($stored));
        $shown = $this->as(self::OWNER, 'show', null, ['id' => (string) $id]);
        self::assertStringNotContainsString(FakeCrm::KEY, $shown->getBody());

        $this->runQueued();
        self::assertSame(1, $this->rows('contacts'), 'a preview writes nothing');
        $preview = $this->ok(200, $this->as(self::OWNER, 'show', null, ['id' => (string) $id]))['preview'];
        self::assertSame(['matched' => 1, 'created' => 2], ['matched' => $preview['people-in']['matched'], 'created' => $preview['people-in']['created']]);
        self::assertSame(1, $preview['people-out']['created'], 'the one contact Whity has would be sent');
        self::assertSame(0, $this->links->count(1, $id));

        // Nothing is due while it waits for a person.
        $this->time += 3600;
        self::assertSame([], $this->store->due($this->now()));

        $accepted = $this->ok(200, $this->as(self::OWNER, 'accept', null, ['id' => (string) $id]));
        self::assertSame('active', $accepted['status']);
        $this->runQueued();

        self::assertSame(3, $this->rows('contacts'), 'two made, one matched by email');
        self::assertSame(3, $this->links->count(1, $id));
        $ahmad = $this->value("SELECT id FROM contacts WHERE LOWER(email) = 'ahmad@example.com'");
        self::assertSame('p3', $this->links->byWhity(1, $id, 'contact', (int) $ahmad)['external_id'] ?? null);
        // No echoes: what came in is not sent back out.
        self::assertSame([], $this->crm->pushed);
    }

    public function testPagesRepeatSafelyAndChangesFlowBothWays(): void
    {
        $id = $this->connected();
        $this->crm->put('p1', 'Ibrahim Mansour', 'ibrahim@example.com');
        $this->crm->put('p2', 'Emad Nasser', 'emad@example.com');
        $this->crm->put('p3', 'Awss Haddad', 'awss@example.com');
        $this->sync->run(1, $id, 'people-in');
        self::assertSame(3, $this->rows('contacts'));
        $cursor = $this->jobRow($id, 'people-in')['cursor'];
        self::assertSame('3', $cursor, 'two pages of two, one cursor');

        // A page read again writes nothing twice.
        $this->store->saveCursor(1, $id, 'people-in', null, $this->now());
        $result = $this->sync->run(1, $id, 'people-in');
        self::assertSame(3, $this->rows('contacts'));
        self::assertSame(3, $result['skipped']);

        // A change outside updates the linked contact.
        $this->crm->put('p1', 'Ibrahim Mansour Jr', 'ibrahim@example.com');
        $this->sync->run(1, $id, 'people-in');
        self::assertSame('Ibrahim Mansour Jr', $this->value("SELECT name FROM contacts WHERE email = 'ibrahim@example.com'"));

        // Whity's own new contact goes out; the ones that came in don't echo.
        $this->time += 5;
        $this->contact('Amro Saleh', 'amro@example.com');
        $this->sync->run(1, $id, 'people-out');
        self::assertCount(1, $this->crm->pushed);
        self::assertSame(['id' => null, 'fields' => ['full_name' => 'Amro Saleh', 'email_address' => 'amro@example.com']], $this->crm->pushed[0]);
        $amro = (int) $this->value("SELECT id FROM contacts WHERE email = 'amro@example.com'");
        self::assertNotNull($this->links->byWhity(1, $id, 'contact', $amro));
        $this->sync->run(1, $id, 'people-out');
        self::assertCount(1, $this->crm->pushed, 'nothing new, nothing sent');

        // Deleted outside: unlinked, never deleted in Whity.
        $this->crm->remove('p2');
        $this->sync->run(1, $id, 'people-in');
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM contacts WHERE email = 'emad@example.com' AND archived_at IS NULL"));
        $emad = (int) $this->value("SELECT id FROM contacts WHERE email = 'emad@example.com'");
        self::assertNull($this->links->byWhity(1, $id, 'contact', $emad));
        $log = $this->store->logPage(1, $id, 50);
        self::assertContains('unlinked', array_column($log, 'kind'));
    }

    public function testARecordThatCantSyncIsLoggedAndTheRestGoOn(): void
    {
        $id = $this->connected();
        $this->crm->put('p1', '', 'nobody@example.com');
        $this->crm->put('p2', 'Emad Nasser', 'emad@example.com');
        $result = $this->sync->run(1, $id, 'people-in');
        self::assertSame(1, $result['failed']);
        self::assertSame(1, $result['created']);
        $errors = array_values(array_filter($this->store->logPage(1, $id, 50), static fn (array $l): bool => $l['kind'] === 'record'));
        self::assertSame('p1', $errors[0]['external_id']);
        self::assertSame('A contact needs a name', $errors[0]['message']);

        $this->contact('Refuse me', 'refuse@example.com');
        $out = $this->sync->run(1, $id, 'people-out');
        self::assertSame(1, $out['failed']);
        $refusals = array_values(array_filter($this->store->logPage(1, $id, 50), static fn (array $l): bool => $l['kind'] === 'record' && $l['whity_id'] !== null));
        self::assertStringContainsString('needs a last name', (string) $refusals[0]['message']);
    }

    public function testFailuresBackOffThenTheConnectionIsFailingAndWaitsForSomeone(): void
    {
        $id = $this->connected();
        $this->crm->fail = new \RuntimeException('token=abc123 leaked in a message');
        $result = $this->sync->run(1, $id, 'people-in');
        self::assertSame(1, $result['failed']);
        self::assertSame(60, $result['retry_in']);
        $job = $this->jobRow($id, 'people-in');
        self::assertSame($this->later(60), $job['waiting_until']);
        self::assertStringNotContainsString('abc123', (string) $job['last_error'], 'an unknown error\'s message is never logged');
        self::assertSame(['skipped' => 'waiting'], $this->sync->run(1, $id, 'people-in'));

        $waits = [300, 900, 3600, 21600, 21600, 21600, 21600];
        foreach ($waits as $wait) {
            $this->time = (int) strtotime(((string) $this->jobRow($id, 'people-in')['waiting_until']) . ' UTC');
            $this->crm->fail = ConnectorException::temporary('Fake CRM is down for maintenance.');
            self::assertSame($wait, $this->sync->run(1, $id, 'people-in')['retry_in']);
        }
        self::assertSame('failing', $this->statusOf($id));
        $inbox = new ConnectionsInboxSource($this->store, fn (int $p, string $perm, int $t): bool => $this->roles->hasPermissionForProfile($p, $perm, $t));
        self::assertSame(1, $inbox->count(1, self::OWNER, true));
        self::assertSame(0, $inbox->count(1, self::SALES, true));

        // It still tries, and working again clears it.
        $this->time = (int) strtotime(((string) $this->jobRow($id, 'people-in')['waiting_until']) . ' UTC');
        $this->sync->run(1, $id, 'people-in');
        self::assertSame('active', $this->statusOf($id));
        self::assertSame(0, $inbox->count(1, self::OWNER, true));
    }

    public function testASyncWhoseWorkerWasGoneRunsAgainAfterAPause(): void
    {
        $id = $this->connected();
        $jobs = new JobRepository($this->pdo);
        $due = new ConnectorsDueJob($this->store, new QueueService($jobs));
        $only = function () use ($id): void {
            $this->pdo->exec("UPDATE connection_sync_jobs SET next_run_at = NULL WHERE connection_id = {$id}");
            $this->pdo->exec("UPDATE connection_sync_jobs SET next_run_at = '2020-01-01 00:00:00', waiting_until = NULL WHERE connection_id = {$id} AND job = 'people-in'");
        };
        $only();
        self::assertSame(['queued' => 1], $due->handle([]));
        self::assertSame(['queued' => 0], $due->handle([]), 'one at a time');

        // The worker takes it and is gone; the queue gives the job up.
        self::assertNotNull($jobs->reserve());
        $this->pdo->exec("UPDATE jobs SET reserved_at = '2020-01-01 00:00:00'");
        self::assertSame(1, $jobs->reclaimExpired(300));
        self::assertSame(['queued' => 0], $due->handle([]), 'a slow worker may still be on it');
        self::assertSame(0, $this->jobRow($id, 'people-in')['failures']);

        $this->pdo->exec("UPDATE jobs SET updated_at = '2020-01-01 00:00:00'");
        self::assertSame(['queued' => 0], $due->handle([]));
        $row = $this->jobRow($id, 'people-in');
        self::assertSame(1, $row['failures'], 'it counts as a failed run, so it waits');
        self::assertNotNull($row['waiting_until']);
        self::assertContains('The sync was stopped before it finished. It goes on from there at the next run.', array_column($this->store->logPage(1, $id, 50), 'message'));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM jobs WHERE status = 'dead'"), 'the stopped job stays to be seen');

        $only();
        self::assertSame(['queued' => 1], $due->handle([]), 'and it runs again');
        self::assertSame(ConnectorSyncJob::NAME, $jobs->reserve()['name'] ?? null);
    }

    /** Cut before the call: nobody can tell it from one cut after, so a person decides, and the rest goes out. */
    public function testCutBeforeTheCallAPersonDecidesAndTheRestGoesOut(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->crm->onPush = function (string $when): void {
            self::assertFalse($this->pdo->inTransaction(), 'the note is committed before the call');
            self::assertSame('sending', $this->value('SELECT state FROM connection_sync_sending'));
            \Fiber::suspend($when);
        };
        self::assertSame('before', $this->cutOff($id));
        self::assertSame([], $this->crm->pushed);

        $this->newContact('Emad Nasser', 'emad@example.com');
        $result = $this->sync->run(1, $id, 'people-out');
        self::assertSame(1, $result['created'], 'the one behind it goes');
        self::assertSame(['emad@example.com'], $this->sent());
        self::assertSame([$amro], array_column($this->unsure($id), 'whity_id'));

        // An edit doesn't send it by another route, and it is said once.
        $this->edit($amro, 'Amro H. Saleh');
        $this->sync->run(1, $id, 'people-out');
        $this->store->saveCursor(1, $id, 'people-out', null, $this->now());
        $this->sync->run(1, $id, 'people-out');
        self::assertSame(['emad@example.com'], $this->sent());
        self::assertCount(1, array_filter($this->store->logPage(1, $id, 50), static fn (array $l): bool => str_contains((string) $l['message'], 'wasn\'t sent again')));

        // A person looked: it isn't there.
        $row = $this->unsure($id)[0];
        self::assertSame('Amro H. Saleh', $row['name']);
        $params = ['id' => (string) $id, 'record' => (string) $row['id']];
        self::assertSame(403, $this->as(self::SALES, 'sendAgain', null, $params)->getStatusCode());
        self::assertSame(403, $this->as(self::OWNER, 'sendAgain', null, $params, 1, 'mcp')->getStatusCode(), 'never an AI app');
        self::assertSame(404, $this->as(self::OWNER, 'sendAgain', null, $params, 2)->getStatusCode(), 'never another workspace');
        self::assertCount(1, $this->unsure($id));
        $this->ok(200, $this->as(self::OWNER, 'sendAgain', null, $params));
        self::assertContains('connection.record_sent_again', $this->audited);
        self::assertSame(409, $this->as(self::OWNER, 'sendAgain', null, $params)->getStatusCode(), 'pressed twice, sent once');
        $this->sync->run(1, $id, 'people-out');
        $this->sync->run(1, $id, 'people-out');
        self::assertSame(['emad@example.com', 'amro@example.com'], $this->sent());
        self::assertSame([], $this->unsure($id));
        self::assertNotNull($this->links->byWhity(1, $id, 'contact', $amro));
    }

    /** Cut after it arrived, and the product gives our reference back: a sure match. */
    public function testCutAfterTheCallOurReferenceLinksIt(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->crm->keepsReferences = true;
        $this->crm->onPush = $this->cutWhen('after');
        self::assertSame('after', $this->cutOff($id));
        $this->edit($amro, 'Amro H. Saleh');
        $this->sync->run(1, $id, 'people-out');
        self::assertCount(1, $this->crm->pushed);
        self::assertCount(1, $this->unsure($id));

        self::assertSame(1, $this->sync->run(1, $id, 'people-in')['linked']);
        self::assertSame([], $this->unsure($id));
        self::assertSame(1, $this->rows('contacts'));
        self::assertSame('Amro H. Saleh', $this->value('SELECT name FROM contacts'), 'what came back is older than the edit');

        // The edit made meanwhile goes out as a change of the same record.
        $this->sync->run(1, $id, 'people-out');
        self::assertCount(1, $this->crm->people);
        self::assertSame('Amro H. Saleh', array_values($this->crm->people)[0]['name']);
        self::assertSame('', $this->crm->references[1], 'a linked record needs no reference');
        self::assertSame('linked', $this->value('SELECT state FROM connection_sync_sending'));
    }

    /** The same cut, and only the email fits: not linked, not made here a second time, a person is asked. */
    public function testCutAfterTheCallAnEmailIsNoProof(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->crm->onPush = $this->cutWhen('after');
        self::assertSame('after', $this->cutOff($id));
        $this->crm->put('p7', 'Ibrahim Mansour', 'ibrahim@example.com');
        $result = $this->sync->run(1, $id, 'people-in');
        self::assertSame(1, $result['failed']);
        self::assertSame(1, $result['created'], 'the others come in');
        self::assertNull($this->links->byWhity(1, $id, 'contact', $amro));
        self::assertSame(2, $this->rows('contacts'));
        $this->sync->run(1, $id, 'people-out');
        self::assertCount(1, $this->crm->pushed);
        self::assertSame([$amro], array_column($this->unsure($id), 'whity_id'));
        self::assertNotSame([], array_filter($this->store->logPage(1, $id, 50), static fn (array $l): bool => str_contains((string) $l['message'], 'only its details match') && $l['external_id'] !== null));
    }

    public function testTwoWithOurReferenceAreForAPerson(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->crm->keepsReferences = true;
        $this->crm->onPush = $this->cutWhen('after');
        $this->cutOff($id);
        $copy = array_values($this->crm->people)[0];
        $this->crm->people['copy'] = ['id' => 'copy', 'seq' => ++$this->crm->seq] + $copy;
        self::assertSame(2, $this->sync->run(1, $id, 'people-in')['failed']);
        self::assertNull($this->links->byWhity(1, $id, 'contact', $amro));
        self::assertSame(1, $this->rows('contacts'));
        $row = $this->unsure($id)[0];
        self::assertTrue($row['twice']);
        self::assertSame(409, $this->as(self::OWNER, 'sendAgain', null, ['id' => (string) $id, 'record' => (string) $row['id']])->getStatusCode(), 'a third one helps nobody');

        // One is deleted there and the other changed: that one is linked.
        $this->crm->remove('copy');
        $kept = array_key_first($this->crm->people);
        $this->crm->people[$kept]['seq'] = ++$this->crm->seq;
        self::assertSame(1, $this->sync->run(1, $id, 'people-in')['linked']);
        self::assertSame([], $this->unsure($id));
    }

    /** No answer, but it had arrived, and the product made it again: the second one is seen when it comes in. */
    public function testASecondOneThatComesInLaterIsNotLinkedEither(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->crm->keepsReferences = true;
        $this->crm->onPush = function (string $when): void {
            if ($when === 'after' && count($this->crm->references) === 1) {
                throw ConnectorException::temporary('Fake CRM didn\'t answer.');
            }
        };
        $this->sync->run(1, $id, 'people-out');
        $this->time += 61;
        $this->sync->run(1, $id, 'people-out');
        self::assertCount(2, $this->crm->people);
        self::assertNotNull($this->links->byWhity(1, $id, 'contact', $amro));
        $this->sync->run(1, $id, 'people-in');
        self::assertNull($this->links->byWhity(1, $id, 'contact', $amro));
        self::assertTrue($this->unsure($id)[0]['twice']);
        self::assertSame(1, $this->rows('contacts'), 'nor made here a second time');
        $this->edit($amro, 'Amro H. Saleh');
        $this->sync->run(1, $id, 'people-out');
        self::assertCount(2, $this->crm->people);
    }

    /** The reference is this connection's: another connection to the same product makes nothing of it. */
    public function testAReferenceMeansNothingToAnotherConnection(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->crm->keepsReferences = true;
        $this->crm->onPush = $this->cutWhen('after');
        $this->cutOff($id);
        $this->sync->run(1, $id, 'people-out');
        $this->crm->accountId = 'portal-8';
        $other = $this->connected();
        $this->sync->run(1, $other, 'people-in');
        self::assertSame([$amro], array_column($this->unsure($id), 'whity_id'), 'still waits in its own connection');
        self::assertNull($this->links->byWhity(1, $id, 'contact', $amro));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $this->value('SELECT reference FROM connection_sync_sending'));
    }

    /** Cut half way through keeping the link: all of it is undone, the note stays. */
    public function testCutWhileTheLinkIsKeptLeavesTheNote(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->cutInTransaction = true;
        self::assertSame('in the transaction', $this->cutOff($id));
        self::assertCount(1, $this->crm->pushed);
        self::assertNull($this->links->byWhity(1, $id, 'contact', $amro));
        $this->sync->run(1, $id, 'people-out');
        self::assertCount(1, $this->crm->pushed);
        self::assertSame([$amro], array_column($this->unsure($id), 'whity_id'));
    }

    /** Cut after the link is kept: that one is finished. */
    public function testCutAfterTheLinkIsKeptNothingIsUnsure(): void
    {
        [$id, $amro] = $this->oneToSend();
        $emad = $this->newContact('Emad Nasser', 'emad@example.com');
        $this->crm->onPush = function (string $when): void {
            if ($when === 'before' && count($this->crm->pushed) === 1) {
                \Fiber::suspend('second');
            }
        };
        self::assertSame('second', $this->cutOff($id));
        self::assertNotNull($this->links->byWhity(1, $id, 'contact', $amro));
        $this->sync->run(1, $id, 'people-out');
        self::assertSame(['amro@example.com'], $this->sent());
        self::assertSame([$emad], array_column($this->unsure($id), 'whity_id'));
    }

    /** No answer is not a cut: it is tried again as before, now under the same reference. */
    public function testNoAnswerIsTriedAgainUnderTheSameReference(): void
    {
        [$id] = $this->oneToSend();
        $this->crm->onPush = function (string $when): void {
            if ($when === 'after' && count($this->crm->references) === 1) {
                throw ConnectorException::temporary('Fake CRM didn\'t answer.');
            }
        };
        self::assertSame(1, $this->sync->run(1, $id, 'people-out')['failed']);
        self::assertSame([], $this->unsure($id));
        $this->time += 61;
        $this->sync->run(1, $id, 'people-out');
        self::assertCount(2, $this->crm->references);
        self::assertSame($this->crm->references[0], $this->crm->references[1]);
        self::assertSame(32, strlen($this->crm->references[0]));
        self::assertSame('linked', $this->value('SELECT state FROM connection_sync_sending'));
    }

    /** One that never gets an answer: three tries, then a person, and the ones behind it go out. */
    public function testAfterThreeTriesWithoutAnAnswerTheOthersGoOn(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->newContact('Emad Nasser', 'emad@example.com');
        $this->crm->onPush = function (string $when): void {
            if ($when === 'after' && $this->crm->pushed[count($this->crm->pushed) - 1]['fields']['email_address'] === 'amro@example.com') {
                throw ConnectorException::temporary('Fake CRM broke.');
            }
        };
        for ($try = 1; $try <= 2; $try++) {
            self::assertArrayHasKey('retry_in', $this->sync->run(1, $id, 'people-out'));
            self::assertSame([], $this->unsure($id), "try {$try}");
            $this->time += 3601;
        }
        self::assertSame(['amro@example.com', 'amro@example.com'], $this->sent());

        $result = $this->sync->run(1, $id, 'people-out');
        self::assertSame([1, 1], [$result['failed'], $result['created']]);
        self::assertSame(['amro@example.com', 'amro@example.com', 'amro@example.com', 'emad@example.com'], $this->sent());
        self::assertCount(1, array_unique(array_slice($this->crm->references, 0, 3)));
        self::assertSame([$amro], array_column($this->unsure($id), 'whity_id'));
        self::assertNotSame([], array_filter($this->store->logPage(1, $id, 50), static fn (array $l): bool => str_contains((string) $l['message'], 'No answer came three times')));

        // Neither the next runs nor an edit send it; a person does, and then it has three tries again.
        $this->edit($amro, 'Amro H. Saleh');
        $this->time += 3601;
        $this->sync->run(1, $id, 'people-out');
        self::assertCount(4, $this->crm->pushed);
        $this->ok(200, $this->as(self::OWNER, 'sendAgain', null, ['id' => (string) $id, 'record' => (string) $this->unsure($id)[0]['id']]));
        self::assertArrayHasKey('retry_in', $this->sync->run(1, $id, 'people-out'));
        self::assertSame([], $this->unsure($id));
        self::assertSame(1, (int) $this->value('SELECT tries FROM connection_sync_sending'));
    }

    /** One change that always gets a 500 is set aside, and the ones behind it go out. */
    public function testAChangeThatNeverGetsAnAnswerDoesNotHoldUpTheOthers(): void
    {
        [$id, $amro] = $this->oneToSend();
        $emad = $this->newContact('Emad Nasser', 'emad@example.com');
        $this->sync->run(1, $id, 'people-out');
        $this->edit($amro, 'Always 500');
        $this->edit($emad, 'Emad F. Nasser');
        for ($try = 1; $try <= 2; $try++) {
            self::assertArrayHasKey('retry_in', $this->sync->run(1, $id, 'people-out'));
            self::assertSame([], $this->notSent($id), "try {$try}");
            $this->time += 3601;
        }
        $result = $this->sync->run(1, $id, 'people-out');
        self::assertSame([1, 1], [$result['failed'], $result['updated']]);
        self::assertSame('Emad F. Nasser', $this->crm->pushed[2]['fields']['full_name']);
        self::assertSame([], $this->unsure($id));
        $row = $this->notSent($id)[0];
        self::assertSame($amro, $row['whity_id']);

        // Try again has three tries; its next edit goes out by itself, with three of its own.
        $params = ['id' => (string) $id, 'record' => (string) $row['id']];
        $this->ok(200, $this->as(self::OWNER, 'sendAgain', null, $params));
        self::assertArrayHasKey('retry_in', $this->sync->run(1, $id, 'people-out'));
        $this->edit($amro, 'Amro H. Saleh');
        $this->time += 3601;
        self::assertSame(1, $this->sync->run(1, $id, 'people-out')['updated']);
        self::assertSame([], $this->notSent($id));
        self::assertNotNull($this->links->byWhity(1, $id, 'contact', $amro));
        $this->edit($amro, 'Always 500');
        self::assertArrayHasKey('retry_in', $this->sync->run(1, $id, 'people-out'));
        self::assertSame(1, (int) $this->value("SELECT tries FROM connection_sync_sending WHERE whity_id = {$amro}"), 'counted from nothing');
        $this->time += 3601;
        $this->sync->run(1, $id, 'people-out');
        $this->time += 3601;
        $this->sync->run(1, $id, 'people-out');

        // Left: that change is dropped, the next one goes out.
        $this->ok(200, $this->as(self::OWNER, 'leaveRecord', null, ['id' => (string) $id, 'record' => (string) $this->notSent($id)[0]['id']]));
        self::assertSame([], $this->notSent($id));
        $this->edit($amro, 'Amro Saleh');
        self::assertSame(1, $this->sync->run(1, $id, 'people-out')['updated']);
    }

    /** A person says that the one with the same email is it: linked, once the product still has it. */
    public function testItsAlreadyThereLinksTheOneThatWasFound(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->crm->onPush = $this->cutWhen('after');
        $this->cutOff($id);
        $this->sync->run(1, $id, 'people-out');
        self::assertNull($this->unsure($id)[0]['found'], 'not read yet');
        $this->sync->run(1, $id, 'people-in');
        $row = $this->unsure($id)[0];
        $there = (string) array_key_first($this->crm->people);
        self::assertSame(['id' => $there, 'name' => 'Amro Saleh'], $row['found']);

        $params = ['id' => (string) $id, 'record' => (string) $row['id']];
        self::assertSame(403, $this->as(self::OWNER, 'linkFound', ['found' => $there], $params, 1, 'mcp')->getStatusCode(), 'never an AI app');
        self::assertSame(403, $this->as(self::SALES, 'linkFound', ['found' => $there], $params)->getStatusCode());
        self::assertSame(404, $this->as(self::OWNER, 'linkFound', ['found' => $there], $params, 2)->getStatusCode(), 'never another workspace');
        self::assertSame(409, $this->as(self::OWNER, 'linkFound', ['found' => 'p999'], $params)->getStatusCode(), 'only the one that was shown');
        $this->crm->fail = ConnectorException::temporary('Fake CRM is down.');
        $unchecked = $this->as(self::OWNER, 'linkFound', ['found' => $there], $params);
        self::assertSame(502, $unchecked->getStatusCode());
        self::assertStringContainsString("couldn't check", (string) json_decode($unchecked->getBody(), true)['error']);
        self::assertSame($there, $this->unsure($id)[0]['found']['id'] ?? null, 'still offered');
        self::assertCount(1, $this->unsure($id), 'no answer decides nothing');

        $this->edit($amro, 'Amro H. Saleh');
        $this->ok(200, $this->as(self::OWNER, 'linkFound', ['found' => $there], $params));
        self::assertSame($there, $this->links->byWhity(1, $id, 'contact', $amro)['external_id'] ?? null);
        self::assertSame([], $this->unsure($id));
        self::assertContains('connection.record_linked', $this->audited);
        self::assertSame(409, $this->as(self::OWNER, 'linkFound', ['found' => $there], $params)->getStatusCode());

        $this->sync->run(1, $id, 'people-out');
        self::assertSame([$there, 'Amro H. Saleh'], [$this->crm->pushed[1]['id'], $this->crm->pushed[1]['fields']['full_name']], 'the edit made meanwhile goes to it');
        self::assertCount(1, $this->crm->people);
    }

    /** Linking and leaving follow the same rule as sending again: a person who may, never an app, whatever it may do. */
    public function testNoAppDecidesAboutAnUnsureRecord(): void
    {
        [$id, $params, $there] = $this->oneFound();
        $before = $this->value("SELECT state || ' ' || found_id || ' ' || found_name FROM connection_sync_sending");
        foreach (['sendAgain' => null, 'linkFound' => ['found' => $there], 'leaveRecord' => null] as $action => $body) {
            $who = [
                'an AI app of an owner' => fn (): Response => $this->as(self::OWNER, $action, $body, $params, 1, 'mcp'),
                'an AI app of somebody without the right' => fn (): Response => $this->as(self::SALES, $action, $body, $params, 1, 'mcp'),
                'an API key' => fn (): Response => $this->as(self::OWNER, $action, $body, $params, 1, ApiKeyGate::CLAIM_TYPE),
                'a person without the right' => fn (): Response => $this->as(self::SALES, $action, $body, $params),
            ];
            foreach ($who as $name => $ask) {
                $answer = $ask();
                self::assertSame(403, $answer->getStatusCode(), "{$action}: {$name}");
                self::assertSame(['error' => 'Forbidden'], array_intersect_key((array) json_decode($answer->getBody(), true), ['error' => 1, 'data' => 1]), "{$action}: {$name}");
            }
        }
        self::assertSame($before, $this->value("SELECT state || ' ' || found_id || ' ' || found_name FROM connection_sync_sending"));
        self::assertSame(403, $this->as(self::SALES, 'show', null, ['id' => (string) $id], 1, 'mcp')->getStatusCode());
        // An app that may look sees that something waits, and no names.
        $seen = $this->ok(200, $this->as(self::OWNER, 'show', null, ['id' => (string) $id], 1, 'mcp'))['unsure'][0];
        self::assertNull($seen['name']);
        self::assertSame(['id' => $there, 'name' => null], $seen['found']);
    }

    /** The name that was found is a person's: it goes with the line, however that goes. */
    #[DataProvider('waysALineGoes')]
    public function testTheNameThatWasFoundGoesWithTheLine(string $way): void
    {
        $contacts = new ContactRepository($this->pdo);
        $ways = [
            'sent again' => fn (int $id, array $params) => $this->ok(200, $this->as(self::OWNER, 'sendAgain', null, $params)),
            'left' => fn (int $id, array $params) => $this->ok(200, $this->as(self::OWNER, 'leaveRecord', null, $params)),
            'linked' => fn (int $id, array $params, string $there) => $this->ok(200, $this->as(self::OWNER, 'linkFound', ['found' => $there], $params)),
            'disconnected' => fn (int $id) => $this->ok(200, $this->as(self::OWNER, 'disconnect', null, ['id' => (string) $id])),
            'the connection deleted' => function (int $id): void {
                foreach (['disconnect', 'delete'] as $step) {
                    $this->ok(200, $this->as(self::OWNER, $step, null, ['id' => (string) $id]));
                }
                self::assertSame(0, $this->rows('connection_sync_sending'));
            },
            'the contact archived' => fn (int $id, array $params, string $there, int $contact) => $contacts->setArchived(1, $contact, true),
            'the contact deleted' => fn (int $id, array $params, string $there, int $contact) => $contacts->delete(1, $contact),
            'the contact made anonymous' => fn (int $id, array $params, string $there, int $contact) => $contacts->update(1, $contact, ['name' => 'Deleted person', 'email' => null]),
        ];
        [$id, $params, $there, $contact] = $this->oneFound();
        self::assertSame('Amro Saleh', $this->value('SELECT found_name FROM connection_sync_sending'));
        $ways[$way]($id, $params, $there, $contact);
        self::assertSame(0, (int) $this->value('SELECT COUNT(found_name) FROM connection_sync_sending'));
        if ($way === 'the contact made anonymous') {
            self::assertSame(['id' => $there, 'name' => null], $this->unsure($id)[0]['found'], 'it can still be linked');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function waysALineGoes(): iterable
    {
        foreach (['sent again', 'left', 'linked', 'disconnected', 'the connection deleted', 'the contact archived', 'the contact deleted', 'the contact made anonymous'] as $way) {
            yield $way => [$way];
        }
    }

    /** Two people press at the same moment: whoever is first decides, the other is told. */
    #[DataProvider('whoIsFirst')]
    public function testLinkingAndSendingAgainAtTheSameMomentOneWins(string $first, string $second): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs two Postgres connections.');
        }
        [$id, $params, $there, $contact] = $this->oneFound();
        $body = ['found' => $there];
        $other = $this->secondConnection($this->pdo);
        $theirs = $this->person($other)['api'];

        $this->pdo->beginTransaction();
        $this->ok(200, $this->as(self::OWNER, $first, $body, $params));
        $this->api = $theirs;
        $this->waits($other, fn () => $this->as(self::OWNER, $second, $body, $params));
        $this->pdo->commit();
        self::assertSame(409, $this->as(self::OWNER, $second, $body, $params)->getStatusCode(), 'the second one is told');

        self::assertSame($first === 'linkFound' ? 'linked' : 'again', $this->value('SELECT state FROM connection_sync_sending'));
        self::assertSame($first === 'linkFound', $this->links->byWhity(1, $id, 'contact', $contact) !== null);
        $this->sync->run(1, $id, 'people-out');
        self::assertCount($first === 'linkFound' ? 1 : 2, $this->crm->pushed, 'never both linked and sent');
    }

    /** @return iterable<string, array{string, string}> */
    public static function whoIsFirst(): iterable
    {
        yield 'linked first' => ['linkFound', 'sendAgain'];
        yield 'sent again first' => ['sendAgain', 'linkFound'];
    }

    public function testOneThatIsGoneThereIsNotLinked(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->crm->onPush = $this->cutWhen('after');
        $this->cutOff($id);
        $this->sync->run(1, $id, 'people-out');
        $this->sync->run(1, $id, 'people-in');
        $row = $this->unsure($id)[0];
        $there = (string) ($row['found']['id'] ?? '');
        $this->crm->remove($there);
        self::assertSame(409, $this->as(self::OWNER, 'linkFound', ['found' => $there], ['id' => (string) $id, 'record' => (string) $row['id']])->getStatusCode());
        self::assertNull($this->links->byWhity(1, $id, 'contact', $amro));
        self::assertNull($this->unsure($id)[0]['found'], 'and not offered any more');
        self::assertCount(1, $this->unsure($id));
    }

    public function testLeftAloneItIsNeverSent(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->crm->onPush = $this->cutWhen('before');
        $this->cutOff($id);
        $this->sync->run(1, $id, 'people-out');
        $params = ['id' => (string) $id, 'record' => (string) $this->unsure($id)[0]['id']];
        self::assertSame(403, $this->as(self::OWNER, 'leaveRecord', null, $params, 1, 'mcp')->getStatusCode(), 'never an AI app');
        $this->ok(200, $this->as(self::OWNER, 'leaveRecord', null, $params));
        self::assertSame(409, $this->as(self::OWNER, 'leaveRecord', null, $params)->getStatusCode());
        self::assertSame(409, $this->as(self::OWNER, 'sendAgain', null, $params)->getStatusCode());
        self::assertContains('connection.record_left', $this->audited);
        $this->edit($amro, 'Amro H. Saleh');
        $this->sync->run(1, $id, 'people-out');
        self::assertSame([], $this->crm->pushed);
        self::assertSame([], $this->unsure($id));

        // Made there by hand later: matched as any other.
        $this->crm->put('p7', 'Amro Saleh', 'amro@example.com');
        self::assertSame(1, $this->sync->run(1, $id, 'people-in')['linked']);
        self::assertSame('p7', $this->links->byWhity(1, $id, 'contact', $amro)['external_id'] ?? null);
    }

    /** A rate limit is an answer: it made nothing, so it doesn't use up a try. */
    public function testARateLimitIsNotATryWithoutAnAnswer(): void
    {
        [$id] = $this->oneToSend();
        $calls = 0;
        $this->crm->onPush = function (string $when) use (&$calls): void {
            if ($when === 'before' && ++$calls <= 5) {
                throw $calls === 1 ? ConnectorException::temporary('Fake CRM broke.') : ConnectorException::rateLimited(5);
            }
        };
        for ($run = 1; $run <= 5; $run++) {
            $this->sync->run(1, $id, 'people-out');
            $this->time += 3601;
        }
        self::assertSame([], $this->unsure($id));
        self::assertSame(1, $this->sync->run(1, $id, 'people-out')['created']);
    }

    /** Archived ones leave the list, never hide the others, and are unsure again when they return. */
    public function testArchivedRecordsDontHideTheOnesThatWait(): void
    {
        [$id, $amro] = $this->oneToSend();
        $this->crm->onPush = $this->cutWhen('before');
        $this->cutOff($id);
        $this->sync->run(1, $id, 'people-out');
        $archived = [];
        for ($i = 0; $i < 101; $i++) {
            $archived[] = $this->newContact("Old {$i}", "old{$i}@example.com");
        }
        $this->pdo->exec('DELETE FROM connection_sync_sending');
        $add = $this->pdo->prepare("INSERT INTO connection_sync_sending (tenant_id, connection_id, job, record_type, whity_id, reference, state) VALUES (1, ?, 'people-out', 'contact', ?, ?, 'unsure')");
        foreach ([...$archived, $amro] as $contact) {
            $add->execute([$id, $contact, 'r' . $contact]);
        }
        $this->pdo->exec("UPDATE contacts SET archived_at = NOW() WHERE email LIKE 'old%'");
        self::assertSame([$amro], array_column($this->unsure($id), 'whity_id'));
        self::assertSame(101, (int) $this->value("SELECT COUNT(*) FROM connection_sync_sending WHERE state = 'gone'"));

        $this->pdo->exec("UPDATE contacts SET archived_at = NULL WHERE id = {$archived[0]}");
        $this->edit($archived[0], 'Old again');
        $before = count($this->crm->pushed);
        $this->sync->run(1, $id, 'people-out');
        self::assertCount($before, $this->crm->pushed, 'it may be there, so it isn\'t sent');
        self::assertEqualsCanonicalizing([$amro, $archived[0]], array_column($this->unsure($id), 'whity_id'));
    }

    /** @return array{0: int, 1: int} a running connection, and a new contact it has not sent */
    private function oneToSend(): array
    {
        $id = $this->connected();
        $this->sync->run(1, $id, 'people-in');
        $this->sync->run(1, $id, 'people-out');

        return [$id, $this->newContact('Amro Saleh', 'amro@example.com')];
    }

    /**
     * Run the job until something suspends it, and never go on: what a worker
     * that is gone leaves. The database undoes a transaction left open.
     */
    private function cutOff(int $id): ?string
    {
        $run = new \Fiber(function () use ($id): void {
            $this->sync->run(1, $id, 'people-out');
        });
        $this->gone[] = $run;
        $where = $run->start();
        self::assertTrue($run->isSuspended(), 'the run was cut off');
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->crm->onPush = null;
        $this->cutInTransaction = false;

        return $where;
    }

    /** @return \Closure(string): void */
    private function cutWhen(string $at): \Closure
    {
        return static function (string $when) use ($at): void {
            if ($when === $at) {
                \Fiber::suspend($when);
            }
        };
    }

    /**
     * One that was cut off after it arrived, and came back in with only its email to go by.
     *
     * @return array{0: int, 1: array{id: string, record: string}, 2: string, 3: int} the connection, the line, its id there, the contact
     */
    private function oneFound(): array
    {
        [$id, $contact] = $this->oneToSend();
        $this->crm->onPush = $this->cutWhen('after');
        $this->cutOff($id);
        $this->sync->run(1, $id, 'people-out');
        $this->sync->run(1, $id, 'people-in');
        $row = $this->unsure($id)[0];
        $this->crm->onPush = null;

        return [$id, ['id' => (string) $id, 'record' => (string) $row['id']], (string) ($row['found']['id'] ?? ''), $contact];
    }

    private function newContact(string $name, string $email): int
    {
        $this->time += 5;
        $this->contact($name, $email);

        return (int) $this->value("SELECT id FROM contacts WHERE email = '{$email}'");
    }

    private function edit(int $contact, string $name): void
    {
        $this->time += 5;
        $this->pdo->prepare('UPDATE contacts SET name = ?, updated_at = ? WHERE id = ?')->execute([$name, $this->now(), $contact]);
    }

    /** @return list<string> */
    private function sent(): array
    {
        return array_map(static fn (array $p): string => (string) $p['fields']['email_address'], $this->crm->pushed);
    }

    /** @return list<array{id: int, whity_id: int}> */
    private function notSent(int $id): array
    {
        /** @var list<array{id: int, whity_id: int}> */
        return $this->ok(200, $this->as(self::OWNER, 'show', null, ['id' => (string) $id]))['not_sent'];
    }

    /** @return list<array{id: int, whity_id: int, name: ?string, twice: bool, found: ?array{id: string, name: ?string}}> as the connection's page shows them */
    private function unsure(int $id): array
    {
        /** @var list<array{id: int, whity_id: int, name: ?string, twice: bool, found: ?array{id: string, name: ?string}}> */
        return $this->ok(200, $this->as(self::OWNER, 'show', null, ['id' => (string) $id]))['unsure'];
    }

    public function testAConnectionPausedOrDisconnectedDuringASyncStaysSo(): void
    {
        $id = $this->connected();
        $this->store->setStatus(1, $id, 'failing', 'Fake CRM is down for maintenance.', $this->now());
        $this->crm->meanwhile = fn () => $this->ok(200, $this->as(self::OWNER, 'pause', null, ['id' => (string) $id]));
        $this->sync->run(1, $id, 'people-in');
        self::assertSame('paused', $this->statusOf($id), 'the run that worked does not turn it on again');

        $this->ok(200, $this->as(self::OWNER, 'resume', null, ['id' => (string) $id]));
        $this->time += 3600;
        $this->crm->meanwhile = fn () => $this->ok(200, $this->as(self::OWNER, 'disconnect', null, ['id' => (string) $id]));
        $this->crm->fail = ConnectorException::signInNeeded('Sign in again.');
        $this->sync->run(1, $id, 'people-in');
        self::assertSame('disconnected', $this->statusOf($id));

        $this->store->saveRenewed(1, $id, ['access_token' => 'access-2'], null, [], $this->now());
        self::assertSame([], $this->store->secret(1, $id), 'tokens renewed meanwhile are not kept');
    }

    public function testRateLimitsParkTheJobInsteadOfWaitingInTheWorker(): void
    {
        $id = $this->connected();
        // A fresh window: connecting already made calls.
        $this->sync = new ConnectorSync($this->store, $this->links, $this->connectors, new OAuth($this->http), $this->http, new SharedStoreRateLimitStore(new ArraySharedStore()), null, fn (): int => $this->time);
        $this->crm->limit = new \Whity\Sdk\Connectors\RateLimit(1, 60);
        $this->crm->put('p1', 'Ibrahim Mansour', 'ibrahim@example.com');
        $this->crm->put('p2', 'Emad Nasser', 'emad@example.com');
        $this->crm->put('p3', 'Awss Haddad', 'awss@example.com');
        $result = $this->sync->run(1, $id, 'people-in');
        self::assertArrayHasKey('waiting', $result);
        self::assertSame(2, $result['created'], 'the first page went through');
        $job = $this->jobRow($id, 'people-in');
        self::assertSame(0, $job['failures'], 'waiting is not failing');
        self::assertNotNull($job['waiting_until']);
        self::assertSame('2', $job['cursor']);

        // The other side asking to slow down does the same.
        $this->crm->limit = new \Whity\Sdk\Connectors\RateLimit(1000, 60);
        $this->time = (int) strtotime($job['waiting_until'] . ' UTC');
        $this->crm->fail = ConnectorException::rateLimited(120);
        self::assertSame(120, $this->sync->run(1, $id, 'people-in')['waiting']);
        self::assertSame($this->later(120), $this->jobRow($id, 'people-in')['waiting_until']);
    }

    public function testOAuthWithPkceRefreshesTokensAndAsksForANewSignInWhenRefused(): void
    {
        $started = $this->ok(201, $this->as(self::OWNER, 'create', ['provider' => 'fake-crm-oauth']), true);
        $url = (string) $started['authorize_url'];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $query = array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $query);
        self::assertStringStartsWith('https://crm.example.com/oauth/authorize?', $url);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame('https://bakery.test/admin/settings/connections/oauth', $query['redirect_uri']);
        self::assertSame('contacts.read contacts.write', $query['scope']);
        $id = (int) $started['data']['id'];
        self::assertSame('connecting', $started['data']['status']);
        self::assertStringNotContainsString((string) $query['state'], (string) $this->value("SELECT oauth_state_hash FROM connections WHERE id = {$id}"));

        // Another workspace can't finish it.
        self::assertSame(410, $this->as(self::OWNER, 'finishOAuth', ['state' => $query['state'], 'code' => 'code-1'], [], 2)->getStatusCode());

        $this->http->on('POST', FakeCrm::TOKEN_URL, ['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600, 'token_type' => 'bearer']);
        $done = $this->ok(200, $this->as(self::OWNER, 'finishOAuth', ['state' => $query['state'], 'code' => 'code-1']));
        self::assertSame('preview', $done['status']);
        $exchange = $this->http->to('POST', FakeCrm::TOKEN_URL)[0];
        parse_str((string) $exchange['body'], $form);
        $form = array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $form);
        self::assertSame('authorization_code', $form['grant_type']);
        self::assertSame($query['code_challenge'], OAuth::challenge((string) $form['code_verifier']), 'the verifier matches the challenge');
        self::assertSame(410, $this->as(self::OWNER, 'finishOAuth', ['state' => $query['state'], 'code' => 'code-1'])->getStatusCode(), 'state is single use');
        $this->as(self::OWNER, 'accept', null, ['id' => (string) $id]);

        // Near the end of the hour the token is refreshed before the call.
        $this->time += 3600 - 60;
        $this->http->on('POST', FakeCrm::TOKEN_URL, ['access_token' => 'access-2', 'expires_in' => 3600]);
        $this->sync->run(1, $id, 'people-in');
        self::assertSame('access-2', end($this->oauthCrm->tokensSeen));
        $refresh = $this->http->to('POST', FakeCrm::TOKEN_URL)[1];
        parse_str((string) $refresh['body'], $form);
        self::assertSame(['refresh_token', 'refresh-1'], [$form['grant_type'], $form['refresh_token']]);
        self::assertSame('refresh-1', $this->store->secret(1, $id)['refresh_token'], 'a refresh token the answer leaves out is kept');

        // The product withdraws the grant: Sign in again, in the Inbox.
        $this->time += 3600;
        $this->http->on('POST', FakeCrm::TOKEN_URL, ['error' => 'invalid_grant'], 400);
        $result = $this->sync->run(1, $id, 'people-in');
        self::assertTrue($result['needs_sign_in']);
        self::assertSame('needs_sign_in', $this->statusOf($id));
        $inbox = new ConnectionsInboxSource($this->store, fn (int $p, string $perm, int $t): bool => $this->roles->hasPermissionForProfile($p, $perm, $t));
        self::assertSame('connection_needs_sign_in', $inbox->list(1, self::OWNER, true, 10, 0)[0]->meta['text']);
        self::assertSame(['skipped' => 'not_running'], $this->sync->run(1, $id, 'people-in'));

        // Disconnecting revokes, forgets the secret and keeps what was synced.
        $this->http->on('POST', 'https://crm.example.com/oauth/revoke', '');
        $this->ok(200, $this->as(self::OWNER, 'disconnect', null, ['id' => (string) $id]));
        self::assertCount(1, $this->http->to('POST', 'https://crm.example.com/oauth/revoke'));
        self::assertSame([], $this->store->secret(1, $id));
        self::assertSame('disconnected', $this->statusOf($id));
    }

    public function testSigningInToAnotherAccountLeavesTheConnectionAsItWas(): void
    {
        $id = $this->connected();
        $this->crm->accountId = 'portal-8';

        $refused = $this->as(self::OWNER, 'signIn', ['values' => ['api_key' => FakeCrm::KEY . ' ']], ['id' => (string) $id]);
        self::assertSame(409, $refused->getStatusCode(), $refused->getBody());

        $started = $this->oauthConnection();
        $this->oauthCrm->accountId = 'portal-9';
        $again = $this->service->startOAuth(1, self::OWNER, 'fake-crm-oauth', $started, null);
        $this->http->on('POST', FakeCrm::TOKEN_URL, ['access_token' => 'access-9', 'refresh_token' => 'other-refresh', 'expires_in' => 3600]);
        self::assertSame(409, $this->as(self::OWNER, 'finishOAuth', ['state' => self::stateOf($again['url']), 'code' => 'code-2'])->getStatusCode());
        self::assertSame(['access_token' => 'access-1', 'refresh_token' => 'refresh-1'], $this->store->secret(1, $started), 'the sign-in it had is kept');
    }

    public function testOnlyThePersonWhoStartedASignInFinishesIt(): void
    {
        $this->role(103, [CorePermissions::CONNECTIONS_MANAGE]);
        $this->pdo->exec('UPDATE memberships SET role_id = 103 WHERE profile_id = 12 AND tenant_id = 1');
        $started = $this->service->startOAuth(1, self::OWNER, 'fake-crm-oauth', null, null);
        $finish = ['state' => self::stateOf($started['url']), 'code' => 'code-1'];
        $this->http->on('POST', FakeCrm::TOKEN_URL, ['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600]);

        self::assertSame(410, $this->as(self::SALES, 'finishOAuth', $finish)->getStatusCode());
        self::assertSame([], $this->store->secret(1, (int) $started['connection']['id']));
        $this->ok(200, $this->as(self::OWNER, 'finishOAuth', $finish));
    }

    private function oauthConnection(): int
    {
        $started = $this->service->startOAuth(1, self::OWNER, 'fake-crm-oauth', null, null);
        $this->http->on('POST', FakeCrm::TOKEN_URL, ['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600]);
        $this->ok(200, $this->as(self::OWNER, 'finishOAuth', ['state' => self::stateOf($started['url']), 'code' => 'code-1']));

        return (int) $started['connection']['id'];
    }

    private static function stateOf(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return is_string($query['state'] ?? null) ? $query['state'] : '';
    }

    public function testWhoMayDoWhat(): void
    {
        $id = $this->connected();
        self::assertSame(403, $this->as(self::SALES, 'list')->getStatusCode());
        self::assertSame(403, $this->as(self::OWNER, 'pause', null, ['id' => (string) $id], 1, 'mcp')->getStatusCode(), 'agents look and never touch');
        self::assertSame(200, $this->as(self::OWNER, 'show', null, ['id' => (string) $id], 1, 'mcp')->getStatusCode());
        self::assertSame(404, $this->as(self::OWNER, 'show', null, ['id' => (string) $id], 2)->getStatusCode(), 'another workspace sees nothing');
        self::assertSame(409, $this->as(self::OWNER, 'delete', null, ['id' => (string) $id])->getStatusCode(), 'disconnect first');

        $paused = $this->ok(200, $this->as(self::OWNER, 'pause', null, ['id' => (string) $id]));
        self::assertSame('paused', $paused['status']);
        self::assertSame(['skipped' => 'not_running'], $this->sync->run(1, $id, 'people-in'));
        self::assertSame('active', $this->ok(200, $this->as(self::OWNER, 'resume', null, ['id' => (string) $id]))['status']);

        $list = json_decode($this->as(self::OWNER, 'list')->getBody(), true);
        self::assertSame(['fake-crm', 'fake-crm-oauth'], array_column($list['offered'], 'key'));
        self::assertSame('api_key', $list['offered'][0]['sign_in']['kind']);

        self::assertSame(409, $this->as(self::OWNER, 'create', ['provider' => 'fake-crm', 'values' => ['api_key' => FakeCrm::KEY]])->getStatusCode(), 'the same account twice');

        $this->ok(200, $this->as(self::OWNER, 'disconnect', null, ['id' => (string) $id]));
        $this->ok(200, $this->as(self::OWNER, 'delete', null, ['id' => (string) $id]));
        self::assertNull($this->store->get(1, $id));
    }

    public function testAConnectorOfferIsChecked(): void
    {
        $connectors = new Connectors();
        self::assertSame("core can't sync 'contact' records", $connectors->offer('P', new FakeCrm()));
        $this->assertSame("another connector is called 'fake-crm'", $this->connectors->offer('OtherPlugin', new FakeCrm()));
    }

    /** A key connection, accepted and running, with the queue drained. */
    private function connected(): int
    {
        $made = $this->ok(201, $this->as(self::OWNER, 'create', ['provider' => 'fake-crm', 'values' => ['api_key' => FakeCrm::KEY]]));
        $this->runQueued();
        $this->ok(200, $this->as(self::OWNER, 'accept', null, ['id' => (string) $made['id']]));
        $this->queued = [];

        return (int) $made['id'];
    }

    private function runQueued(): void
    {
        while ($this->queued !== []) {
            [$tenantId, $connectionId, $job] = array_shift($this->queued);
            TenantContext::setTenantId($tenantId);
            try {
                $this->sync->run($tenantId, $connectionId, $job);
            } finally {
                TenantContext::reset();
            }
        }
    }

    private function contact(string $name, string $email): void
    {
        $this->pdo->prepare("INSERT INTO contacts (tenant_id, name, email, kind, created_at, updated_at) VALUES (1, ?, ?, 'person', ?, ?)")
            ->execute([$name, $email, $this->now(), $this->now()]);
    }

    private function rows(string $table): int
    {
        return (int) $this->value("SELECT COUNT(*) FROM {$table} WHERE tenant_id = 1");
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', $this->time);
    }

    private function later(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', $this->time + $seconds);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $params
     */
    private function as(int $profileId, string $action, ?array $body = null, array $params = [], int $tenantId = 1, string $type = 'access'): Response
    {
        $this->clear();
        TenantContext::setTenantId($tenantId);
        $request = new Request('POST', '/api/v1/connections/products', ['Host' => 'bakery.test'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId, 'type' => $type];
        try {
            return $params === [] ? $this->api->{$action}($request) : $this->api->{$action}($request, $params);
        } finally {
            $this->clear();
        }
    }

    /** @return array<array-key, mixed> */
    private function ok(int $status, Response $response, bool $whole = false): array
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true);

        return $whole ? $body : $body['data'];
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
        $note = function (string $action): void {
            $this->audited[] = $action;
        };

        return new class ($note) implements AuditLoggerInterface {
            public function __construct(private readonly \Closure $note)
            {
            }

            public function record(string $action, array $options = []): void
            {
                ($this->note)($action);
            }
        };
    }

    private function value(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    /** @return array<string, mixed> */
    private function jobRow(int $id, string $job): array
    {
        $row = $this->store->job(1, $id, $job);
        self::assertNotNull($row);

        return $row;
    }

    private function statusOf(int $id): string
    {
        $row = $this->store->get(1, $id);
        self::assertNotNull($row);

        return $row['status'];
    }
}
