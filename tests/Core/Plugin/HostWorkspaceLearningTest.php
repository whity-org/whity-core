<?php

declare(strict_types=1);

namespace Tests\Core\Plugin;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Learning\Results;
use Whity\Core\Plugin\HostWorkspaceLearning;
use Whity\Sdk\Learning\LearningRefused;

/**
 * SDK 1.280: what `$ctx->learning()` lets a plugin do in its own workspace,
 * and what it never gets (design 57, section 4).
 */
final class HostWorkspaceLearningTest extends TestCase
{
    public function testAPluginWorksInItsWorkspaceOnlyAndGetsNoSmallGroupTotals(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Northwind', 'northwind')");
        $pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (61, 1, 'Ahmad Khalil'), (62, 1, 'Ibrahim Mansour'), (71, 2, 'Northwind learner')");
        $pdo->exec("INSERT INTO learn_courses (id, tenant_id, handle, title, status) VALUES (1, 1, 'bp-basics', '{\"en\":\"Blood pressure basics\"}', 'published'), (2, 2, 'theirs', '{\"en\":\"Theirs\"}', 'published')");
        SchemaFromMigrations::syncSequences($pdo);
        (new \Whity\Core\Settings\TenantSettingsRepository($pdo))->set(1, \Whity\Core\Settings\SettingsRegistry::LEARNING_ENABLED, 'true');
        (new \Whity\Core\Settings\TenantSettingsRepository($pdo))->set(2, \Whity\Core\Settings\SettingsRegistry::LEARNING_ENABLED, 'true');
        $registered = new HostWorkspaceLearning($pdo, new Results($pdo, 'test-secret'), static fn (): ?int => null);
        $learning = $registered->pinnedTo(static fn (): int => 1, static fn (string $permission, int $t): bool => true);

        self::assertSame([1], array_column($learning->courses(), 'id'));
        $saved = $learning->saveDraft(1, 'q1', 'true_false', [
            'stem' => ['en' => 'The heart has four chambers.'], 'answer_key' => ['correct' => ['true']],
            'options' => [['id' => 'true', 'text' => ['en' => 'True'], 'reason' => ['en' => 'Two atria, two ventricles']], ['id' => 'false', 'text' => ['en' => 'False'], 'reason' => ['en' => 'It has four']]],
        ]);
        self::assertTrue($saved['created']);
        $item = $learning->items(1)[0];
        self::assertSame('draft', $item['status'], 'waits for a person');
        self::assertSame('plugin', $item['latest']['origin']);
        self::assertNull($item['published_version_id']);

        $learning->enrol(1, 61);
        $learning->enrol(1, 62, 'a');
        $totals = $learning->totals(1);
        self::assertFalse($totals['shown'], 'two learners is under five');
        self::assertArrayNotHasKey('rows', $totals);

        foreach ([static fn () => $learning->items(2), static fn () => $learning->enrol(1, 71), static fn () => $learning->totals(2)] as $i => $call) {
            try {
                $call();
                self::fail("call {$i} reached another workspace");
            } catch (LearningRefused $e) {
                self::assertSame(404, $e->status);
            }
        }

        $this->expectException(\RuntimeException::class);
        $registered->courses();
    }

    /** @return array{\PDO, HostWorkspaceLearning} */
    private static function workspace(): array
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (61, 1, 'Ahmad Khalil')");
        $pdo->exec("INSERT INTO learn_courses (id, tenant_id, handle, title, status) VALUES (1, 1, 'bp-basics', '{\"en\":\"Blood pressure basics\"}', 'published')");
        SchemaFromMigrations::syncSequences($pdo);

        return [$pdo, new HostWorkspaceLearning($pdo, new Results($pdo, 'test-secret'), static fn (): ?int => null)];
    }

    /** @param array<string, \Closure(): mixed> $calls */
    private static function allRefused(array $calls, int $status): void
    {
        foreach ($calls as $what => $call) {
            try {
                $call();
                self::fail($what . ' was allowed');
            } catch (LearningRefused $e) {
                self::assertSame($status, $e->status, $what);
            }
        }
    }

    public function testWithLearningOffAPluginGetsNothing(): void
    {
        [, $registered] = self::workspace();
        $learning = $registered->pinnedTo(static fn (): int => 1, static fn (string $permission, int $t): bool => true);
        self::allRefused([
            'courses' => static fn () => $learning->courses(),
            'items' => static fn () => $learning->items(1),
            'enrol' => static fn () => $learning->enrol(1, 61),
            'totals' => static fn () => $learning->totals(1),
        ], 404);
    }

    public function testAPluginNeedsTheApprovedPermissionForEachKindOfCall(): void
    {
        [$pdo, $registered] = self::workspace();
        (new \Whity\Core\Settings\TenantSettingsRepository($pdo))->set(1, \Whity\Core\Settings\SettingsRegistry::LEARNING_ENABLED, 'true');
        $asked = [];
        $none = $registered->pinnedTo(static fn (): int => 1, static function (string $permission, int $t) use (&$asked): bool {
            $asked[] = $permission;

            return false;
        });
        self::allRefused([
            'courses' => static fn () => $none->courses(),
            'items' => static fn () => $none->items(1),
            'saveDraft' => static fn () => $none->saveDraft(1, 'q1', 'true_false', []),
            'saveTopic' => static fn () => $none->saveTopic(1, 'chapter', ['en' => 'Chapter'], []),
            'saveSkill' => static fn () => $none->saveSkill(1, 'read-bp', ['en' => 'Reading blood pressure']),
            'tag' => static fn () => $none->tag(1, 'q1', [], []),
            'enrol' => static fn () => $none->enrol(1, 61),
            'endEnrolment' => static fn () => $none->endEnrolment(1, 61),
            'totals' => static fn () => $none->totals(1),
        ], 403);
        self::assertSame(['learn_courses:read', 'learn_items:read', 'learn_items:write', 'learn_courses:manage', 'learn_courses:manage', 'learn_items:write', 'learn_enrolments:manage', 'learn_enrolments:manage', 'learn_results:read_all'], $asked);
        self::assertSame(0, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_enrolments'));

        $reader = $registered->pinnedTo(static fn (): int => 1, static fn (string $permission, int $t): bool => $permission === 'learn_courses:read' && $t === 1);
        self::assertSame([1], array_column($reader->courses(), 'id'));
        self::allRefused(['enrol' => static fn () => $reader->enrol(1, 61)], 403);
    }

    public function testAPluginNamesTopicsAndSkillsTagsQuestionsAndSeesNamedTotals(): void
    {
        [$pdo, $registered] = self::workspace();
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Northwind', 'northwind')");
        $pdo->exec("INSERT INTO learn_courses (id, tenant_id, handle, title, status) VALUES (2, 2, 'theirs', '{\"en\":\"Theirs\"}', 'published')");
        $pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (62, 1, 'Ibrahim Mansour'), (63, 1, 'Emad Nasser'), (64, 1, 'Awss Haddad'), (65, 1, 'Amro Saleh')");
        SchemaFromMigrations::syncSequences($pdo);
        foreach ([1, 2] as $t) {
            (new \Whity\Core\Settings\TenantSettingsRepository($pdo))->set($t, \Whity\Core\Settings\SettingsRegistry::LEARNING_ENABLED, 'true');
        }
        $learning = $registered->pinnedTo(static fn (): int => 1, static fn (string $permission, int $t): bool => true);

        $learning->saveTopic(1, 'chapter', ['en' => 'Chapter', 'ar' => 'الفصل'], [
            ['key' => 'heart', 'name' => ['en' => 'The heart', 'ar' => 'القلب']],
            ['key' => 'vessels', 'name' => ['en' => 'Blood vessels']],
        ]);
        $learning->saveSkill(1, 'read-bp', ['en' => 'Reading blood pressure']);
        $saved = $learning->saveDraft(1, 'q1', 'true_false', [
            'stem' => ['en' => 'The heart has four chambers.'], 'answer_key' => ['correct' => ['true']],
            'options' => [['id' => 'true', 'text' => ['en' => 'True']], ['id' => 'false', 'text' => ['en' => 'False']]],
        ]);
        $learning->tag(1, 'q1', ['chapter' => ['heart']], ['read-bp']);
        self::assertSame(1, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_item_facet_values'));
        self::assertSame(1, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_item_skills'));

        self::allRefused([
            'a question not in the course' => static fn () => $learning->tag(1, 'nope', [], []),
            'another workspace' => static fn () => $learning->tag(2, 'q1', [], []),
            'a topic in another workspace' => static fn () => $learning->saveTopic(2, 'chapter', ['en' => 'Chapter'], []),
        ], 404);
        self::allRefused(['a value not in the course' => static fn () => $learning->tag(1, 'q1', ['chapter' => ['lungs']], [])], 422);
        self::assertSame(1, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_item_facet_values'), 'a refused tag keeps the old ones');

        self::fiveAnswer($pdo, $learning, $saved);
        $totals = $learning->totals(1);
        self::assertTrue($totals['shown']);
        self::assertSame([['id' => $totals['by_facet_value'][0]['id'], 'topic' => 'chapter', 'key' => 'heart', 'name' => ['en' => 'The heart', 'ar' => 'القلب'], 'total' => 5, 'correct' => 4]], $totals['by_facet_value']);
        self::assertSame([['id' => $totals['by_skill'][0]['id'], 'key' => 'read-bp', 'name' => ['en' => 'Reading blood pressure'], 'total' => 5, 'correct' => 4]], $totals['by_skill']);
    }

    public function testANamingOrTaggingThatFailsPartwayChangesNothing(): void
    {
        [$pdo, $learning] = self::enabled();
        self::allRefused(['a bad second value' => static fn () => $learning->saveTopic(1, 'chapter', ['en' => 'Chapter'], [
            ['key' => 'heart', 'name' => ['en' => 'The heart']],
            ['key' => 'Not A Key', 'name' => ['en' => 'Lungs']],
        ])], 422);
        self::assertSame(0, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_facets'), 'the group is not saved');
        self::assertSame(0, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_facet_values'), 'nor the first value');

        $learning->saveTopic(1, 'chapter', ['en' => 'Chapter'], [['key' => 'heart', 'name' => ['en' => 'The heart']]]);
        $learning->saveSkill(1, 'read-bp', ['en' => 'Reading blood pressure']);
        self::draft($learning);
        $learning->tag(1, 'q1', ['chapter' => ['heart']], ['read-bp']);
        self::allRefused([
            'a skill that is not text' => static fn () => $learning->tag(1, 'q1', [], [['read-bp']]), // @phpstan-ignore-line refused at run time too
            'a topic that is not a list' => static fn () => $learning->tag(1, 'q1', ['chapter' => 'heart'], []), // @phpstan-ignore-line refused at run time too
            'a value that is not text' => static fn () => $learning->tag(1, 'q1', ['chapter' => [['heart']]], []), // @phpstan-ignore-line refused at run time too
            'a skill not in the course, after a good topic' => static fn () => $learning->tag(1, 'q1', ['chapter' => ['heart']], ['nope']),
        ], 422);
        self::assertSame(1, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_item_facet_values'), 'the old tags stay');
        self::assertSame(1, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_item_skills'));
    }

    public function testTopicValuesSentAgainInAnotherOrderTakeThatOrder(): void
    {
        [$pdo, $learning] = self::enabled();
        $values = [['key' => 'heart', 'name' => ['en' => 'The heart']], ['key' => 'vessels', 'name' => ['en' => 'Blood vessels']]];
        $learning->saveTopic(1, 'chapter', ['en' => 'Chapter'], $values);
        $learning->saveTopic(1, 'chapter', ['en' => 'Chapter'], array_reverse($values));

        $stmt = $pdo->query('SELECT key FROM learn_facet_values ORDER BY position, id');
        self::assertNotFalse($stmt);
        self::assertSame(['vessels', 'heart'], $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testKeysMadeOfDigitsWorkInAndOut(): void
    {
        [$pdo, $learning] = self::enabled();
        $learning->saveTopic(1, '1', ['en' => 'Unit'], [['key' => '2', 'name' => ['en' => 'Unit two']]]);
        $learning->saveSkill(1, '3', ['en' => 'Skill three']);
        $saved = self::draft($learning);
        // PHP turns the key "1" of this array into the number 1.
        $learning->tag(1, 'q1', ['1' => ['2']], ['3']);
        self::assertSame(1, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_item_facet_values'));
        self::assertSame(1, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_item_skills'));

        self::fiveAnswer($pdo, $learning, $saved);
        $totals = $learning->totals(1);
        self::assertSame(['1', '2', ['en' => 'Unit two']], [$totals['by_facet_value'][0]['topic'], $totals['by_facet_value'][0]['key'], $totals['by_facet_value'][0]['name']]);
        self::assertSame(['3', ['en' => 'Skill three']], [$totals['by_skill'][0]['key'], $totals['by_skill'][0]['name']]);
        self::assertSame('{"topic":"1","key":"2"}', json_encode(['topic' => $totals['by_facet_value'][0]['topic'], 'key' => $totals['by_facet_value'][0]['key']]), 'text in JSON too');
    }

    /** @return array{\PDO, HostWorkspaceLearning} learning on, every permission approved */
    private static function enabled(): array
    {
        [$pdo, $registered] = self::workspace();
        (new \Whity\Core\Settings\TenantSettingsRepository($pdo))->set(1, \Whity\Core\Settings\SettingsRegistry::LEARNING_ENABLED, 'true');
        $pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (62, 1, 'Ibrahim Mansour'), (63, 1, 'Emad Nasser'), (64, 1, 'Awss Haddad'), (65, 1, 'Amro Saleh')");

        return [$pdo, $registered->pinnedTo(static fn (): int => 1, static fn (string $permission, int $t): bool => true)];
    }

    /** @return array{item_id: int, version_id: int, version_no: int, created: bool} */
    private static function draft(HostWorkspaceLearning $learning): array
    {
        return $learning->saveDraft(1, 'q1', 'true_false', [
            'stem' => ['en' => 'The heart has four chambers.'], 'answer_key' => ['correct' => ['true']],
            'options' => [['id' => 'true', 'text' => ['en' => 'True']], ['id' => 'false', 'text' => ['en' => 'False']]],
        ]);
    }

    /**
     * Five learners answer the question once each, four of them right.
     *
     * @param array{item_id: int, version_id: int, version_no: int, created: bool} $saved
     */
    private static function fiveAnswer(\PDO $pdo, HostWorkspaceLearning $learning, array $saved): void
    {
        foreach ([61, 62, 63, 64, 65] as $i => $contact) {
            $learning->enrol(1, $contact);
            $pdo->prepare("INSERT INTO learn_responses (tenant_id, client_uuid, contact_id, course_id, item_id, item_version_id, answer, correct, seconds, answered_at)
                           VALUES (1, :u, :c, 1, :i, :v, '{\"choices\":[\"true\"]}', :ok, 5, CURRENT_TIMESTAMP)")
                ->execute([':u' => sprintf('8a1f0c52-4e7b-4c55-9e7e-%012d', $contact), ':c' => $contact, ':i' => $saved['item_id'], ':v' => $saved['version_id'], ':ok' => $i < 4 ? 1 : 0]);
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
