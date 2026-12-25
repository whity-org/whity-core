<?php

declare(strict_types=1);

namespace Tests\Integration\Learning;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;

/**
 * Two writers at the same moment, as separate PostgreSQL connections: two
 * phones sending one finished test (or a retry after a lost reply), and two
 * plugin calls on one question or one new topic (design 57). Each pair waits
 * at a gate the test holds, so they really collide.
 */
final class LearningRaceRealEngineTest extends TestCase
{
    private const ROUNDS = 8;

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs separate Postgres connections.');
        }
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (61, 1, 'Ahmad Khalil')");
        $this->pdo->exec("INSERT INTO learn_courses (id, tenant_id, handle, title, status) VALUES (1, 1, 'bp-basics', '{\"en\":\"Blood pressure basics\"}', 'published')");
        $this->pdo->exec("INSERT INTO learn_items (id, tenant_id, course_id, uid, type_key, status) VALUES (1, 1, 1, 'q1', 'true_false', 'published')");
        $this->pdo->exec("INSERT INTO learn_item_versions (id, tenant_id, item_id, version_no, stem, options, answer_key, approved_at)
                          VALUES (1, 1, 1, 1, '{\"en\":\"The heart has four chambers.\"}', '[{\"id\":\"true\",\"text\":{\"en\":\"True\"}},{\"id\":\"false\",\"text\":{\"en\":\"False\"}}]', '{\"correct\":[\"true\"]}', CURRENT_TIMESTAMP)");
        $this->pdo->exec('UPDATE learn_items SET current_version_id = 1 WHERE id = 1');
        $this->pdo->exec("INSERT INTO learn_facets (id, tenant_id, course_id, key, name) VALUES (1, 1, 1, 'chapter', '{\"en\":\"Chapter\"}')");
        $this->pdo->exec("INSERT INTO learn_facet_values (id, tenant_id, facet_id, key, name) VALUES (1, 1, 1, 'heart', '{\"en\":\"The heart\"}'), (2, 1, 1, 'vessels', '{\"en\":\"Blood vessels\"}')");
        $this->pdo->exec("INSERT INTO learn_skills (id, tenant_id, course_id, key, title) VALUES (1, 1, 1, 'read-bp', '{\"en\":\"Reading blood pressure\"}')");
        SchemaFromMigrations::syncSequences($this->pdo);
        (new \Whity\Core\Settings\TenantSettingsRepository($this->pdo))->set(1, \Whity\Core\Settings\SettingsRegistry::LEARNING_ENABLED, 'true');
    }

    public function testAFinishedTestSentTwiceAtOnceGivesOneResult(): void
    {
        for ($i = 1; $i <= self::ROUNDS; $i++) {
            $test = sprintf('5b2f0c52-4e7b-4c55-9e7e-%012d', $i);
            $answer = sprintf('8a1f0c52-4e7b-4c55-9e7e-%012d', $i);
            [$a, $b] = $this->together(['finish', $test, $answer], ['finish', $test, $answer]);
            $why = "round {$i}: " . json_encode([$a, $b]);

            self::assertArrayNotHasKey('error', $a, $why);
            self::assertArrayNotHasKey('error', $b, $why);
            self::assertSame($a['session'], $b['session'], $why);
            self::assertSame(1, (int) $a['stored'] + (int) $b['stored'], $why . ' stores the answer once');
            self::assertSame(1, (int) ($a['submit'] === 'ok') + (int) ($b['submit'] === 'ok'), $why . ' submits once; the other is told it is done');
            self::assertSame(1, $this->rows("learn_sessions WHERE client_uuid = '{$test}' AND state = 'submitted'"), $why);
            self::assertSame(1, $this->rows("learn_responses WHERE client_uuid = '{$answer}'"), $why);
        }
        self::assertSame(self::ROUNDS, $this->rows('learn_responses r WHERE ' . \Whity\Core\Learning\Practice::COUNTED), 'each answer counts once');
        self::assertSame(self::ROUNDS, $this->rows('learn_responses'));
    }

    public function testTwoTaggersAtOnceLeaveOneWritersTags(): void
    {
        for ($i = 1; $i <= self::ROUNDS; $i++) {
            [$a, $b] = $this->together(['tag', 'heart', 'read-bp'], ['tag', 'vessels', '-']);
            $why = "round {$i}: " . json_encode([$a, $b]);
            self::assertSame([true, true], [$a['ok'] ?? $a, $b['ok'] ?? $b], $why);
            $values = $this->column('SELECT facet_value_id FROM learn_item_facet_values WHERE item_id = 1 ORDER BY 1');
            $skills = $this->column('SELECT skill_id FROM learn_item_skills WHERE item_id = 1 ORDER BY 1');
            self::assertContains([$values, $skills], [[[1], [1]], [[2], []]], $why . ' never a mix of the two');
        }
    }

    public function testTwoPluginsNamingOneNewTopicAtOnceBothSucceed(): void
    {
        for ($i = 1; $i <= self::ROUNDS; $i++) {
            [$a, $b] = $this->together(['topic', 'unit-' . $i, '-'], ['topic', 'unit-' . $i, '-']);
            $why = "round {$i}: " . json_encode([$a, $b]);
            self::assertSame([true, true], [$a['ok'] ?? $a, $b['ok'] ?? $b], $why);
            self::assertSame(1, $this->rows("learn_facets WHERE key = 'unit-{$i}'"), $why);
            self::assertSame(2, $this->rows("learn_facet_values v JOIN learn_facets f ON f.id = v.facet_id WHERE f.key = 'unit-{$i}'"), $why);
        }
    }

    /**
     * Starts both, lets them through the gate at once, and returns what each said.
     *
     * @param list<string> $first
     * @param list<string> $second
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function together(array $first, array $second): array
    {
        $base = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN'));
        $dsn = preg_replace('/dbname=[^;]+/', 'dbname=' . $this->one('SELECT current_database()'), $base) ?? $base;
        $user = (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity');
        $password = (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev');
        $schema = (string) $this->one('SELECT current_schema()');

        $this->pdo->query('SELECT pg_advisory_lock(4242)');
        $procs = [];
        $pipes = [];
        foreach ([$first, $second] as $i => $args) {
            $procs[$i] = proc_open([PHP_BINARY, __DIR__ . '/fixtures/learn-race.php', $dsn, $user, $password, $schema, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }
        // Both are waiting at the gate once each holds a connection.
        for ($tries = 0; $tries < 200 && (int) $this->one("SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND objid = 4242 AND NOT granted") < 2; $tries++) {
            usleep(50000);
        }
        $this->pdo->query('SELECT pg_advisory_unlock(4242)');
        $out = [];
        foreach ($procs as $i => $proc) {
            $text = trim((string) stream_get_contents($pipes[$i][1])) . trim((string) stream_get_contents($pipes[$i][2]));
            if (is_resource($proc)) {
                proc_close($proc);
            }
            $decoded = json_decode($text, true);
            $out[$i] = is_array($decoded) ? $decoded : ['error' => $text];
        }

        return [$out[0], $out[1]];
    }

    private function rows(string $from): int
    {
        return (int) $this->one('SELECT COUNT(*) FROM ' . $from);
    }

    /** @return list<int> */
    private function column(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function one(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
