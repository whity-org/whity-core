<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Document\DocumentSourceVersionRepository;
use Whity\Core\Messaging\MessageRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Workspace\Templates\TemplateRuns;

/**
 * Concurrency and edge-case regressions for inbound webhook dedup, chat
 * decideHeld + changed_at, lapsed booking hold cap, document publishing lock,
 * template run upsert, and multi-tenant persons profile uniqueness (#2537,
 * #2538, #2540, #2541, #2542, #2543, #2583, #2585).
 */
final class CalendarChatDocsConcurrencyRealEngineTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'T1', 't1'), (2, 'T2', 't2')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Alice', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
    }

    public function testMessageRepositoryDetectsExternalIdAcrossTenant(): void
    {
        $this->pdo->exec(
            "INSERT INTO conversations (id, tenant_id, channel, contact_address, status, created_at, updated_at)
             VALUES (1, 1, 'email', 'a@example.test', 'open', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO messages (tenant_id, conversation_id, kind, status, body_text, external_id, created_at)
             VALUES (1, 1, 'inbound', 'received', 'Hello', 'ext-msg-1', CURRENT_TIMESTAMP)"
        );

        $repo = new MessageRepository($this->pdo);
        // Tenant-wide dedup catches retries before a second conversation is created (#2537).
        self::assertTrue($repo->hasExternalIdInTenant(1, 'ext-msg-1'));
        self::assertFalse($repo->hasExternalIdInTenant(2, 'ext-msg-1'));
        self::assertFalse($repo->hasExternalIdInTenant(1, 'ext-msg-2'));
    }

    public function testChatDecideHeldIsAtomicAndUpdatesChangedAt(): void
    {
        $this->pdo->exec(
            "INSERT INTO conversations (id, tenant_id, kind, channel, contact_address, status, created_at, updated_at)
             VALUES (1, 1, 'team', 'chat', 'team-1', 'open', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $meta = json_encode(['held' => ['by' => ['id' => 11, 'name' => 'Alice']]], JSON_THROW_ON_ERROR);
        $this->pdo->prepare(
            "INSERT INTO messages (id, tenant_id, conversation_id, kind, status, body_text, chat_meta, created_at)
             VALUES (1, 1, 1, 'note', 'noted', 'Draft reply', :meta, CURRENT_TIMESTAMP)"
        )->execute([':meta' => $meta]);

        $repo = new ChatRepository($this->pdo);

        // First decideHeldMessage succeeds and removes held.
        $first = $repo->decideHeldMessage(1, 1, static function (array $m): array {
            unset($m['held']);
            $m['decided'] = ['approved' => true];

            return [$m, 'noted'];
        });
        self::assertNotNull($first);
        self::assertArrayNotHasKey('held', $first);

        // Second concurrent decideHeldMessage returns null (#2538).
        $second = $repo->decideHeldMessage(1, 1, static fn (array $m): array => [$m, 'cancelled']);
        self::assertNull($second);

        // changed_at must be stamped (#2538).
        $stmt = $this->pdo->query('SELECT changed_at FROM messages WHERE id = 1');
        self::assertNotFalse($stmt);
        self::assertNotNull($stmt->fetchColumn());
    }

    public function testBookingOpenForEmailExcludesLapsedPendingPaymentHolds(): void
    {
        $serviceId = (new ServiceRepository($this->pdo))->insert(1, [
            'name' => ['en' => 'Cut'],
            'description' => [],
            'duration_minutes' => 30,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
            'price_minor' => 1000,
            'currency' => 'USD',
            'bookable_online' => true,
            'active' => true,
            'sort_order' => 0,
        ]);

        // One lapsed pending_payment hold (expired 10 minutes ago) and one active hold.
        $this->pdo->prepare(
            "INSERT INTO calendar_bookings
             (tenant_id, service_id, profile_id, customer_name, customer_email, starts_at, ends_at, blocks_from, blocks_until, status, hold_expires_at, source, created_at, updated_at)
             VALUES
             (1, :sid, 11, 'Guest', 'guest@example.test', '2026-11-20 10:00:00', '2026-11-20 10:30:00', '2026-11-20 10:00:00', '2026-11-20 10:30:00', 'pending_payment', '2026-11-15 03:50:00', 'public', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (1, :sid2, 11, 'Guest', 'guest@example.test', '2026-11-20 11:00:00', '2026-11-20 11:30:00', '2026-11-20 11:00:00', '2026-11-20 11:30:00', 'pending_payment', '2026-11-15 04:30:00', 'public', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        )->execute([':sid' => $serviceId, ':sid2' => $serviceId]);

        $repo = new BookingRepository($this->pdo);
        $now = new DateTimeImmutable('2026-11-15 04:00:00 UTC');

        // Only the unexpired hold counts toward openForEmail() (#2543).
        self::assertSame(1, $repo->openForEmail(1, 'guest@example.test', $now));
    }

    public function testTemplateRunsStartIsIdempotentUpsert(): void
    {
        $runs = new TemplateRuns($this->pdo);
        $id1 = $runs->start(1, 'clinic-starter', null, 1, 11);
        $id2 = $runs->start(1, 'clinic-starter', null, 2, 11);

        // Same run id updated cleanly without unique-constraint 500 (#2585).
        self::assertSame($id1, $id2);
        $found = $runs->find(1, 'clinic-starter');
        self::assertNotNull($found);
        self::assertSame(2, $found['version']);
    }

    public function testDocumentSourceVersionPublishSucceedsWithRowLock(): void
    {
        $this->pdo->exec(
            "INSERT INTO document_sources (id, tenant_id, kind, title, lang, scope, draft_version, blocks, own_fields)
             VALUES (1, 1, 'document', 'Policy', 'en', 'tenant', 1, '[]', '[]')"
        );

        $repo = new DocumentSourceVersionRepository($this->pdo);
        $v1 = $repo->publish(1, 1, 1, 11);
        $v2 = $repo->publish(1, 1, 1, 11);

        self::assertSame(1, $v1);
        self::assertSame(2, $v2);
    }

    public function testPersonsAllowsSameProfileIdInMultipleTenantsOnPostgres(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Multi-tenant persons unique index rebuild is verified on PostgreSQL.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO persons (tenant_id, display_name, profile_id, deceased, created_at) VALUES (?, ?, ?, false, NOW())'
        );
        $stmt->execute([1, 'Alice T1', 11]);
        $stmt->execute([2, 'Alice T2', 11]);

        $q = $this->pdo->query('SELECT COUNT(*) FROM persons WHERE profile_id = 11');
        self::assertNotFalse($q);
        // Same profile_id can now exist in both Tenant 1 and Tenant 2 (#2583).
        self::assertSame(2, (int) $q->fetchColumn());
    }
}
