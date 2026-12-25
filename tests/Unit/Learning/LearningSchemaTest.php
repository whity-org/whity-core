<?php

declare(strict_types=1);

namespace Tests\Unit\Learning;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;

/**
 * Design 57, section 3: the learning tables hold what they should and refuse
 * what they must (one answer per phone id, one note per learner and question,
 * a question's types and states), with every key carrying the workspace.
 */
final class LearningSchemaTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Northwind', 'northwind')");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (11, 1, 'Ahmad Khalil'), (21, 2, 'Emad Nasser')");
        $this->pdo->exec(<<<'SQL'
            INSERT INTO learn_courses (id, tenant_id, handle, title) VALUES
                (1, 1, 'bp-basics', '{"en":"Blood pressure basics"}'),
                (2, 2, 'bp-basics', '{"en":"Blood pressure basics"}')
            SQL);
        $this->pdo->exec(<<<'SQL'
            INSERT INTO learn_items (id, tenant_id, course_id, uid, type_key, status) VALUES (1, 1, 1, 'q1', 'mcq_single', 'published')
            SQL);
        $this->pdo->exec(<<<'SQL'
            INSERT INTO learn_item_versions (id, tenant_id, item_id, version_no, stem, answer_key)
                VALUES (1, 1, 1, 1, '{"en":"Normal resting heart rate?"}', '{"correct":["b"]}')
            SQL);
        SchemaFromMigrations::syncSequences($this->pdo);
    }

    public function testTwoWorkspacesMayUseTheSameCourseHandle(): void
    {
        self::assertSame('2', (string) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_courses'));
        $this->expectException(\PDOException::class);
        $this->pdo->exec("INSERT INTO learn_courses (tenant_id, handle, title) VALUES (1, 'bp-basics', '{}')");
    }

    public function testAnAnswerIsStoredOncePerPhoneId(): void
    {
        $answer = "INSERT INTO learn_responses (tenant_id, client_uuid, contact_id, course_id, item_id, item_version_id, answer, correct, answered_at)
                   VALUES (1, '8a1f0c52-4e7b-4c55-9e7e-1d2c3b4a5f60', 11, 1, 1, 1, '{\"choices\":[\"b\"]}', TRUE, CURRENT_TIMESTAMP)";
        $this->pdo->exec($answer);
        $this->expectException(\PDOException::class);
        $this->pdo->exec($answer);
    }

    public function testOneNotePerLearnerAndQuestion(): void
    {
        $this->pdo->exec("INSERT INTO learn_notes (tenant_id, contact_id, item_id, body) VALUES (1, 11, 1, 'remember the range')");
        $this->expectException(\PDOException::class);
        $this->pdo->exec("INSERT INTO learn_notes (tenant_id, contact_id, item_id, body) VALUES (1, 11, 1, 'again')");
    }

    public function testAQuestionTypeLearningCannotMarkIsRefused(): void
    {
        $this->expectException(\PDOException::class);
        $this->pdo->exec("INSERT INTO learn_items (tenant_id, course_id, uid, type_key) VALUES (1, 1, 'q2', 'essay')");
    }

    public function testDeletingAContactDeletesTheirLearningData(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec("INSERT INTO learn_enrolments (tenant_id, course_id, contact_id) VALUES (1, 1, 11)");
        $this->pdo->exec("INSERT INTO learn_item_state (tenant_id, contact_id, item_id, seen) VALUES (1, 11, 1, 1)");
        $this->pdo->exec("INSERT INTO learn_notes (tenant_id, contact_id, item_id, body) VALUES (1, 11, 1, 'mine')");
        $this->pdo->exec('DELETE FROM contacts WHERE tenant_id = 1 AND id = 11');
        foreach (['learn_enrolments', 'learn_item_state', 'learn_notes'] as $table) {
            self::assertSame('0', (string) self::one($this->pdo, "SELECT COUNT(*) FROM {$table}"), $table);
        }
    }

    /** One value from the test database. */
    private static function one(\PDO $pdo, string $sql): mixed
    {
        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
