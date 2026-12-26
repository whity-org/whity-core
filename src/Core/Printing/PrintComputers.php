<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

use Closure;
use PDO;

/**
 * The computers that print for a workspace (WHIT-2155, whity-desktop ADR 0011,
 * section 3): an admin makes a one-time code, someone types it on the
 * computer, and the admin compares a short number and approves.
 *
 * A computer signs in with its own credential, of which core keeps a hash. It
 * is not a person and never becomes one: it opens its own jobs and nothing
 * else, and stops working the moment it is removed.
 *
 * @phpstan-type Computer array{id: int, tenant_id: int, name: string, check_number: string, platform: string, version: string, approved_at: string|null, approved_by: int|null, last_seen_at: string|null, removed_at: string|null, created_at: string}
 */
final class PrintComputers
{
    public const CREDENTIAL_PREFIX = 'wrn_';
    public const CODE_LENGTH = 10;
    public const CODE_SECONDS = 600;
    /** How long a computer waits to be approved before it has to start again. */
    public const PENDING_SECONDS = 3600;
    /** A computer is online while it was heard from this lately. */
    public const ONLINE_SECONDS = 60;
    public const MAX_COMPUTERS = 50;
    private const SEEN_WRITE_SECONDS = 15;

    /** 32 letters and digits that are not mixed up when read out: no I, O, 0 or 1. */
    private const CODE_LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const COLUMNS = 'id, tenant_id, name, check_number, platform, version, approved_at, approved_by, last_seen_at, removed_at, created_at';

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @param (Closure(): int)|null $clock unix seconds; time() when null */
    public function __construct(private readonly PDO $db, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    // ── Pairing ──────────────────────────────────────────────────────────

    /**
     * A new code, replacing the person's earlier one. It is shown once.
     *
     * @return array{code: string, expires_at: string}
     */
    public function makeCode(int $tenantId, int $profileId): array
    {
        $this->db->prepare('DELETE FROM print_pair_codes WHERE tenant_id = :t AND (created_by = :p OR expires_at <= :now)')
            ->execute([':t' => $tenantId, ':p' => $profileId, ':now' => $this->at(0)]);
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_LETTERS[random_int(0, 31)];
        }
        $expires = $this->at(self::CODE_SECONDS);
        $this->db->prepare(
            'INSERT INTO print_pair_codes (tenant_id, created_by, code_hash, expires_at, created_at)
             VALUES (:t, :p, :hash, :expires, :now)'
        )->execute([':t' => $tenantId, ':p' => $profileId, ':hash' => hash('sha256', $code), ':expires' => $expires, ':now' => $this->at(0)]);

        return ['code' => substr($code, 0, 5) . '-' . substr($code, 5), 'expires_at' => $expires];
    }

    /**
     * A computer uses a code. It waits for an admin after this.
     *
     * @return array{computer: Computer, credential: string}|null null when the code doesn't work
     */
    public function pair(int $tenantId, string $code, string $name, string $platform, string $version): ?array
    {
        $clean = preg_replace('/[^A-Z0-9]/', '', strtoupper($code)) ?? '';
        if (strlen($clean) !== self::CODE_LENGTH) {
            return null;
        }
        $now = $this->at(0);
        $used = $this->db->prepare(
            'UPDATE print_pair_codes SET used_at = :used
              WHERE tenant_id = :t AND code_hash = :hash AND used_at IS NULL AND expires_at > :now'
        );
        $used->execute([':used' => $now, ':t' => $tenantId, ':hash' => hash('sha256', $clean), ':now' => $now]);
        if ($used->rowCount() !== 1) {
            return null;
        }

        $credential = self::CREDENTIAL_PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $stmt = $this->db->prepare(
            'INSERT INTO print_computers (tenant_id, name, credential_hash, check_number, platform, version, last_seen_at, created_at)
             VALUES (:t, :name, :hash, :check, :platform, :version, :seen, :now) RETURNING id'
        );
        $stmt->execute([
            ':t' => $tenantId, ':name' => $name, ':hash' => hash('sha256', $credential), ':check' => self::checkNumber($credential),
            ':platform' => $platform, ':version' => $version, ':seen' => $now, ':now' => $now,
        ]);
        $computer = $this->find($tenantId, (int) $stmt->fetchColumn());

        return $computer === null ? null : ['computer' => $computer, 'credential' => $credential];
    }

    /** Six digits both sides work out from the credential, so an admin approves the computer in front of them. */
    public static function checkNumber(string $credential): string
    {
        return str_pad((string) (hexdec(substr(hash('sha256', 'whity-runner-check:' . $credential), 0, 12)) % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Whether the workspace has room for one more computer. Those nobody approved in time are forgotten first. */
    public function hasRoom(int $tenantId): bool
    {
        $this->db->prepare('DELETE FROM print_computers WHERE tenant_id = :t AND approved_at IS NULL AND created_at <= :cut')
            ->execute([':t' => $tenantId, ':cut' => $this->at(-self::PENDING_SECONDS)]);

        return count($this->list($tenantId)) < self::MAX_COMPUTERS;
    }

    /** Lets a waiting computer in. False when there is none, it waited too long, or the workspace has no room. */
    public function approve(int $tenantId, int $id, int $profileId): bool
    {
        if (count(array_filter($this->list($tenantId), static fn (array $c): bool => $c['approved_at'] !== null)) >= self::MAX_COMPUTERS) {
            return false;
        }
        $stmt = $this->db->prepare(
            'UPDATE print_computers SET approved_at = :now, approved_by = :p
              WHERE id = :id AND tenant_id = :t AND approved_at IS NULL AND removed_at IS NULL AND created_at > :cut'
        );
        $stmt->execute([':now' => $this->at(0), ':p' => $profileId, ':id' => $id, ':t' => $tenantId, ':cut' => $this->at(-self::PENDING_SECONDS)]);

        return $stmt->rowCount() === 1;
    }

    /** Ends a computer's access at once. Its jobs are ended by {@see PrintJobs::endForComputer()}. */
    public function remove(int $tenantId, int $id): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE print_computers SET removed_at = :now, credential_hash = NULL WHERE id = :id AND tenant_id = :t AND removed_at IS NULL'
        );
        $stmt->execute([':now' => $this->at(0), ':id' => $id, ':t' => $tenantId]);

        return $stmt->rowCount() === 1;
    }

    // ── Reading ──────────────────────────────────────────────────────────

    /** @return list<Computer> the approved and the waiting ones, oldest first */
    public function list(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM print_computers
              WHERE tenant_id = :t AND removed_at IS NULL AND (approved_at IS NOT NULL OR created_at > :cut) ORDER BY id'
        );
        $stmt->execute([':t' => $tenantId, ':cut' => $this->at(-self::PENDING_SECONDS)]);

        return array_values(array_map(self::row(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return Computer|null */
    public function find(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM print_computers WHERE id = :id AND tenant_id = :t AND removed_at IS NULL');
        $stmt->execute([':id' => $id, ':t' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::row($row);
    }

    /**
     * The computer a credential belongs to; null once it is removed, or when it
     * waited too long to be approved.
     *
     * @return Computer|null
     */
    public function byCredential(string $credential): ?array
    {
        if (preg_match('/^' . self::CREDENTIAL_PREFIX . '[A-Za-z0-9_-]{43}$/D', $credential) !== 1) {
            return null;
        }
        // @tenant-guard-ignore: the credential's hash is unique across the installation and is what names the workspace, as an API key's is.
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM print_computers WHERE credential_hash = :hash AND removed_at IS NULL');
        $stmt->execute([':hash' => hash('sha256', $credential)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $computer = self::row($row);

        return $computer['approved_at'] === null && $computer['created_at'] <= $this->at(-self::PENDING_SECONDS) ? null : $computer;
    }

    /** @param Computer $computer */
    public function seen(array $computer, string $version): void
    {
        if ($computer['last_seen_at'] !== null && $computer['last_seen_at'] > $this->at(-self::SEEN_WRITE_SECONDS) && $computer['version'] === $version) {
            return;
        }
        $this->db->prepare('UPDATE print_computers SET last_seen_at = :now, version = :version WHERE id = :id AND tenant_id = :t')
            ->execute([':now' => $this->at(0), ':version' => $version, ':id' => $computer['id'], ':t' => $computer['tenant_id']]);
    }

    /** @param Computer $computer */
    public function isOnline(array $computer): bool
    {
        return $computer['last_seen_at'] !== null && $computer['last_seen_at'] > $this->at(-self::ONLINE_SECONDS);
    }

    /**
     * @param array<string, mixed> $row
     * @return Computer
     */
    private static function row(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'name' => (string) $row['name'],
            'check_number' => (string) $row['check_number'],
            'platform' => (string) $row['platform'],
            'version' => (string) $row['version'],
            'approved_at' => self::time($row['approved_at']),
            'approved_by' => $row['approved_by'] === null ? null : (int) $row['approved_by'],
            'last_seen_at' => self::time($row['last_seen_at']),
            'removed_at' => self::time($row['removed_at']),
            'created_at' => (string) self::time($row['created_at']),
        ];
    }

    private static function time(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? substr($value, 0, 19) : null;
    }

    private function at(int $offset): string
    {
        return gmdate('Y-m-d H:i:s', ($this->clock)() + $offset);
    }
}
