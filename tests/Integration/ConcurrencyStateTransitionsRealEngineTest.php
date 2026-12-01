<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\Interval;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Convening\MeetingRepository;
use Whity\Core\Convening\MeetingStatus;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Taskaat\TaskaatConnection;
use Whity\Core\Tenant\TenantContext;

/**
 * Concurrency and state-transition regressions for calendar booking moves,
 * Taskaat OAuth refresh race, messaging delivery lock, and convening meeting
 * status transitions (#2529, #2530, #2532, #2539).
 */
final class ConcurrencyStateTransitionsRealEngineTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'T1', 't1')");
    }

    public function testBookingRepositoryMoveRefusesCancelledOrExpiredBooking(): void
    {
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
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
        $this->pdo->prepare(
            "INSERT INTO calendar_bookings (id, tenant_id, service_id, profile_id, customer_name, starts_at, ends_at, blocks_from, blocks_until, status, source, created_at, updated_at)
             VALUES (1, 1, :sid, 11, 'Guest', '2026-11-18 09:00:00', '2026-11-18 09:30:00', '2026-11-18 09:00:00', '2026-11-18 09:30:00', 'cancelled', 'staff', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        )->execute([':sid' => $serviceId]);

        $repo = new BookingRepository($this->pdo);
        $start = new DateTimeImmutable('2026-11-18 11:00:00 UTC');
        $end = new DateTimeImmutable('2026-11-18 11:30:00 UTC');

        // Moving a cancelled booking must return false and leave starts_at untouched (#2529).
        self::assertFalse($repo->move(1, 1, 11, $start, $end, new Interval($start, $end), null));
        $row = $repo->find(1, 1);
        self::assertNotNull($row);
        self::assertSame('2026-11-18 09:00:00', (string) $row['starts_at']);
    }

    public function testMeetingRepositoryEnforcesAllowedStatusTransitions(): void
    {
        $this->pdo->exec(
            "INSERT INTO convening_bodies (id, tenant_id, body_key, name, is_active)
             VALUES (1, 1, 'bod', 'Board', true)"
        );
        $this->pdo->exec(
            "INSERT INTO meetings (id, tenant_id, body_id, meeting_number, title, status, created_at)
             VALUES (1, 1, 1, 1, 'M1', 'held', CURRENT_TIMESTAMP),
                    (2, 1, 1, 2, 'M2', 'cancelled', CURRENT_TIMESTAMP)"
        );

        $repo = new MeetingRepository($this->pdo, new \Whity\Database\SequenceCounters($this->pdo));

        // Held meeting cannot be cancelled or re-scheduled (#2539).
        self::assertFalse($repo->cancel(1, 1));
        self::assertFalse($repo->schedule(1, 1, '2026-12-01 10:00:00', 'Room A'));
        self::assertFalse($repo->hold(1, 1, '2026-12-01 10:00:00'));

        // Cancelled meeting cannot be resurrected via schedule() or hold() (#2539).
        self::assertFalse($repo->schedule(1, 2, '2026-12-01 10:00:00', 'Room A'));
        self::assertFalse($repo->hold(1, 2, '2026-12-01 10:00:00'));

        $stmt = $this->pdo->query('SELECT status FROM meetings WHERE id = 1');
        self::assertNotFalse($stmt);
        self::assertSame(MeetingStatus::HELD, $stmt->fetchColumn());
    }

    public function testTaskaatRefreshClearsNeedsReconnectFlagSetByRacingLoser(): void
    {
        $settings = new TenantSettingsRepository($this->pdo);
        $secrets = new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1');

        $settings->set(1, 'taskaat.connection', json_encode([
            'origin' => 'https://app.taskaat.dev',
            'token_endpoint' => 'https://app.taskaat.dev/oauth/token',
            'client_id' => 'cid-1',
            'needs_reconnect' => false,
        ], JSON_THROW_ON_ERROR));
        $settings->set(1, 'taskaat.refresh_token', $secrets->encrypt('R1'));

        $conn = new TaskaatConnection(
            $settings,
            $secrets,
            'https://app.taskaat.dev',
            'https://app.example.com/callback',
            'Whity',
            static fn (): ?array => null,
            // Simulate a racing request setting needs_reconnect=true while this refresh is in flight (#2530).
            static function () use ($settings): array {
                $settings->set(1, 'taskaat.connection', json_encode([
                    'origin' => 'https://app.taskaat.dev',
                    'token_endpoint' => 'https://app.taskaat.dev/oauth/token',
                    'client_id' => 'cid-1',
                    'needs_reconnect' => true,
                ], JSON_THROW_ON_ERROR));

                return [
                    'access_token' => 'A2',
                    'refresh_token' => 'R2',
                    'expires_in' => 3600,
                ];
            },
            static fn (): ?array => null,
            static fn (): int => 1_700_000_000,
        );

        $token = $conn->accessToken(1, true);
        self::assertSame('A2', $token);

        $raw = $settings->allForTenant(1)['taskaat.connection'] ?? '';
        $decoded = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
        // needs_reconnect must be cleared back to false (#2530).
        self::assertFalse($decoded['needs_reconnect']);
    }
}
