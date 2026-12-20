<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Realtime;

use PHPUnit\Framework\TestCase;
use Whity\Core\Realtime\PluginLiveTopics;

/**
 * #2862: which plugin topics a person may hear. Only those of plugins that are
 * on in the workspace asked about, and only those whose permission the person
 * holds there.
 */
final class PluginLiveTopicsTest extends TestCase
{
    public function testABadTopicIsLeftOutAndTheRestStay(): void
    {
        $topics = new PluginLiveTopics();
        $refused = $topics->registerPlugin('exam_board', [
            'results' => 'exams:read',
            'Results!' => 'exams:read',
            'core_gated' => 'messages:read',
            'borrowed' => 'billing_plus:read',
            'no_permission' => 42,
        ], ['exams:read'], static fn (string $p): bool => $p === 'messages:read', static fn (int $t): bool => true);

        self::assertCount(3, $refused);
        self::assertSame('exams:read', $topics->permissionFor('exam_board', 'results'));
        self::assertSame('messages:read', $topics->permissionFor('exam_board', 'core_gated'));
        self::assertNull($topics->permissionFor('exam_board', 'borrowed'));
        self::assertNull($topics->permissionFor('exam_board', 'Results!'));
        self::assertNull($topics->permissionFor('other', 'results'), 'another plugin\'s topic of the same name is not this one');
    }

    public function testNotAnArrayIsRefusedWhole(): void
    {
        self::assertSame(
            ['getLiveTopics() must return an array of topic => permission'],
            (new PluginLiveTopics())->registerPlugin('x', 'results', [], static fn (): bool => true, static fn (): bool => true),
        );
    }

    public function testTooManyTopicsAreCut(): void
    {
        $many = [];
        for ($i = 0; $i < PluginLiveTopics::MAX_PER_PLUGIN + 3; $i++) {
            $many["t{$i}"] = 'x:read';
        }
        $topics = new PluginLiveTopics();
        self::assertCount(3, $topics->registerPlugin('x', $many, ['x:read'], static fn (): bool => false, static fn (): bool => true));
        self::assertCount(PluginLiveTopics::MAX_PER_PLUGIN, $topics->readableBy(1, static fn (): bool => true));
    }

    public function testAPersonHearsOnlyTopicsWhosePermissionTheyHold(): void
    {
        $topics = $this->twoPlugins();
        $holds = static fn (string $permission): bool => $permission === 'exams:read';

        self::assertSame(
            [['plugin' => 'exam_board', 'topic' => 'results'], ['plugin' => 'exam_board', 'topic' => 'intake']],
            $topics->readableBy(1, $holds),
            'both exam_board topics are gated on exams:read; kitchen:read is not held',
        );
        self::assertSame([], $topics->readableBy(1, static fn (): bool => false), 'no permission, no topic');
    }

    public function testATopicIsHeardOnlyWhereItsPluginIsOn(): void
    {
        $topics = $this->twoPlugins();
        $all = static fn (): bool => true;

        self::assertSame(
            [['plugin' => 'exam_board', 'topic' => 'results'], ['plugin' => 'exam_board', 'topic' => 'intake'], ['plugin' => 'kitchen', 'topic' => 'orders']],
            $topics->readableBy(1, $all),
        );
        self::assertSame([['plugin' => 'kitchen', 'topic' => 'orders']], $topics->readableBy(2, $all), 'exam_board is off in workspace 2');
    }

    public function testEachPermissionIsAskedOnce(): void
    {
        $asked = [];
        $this->twoPlugins()->readableBy(1, static function (string $p) use (&$asked): bool {
            $asked[] = $p;

            return true;
        });
        self::assertSame(['exams:read', 'kitchen:read'], $asked);
    }

    private function twoPlugins(): PluginLiveTopics
    {
        $topics = new PluginLiveTopics();
        $topics->registerPlugin('exam_board', ['results' => 'exams:read', 'intake' => 'exams:read'], ['exams:read'], static fn (): bool => false, static fn (int $t): bool => $t === 1);
        $topics->registerPlugin('kitchen', ['orders' => 'kitchen:read'], ['kitchen:read'], static fn (): bool => false, static fn (int $t): bool => true);

        return $topics;
    }
}
