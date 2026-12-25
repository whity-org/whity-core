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
            'enrol' => static fn () => $none->enrol(1, 61),
            'endEnrolment' => static fn () => $none->endEnrolment(1, 61),
            'totals' => static fn () => $none->totals(1),
        ], 403);
        self::assertSame(['learn_courses:read', 'learn_items:read', 'learn_items:write', 'learn_enrolments:manage', 'learn_enrolments:manage', 'learn_results:read_all'], $asked);
        self::assertSame(0, (int) self::one($pdo, 'SELECT COUNT(*) FROM learn_enrolments'));

        $reader = $registered->pinnedTo(static fn (): int => 1, static fn (string $permission, int $t): bool => $permission === 'learn_courses:read' && $t === 1);
        self::assertSame([1], array_column($reader->courses(), 'id'));
        self::allRefused(['enrol' => static fn () => $reader->enrol(1, 61)], 403);
    }

    /** One value from the test database. */
    private static function one(\PDO $pdo, string $sql): mixed
    {
        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
