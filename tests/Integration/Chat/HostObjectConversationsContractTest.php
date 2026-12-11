<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use Tests\Sdk\Chat\ObjectConversationsContractTestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Chat\ChatGuests;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\HostObjectConversations;
use Whity\Sdk\Chat\ObjectConversations;

/** The host's conversations on things keep the SDK's promises, on the real schema (WHIT-1594). */
final class HostObjectConversationsContractTest extends ObjectConversationsContractTestCase
{
    protected function conversations(): ObjectConversations
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Couriers', 'couriers')");
        $stmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        $stmt->execute();
        $role = (int) $stmt->fetchColumn();
        foreach ([self::STAFF => ['Amro Saleh', self::WORKSPACE], self::COURIER => ['Emad Nasser', self::OTHER], self::CUSTOMER => ['Ibrahim Mansour', null]] as $id => [$name, $tenant]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            if ($tenant !== null) {
                $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, {$tenant}, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
            }
        }

        return new HostObjectConversations(
            new ChatGuests($pdo, new ChatRepository($pdo)),
            static fn (string $type): bool => $type === 'acme_orders:order',
            'acme_orders',
            static fn (): int => self::WORKSPACE,
        );
    }
}
