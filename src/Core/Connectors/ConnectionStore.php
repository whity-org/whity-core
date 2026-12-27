<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use PDO;
use Whity\Core\Security\EncryptedSecretStore;

/**
 * Connections to outside products, their sync jobs and their log (WHIT-1583,
 * migrations 424 and 426, docs/design/46-connector-framework.md §2).
 *
 * Secrets go in and out of here only: {@see secret()} decrypts, nothing else
 * returns them, and {@see Connection} carries none.
 *
 * @phpstan-type Connection array{id: int, tenant_id: int, profile_id: ?int, provider: string, plugin: ?string, name: string, status: string, auth_kind: string, token_expires_at: ?string, scopes: list<string>, account_id: ?string, account_label: ?string, settings: array<string, mixed>, preview: ?array<string, mixed>, last_error: ?string, attention_since: ?string, last_sync_at: ?string, disconnected_at: ?string, created_at: string, has_secret: bool}
 * @phpstan-type SyncJobRow array{id: int, connection_id: int, job: string, cursor: ?string, next_run_at: ?string, waiting_until: ?string, failures: int, last_run_at: ?string, last_success_at: ?string, last_error: ?string}
 * @phpstan-type LogRow array{id: int, job: ?string, kind: string, level: string, message: ?string, counts: ?array<string, int>, record_type: ?string, whity_id: ?int, external_id: ?string, created_at: string}
 */
final class ConnectionStore
{
    public const CONNECTING = 'connecting';
    public const PREVIEW = 'preview';
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const NEEDS_SIGN_IN = 'needs_sign_in';
    public const FAILING = 'failing';
    public const DISCONNECTED = 'disconnected';

    /** A sign-in has this long to come back. */
    public const SIGN_IN_SECONDS = 900;
    /** The log is kept this long. */
    public const KEEP_DAYS = 30;

    /** @param \Closure(): EncryptedSecretStore $secrets */
    public function __construct(private readonly PDO $db, private readonly \Closure $secrets)
    {
    }

    public function pdo(): PDO
    {
        return $this->db;
    }

    // ---- Connections ----

    public function create(int $tenantId, int $profileId, string $provider, ?string $plugin, string $name, string $authKind, string $now): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO connections (tenant_id, profile_id, provider, plugin, name, status, auth_kind, settings, created_at, updated_at)
             VALUES (:tid, :pid, :provider, :plugin, :name, :status, :kind, :settings, :now, :now2) RETURNING id'
        );
        $stmt->execute([
            ':tid' => $tenantId, ':pid' => $profileId, ':provider' => $provider, ':plugin' => $plugin, ':name' => $name,
            ':status' => self::CONNECTING, ':kind' => $authKind, ':settings' => '{}', ':now' => $now, ':now2' => $now,
        ]);

        return (int) $stmt->fetchColumn();
    }

    /** @return Connection|null */
    public function get(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM connections WHERE tenant_id = :tid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::connection($row) : null;
    }

    /** @return list<Connection> */
    public function list(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM connections WHERE tenant_id = :tid ORDER BY id');
        $stmt->execute([':tid' => $tenantId]);

        return array_map(self::connection(...), array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return list<Connection> the ones a person has to see to, for Waiting for you */
    public function needingAttention(int $tenantId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM connections WHERE tenant_id = :tid AND status IN ('needs_sign_in', 'failing') ORDER BY id");
        $stmt->execute([':tid' => $tenantId]);

        return array_map(self::connection(...), array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Start an OAuth sign-in: only the hash of `state`, with who started it, is
     * kept, and the PKCE verifier encrypted.
     */
    public function startSignIn(int $tenantId, int $id, int $profileId, string $state, ?string $verifier, string $now): void
    {
        $this->run(
            'UPDATE connections SET oauth_state_hash = :hash, oauth_verifier_encrypted = :verifier, oauth_started_at = :now, updated_at = :now2
              WHERE tenant_id = :tid AND id = :id',
            [':hash' => self::hash($state, $profileId), ':verifier' => $verifier === null ? null : ($this->secrets)()->encrypt($verifier), ':now' => $now, ':now2' => $now, ':tid' => $tenantId, ':id' => $id]
        );
    }

    /**
     * The sign-in a `state` belongs to, still fresh, and its verifier. The
     * `state` is single use: it is cleared here. Only the person who started
     * the sign-in finishes it; for anyone else there is none.
     *
     * @return array{connection: Connection, verifier: ?string}|null
     */
    public function finishSignIn(int $tenantId, int $profileId, string $state, string $now): ?array
    {
        // The state's hash is unique across workspaces; the tenant predicate keeps a state from another workspace from matching.
        $stmt = $this->db->prepare('SELECT * FROM connections WHERE tenant_id = :tid AND oauth_state_hash = :hash');
        $stmt->execute([':tid' => $tenantId, ':hash' => self::hash($state, $profileId)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $this->run(
            'UPDATE connections SET oauth_state_hash = NULL, oauth_verifier_encrypted = NULL, oauth_started_at = NULL WHERE tenant_id = :tid AND id = :id',
            [':tid' => $tenantId, ':id' => (int) $row['id']]
        );
        $started = is_string($row['oauth_started_at']) ? (int) strtotime($row['oauth_started_at'] . ' UTC') : 0;
        if ($started + self::SIGN_IN_SECONDS < (int) strtotime($now . ' UTC')) {
            return null;
        }
        $verifier = is_string($row['oauth_verifier_encrypted']) && $row['oauth_verifier_encrypted'] !== ''
            ? ($this->secrets)()->decrypt($row['oauth_verifier_encrypted'])
            : null;

        return ['connection' => self::connection($row), 'verifier' => $verifier];
    }

    /**
     * Keep a sign-in's secret: tokens, or the values a person typed.
     *
     * @param array<string, mixed> $secret
     * @param list<string> $scopes
     */
    public function saveSecret(int $tenantId, int $id, array $secret, ?string $expiresAt, array $scopes, string $now): void
    {
        $this->writeSecret($tenantId, $id, $secret, $expiresAt, $scopes, $now, '');
    }

    /**
     * @param array<string, mixed> $secret
     * @param list<string> $scopes
     */
    private function writeSecret(int $tenantId, int $id, array $secret, ?string $expiresAt, array $scopes, string $now, string $onlyWhere): void
    {
        $this->run(
            'UPDATE connections SET secret_encrypted = :secret, token_expires_at = :expires, scopes = :scopes, updated_at = :now WHERE tenant_id = :tid AND id = :id' . $onlyWhere,
            [
                ':secret' => ($this->secrets)()->encrypt(json_encode($secret, JSON_THROW_ON_ERROR)),
                ':expires' => $expiresAt, ':scopes' => implode(' ', $scopes), ':now' => $now, ':tid' => $tenantId, ':id' => $id,
            ]
        );
    }

    /**
     * Keep the tokens a sync renewed, also when the connection was paused
     * meanwhile: the old ones may no longer work. Not after a disconnect,
     * which forgot them.
     *
     * @param array<string, mixed> $secret
     * @param list<string> $scopes
     */
    public function saveRenewed(int $tenantId, int $id, array $secret, ?string $expiresAt, array $scopes, string $now): void
    {
        $this->writeSecret($tenantId, $id, $secret, $expiresAt, $scopes, $now, " AND status <> 'disconnected'");
    }

    /** @return array<string, mixed> the decrypted secret; empty when there is none */
    public function secret(int $tenantId, int $id): array
    {
        $stmt = $this->db->prepare('SELECT secret_encrypted FROM connections WHERE tenant_id = :tid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        $stored = $stmt->fetchColumn();
        if (!is_string($stored) || $stored === '') {
            return [];
        }
        $decoded = json_decode(($this->secrets)()->decrypt($stored), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** Signed in and checked: who it acts as, which account, and its state. */
    public function connected(int $tenantId, int $id, int $profileId, string $accountId, string $accountLabel, string $status, string $now): void
    {
        $this->run(
            'UPDATE connections SET profile_id = :pid, account_id = :aid, account_label = :label, status = :status, last_error = NULL, attention_since = NULL,
                    disconnected_at = NULL, updated_at = :now WHERE tenant_id = :tid AND id = :id',
            [':pid' => $profileId, ':aid' => $accountId, ':label' => $accountLabel, ':status' => $status, ':now' => $now, ':tid' => $tenantId, ':id' => $id]
        );
    }

    /** Another connection of this workspace already reaches the same account. */
    public function sameAccount(int $tenantId, string $provider, string $accountId, int $except): ?int
    {
        $stmt = $this->db->prepare(
            "SELECT id FROM connections WHERE tenant_id = :tid AND provider = :provider AND account_id = :aid AND id <> :id AND status <> 'disconnected' LIMIT 1"
        );
        $stmt->execute([':tid' => $tenantId, ':provider' => $provider, ':aid' => $accountId, ':id' => $except]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * What a sync found out. Somebody may have paused or disconnected the
     * connection while it ran: then it stays so.
     */
    public function syncFound(int $tenantId, int $id, string $status, ?string $error, string $now): void
    {
        $this->writeStatus($tenantId, $id, $status, $error, $now, " AND status IN ('active', 'failing', 'preview')");
    }

    public function setStatus(int $tenantId, int $id, string $status, ?string $error, string $now): void
    {
        $this->writeStatus($tenantId, $id, $status, $error, $now, '');
    }

    private function writeStatus(int $tenantId, int $id, string $status, ?string $error, string $now, string $onlyWhere): void
    {
        $attention = in_array($status, [self::NEEDS_SIGN_IN, self::FAILING], true);
        $this->run(
            'UPDATE connections SET status = :status, last_error = :error, updated_at = :now,
                    attention_since = ' . ($attention ? 'COALESCE(attention_since, :since)' : 'NULL') . '
              WHERE tenant_id = :tid AND id = :id' . $onlyWhere,
            [':status' => $status, ':error' => $error === null ? null : mb_substr($error, 0, 500), ':now' => $now, ':tid' => $tenantId, ':id' => $id]
                + ($attention ? [':since' => $now] : [])
        );
    }

    /** @param array<string, mixed> $settings */
    public function saveSettings(int $tenantId, int $id, array $settings, string $now): void
    {
        $this->run('UPDATE connections SET settings = :settings, updated_at = :now WHERE tenant_id = :tid AND id = :id', [
            ':settings' => json_encode($settings, JSON_THROW_ON_ERROR), ':now' => $now, ':tid' => $tenantId, ':id' => $id,
        ]);
    }

    /** @param array<string, mixed>|null $preview */
    public function savePreview(int $tenantId, int $id, ?array $preview, string $now): void
    {
        $this->run('UPDATE connections SET preview = :preview, updated_at = :now WHERE tenant_id = :tid AND id = :id', [
            ':preview' => $preview === null ? null : json_encode($preview, JSON_THROW_ON_ERROR), ':now' => $now, ':tid' => $tenantId, ':id' => $id,
        ]);
    }

    public function synced(int $tenantId, int $id, string $now): void
    {
        $this->run('UPDATE connections SET last_sync_at = :now WHERE tenant_id = :tid AND id = :id', [':now' => $now, ':tid' => $tenantId, ':id' => $id]);
    }

    public function rename(int $tenantId, int $id, string $name, string $now): void
    {
        $this->run('UPDATE connections SET name = :name, updated_at = :now WHERE tenant_id = :tid AND id = :id', [':name' => $name, ':now' => $now, ':tid' => $tenantId, ':id' => $id]);
    }

    /** Stop it and forget its secret. Its links and log stay, and so does what it synced. */
    public function disconnect(int $tenantId, int $id, string $now): void
    {
        $this->run(
            "UPDATE connections SET status = 'disconnected', secret_encrypted = NULL, token_expires_at = NULL, oauth_state_hash = NULL,
                    oauth_verifier_encrypted = NULL, attention_since = NULL, disconnected_at = :now, updated_at = :now2
              WHERE tenant_id = :tid AND id = :id",
            [':now' => $now, ':now2' => $now, ':tid' => $tenantId, ':id' => $id]
        );
        $this->run('UPDATE connection_sync_jobs SET next_run_at = NULL WHERE tenant_id = :tid AND connection_id = :id', [':tid' => $tenantId, ':id' => $id]);
        SendingRecords::forgetFound($this->db, $tenantId, $id);
    }

    /** With its links, jobs and log. */
    public function delete(int $tenantId, int $id): void
    {
        foreach (['external_links', 'connection_sync_jobs', 'connection_sync_log', 'connection_sync_sending'] as $table) {
            $this->run("DELETE FROM {$table} WHERE tenant_id = :tid AND connection_id = :id", [':tid' => $tenantId, ':id' => $id]);
        }
        $this->run('DELETE FROM connections WHERE tenant_id = :tid AND id = :id', [':tid' => $tenantId, ':id' => $id]);
    }

    public function count(int $tenantId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM connections WHERE tenant_id = :tid AND status <> 'disconnected'");
        $stmt->execute([':tid' => $tenantId]);

        return (int) $stmt->fetchColumn();
    }

    // ---- Sync jobs ----

    /**
     * Make sure a row exists for each of the connector's jobs, and schedule
     * them from `$runAt` (null: leave unscheduled).
     *
     * @param list<string> $jobs
     */
    public function ensureJobs(int $tenantId, int $connectionId, array $jobs, ?string $runAt, string $now): void
    {
        foreach ($jobs as $job) {
            if ($this->job($tenantId, $connectionId, $job) === null) {
                $this->run(
                    'INSERT INTO connection_sync_jobs (tenant_id, connection_id, job, next_run_at, created_at, updated_at) VALUES (:tid, :cid, :job, :run, :now, :now2)',
                    [':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job, ':run' => $runAt, ':now' => $now, ':now2' => $now]
                );
            } elseif ($runAt !== null) {
                $this->run(
                    'UPDATE connection_sync_jobs SET next_run_at = :run, updated_at = :now WHERE tenant_id = :tid AND connection_id = :cid AND job = :job',
                    [':run' => $runAt, ':now' => $now, ':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job]
                );
            }
        }
    }

    /** @return SyncJobRow|null */
    public function job(int $tenantId, int $connectionId, string $job): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM connection_sync_jobs WHERE tenant_id = :tid AND connection_id = :cid AND job = :job');
        $stmt->execute([':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::jobRow($row) : null;
    }

    /** @return list<SyncJobRow> */
    public function jobs(int $tenantId, int $connectionId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM connection_sync_jobs WHERE tenant_id = :tid AND connection_id = :cid ORDER BY id');
        $stmt->execute([':tid' => $tenantId, ':cid' => $connectionId]);

        return array_map(self::jobRow(...), array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * The sync jobs due now in every workspace whose connection is running.
     *
     * @return list<array{tenant_id: int, connection_id: int, job: string}>
     */
    public function due(string $now, int $limit = 200): array
    {
        // The scheduler finds what is due in any workspace, as the job queue does; each row names the workspace its job runs in.
        $stmt = $this->db->prepare(
            "SELECT j.tenant_id, j.connection_id, j.job FROM connection_sync_jobs j
               JOIN connections c ON c.id = j.connection_id AND c.tenant_id = j.tenant_id
              WHERE c.status IN ('active', 'failing', 'preview')
                AND j.next_run_at IS NOT NULL AND j.next_run_at <= :now
                AND (j.waiting_until IS NULL OR j.waiting_until <= :now2)
                AND " . \Whity\Core\Tenant\WorkspaceLifecycle::open('j.tenant_id') . "
              ORDER BY j.next_run_at, j.id LIMIT " . max(1, $limit)
        );
        $stmt->execute([':now' => $now, ':now2' => $now]);

        return array_map(
            static fn (array $r): array => ['tenant_id' => (int) $r['tenant_id'], 'connection_id' => (int) $r['connection_id'], 'job' => (string) $r['job']],
            array_values($stmt->fetchAll(PDO::FETCH_ASSOC))
        );
    }

    public function saveCursor(int $tenantId, int $connectionId, string $job, ?string $cursor, string $now): void
    {
        $this->run(
            'UPDATE connection_sync_jobs SET sync_cursor = :cursor, updated_at = :now WHERE tenant_id = :tid AND connection_id = :cid AND job = :job',
            [':cursor' => $cursor, ':now' => $now, ':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job]
        );
    }

    /** Start again from the beginning: after a preview is accepted, or a person asks. */
    public function resetCursors(int $tenantId, int $connectionId, string $now): void
    {
        $this->run(
            'UPDATE connection_sync_jobs SET sync_cursor = NULL, last_success_at = NULL, failures = 0, waiting_until = NULL, last_error = NULL, next_run_at = :now, updated_at = :now2
              WHERE tenant_id = :tid AND connection_id = :cid',
            [':now' => $now, ':now2' => $now, ':tid' => $tenantId, ':cid' => $connectionId]
        );
    }

    /** Run each of the connection's jobs as soon as a worker can. */
    public function runSoon(int $tenantId, int $connectionId, string $now): void
    {
        $this->run(
            'UPDATE connection_sync_jobs SET next_run_at = :now, waiting_until = NULL, updated_at = :now2 WHERE tenant_id = :tid AND connection_id = :cid',
            [':now' => $now, ':now2' => $now, ':tid' => $tenantId, ':cid' => $connectionId]
        );
    }

    /** The run went through: the next is `$next`. */
    public function jobSucceeded(int $tenantId, int $connectionId, string $job, string $next, string $now): void
    {
        $this->run(
            'UPDATE connection_sync_jobs SET failures = 0, waiting_until = NULL, last_error = NULL, last_run_at = :now, last_success_at = :now2,
                    next_run_at = :next, updated_at = :now3
              WHERE tenant_id = :tid AND connection_id = :cid AND job = :job',
            [':now' => $now, ':now2' => $now, ':next' => $next, ':now3' => $now, ':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job]
        );
    }

    /** It failed again; it waits until `$until`. Returns the failures in a row. */
    public function jobFailed(int $tenantId, int $connectionId, string $job, string $error, string $until, string $now): int
    {
        $this->run(
            'UPDATE connection_sync_jobs SET failures = failures + 1, waiting_until = :until, next_run_at = :next, last_error = :error,
                    last_run_at = :now, updated_at = :now2
              WHERE tenant_id = :tid AND connection_id = :cid AND job = :job',
            [':until' => $until, ':next' => $until, ':error' => mb_substr($error, 0, 500), ':now' => $now, ':now2' => $now, ':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job]
        );

        return (int) ($this->job($tenantId, $connectionId, $job)['failures'] ?? 0);
    }

    /** Waiting for room under a rate limit; not a failure. */
    public function jobWaits(int $tenantId, int $connectionId, string $job, string $until, string $now): void
    {
        $this->run(
            'UPDATE connection_sync_jobs SET waiting_until = :until, next_run_at = :next, updated_at = :now WHERE tenant_id = :tid AND connection_id = :cid AND job = :job',
            [':until' => $until, ':next' => $until, ':now' => $now, ':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job]
        );
    }

    // ---- The log ----

    /**
     * @param array<string, int>|null $counts
     */
    public function log(
        int $tenantId,
        int $connectionId,
        ?string $job,
        string $kind,
        string $level,
        ?string $message,
        string $now,
        ?array $counts = null,
        ?string $recordType = null,
        ?int $whityId = null,
        ?string $externalId = null,
    ): void {
        $this->run(
            'INSERT INTO connection_sync_log (tenant_id, connection_id, job, kind, level, message, counts, record_type, whity_id, external_id, created_at)
             VALUES (:tid, :cid, :job, :kind, :level, :message, :counts, :rtype, :wid, :xid, :now)',
            [
                ':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job, ':kind' => $kind, ':level' => $level,
                ':message' => $message === null ? null : mb_substr($message, 0, 500),
                ':counts' => $counts === null ? null : json_encode($counts, JSON_THROW_ON_ERROR),
                ':rtype' => $recordType, ':wid' => $whityId, ':xid' => $externalId === null ? null : mb_substr($externalId, 0, 255), ':now' => $now,
            ]
        );
    }

    /** @return list<LogRow> newest first */
    public function logPage(int $tenantId, int $connectionId, int $limit, ?int $before = null): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM connection_sync_log WHERE tenant_id = :tid AND connection_id = :cid' . ($before === null ? '' : ' AND id < :before')
            . ' ORDER BY id DESC LIMIT ' . max(1, min(101, $limit))
        );
        $stmt->execute([':tid' => $tenantId, ':cid' => $connectionId] + ($before === null ? [] : [':before' => $before]));

        return array_map(self::logRow(...), array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function prune(string $now): int
    {
        // @tenant-guard-ignore: the log is kept 30 days everywhere; this deletes by age alone
        $stmt = $this->db->prepare('DELETE FROM connection_sync_log WHERE created_at < :before');
        $stmt->execute([':before' => self::later($now, -self::KEEP_DAYS * 86400)]);

        return $stmt->rowCount();
    }

    public static function later(string $at, int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', (int) strtotime($at . ' UTC') + $seconds);
    }

    public static function hash(string $state, int $profileId): string
    {
        return hash('sha256', $profileId . ':' . $state);
    }

    /** @param array<string, mixed> $params */
    private function run(string $sql, array $params): void
    {
        $this->db->prepare($sql)->execute($params);
    }

    /**
     * @param array<string, mixed> $r
     * @return Connection
     */
    private static function connection(array $r): array
    {
        $settings = json_decode((string) ($r['settings'] ?? '{}'), true);
        $preview = is_string($r['preview'] ?? null) ? json_decode($r['preview'], true) : null;

        return [
            'id' => (int) $r['id'],
            'tenant_id' => (int) $r['tenant_id'],
            'profile_id' => $r['profile_id'] === null ? null : (int) $r['profile_id'],
            'provider' => (string) $r['provider'],
            'plugin' => self::text($r['plugin']),
            'name' => (string) $r['name'],
            'status' => (string) $r['status'],
            'auth_kind' => (string) $r['auth_kind'],
            'token_expires_at' => self::text($r['token_expires_at']),
            'scopes' => array_values(array_filter(explode(' ', (string) ($r['scopes'] ?? '')), static fn (string $s): bool => $s !== '')),
            'account_id' => self::text($r['account_id']),
            'account_label' => self::text($r['account_label']),
            'settings' => is_array($settings) ? $settings : [],
            'preview' => is_array($preview) ? $preview : null,
            'last_error' => self::text($r['last_error']),
            'attention_since' => self::text($r['attention_since']),
            'last_sync_at' => self::text($r['last_sync_at']),
            'disconnected_at' => self::text($r['disconnected_at']),
            'created_at' => (string) $r['created_at'],
            'has_secret' => is_string($r['secret_encrypted'] ?? null) && $r['secret_encrypted'] !== '',
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return SyncJobRow
     */
    private static function jobRow(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'connection_id' => (int) $r['connection_id'],
            'job' => (string) $r['job'],
            'cursor' => is_string($r['sync_cursor'] ?? null) ? $r['sync_cursor'] : null,
            'next_run_at' => self::text($r['next_run_at']),
            'waiting_until' => self::text($r['waiting_until']),
            'failures' => (int) $r['failures'],
            'last_run_at' => self::text($r['last_run_at']),
            'last_success_at' => self::text($r['last_success_at']),
            'last_error' => self::text($r['last_error']),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return LogRow
     */
    private static function logRow(array $r): array
    {
        $counts = is_string($r['counts'] ?? null) ? json_decode($r['counts'], true) : null;

        return [
            'id' => (int) $r['id'],
            'job' => self::text($r['job']),
            'kind' => (string) $r['kind'],
            'level' => (string) $r['level'],
            'message' => self::text($r['message']),
            'counts' => is_array($counts) ? array_map('intval', $counts) : null,
            'record_type' => self::text($r['record_type']),
            'whity_id' => $r['whity_id'] === null ? null : (int) $r['whity_id'],
            'external_id' => self::text($r['external_id']),
            'created_at' => (string) $r['created_at'],
        ];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
