<?php

declare(strict_types=1);

namespace Tests\Core\Plugin;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Learning\Results;
use Whity\Core\Plugin\HostWorkspaceLearning;
use Whity\Sdk\Learning\LearningRefused;

/**
 * SDK 1.272: what `$ctx->learning()` lets a plugin do in its own workspace,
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
        $registered = new HostWorkspaceLearning($pdo, new Results($pdo, 'test-secret'), static fn (): ?int => null);
        $learning = $registered->pinnedTo(static fn (): ?int => 1);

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
}
