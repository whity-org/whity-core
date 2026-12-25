<?php

declare(strict_types=1);

namespace Tests\Commands;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Commands\LearningKeepCommand;
use Whity\Core\Learning\LearnerData;

/** The nightly keeping job visits every workspace that holds learning data (design 57, section 5). */
final class LearningKeepCommandRealEngineTest extends TestCase
{
    public function testAWorkspaceWithOnlyUnlinkedAnswersIsStillVisited(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $pdo->exec("INSERT INTO learn_courses (id, tenant_id, handle, title, status) VALUES (1, 1, 'bp-basics', '{\"en\":\"Blood pressure basics\"}', 'published')");
        $pdo->exec("INSERT INTO learn_items (id, tenant_id, course_id, uid, type_key) VALUES (1, 1, 1, 'q1', 'true_false')");
        $pdo->exec("INSERT INTO learn_item_versions (id, tenant_id, item_id, version_no, stem, options, answer_key) VALUES (1, 1, 1, 1, '{\"en\":\"Q\"}', '[]', '{\"correct\":[\"true\"]}')");
        // An answer left behind by a deleted account, and no enrolment at all.
        $pdo->exec("INSERT INTO learn_responses (tenant_id, client_uuid, contact_id, course_id, item_id, item_version_id, answer, correct, seconds, answered_at)
                    VALUES (1, '8a1f0c52-4e7b-4c55-9e7e-000000000001', NULL, 1, 1, 1, '{\"choices\":[\"true\"]}', true, 5, '2020-01-01 00:00:00')");
        SchemaFromMigrations::syncSequences($pdo);

        $job = new LearningKeepCommand($pdo, new LearnerData($pdo), static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-25 03:00:00'));
        ob_start();
        self::assertSame(0, $job->execute([]));
        $said = (string) ob_get_clean();
        self::assertStringContainsString('Deleted 1 answers', $said);
        self::assertSame(0, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_responses'));
    }

    /** One value from the test database. */
    private static function one(\PDO $pdo, string $sql): mixed
    {
        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
