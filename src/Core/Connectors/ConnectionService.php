<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Sdk\Connectors\ApiKeySignIn;
use Whity\Sdk\Connectors\Connector;
use Whity\Sdk\Connectors\ConnectorException;
use Whity\Sdk\Connectors\FindsRecord;
use Whity\Sdk\Connectors\OAuth2SignIn;

/**
 * What people do with connections (WHIT-1583, docs/design/46-connector-framework.md
 * §3, §6): connect by key or by OAuth, sign in again, accept the first-sync
 * preview, sync now, pause, resume, disconnect and delete. Every change is
 * audited; no secret is ever in an answer, a log line or an audit row.
 *
 * @phpstan-import-type Connection from ConnectionStore
 */
final class ConnectionService
{
    /** A workspace keeps at most this many connections that aren't disconnected. */
    public const MOST = 20;

    /**
     * @param \Closure(int, int, string): void $dispatch queues one sync job now: tenant, connection, job
     * @param \Closure(): int|null $clock
     */
    public function __construct(
        private readonly ConnectionStore $store,
        private readonly Connectors $connectors,
        private readonly ConnectorSync $sync,
        private readonly OAuth $oauth,
        private readonly string $redirectUri,
        private readonly \Closure $dispatch,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function redirectUri(): string
    {
        return $this->redirectUri;
    }

    /**
     * Connect with typed values (an API key and whatever else the product
     * needs). Checked with the product before it is saved as connected.
     *
     * @param array<string, mixed> $values
     * @return Connection
     */
    public function connectWithKey(int $tenantId, int $profileId, string $provider, array $values, ?string $name): array
    {
        $connector = $this->offered($tenantId, $provider);
        $signIn = $connector->signIn();
        if (!$signIn instanceof ApiKeySignIn) {
            throw new ConnectionRefused('This product signs in through its own page.');
        }
        $fields = self::typed($signIn, $values);
        $this->room($tenantId);
        $id = $this->store->create($tenantId, $profileId, $provider, $this->connectors->pluginOf($provider), self::name($connector, $name), 'api_key', $this->now());
        try {
            return $this->checkAndSave($tenantId, $profileId, $id, $connector, ['fields' => $fields], null, [], true);
        } catch (ConnectionRefused $e) {
            $this->store->delete($tenantId, $id);
            throw $e;
        }
    }

    /**
     * Start an OAuth sign-in, for a new connection or to sign one in again.
     *
     * @return array{connection: Connection, url: string}
     */
    public function startOAuth(int $tenantId, int $profileId, string $provider, ?int $connectionId, ?string $name): array
    {
        $connector = $this->offered($tenantId, $provider);
        $signIn = $connector->signIn();
        if (!$signIn instanceof OAuth2SignIn) {
            throw new ConnectionRefused('This product signs in with a key.');
        }
        if ($connectionId === null) {
            $this->room($tenantId);
            $connectionId = $this->store->create($tenantId, $profileId, $provider, $this->connectors->pluginOf($provider), self::name($connector, $name), 'oauth2', $this->now());
        }
        $started = $this->oauth->start($signIn, $this->redirectUri);
        $this->store->startSignIn($tenantId, $connectionId, $profileId, $started['state'], $started['verifier'], $this->now());
        $connection = $this->store->get($tenantId, $connectionId) ?? throw new ConnectionRefused('Not found', 404, 'connection_gone');

        return ['connection' => $connection, 'url' => $started['url']];
    }

    /**
     * Finish an OAuth sign-in from the page the product sent the person back to.
     *
     * @return Connection
     */
    public function finishOAuth(int $tenantId, int $profileId, string $state, string $code): array
    {
        $pending = $this->store->finishSignIn($tenantId, $profileId, $state, $this->now());
        if ($pending === null) {
            throw new ConnectionRefused('This sign-in has run out or was already used. Start it again from Settings › Connections.', 410, 'sign_in_old');
        }
        $connection = $pending['connection'];
        $connector = $this->offered($tenantId, $connection['provider']);
        $signIn = $connector->signIn();
        if (!$signIn instanceof OAuth2SignIn) {
            throw new ConnectionRefused('This product signs in with a key.');
        }
        try {
            $tokens = $this->oauth->exchange($signIn, $code, $pending['verifier'], $this->redirectUri, $this->clock());
        } catch (ConnectorException $e) {
            throw new ConnectionRefused($e->getMessage(), 502, 'product_' . $e->reason);
        }

        return $this->checkAndSave(
            $tenantId,
            $profileId,
            $connection['id'],
            $connector,
            ['access_token' => $tokens['access_token'], 'refresh_token' => $tokens['refresh_token']],
            $tokens['expires_at'],
            $tokens['scopes'],
            $connection['status'] === ConnectionStore::CONNECTING,
        );
    }

    /**
     * Sign in again with typed values.
     *
     * @param array<string, mixed> $values
     * @return Connection
     */
    public function signInWithKey(int $tenantId, int $profileId, int $id, array $values): array
    {
        $connection = $this->get($tenantId, $id);
        $connector = $this->offered($tenantId, $connection['provider']);
        $signIn = $connector->signIn();
        if (!$signIn instanceof ApiKeySignIn) {
            throw new ConnectionRefused('This product signs in through its own page.');
        }

        return $this->checkAndSave($tenantId, $profileId, $id, $connector, ['fields' => self::typed($signIn, $values)], null, [], false);
    }

    /** @return Connection */
    public function accept(int $tenantId, int $profileId, int $id): array
    {
        $connection = $this->get($tenantId, $id);
        if ($connection['status'] !== ConnectionStore::PREVIEW) {
            throw new ConnectionRefused('There is no first sync waiting to be accepted.', 409, 'nothing_to_accept');
        }
        $now = $this->now();
        $this->store->setStatus($tenantId, $id, ConnectionStore::ACTIVE, null, $now);
        $this->store->resetCursors($tenantId, $id, $now);
        $this->store->log($tenantId, $id, null, 'accepted', 'info', 'The first sync was accepted.', $now);
        $this->record('connection.accepted', $profileId, $connection);
        $this->queueAll($tenantId, $id);

        return $this->get($tenantId, $id);
    }

    /** @return Connection */
    public function syncNow(int $tenantId, int $id): array
    {
        $connection = $this->get($tenantId, $id);
        if (!in_array($connection['status'], [ConnectionStore::ACTIVE, ConnectionStore::FAILING], true)) {
            throw new ConnectionRefused('Only a working connection syncs.', 409, 'not_working');
        }
        $this->store->runSoon($tenantId, $id, $this->now());
        $this->queueAll($tenantId, $id);

        return $this->get($tenantId, $id);
    }

    /**
     * A person looked and the other product doesn't have it: send the record a
     * cut-off sync was sending. Or a change that was set aside, once more.
     *
     * @return Connection
     */
    public function sendAgain(int $tenantId, int $profileId, int $id, int $sendingId): array
    {
        $connection = $this->get($tenantId, $id);
        if (!in_array($connection['status'], [ConnectionStore::ACTIVE, ConnectionStore::FAILING], true)) {
            throw new ConnectionRefused('Only a working connection syncs.', 409, 'not_working');
        }
        $whityId = (new SendingRecords($this->store->pdo()))->askedAgain($tenantId, $id, $sendingId, $this->now());
        if ($whityId === null) {
            throw new ConnectionRefused('This record isn\'t waiting any more. Reload the page.', 409, 'record_settled');
        }
        $this->record('connection.record_sent_again', $profileId, $connection, ['record' => $whityId]);

        return $this->syncNow($tenantId, $id);
    }

    /**
     * A person looked and it is there: link the record a cut-off sync was
     * sending with the one they saw, once the product says it still exists.
     *
     * @return Connection
     */
    public function linkFound(int $tenantId, int $profileId, int $id, int $sendingId, string $externalId): array
    {
        $connection = $this->get($tenantId, $id);
        if (!in_array($connection['status'], [ConnectionStore::ACTIVE, ConnectionStore::FAILING], true)) {
            throw new ConnectionRefused('Only a working connection syncs.', 409, 'not_working');
        }
        $sending = new SendingRecords($this->store->pdo());
        $held = $sending->unsureOne($tenantId, $id, $sendingId);
        $connector = $this->offered($tenantId, $connection['provider']);
        $job = $held === null ? null : Connectors::job($connector, $held['job']);
        if ($held === null || $job === null || $externalId === '' || $held['found_id'] !== $externalId || !$connector instanceof FindsRecord) {
            throw new ConnectionRefused('This record isn\'t waiting any more. Reload the page.', 409, 'record_settled');
        }
        try {
            $this->sync->take($connector, $id);
            $there = $connector->find($this->sync->connection($connection, $connector), $job, $externalId);
        } catch (Waiting) {
            throw new ConnectionRefused('Whity couldn\'t check: the other product is busy. Try again in a minute.', 409, 'product_rate_limited');
        } catch (ConnectorException $e) {
            // No answer never means that it is gone: the line stays as it is.
            throw new ConnectionRefused('Whity couldn\'t check whether it is still there. ' . $e->getMessage(), $e->reason === ConnectorException::SIGN_IN ? 422 : 502, 'product_' . $e->reason);
        } catch (\Throwable) {
            // No detail: a message can carry a token.
            throw new ConnectionRefused('Whity couldn\'t check whether it is still there. Try again.', 502, 'product_temporary');
        }
        if ($there === null || $there->gone || $there->id !== $externalId) {
            $sending->notFound($tenantId, $id, $held['record_type'], $externalId);
            throw new ConnectionRefused('The other product doesn\'t have that record any more.', 409, 'record_gone');
        }
        if (!$this->sync->linkFound($tenantId, $id, $held, $there)) {
            throw new ConnectionRefused('This record isn\'t waiting any more. Reload the page.', 409, 'record_settled');
        }
        $this->record('connection.record_linked', $profileId, $connection, ['record' => $held['whity_id'], 'external' => $externalId]);

        return $this->get($tenantId, $id);
    }

    /**
     * A person said not to send it: the line goes, and nothing sends it again.
     *
     * @return Connection
     */
    public function leaveRecord(int $tenantId, int $profileId, int $id, int $sendingId): array
    {
        $connection = $this->get($tenantId, $id);
        $whityId = (new SendingRecords($this->store->pdo()))->leave($tenantId, $id, $sendingId, $this->now());
        if ($whityId === null) {
            throw new ConnectionRefused('This record isn\'t waiting any more. Reload the page.', 409, 'record_settled');
        }
        $this->record('connection.record_left', $profileId, $connection, ['record' => $whityId]);

        return $connection;
    }

    /** @return Connection */
    public function pause(int $tenantId, int $profileId, int $id): array
    {
        $connection = $this->get($tenantId, $id);
        if (!in_array($connection['status'], [ConnectionStore::ACTIVE, ConnectionStore::FAILING], true)) {
            throw new ConnectionRefused('Only a working connection can be paused.', 409, 'not_working');
        }
        $this->store->setStatus($tenantId, $id, ConnectionStore::PAUSED, null, $this->now());
        $this->store->log($tenantId, $id, null, 'paused', 'info', 'Paused.', $this->now());
        $this->record('connection.paused', $profileId, $connection);

        return $this->get($tenantId, $id);
    }

    /** @return Connection */
    public function resume(int $tenantId, int $profileId, int $id): array
    {
        $connection = $this->get($tenantId, $id);
        if ($connection['status'] !== ConnectionStore::PAUSED) {
            throw new ConnectionRefused('This connection isn\'t paused.', 409, 'not_paused');
        }
        $this->store->setStatus($tenantId, $id, ConnectionStore::ACTIVE, null, $this->now());
        $this->store->runSoon($tenantId, $id, $this->now());
        $this->store->log($tenantId, $id, null, 'resumed', 'info', 'Resumed.', $this->now());
        $this->record('connection.resumed', $profileId, $connection);
        $this->queueAll($tenantId, $id);

        return $this->get($tenantId, $id);
    }

    /** @return Connection */
    public function rename(int $tenantId, int $profileId, int $id, string $name): array
    {
        $connection = $this->get($tenantId, $id);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new ConnectionRefused('A name is 1 to 120 characters.', why: 'connection_name');
        }
        $this->store->rename($tenantId, $id, $name, $this->now());
        $this->record('connection.changed', $profileId, $connection, ['name' => $name]);

        return $this->get($tenantId, $id);
    }

    /**
     * Stop it, revoke what can be revoked and forget the secret. What was
     * synced, and the links, stay (section 46 §6.1 rule 6).
     *
     * @return Connection
     */
    public function disconnect(int $tenantId, int $profileId, int $id): array
    {
        $connection = $this->get($tenantId, $id);
        if ($connection['status'] === ConnectionStore::DISCONNECTED) {
            return $connection;
        }
        $connector = $this->connectors->get($connection['provider']);
        $signIn = $connector?->signIn();
        if ($signIn instanceof OAuth2SignIn && $connection['auth_kind'] === 'oauth2') {
            $secret = $this->store->secret($tenantId, $id);
            $token = $secret['refresh_token'] ?? $secret['access_token'] ?? null;
            if (is_string($token) && $token !== '') {
                $this->oauth->revoke($signIn, $token);
            }
        }
        $this->store->disconnect($tenantId, $id, $this->now());
        $this->store->log($tenantId, $id, null, 'disconnected', 'info', 'Disconnected. What was synced stays in Whity.', $this->now());
        $this->record('connection.disconnected', $profileId, $connection);

        return $this->get($tenantId, $id);
    }

    /** Only a disconnected one: its links and log go with it. */
    public function delete(int $tenantId, int $profileId, int $id): void
    {
        $connection = $this->get($tenantId, $id);
        if (!in_array($connection['status'], [ConnectionStore::DISCONNECTED, ConnectionStore::CONNECTING], true)) {
            throw new ConnectionRefused('Disconnect it first.', 409, 'disconnect_first');
        }
        $this->store->delete($tenantId, $id);
        $this->record('connection.deleted', $profileId, $connection);
    }

    /** @return Connection */
    public function get(int $tenantId, int $id): array
    {
        return $this->store->get($tenantId, $id) ?? throw new ConnectionRefused('Not found', 404, 'connection_gone');
    }

    /**
     * Ask the product who this sign-in is, then keep it. A refused one leaves
     * the connection with the sign-in it had.
     *
     * @param array<string, mixed> $secret
     * @param list<string> $scopes
     * @return Connection
     */
    private function checkAndSave(int $tenantId, int $profileId, int $id, Connector $connector, array $secret, ?string $expiresAt, array $scopes, bool $first): array
    {
        $now = $this->now();
        $connection = $this->get($tenantId, $id);
        try {
            $account = $connector->account($this->sync->connectionWith($connection, $secret));
        } catch (ConnectorException $e) {
            if (!$first) {
                $this->store->log($tenantId, $id, null, 'sign_in', 'error', $e->getMessage(), $now);
            }
            throw new ConnectionRefused($e->getMessage(), $e->reason === ConnectorException::SIGN_IN ? 422 : 502, 'product_' . $e->reason);
        } catch (\Throwable) {
            throw new ConnectionRefused('The product\'s answer couldn\'t be read. Try again in a minute.', 502, 'product_temporary');
        }
        $other = $this->store->sameAccount($tenantId, $connection['provider'], $account->id, $id);
        if ($other !== null) {
            throw new ConnectionRefused('This workspace is already connected to that account.', 409, 'account_connected');
        }
        if (!$first && $connection['account_id'] !== null && $connection['account_id'] !== $account->id) {
            throw new ConnectionRefused('That is another account. Sign in to ' . ($connection['account_label'] ?? 'the same account') . ', or connect the other one separately.', 409, 'account_other', ['name' => (string) ($connection['account_label'] ?? '')]);
        }
        $this->store->saveSecret($tenantId, $id, $secret, $expiresAt, $scopes, $now);
        // A new connection shows its first sync before anything is written;
        // one signed in again goes on as it was, unless it needed the sign-in.
        $status = $first ? ConnectionStore::PREVIEW : match ($connection['status']) {
            ConnectionStore::NEEDS_SIGN_IN, ConnectionStore::FAILING => ConnectionStore::ACTIVE,
            default => $connection['status'],
        };
        $this->store->connected($tenantId, $id, $profileId, $account->id, mb_substr($account->label, 0, 255), $status, $now);
        $jobs = array_map(static fn ($job): string => $job->key, $connector->syncJobs());
        $this->store->ensureJobs($tenantId, $id, $jobs, $now, $now);
        $this->store->log($tenantId, $id, null, 'sign_in', 'info', 'Signed in to ' . $account->label . '.', $now);
        $this->record($first ? 'connection.created' : 'connection.signed_in', $profileId, $this->get($tenantId, $id));
        if ($status !== ConnectionStore::PAUSED) {
            $this->queueAll($tenantId, $id);
        }

        return $this->get($tenantId, $id);
    }

    private function queueAll(int $tenantId, int $id): void
    {
        foreach ($this->store->jobs($tenantId, $id) as $job) {
            ($this->dispatch)($tenantId, $id, $job['job']);
        }
    }

    private function offered(int $tenantId, string $provider): Connector
    {
        return $this->connectors->usable($tenantId, $provider)
            ?? throw new ConnectionRefused('This product can\'t be connected in this workspace. Turn its plugin on first.', 404, 'product_off');
    }

    private function room(int $tenantId): void
    {
        if ($this->store->count($tenantId) >= self::MOST) {
            throw new ConnectionRefused('A workspace can have ' . self::MOST . ' connections. Disconnect one you no longer use first.', 409, 'connections_many', ['max' => self::MOST]);
        }
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    private static function typed(ApiKeySignIn $signIn, array $values): array
    {
        $fields = [];
        foreach ($signIn->fields as $field) {
            $value = $values[$field['key']] ?? null;
            if (!is_string($value) || trim($value) === '' || strlen($value) > 2000) {
                throw new ConnectionRefused('Fill in ' . ($field['label']['en'] ?? $field['key']) . '.', why: 'field_needed', values: self::labels($field));
            }
            $value = trim($value);
            if (($field['url'] ?? false) && (!str_starts_with($value, 'https://') || filter_var($value, FILTER_VALIDATE_URL) === false)) {
                throw new ConnectionRefused(($field['label']['en'] ?? $field['key']) . ' must be an https address.', why: 'field_address', values: self::labels($field));
            }
            $fields[$field['key']] = $value;
        }

        return $fields;
    }

    /**
     * What a field is called, in each language a screen may be in.
     *
     * @param array<string, mixed> $field
     * @return array<string, string>
     */
    private static function labels(array $field): array
    {
        $label = is_array($field['label'] ?? null) ? $field['label'] : [];
        $en = (string) ($label['en'] ?? $field['key'] ?? '');

        return ['name' => $en, 'name_ar' => (string) ($label['ar'] ?? $en)];
    }

    private static function name(Connector $connector, ?string $name): string
    {
        $name = trim((string) $name);

        return mb_substr($name !== '' ? $name : ($connector->label()['en'] ?? $connector->key()), 0, 120);
    }

    /**
     * @param Connection $connection
     * @param array<string, mixed> $metadata
     */
    private function record(string $action, int $actor, array $connection, array $metadata = []): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $connection['tenant_id'],
            'actor_user_id' => $actor,
            'target_type' => 'connection',
            'target_id' => $connection['id'],
            'metadata' => ['name' => $connection['name'], 'provider' => $connection['provider'], 'account' => $connection['account_label']] + $metadata,
        ]);
    }

    private function clock(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', $this->clock());
    }
}
