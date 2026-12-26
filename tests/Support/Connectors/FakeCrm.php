<?php

declare(strict_types=1);

namespace Tests\Support\Connectors;

use Whity\Sdk\Connectors\Account;
use Whity\Sdk\Connectors\ApiKeySignIn;
use Whity\Sdk\Connectors\Connection;
use Whity\Sdk\Connectors\Connector;
use Whity\Sdk\Connectors\ConnectorException;
use Whity\Sdk\Connectors\FindsRecord;
use Whity\Sdk\Connectors\OAuth2SignIn;
use Whity\Sdk\Connectors\OutboundRecord;
use Whity\Sdk\Connectors\OutsideRecord;
use Whity\Sdk\Connectors\Page;
use Whity\Sdk\Connectors\Pushed;
use Whity\Sdk\Connectors\RateLimit;
use Whity\Sdk\Connectors\SyncJob;

/**
 * The fake product the connector framework is proven against (WHIT-1583): a
 * small CRM held in memory, with people that change and a sequence number for
 * each change, as a real CRM's "modified since" works.
 *
 * It signs in with a key (`fake-crm`) or with OAuth (`fake-crm-oauth`), and
 * checks either on every call the way a real API would. Tests reach into
 * {@see $people} to change the outside side, and set {@see $fail} to make the
 * next call fail.
 */
final class FakeCrm implements Connector, FindsRecord
{
    public const KEY = 'secret-key-123';
    public const TOKEN_URL = 'https://crm.example.com/oauth/token';

    /** @var array<string, array{id: string, seq: int, name: string, email: string, deleted: bool, reference?: string}> */
    public array $people = [];
    public int $seq = 0;
    /** @var ConnectorException|\Throwable|null thrown by the next pull or push, once */
    public ?\Throwable $fail = null;
    /** Whether it keeps Whity's reference and gives it back. */
    public bool $keepsReferences = false;
    /** @var (\Closure(string): void)|null told `before` the record arrives and `after`, while Whity still waits */
    public ?\Closure $onPush = null;
    /** @var list<string> the reference of each push */
    public array $references = [];
    /** Runs once, while the next pull is under way. */
    public ?\Closure $meanwhile = null;
    /** @var list<array{id: ?string, fields: array<string, mixed>}> what Whity pushed */
    public array $pushed = [];
    public int $pageSize = 2;
    public RateLimit $limit;
    /** @var list<string> the access tokens calls came with */
    public array $tokensSeen = [];
    /** Which account the sign-in belongs to. */
    public string $accountId = 'portal-7';

    public function __construct(private readonly bool $oauth = false)
    {
        $this->limit = new RateLimit(1000, 60);
    }

    public function key(): string
    {
        return $this->oauth ? 'fake-crm-oauth' : 'fake-crm';
    }

    public function label(): array
    {
        return ['en' => 'Fake CRM', 'ar' => 'Fake CRM'];
    }

    public function signIn(): OAuth2SignIn|ApiKeySignIn
    {
        return $this->oauth
            ? new OAuth2SignIn('https://crm.example.com/oauth/authorize', self::TOKEN_URL, 'client-1', 'client-secret-1', ['contacts.read', 'contacts.write'], true, 'https://crm.example.com/oauth/revoke')
            : ApiKeySignIn::key();
    }

    public function syncJobs(): array
    {
        $mapper = new FakeCrmMapper();

        return [
            new SyncJob('people-in', SyncJob::CONTACT, SyncJob::IN, $mapper, ['en' => 'People into Whity', 'ar' => 'الأشخاص إلى Whity']),
            new SyncJob('people-out', SyncJob::CONTACT, SyncJob::OUT, $mapper, ['en' => 'Contacts out to Fake CRM', 'ar' => 'جهات الاتصال إلى Fake CRM']),
        ];
    }

    public function rateLimit(): RateLimit
    {
        return $this->limit;
    }

    public function account(Connection $connection): Account
    {
        $this->check($connection);

        return new Account($this->accountId, 'Example Bakery on Fake CRM');
    }

    public function pull(Connection $connection, SyncJob $job, ?string $cursor): Page
    {
        $this->check($connection);
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;
        if ($meanwhile !== null) {
            $meanwhile();
        }
        $this->maybeFail();
        $after = (int) ($cursor ?? 0);
        $changed = array_values(array_filter($this->people, static fn (array $p): bool => $p['seq'] > $after));
        usort($changed, static fn (array $a, array $b): int => $a['seq'] <=> $b['seq']);
        $page = array_slice($changed, 0, $this->pageSize);
        $records = array_map(fn (array $p): OutsideRecord => new OutsideRecord(
            $p['id'],
            'v' . $p['seq'],
            ['full_name' => $p['name'], 'email_address' => $p['email']],
            $p['deleted'],
            reference: $this->keepsReferences ? ($p['reference'] ?? null) : null,
        ), $page);
        $last = $page === [] ? $after : $page[count($page) - 1]['seq'];

        return new Page($records, (string) $last, count($changed) > count($page));
    }

    public function find(Connection $connection, SyncJob $job, string $externalId): ?OutsideRecord
    {
        $this->check($connection);
        $this->maybeFail();
        $p = $this->people[$externalId] ?? null;

        return $p === null || $p['deleted'] ? null : new OutsideRecord($p['id'], 'v' . $p['seq'], ['full_name' => $p['name'], 'email_address' => $p['email']]);
    }

    public function push(Connection $connection, SyncJob $job, OutboundRecord $record): Pushed
    {
        $this->check($connection);
        $this->maybeFail();
        if (($record->fields['full_name'] ?? '') === 'Always 500') {
            throw ConnectorException::temporary('Fake CRM had an error.');
        }
        if (($record->fields['full_name'] ?? '') === 'Refuse me') {
            throw ConnectorException::refused('Fake CRM needs a last name for this person.');
        }
        if ($this->onPush !== null) {
            ($this->onPush)('before');
        }
        $this->references[] = $record->reference;
        $this->pushed[] = ['id' => $record->externalId, 'fields' => $record->fields];
        $id = $record->externalId ?? 'p' . (count($this->people) + 100);
        $this->seq++;
        $this->people[$id] = ['id' => $id, 'seq' => $this->seq, 'name' => (string) ($record->fields['full_name'] ?? ''), 'email' => (string) ($record->fields['email_address'] ?? ''), 'deleted' => false, 'reference' => $record->reference];
        if ($this->onPush !== null) {
            ($this->onPush)('after');
        }

        return new Pushed($id, 'v' . $this->seq);
    }

    /** A person made or changed on the outside. */
    public function put(string $id, string $name, string $email): void
    {
        $this->seq++;
        $this->people[$id] = ['id' => $id, 'seq' => $this->seq, 'name' => $name, 'email' => $email, 'deleted' => false];
    }

    public function remove(string $id): void
    {
        if (!isset($this->people[$id])) {
            return;
        }
        $this->seq++;
        $this->people[$id] = ['seq' => $this->seq, 'deleted' => true] + $this->people[$id];
    }

    private function check(Connection $connection): void
    {
        if ($this->oauth) {
            $token = $connection->accessToken();
            $this->tokensSeen[] = $token;
            if (!str_starts_with($token, 'access-')) {
                throw ConnectorException::signInNeeded('Fake CRM refused the sign-in.');
            }

            return;
        }
        if ($connection->credential('api_key') !== self::KEY) {
            throw ConnectorException::signInNeeded('Fake CRM refused that key. Check it and try again.');
        }
    }

    private function maybeFail(): void
    {
        if ($this->fail !== null) {
            $e = $this->fail;
            $this->fail = null;
            throw $e;
        }
    }
}
