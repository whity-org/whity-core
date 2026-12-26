<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connectors\FakeCrm;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ConnectionsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Connectors\ConnectionService;
use Whity\Core\Connectors\ConnectionsInboxSource;
use Whity\Core\Connectors\ConnectionStore;
use Whity\Core\Connectors\ConnectorSync;
use Whity\Core\Connectors\Connectors;
use Whity\Core\Connectors\ContactRecords;
use Whity\Core\Connectors\ExternalLinks;
use Whity\Core\Connectors\OAuth;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Contacts\ContactService;
use Whity\Core\Contacts\ContactTags;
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
        $this->store = new ConnectionStore($this->pdo, static fn (): EncryptedSecretStore => $secrets);
        $this->links = new ExternalLinks($this->pdo);
        $this->connectors = new Connectors();
        $this->connectors->addRecordType(new ContactRecords($this->pdo, new ContactService(new ContactRepository($this->pdo), new ContactTags($this->pdo))));
        $this->crm = new FakeCrm();
        $this->oauthCrm = new FakeCrm(true);
        self::assertNull($this->connectors->offer('FakeCrmPlugin', $this->crm));
        self::assertNull($this->connectors->offer('FakeCrmPlugin', $this->oauthCrm));

        $this->http = new RecordedHttpClient();
        $clock = fn (): int => $this->time;
        $oauth = new OAuth($this->http);
        $this->sync = new ConnectorSync($this->store, $this->links, $this->connectors, $oauth, $this->http, new SharedStoreRateLimitStore(new ArraySharedStore()), null, $clock);
        $this->service = new ConnectionService(
            $this->store,
            $this->connectors,
            $this->sync,
            $oauth,
            'https://bakery.test/admin/settings/connections/oauth',
            function (int $tenantId, int $connectionId, string $job): void {
                $this->queued[] = [$tenantId, $connectionId, $job];
            },
            $this->audit(),
            $clock,
        );
        $this->api = new ConnectionsApiHandler($this->service, $this->store, $this->connectors, $this->links, $this->roles);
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
