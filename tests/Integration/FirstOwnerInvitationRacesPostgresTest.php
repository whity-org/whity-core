<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Core\Tenant\WorkspaceOwnership;

/**
 * Two people at once, one owner (WHIT-2100). The first is stopped just before
 * its commit; the second has to wait for it, and then finds the place taken.
 * SQLite lets one writer in at a time, so there is nothing to prove there.
 */
final class FirstOwnerInvitationRacesPostgresTest extends TestCase
{
    private PDO $a;
    private PDO $b;

    protected function setUp(): void
    {
        $dsn = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? (getenv('PHPUNIT_PG_DSN') ?: ''));
        if ($dsn === '') {
            self::markTestSkipped('Needs PostgreSQL: two connections that write at the same time.');
        }
        $this->a = SchemaFromMigrations::make(true);
        $place = $this->a->query('SELECT current_database() AS db, current_schema() AS schema');
        self::assertNotFalse($place);
        $at = $place->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($at);
        $this->b = new PDO(
            (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $at['db'], $dsn),
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? (getenv('PHPUNIT_PG_USER') ?: 'whity')),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? (getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev')),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->b->exec('SET search_path TO "' . $at['schema'] . '", public');
        $this->b->exec("SET lock_timeout = '300ms'");
        $this->a->exec("INSERT INTO tenants (id, name, slug) VALUES (40, 'Example Bakery', 'example-bakery')");
    }

    protected function tearDown(): void
    {
        if (isset($this->a) && $this->a->inTransaction()) {
            $this->a->rollBack();
        }
        RoleChecker::clearCache();
    }

    public function testTheSameLinkOpenedTwiceAtOnce(): void
    {
        $token = $this->on($this->a)->inviteFirstOwner(40, 'sara@example.com')['token'];

        $this->a->beginTransaction();
        self::assertSame(InvitationService::ACCEPT_JOINED, $this->on($this->a)->accept($token, 'first hash')['result']);
        self::assertSame('55P03', $this->stopped(fn () => $this->on($this->b)->accept($token, 'second hash')), 'the second waits');
        $this->a->commit();

        self::assertSame(InvitationService::ACCEPT_INVALID, $this->on($this->b)->accept($token, 'second hash')['result']);
        self::assertSame(1, (new WorkspaceOwners($this->b))->count(40));
    }

    public function testANewInvitationWhileTheOldOneIsBeingAccepted(): void
    {
        $token = $this->on($this->a)->inviteFirstOwner(40, 'sara@example.com')['token'];

        $this->a->beginTransaction();
        $this->on($this->a)->accept($token, 'hash');
        self::assertSame('55P03', $this->stopped(fn () => $this->on($this->b)->inviteFirstOwner(40, 'omar@example.com')));
        $this->a->commit();

        self::assertSame(InvitationService::INVITE_HAS_OWNER, $this->on($this->b)->inviteFirstOwner(40, 'omar@example.com')['result']);
        self::assertSame(['sara@example.com'], array_column((new WorkspaceOwners($this->b))->list(40), 'email'));
    }

    /** The index allows one open invitation; the workspace's lock holds even without it. */
    public function testTwoDifferentLinksAtOnce(): void
    {
        $this->a->exec('DROP INDEX uq_invitations_first_owner');
        $sara = $this->on($this->a)->inviteFirstOwner(40, 'sara@example.com')['token'];
        $this->a->exec("UPDATE invitations SET status = 'revoked'");
        $omar = $this->on($this->a)->inviteFirstOwner(40, 'omar@example.com')['token'];
        $this->a->exec("UPDATE invitations SET status = 'pending'");

        $this->a->beginTransaction();
        self::assertSame(InvitationService::ACCEPT_JOINED, $this->on($this->a)->accept($sara, 'hash')['result']);
        self::assertSame('55P03', $this->stopped(fn () => $this->on($this->b)->accept($omar, 'hash')));
        $this->a->commit();

        self::assertSame(InvitationService::ACCEPT_INVALID, $this->on($this->b)->accept($omar, 'hash')['result']);
        self::assertSame(['sara@example.com'], array_column((new WorkspaceOwners($this->b))->list(40), 'email'));
    }

    private function on(PDO $db): InvitationService
    {
        $service = new InvitationService($db, new ProfileProvisioner($db));
        $service->useOwnership(new WorkspaceOwnership($db));

        return $service;
    }

    private function stopped(\Closure $do): ?string
    {
        try {
            $do();
        } catch (\PDOException $e) {
            return (string) $e->getCode();
        }

        return null;
    }
}
