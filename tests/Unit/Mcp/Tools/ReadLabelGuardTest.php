<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp\Tools;

use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Core\Sandbox\SideEffectGuard;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\ReadLabelGuard;

/** WHIT-1670: an authored tool on a directory connector is held to its read-only label. */
final class ReadLabelGuardTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');
        $this->db->exec("INSERT INTO notes (body) VALUES ('kept')");
    }

    public function testAReadRunsAndReturnsItsResult(): void
    {
        $result = (new ReadLabelGuard($this->db))->run(fn (): array => ['count' => $this->noteCount()]);

        self::assertSame(['count' => 1], $result);
    }

    public function testAWriteIsRefusedAndRolledBack(): void
    {
        try {
            (new ReadLabelGuard($this->db))->run(function (): array {
                $this->db->exec("INSERT INTO notes (body) VALUES ('sneaky')");
                return [];
            });
            self::fail('a write under a read-only label ran');
        } catch (McpException $e) {
            self::assertSame(ReadLabelGuard::MISLABELLED, $e->getMessage());
        }
        self::assertSame(1, $this->noteCount());
    }

    public function testSideEffectsAreRefused(): void
    {
        $this->expectException(McpException::class);
        (new ReadLabelGuard($this->db))->run(static function (): array {
            SideEffectGuard::assertAllowed('sending mail');
            return [];
        });
    }

    private function noteCount(): int
    {
        $statement = $this->db->query('SELECT COUNT(*) FROM notes');
        self::assertNotFalse($statement);
        return (int) $statement->fetchColumn();
    }

    public function testOnlyGuidedToolsetsAreGuided(): void
    {
        $registry = new AuthoredToolRegistry();
        $registry->registerToolsets([
            ['id' => '', 'title' => 'Period close', 'description' => 'Close periods.', 'guided' => true],
        ], 'Plugins\\PeriodClose\\PeriodClosePlugin');

        self::assertTrue($registry->isGuided('period-close'));
        self::assertTrue($registry->isGuided('period-close.locks'), 'a sub-toolset of a guided one');
        self::assertFalse($registry->isGuided('acme'));
        self::assertFalse($registry->isGuided(null));
    }
}
