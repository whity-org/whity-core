<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

use Closure;
use PDO;

/**
 * The printers of the workspace's computers (WHIT-2155, whity-desktop ADR
 * 0011, section 4). The computer says which it has; every one is off until an
 * admin gives it a name and the roles that may use it, and turns it on.
 *
 * @phpstan-type Printer array{id: int, tenant_id: int, computer_id: int, system_key: string, system_name: string, language: string|null, name: string|null, kind: string, settings: array<string, mixed>, allowed_at: string|null, missing_since: string|null, role_ids: list<int>, plugins: list<string>}
 */
final class Printers
{
    public const DOCUMENT = 'document';
    public const RECEIPT = 'receipt';
    public const LABEL = 'label';
    public const KINDS = [self::DOCUMENT, self::RECEIPT, self::LABEL];

    public const MAX_PER_COMPUTER = 100;
    public const MAX_NAME = 80;
    /** The most copies in one go when an admin didn't choose. */
    public const COPIES = [self::DOCUMENT => 5, self::RECEIPT => 10, self::LABEL => 100];
    /** An admin can allow up to this many receipts or labels. */
    public const MOST_COPIES = 1000;

    private const COLUMNS = 'p.id, p.tenant_id, p.computer_id, p.system_key, p.system_name, p.language, p.name, p.kind, p.settings, p.allowed_at, p.missing_since';

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @param (Closure(): int)|null $clock unix seconds; time() when null */
    public function __construct(private readonly PDO $db, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * What the computer sees now. A new printer starts off; one that is gone is
     * marked missing and keeps its name for when it comes back, if an admin gave it one.
     *
     * @param list<array{key: string, name: string, language: string|null, kind: string}> $seen
     */
    public function report(int $tenantId, int $computerId, array $seen): void
    {
        $now = gmdate('Y-m-d H:i:s', ($this->clock)());
        $known = [];
        foreach ($this->ofComputer($tenantId, $computerId) as $printer) {
            $known[$printer['system_key']] = $printer;
        }
        $insert = $this->db->prepare(
            'INSERT INTO print_printers (tenant_id, computer_id, system_key, system_name, language, kind, created_at)
             VALUES (:t, :c, :key, :name, :language, :kind, :now) ON CONFLICT (computer_id, system_key) DO NOTHING'
        );
        $update = $this->db->prepare(
            'UPDATE print_printers SET system_name = :name, language = :language, missing_since = NULL WHERE id = :id AND tenant_id = :t'
        );
        foreach ($seen as $printer) {
            $old = $known[$printer['key']] ?? null;
            unset($known[$printer['key']]);
            if ($old === null) {
                $insert->execute([
                    ':t' => $tenantId, ':c' => $computerId, ':key' => $printer['key'], ':name' => $printer['name'],
                    ':language' => $printer['language'], ':kind' => $printer['kind'], ':now' => $now,
                ]);
            } elseif ($old['system_name'] !== $printer['name'] || $old['language'] !== $printer['language'] || $old['missing_since'] !== null) {
                $update->execute([':name' => $printer['name'], ':language' => $printer['language'], ':id' => $old['id'], ':t' => $tenantId]);
            }
        }
        $missing = $this->db->prepare('UPDATE print_printers SET missing_since = :now WHERE id = :id AND tenant_id = :t AND missing_since IS NULL');
        // One nobody ever set up has nothing to keep; without this a computer could add rows for ever.
        $forget = $this->db->prepare('DELETE FROM print_printers WHERE id = :id AND tenant_id = :t AND name IS NULL');
        foreach ($known as $gone) {
            $forget->execute([':id' => $gone['id'], ':t' => $tenantId]);
            $missing->execute([':now' => $now, ':id' => $gone['id'], ':t' => $tenantId]);
        }
    }

    /**
     * An admin's choices for one printer, all of them.
     *
     * @param list<int> $roleIds
     * @param array<string, mixed> $settings
     * @param list<string> $plugins the slugs of the plugins that may use it
     */
    public function save(int $tenantId, int $id, int $profileId, ?string $name, string $kind, bool $allowed, array $roleIds, array $settings, array $plugins): void
    {
        $this->db->beginTransaction();
        try {
            // Turning it on again keeps nothing of when it was on before.
            $this->db->prepare(
                'UPDATE print_printers SET name = :name, kind = :kind, settings = :settings, allowed_at = :at, allowed_by = :by
                  WHERE id = :id AND tenant_id = :t'
            )->execute([
                ':name' => $name, ':kind' => $kind, ':settings' => json_encode((object) $settings, JSON_THROW_ON_ERROR),
                ':at' => $allowed ? gmdate('Y-m-d H:i:s', ($this->clock)()) : null, ':by' => $allowed ? $profileId : null,
                ':id' => $id, ':t' => $tenantId,
            ]);
            $this->db->prepare('DELETE FROM print_printer_roles WHERE printer_id = :id AND tenant_id = :t')->execute([':id' => $id, ':t' => $tenantId]);
            $insert = $this->db->prepare('INSERT INTO print_printer_roles (printer_id, role_id, tenant_id) VALUES (:id, :role, :t)');
            foreach (array_unique($roleIds) as $roleId) {
                $insert->execute([':id' => $id, ':role' => $roleId, ':t' => $tenantId]);
            }
            $this->db->prepare('DELETE FROM print_printer_plugins WHERE printer_id = :id AND tenant_id = :t')->execute([':id' => $id, ':t' => $tenantId]);
            $insert = $this->db->prepare('INSERT INTO print_printer_plugins (printer_id, plugin, tenant_id) VALUES (:id, :plugin, :t)');
            foreach (array_unique($plugins) as $plugin) {
                $insert->execute([':id' => $id, ':plugin' => $plugin, ':t' => $tenantId]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return Printer|null a printer of a computer that is still connected and approved */
    public function find(int $tenantId, int $id): ?array
    {
        return $this->select($tenantId, 'p.id = :value', $id)[0] ?? null;
    }

    /** @return list<Printer> */
    public function ofComputer(int $tenantId, int $computerId): array
    {
        return $this->select($tenantId, 'p.computer_id = :value', $computerId);
    }

    /** @return list<Printer> every printer of the workspace */
    public function all(int $tenantId): array
    {
        return $this->select($tenantId, 'p.tenant_id = :value', $tenantId);
    }

    /** @param Printer $printer */
    public static function maxCopies(array $printer): int
    {
        $chosen = $printer['settings']['max_copies'] ?? null;

        return $printer['kind'] !== self::DOCUMENT && is_int($chosen) && $chosen >= 1 && $chosen <= self::MOST_COPIES
            ? $chosen
            : self::COPIES[$printer['kind']];
    }

    /** @return list<Printer> */
    private function select(int $tenantId, string $where, int $value): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . " FROM print_printers p
               JOIN print_computers c ON c.id = p.computer_id AND c.tenant_id = p.tenant_id AND c.removed_at IS NULL AND c.approved_at IS NOT NULL
              WHERE p.tenant_id = :t AND {$where} ORDER BY p.id"
        );
        $stmt->execute([':t' => $tenantId, ':value' => $value]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $roles = $this->pairs('SELECT printer_id, role_id FROM print_printer_roles WHERE tenant_id = :t ORDER BY role_id', $tenantId);
        $plugins = $this->pairs('SELECT printer_id, plugin FROM print_printer_plugins WHERE tenant_id = :t ORDER BY plugin', $tenantId);
        $printers = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $settings = json_decode((string) $row['settings'], true);
            $printers[] = [
                'id' => $id,
                'tenant_id' => (int) $row['tenant_id'],
                'computer_id' => (int) $row['computer_id'],
                'system_key' => (string) $row['system_key'],
                'system_name' => (string) $row['system_name'],
                'language' => $row['language'] === null ? null : (string) $row['language'],
                'name' => $row['name'] === null ? null : (string) $row['name'],
                'kind' => (string) $row['kind'],
                'settings' => is_array($settings) ? $settings : [],
                'allowed_at' => $row['allowed_at'] === null ? null : substr((string) $row['allowed_at'], 0, 19),
                'missing_since' => $row['missing_since'] === null ? null : substr((string) $row['missing_since'], 0, 19),
                'role_ids' => array_map(intval(...), $roles[$id] ?? []),
                'plugins' => $plugins[$id] ?? [],
            ];
        }

        return $printers;
    }

    /** @return array<int, list<string>> printer id => values */
    private function pairs(string $sql, int $tenantId): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':t' => $tenantId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$printer, $value]) {
            $out[(int) $printer][] = (string) $value;
        }

        return $out;
    }
}
